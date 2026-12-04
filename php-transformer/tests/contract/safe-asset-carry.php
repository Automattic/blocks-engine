<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PlanWrites;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$files = array(
    'index.html' => '<link rel="stylesheet" href="theme.css"><main><p>Home</p></main>',
    'theme.css' => 'main { color: red; }',
    'block.json' => '{"name":"example/root"}',
    'blocks/hero/block.json' => '{"name":"example/hero","render":"file:./render.php","style":"file:./style.css"}',
    'blocks/hero/style.css' => '.hero { color: red; }',
);
$disallowed = array(
    'render.php' => '<?php /* static fixture */',
    'index.asset.php' => '<?php /* static fixture */',
    'file.phtml' => 'fixture',
    '.htaccess' => 'fixture',
    'file.php.png' => 'fixture',
    'file.png.php' => 'fixture',
    'file.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>',
);
foreach ($disallowed as $name => $content) {
    $files['blocks/hero/' . $name] = $content;
}
$files[] = array('path' => 'mismatch.png', 'mime_type' => 'text/css', 'content' => 'main{}');
$reports = (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['source_reports'];
$plan = $reports['wordpress_site_plan'] ?? null;
if (!is_array($plan) || !in_array('theme.css', array_column($plan['writes'], 'source_path'), true)) {
    throw new RuntimeException('Expected a plan retaining the linked stylesheet.');
}
foreach ($plan['writes'] as $write) {
    if ('theme_asset' === $write['kind'] && (isset($disallowed[basename($write['target_path'])]) || 'mismatch.png' === $write['source_path'])) {
        throw new RuntimeException('Disallowed theme asset: ' . $write['target_path']);
    }
}
$invalidPlan = $plan;
$invalidPlan['writes'][] = PlanWrites::inline('theme_asset', 'assets/extra.phtml', 'fixture');
$invalidPlan['plan_identity'] = WordPressSitePlan::planIdentity($invalidPlan);
try {
    WordPressSitePlan::assertValid($invalidPlan);
    throw new RuntimeException('An unbound theme asset write was accepted.');
} catch (InvalidArgumentException $error) {
    if (!str_contains($error->getMessage(), 'asset write lacks a corresponding asset')) throw $error;
}
$blocks = array_column($reports['companion_plugin_payload']['blocks'], null, 'name');
if (!isset($blocks['root'], $blocks['hero']) || isset($blocks['root']['assets']) || isset($blocks['hero']['render']) || isset($blocks['hero']['block_json']['render']) || array('style.css') !== array_keys($blocks['hero']['assets'] ?? array())) {
    throw new RuntimeException('Companion payload must contain only eligible block assets.');
}

foreach (array('<!-- <?php marker ?> -->', '<!-- <?= marker ?> -->', '<?marker ?>') as $source) {
    $html = '<my-pricing><div class="tier"><h3>Basic</h3><p>$9</p>' . $source . '</div><div class="tier"><h3>Pro</h3><p>$19</p></div><div class="tier"><h3>Max</h3><p>$49</p></div></my-pricing>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $generated = $result['source_reports']['generated_blocks'] ?? array();
    $content = $result['blocks'][0]['attrs']['content'] ?? null;
    if (array() === $generated || !is_string($content) || str_contains($content, '<?') || str_contains(implode('', array_column($generated, 'render')), '<?')) {
        throw new RuntimeException('Generated render and reference content must not contain PHP open tags.');
    }
}
echo "Safe asset carry contract passed\n";
