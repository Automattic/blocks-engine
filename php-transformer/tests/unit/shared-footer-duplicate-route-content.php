<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// One page captured at two addresses repeats all of its content. That repetition
// is not evidence of chrome, so the content must not leave for the footer part,
// which the generic templates show on every other route.
$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$compile = static function (array $bodies): array {
    $files = array();
    foreach ($bodies as $path => $body) {
        $files[$path] = '<html><head><title>Site</title></head><body><div class="site">'
            . '<header class="site-header"><p>Site</p><nav><a href="/index.html">Home</a> <a href="/basket/index.html">Basket</a></nav></header>'
            . $body . (str_contains($body, '<footer') ? '' : '<footer class="site-footer"><p>Shared footer</p></footer>') . '</div></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return array('parts' => implode('', array_column($plan['template_parts'], 'canonical_block_markup')), 'pages' => array_column($plan['pages'], 'canonical_block_markup', 'source_path'));
};
$home = '<main><h1>Home</h1><p>Welcome home.</p></main>';
$basket = '<div class="view"><h1>Basket</h1><p>Nothing here yet.</p></div>';

// Two addresses of one page, without a main landmark to stop the run. Their
// footer differs from the home footer, so the part serves only the two copies.
$plan = $compile(array('basket/index.html' => $basket, 'basket/index-2.html' => $basket, 'index.html' => $home . '<footer class="home-footer"><p>Home footer</p></footer>'));
$assert(!str_contains($plan['parts'], 'Nothing here yet.'), 'The repeated page content stays out of the shared parts.');
foreach (array('basket/index.html', 'basket/index-2.html') as $source) $assert(1 === substr_count($plan['pages'][$source], 'Nothing here yet.'), $source . ' keeps its own content.');
$assert(str_contains($plan['parts'], 'Shared footer'), 'The footer is still shared.');

// A third, different page proves which siblings are chrome again.
$chrome = '<div class="notice"><p>Repeated notice</p></div>';
$plan = $compile(array('index.html' => '<div><h1>Home</h1><p>Welcome home.</p></div>' . $chrome, 'basket/index.html' => $basket . $chrome, 'basket/index-2.html' => $basket . $chrome));
$assert(1 === substr_count($plan['parts'], 'Repeated notice') && !str_contains($plan['parts'], 'Nothing here yet.'), 'Chrome every different page repeats still joins the footer part.');
foreach ($plan['pages'] as $source => $page) $assert(!str_contains($page, 'Repeated notice'), $source . ' does not keep the moved chrome.');

echo "shared-footer-duplicate-route-content: passed\n";
