<?php
declare(strict_types=1);

/**
 * A page and its only section are the same box, and the author's rules name
 * the id of each. The section takes the page's place and keeps its own id;
 * the page's rules name that id instead, which weighs the same. An id
 * something other than a rule reads stays where it is, with its box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$box = array(0, 120, 1440, 400);
$compile = static function (string $css, string $before = '', array $child = array(), array $title = array(), string $outer = 'id="page" class="outer"') use ($box): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>' . $before
        . '<div class="around" data-blocks-engine-node-id="h"><div ' . $outer . ' data-blocks-engine-node-id="w"><div id="offer" class="inner" data-blocks-engine-node-id="c">'
        . '<h2 class="head" data-blocks-engine-node-id="t">Prices</h2><p class="text" data-blocks-engine-node-id="p">One session</p></div></div></div></main><footer><p>Foot</p></footer></body></html>';
    $boxes = array('box' => $box);
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'div,h2,p{margin:0;padding:0}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => $boxes, 'h' => $boxes, 'w' => $boxes + array('styles' => array('box-sizing' => str_contains($css, 'border-box') ? 'border-box' : 'content-box')), 'c' => $boxes + array('styles' => $child + array('box-sizing' => 'content-box')),
            't' => array('box' => array(0, 120, 1440, 40), 'styles' => $title + array('box-sizing' => 'content-box')), 'p' => array('box' => array(0, 160, 1440, 40), 'styles' => array('box-sizing' => 'content-box')),
        )),
    )))->toArray();
    $css = implode("\n", array_map(static fn (array $file): string => str_ends_with((string) ($file['path'] ?? ''), '.css') ? (string) ($file['content'] ?? '') : '', $result['assets'] ?? array()));
    return array((string) $result['serialized_blocks'], $css);
};
$folds = static fn (array $page): bool => 1 === preg_match('/<div (?=[^>]*\bid="offer")[^>]*class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', $page[0]) && ! str_contains($page[0], 'id="page"');
$failures = array();

$rules = '#page{width:auto;min-height:40px}#page .head{color:#123456}#offer{width:100%}';
$page = $compile($rules);
if (! $folds($page)) $failures[] = 'two boxes that are one keep a wrapper for the id of each: ' . $page[0];
if (! preg_match('/#offer(?![\w-])[^{}]*\{[^{}]*min-height:\s*40px/', $page[1])) $failures[] = 'the rule of the wrapper does not reach the box that took its place: ' . $page[1];
if (! preg_match('/#offer(?![\w-]) \.head[^{}]*\{[^{}]*color/', $page[1]) && ! preg_match('/#offer(?![\w-])[^{},]*\.head/', $page[1]) && ! str_contains($page[0], '123456')) $failures[] = 'a rule below the wrapper no longer reaches its element: ' . $page[1];
if (! $folds($both = $compile($rules . '#page>#offer{min-width:10px}')) || ! preg_match('/#offer#offer[^{}]*\{[^{}]*min-width:\s*10px/', $both[1])) $failures[] = 'a rule naming both boxes does not reach the one that is left: ' . $both[1];
if (! $folds($compile($rules . '#page{position:relative;left:0}#offer{position:relative;left:0px}'))) $failures[] = 'offsets of nothing on both boxes keep a wrapper';
if ($folds($compile($rules . '#page{position:relative;left:0}#offer{position:relative}@media(max-width:700px){#offer{left:9px}}'))) $failures[] = 'an offset of nothing moved over an offset the child has at some width';
// A wrapper left at its automatic width by a later rule leaves the child the width it has.
$auto = $compile('#page{width:1440px}#offer{width:1440px}.inner{width:100%}#page{width:auto;min-height:40px}');
if (! $folds($auto) || ! preg_match('/#page,#offer:where\(\.blocks-engine-attribute-[\w-]+\)\{min-height:40px\}/', $auto[1]) || preg_match('/#offer(?![^{},]*:where\(:not\()[^{},]*\{width:auto/', $auto[1])) $failures[] = 'the automatic width of the wrapper reaches a child that has its own: ' . $auto[1];
if ($folds($compile('#page{width:100%}@media(max-width:700px){#offer{width:100%}}#page{width:auto;min-height:40px}#offer{width:50%}'))) $failures[] = 'a width a later rule undid came back on the child';
$sized = $compile('#page{width:500px}#offer{width:100%}');
if (! $folds($sized) || ! preg_match('/#page,#offer:where\(\.blocks-engine-attribute-[\w-]+\)\{width:500px\}/', $sized[1]) || ! preg_match('/#offer:where\(:not\([^)]*\)\)\{width:100%\}/', $sized[1])) $failures[] = 'a size the child only filled beats the wrapper\'s: ' . $sized[1];
if (! $folds($compile($rules . '.phone .text{display:none}', '<script data-blocks-engine-capture-device-body>document.body.classList.add("phone")</script>'))) $failures[] = 'a class the phone sets for something else keeps a wrapper';
foreach (array(
    'a link that leads to the wrapper' => array($rules, '<p><a href="#page">Prices</a></p>'),
    'a rule reading the id as an attribute' => array($rules . '[id^="pa"]{min-width:0}'),
    'a rule for the box beside another' => array($rules . ':is(#page,.none) .text{color:#654321}'),
    'a rule a class the phone sets on the page switches on' => array($rules . '.phone #page{display:flex}', '<script data-blocks-engine-capture-device-body>var roots={"desktop":{"body":{"class":""}},"mobile":{"body":{"class":"phone"}}};document.body.classList.add("phone")</script>'),
    'a margin on each' => array($rules . '#page{margin-left:5px}#offer{margin-left:9px}'),
) as $case => $arguments) {
    if ($folds($compile(...$arguments))) $failures[] = $case . ' lost its wrapper';
}

// The wrapper names the only cell of a grid. A child that names none lands in it all the same.
$cell = static function (string $css, array $place) use ($box): bool {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p><div class="around" data-blocks-engine-node-id="h"><div class="outer" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
        . '<h2 class="head" data-blocks-engine-node-id="t">Prices</h2><p class="text" data-blocks-engine-node-id="p">One session</p></div></div></div></main><footer><p>Foot</p></footer></body></html>';
    $lines = array('grid-row-start' => 'auto', 'grid-row-end' => 'auto', 'grid-column-start' => 'auto', 'grid-column-end' => 'auto', 'justify-self' => 'auto', 'align-self' => 'auto', 'justify-items' => 'normal', 'align-items' => 'normal');
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'div,h2,p{margin:0;padding:0}.around{display:grid;grid-template-columns:1fr;grid-template-rows:1fr}.around>.outer{grid-area:1/1/2/2;position:relative}.inner{width:100%}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => $box), 'h' => array('box' => $box, 'styles' => $lines + array('display' => 'grid', 'grid-template-columns' => '1440px', 'grid-template-rows' => '400px')),
            'w' => array('box' => $box, 'styles' => array('position' => 'relative', 'grid-row-start' => '1', 'grid-row-end' => '2', 'grid-column-start' => '1', 'grid-column-end' => '2') + $lines), 'c' => array('box' => $box, 'styles' => $place + $lines),
            't' => array('box' => array(0, 120, 1440, 40)), 'p' => array('box' => array(0, 160, 1440, 40)),
        )),
    )))->toArray();
    return 1 === preg_match('/<div class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', (string) $result['serialized_blocks']);
};
if (! $cell('', array())) $failures[] = 'the only item of a one-cell grid stays around a child that names no cell';
if (! $cell('.around>.outer{height:100%}', array())) $failures[] = 'the height of a grid item stays around a child that never has a margin';
if ($cell('.around>.outer{height:100%}@media(max-width:700px){.inner{margin-bottom:20px}}', array())) $failures[] = 'the height of a grid item moved to a child that has a margin at some width';
if ($cell('.inner{grid-column:2}', array('grid-column-start' => '2'))) $failures[] = 'a child that names another cell took the place of the item';

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-two-ids:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-two-ids: ok\n";
