<?php
declare(strict_types=1);

/**
 * A page of pictures with short captions says nothing about the column a new
 * page sets its text in. Here the captions are the only text whose boxes the
 * capture proves as columns: as wide as a phone there, 200px wide on desktop.
 * A new page then takes the column of the home page's own text.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$css = 'body{margin:0}.canvas{position:relative;height:900px}.at{position:absolute}';
$page = static fn (string $title, string $main): string => '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"></head><body><header><nav><a href="/">Home</a><a href="/lamps/">Lamps</a><a href="/visit/">Visit</a></nav></header><main><div class="canvas">' . $main . '</div></main></body></html>';
$text = static fn (string $id, string $copy): string => '<div class="at" data-blocks-engine-node-id="' . $id . '"><p data-blocks-engine-node-id="' . $id . '-text">' . $copy . '</p></div>';
$box = static fn (string $id, array $desktop, array $mobile): array => array_fill_keys(array($id, $id . '-text'), array('box' => $desktop, 'viewports' => array('mobile' => array('box' => $mobile))));
$routes = array(
    'index.html' => array($page('Home', $text('intro', 'Furniture and lighting made by hand in a small workshop.')), $box('intro', array(120, 200, 800, 60), array(20, 200, 350, 90))),
    'lamps/index.html' => array($page('Lamps', $text('one', 'Brass lamp') . $text('two', 'Oak lamp')), $box('one', array(500, 200, 200, 30), array(20, 200, 350, 30)) + $box('two', array(900, 600, 200, 30), array(20, 600, 350, 30))),
    'visit/index.html' => array($page('Visit', '<img src="/map.png" alt="Map" width="600" height="400">'), array()),
);
$files = array(array('path' => 's.css', 'kind' => 'css', 'content' => $css));
foreach ($routes as $path => [$html, $nodes]) {
    $files[] = array('path' => $path, 'kind' => 'html', 'content' => $html);
    if (array() !== $nodes) $files[] = box_tree_fixture_sidecar($path, $html, $nodes, 'box-tree/' . str_replace('/', '-', $path) . '.json');
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$authored = array_column($plan['templates'], 'canonical_block_markup', 'slug')['authored-page'] ?? '';
// 120px from the left and 520px from the right at 1440px.
foreach (array(',120px)', ',520px)') as $needle) {
    if (!str_contains($authored, $needle)) throw new RuntimeException("A new page's text takes the home page's column ({$needle}), not a caption's: {$authored}");
}
echo "authored-page-caption-column: ok\n";
