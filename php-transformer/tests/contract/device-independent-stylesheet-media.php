<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A device-selected capture serializes every stylesheet inert and lets its
// selection script activate the selected profile's sheets. A sheet tagged with
// every profile applies under any selection, so the front end must load it at
// its authored media without waiting for that script: an importer that
// withholds capture scripts otherwise serves every page unstyled. Sheets for
// one profile keep their inert media and markers for the selection.
$link = static fn(string $href, string $devices): string => '<link rel="stylesheet" href="' . $href . '" media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">';
$html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Device stylesheets</title>'
    . $link('shared.css', 'desktop mobile') . $link('desktop.css', 'desktop') . $link('mobile.css', 'mobile')
    . '<style data-blocks-engine-capture-device-style="mobile desktop" data-blocks-engine-capture-source-media="screen" media="not all">.inline-shared{color:#0a0b0c}</style>'
    . '</head><body><main><h1 class="inline-shared">Title</h1><p class="lede">Neutral content</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $html,
    'shared.css' => 'h1{letter-spacing:3px}',
    'desktop.css' => '.lede{font-size:20px}',
    'mobile.css' => '.lede{font-size:14px}',
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$content = array_column($plan['assets'], 'content', 'target_path');
$markers = array();
foreach ($plan['assets'] as $asset) foreach ($asset['stylesheet_instances'] ?? array() as $instance) $markers[$asset['target_path']] = $instance['data-blocks-engine-capture-device-style'] ?? null;
$delivered = array();
foreach (ThemeBootstrap::stylesheetDelivery($plan['assets'], $plan['pages'], $plan['theme']['document_roots'] ?? array())['enqueues'] as $enqueue) {
    $bytes = (string) ($content[$enqueue['target_path']] ?? '');
    foreach (array('shared' => 'letter-spacing:3px', 'desktop' => 'font-size:20px', 'mobile' => '14px', 'inline' => '#0a0b0c') as $name => $needle) {
        if (str_contains($bytes, $needle)) $delivered[$name] = array($enqueue['media'], $markers[$enqueue['target_path']] ?? null);
    }
}
ksort($delivered);
$expected = array(
    'desktop' => array('not all', 'desktop'),
    'inline' => array('screen', null),
    'mobile' => array('not all', 'mobile'),
    'shared' => array('all', null),
);
if ($expected !== $delivered) {
    fwrite(STDERR, 'FAIL: every-profile sheets load at their authored media, profile sheets stay inert: ' . json_encode($delivered) . "\n");
    exit(1);
}

echo "device-independent-stylesheet-media contract passed\n";
