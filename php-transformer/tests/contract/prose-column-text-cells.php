<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page written after the import renders in the column the home page sets its
// text in. The text of a row's cells (cards) is only as wide as one card, so it
// gives no column; an article that holds most of the text beside a short note
// does. Declared styles and captured boxes agree on both.
$short = 'A card about one of our workshops.';
$long = 'An article that explains at length how the workshop started, who runs it today and which courses it will offer next year.';
$cases = array(
    'cards' => array('1fr 1fr', $short, $short, false),
    'an article beside a note' => array('2fr 1fr', $long, $short, true),
);
foreach ($cases as $name => [$tracks, $first, $second, $placed]) foreach (array('declared', 'captured') as $evidence) {
    $html = '<html><head><title>Home</title><style>body,p,h1{margin:0}.wrap{width:1080px;margin-left:180px}.row{display:grid;grid-template-columns:' . $tracks . '}</style></head><body><main><h1>Workshops</h1><div class="wrap"><div class="row" data-blocks-engine-node-id="row">'
        . '<div data-blocks-engine-node-id="a"><p data-blocks-engine-node-id="at">' . $first . '</p></div><div data-blocks-engine-node-id="b"><p data-blocks-engine-node-id="bt">' . $second . '</p></div></div></div></main></body></html>';
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html));
    $width = $placed ? 720 : 540;
    if ('captured' === $evidence) {
        $a = array('box' => array(180, 100, $width, 80));
        $b = array('box' => array(180 + $width, 100, 1080 - $width, 80));
        $files[] = box_tree_fixture_sidecar('index.html', $html, array('row' => array('box' => array(180, 100, 1080, 80)), 'a' => $a, 'at' => $a, 'b' => $b, 'bt' => $b), '', array('desktop' => BOX_TREE_FIXTURE_VIEWPORTS['desktop']));
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $new = array_column($plan['templates'], 'canonical_block_markup', 'slug')['page'];
    $found = 1 === preg_match('/margin-right:[^;"]+;margin-left:([^;"]+)/', $new, $match);
    if ($placed !== $found || ($found && !str_contains($match[1], '180px'))) {
        fwrite(STDERR, "FAIL: {$evidence}: {$name}: a new page must render in " . ($placed ? 'the article column' : 'no captured column') . "\n{$new}\n");
        exit(1);
    }
}
echo "prose-column-text-cells: ok\n";
