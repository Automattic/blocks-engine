<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A card a press turns over: both faces stay native blocks, and the theme
// gets what it needs to turn them.
$poses = '{"poses":["rotateY(0deg)","rotateY(180deg)"]}';
$html = '<!doctype html><html><head><title>Card</title><style>.card{perspective:900px}.turn{position:relative;height:160px;transform-style:preserve-3d}.side{position:absolute;inset:0;backface-visibility:hidden}.back{transform:rotateY(180deg)}</style></head><body><main><h1>Cards</h1>'
    . '<div class="card" role="button" tabindex="0" aria-label="Sample card" data-blocks-engine-capture-transform-toggle-trigger=""><div class="turn" style="transform:rotateY(-2deg)" data-blocks-engine-capture-transform-toggle="' . htmlspecialchars($poses, ENT_QUOTES) . '">'
    . '<div class="side"><h2>Front text</h2></div><div class="side back"><p>Back text</p></div></div></div>'
    . '</main><script data-blocks-engine-capture-transform-toggle-runtime>throw new Error("capture plumbing must not ship");</script></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$bootstrap = '';
foreach ($plan['writes'] as $operation) if ('theme_bootstrap' === ($operation['kind'] ?? '')) $bootstrap = $operation['canonical_payload'] ?? $operation['payload']['data'] ?? '';
if (1 !== substr_count($bootstrap, 'function replayTransformToggles()')) throw new RuntimeException('Exactly one engine-owned toggle runtime is emitted.');
if (str_contains(json_encode(array($plan, $result['assets'])), 'capture plumbing must not ship')) throw new RuntimeException('The capture script must not ship as a theme script.');

$carried = array();
$names = array();
$visit = static function (array $blocks) use (&$visit, &$carried, &$names): void {
    foreach ($blocks as $block) {
        $names[$block['blockName']] = true;
        $carried += $block['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array();
        $visit($block['innerBlocks'] ?? array());
    }
};
$visit($result['blocks']);
ksort($carried);
$expected = array('aria-label' => 'Sample card', 'data-blocks-engine-capture-transform-toggle' => $poses, 'data-blocks-engine-capture-transform-toggle-trigger' => '', 'role' => 'button', 'tabindex' => '0');
if ($expected !== $carried) throw new RuntimeException('The rendered card keeps its poses, trigger and name: ' . json_encode($carried));
if (array() !== array_diff(array_keys($names), array('core/group', 'core/heading', 'core/paragraph'))) throw new RuntimeException('Both faces stay native blocks: ' . json_encode(array_keys($names)));
if ('pass' !== (new BlockValidityValidator())->validateBlocks($result['blocks'])['status']) throw new RuntimeException('Toggle evidence must not invalidate editor blocks.');
echo "Transform toggle runtime contract passed.\n";
