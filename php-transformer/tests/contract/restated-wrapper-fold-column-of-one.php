<?php
declare(strict_types=1);

/**
 * A painted flex column whose only item is a padded block (`.card` around
 * `.card-body`) folds into that block: the item takes the wrapper's colour
 * and classes, and the wrapper's `display: flex` is kept off it, so its own
 * content stays in block layout. Whatever the column or the item states that
 * would lay out differently without the wrapper keeps both boxes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$box = array(8, 120, 1424, 200);
$compile = static function (string $css = '', array $wrapper = array(), array $child = array(), string $before = '', string $inner = '') use ($box): array {
    $base = '.tile{position:relative;display:flex;flex-direction:column;min-width:0;background-color:#fff;background-clip:border-box;border:none}'
        . '.filling{flex:1 1 auto;padding:20px}.list .tile{padding:0;width:100%!important}.list .tile .filling{padding:50px 40px;font-family:Georgia,serif}';
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<section class="list" data-blocks-engine-node-id="h">' . $before . '<div class="tile" style="" data-blocks-engine-node-id="w"><div class="filling" data-blocks-engine-node-id="c">'
        . '<h2 data-blocks-engine-node-id="t">Prices</h2><table data-blocks-engine-node-id="b"><tbody data-blocks-engine-node-id="b1"><tr data-blocks-engine-node-id="b2"><td data-blocks-engine-node-id="b3">One session</td><td align="right" data-blocks-engine-node-id="b4">60</td></tr></tbody></table>' . $inner . '</div></div></section><p>Outro</p></main></body></html>';
    $padding = array('padding-top' => '50px', 'padding-right' => '40px', 'padding-bottom' => '50px', 'padding-left' => '40px', 'box-sizing' => 'border-box');
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '*{box-sizing:border-box}' . $base . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => $box), 'h' => array('box' => $box), 't' => array(), 'b' => array('styles' => array('display' => 'table')), 'b1' => array(), 'b2' => array(), 'b3' => array(), 'b4' => array(), 'p' => array(),
            'w' => array('box' => $box, 'styles' => $wrapper + array('display' => 'flex', 'flex-direction' => 'column', 'position' => 'relative', 'background-color' => 'rgb(255, 255, 255)', 'box-sizing' => 'border-box')),
            'c' => array('box' => $box, 'styles' => $child + $padding),
        )),
    )))->toArray();
    return array((string) $result['serialized_blocks'], (string) ($result['source_reports']['compiled_site']['theme']['static_css'] ?? ''));
};
$folds = static fn (string $markup): bool => 1 === preg_match('/<(?:div|section) class="(?=[^"]*\btile\b)(?=[^"]*\bfilling\b)[^"]*"/', $markup);

$failures = array();
[$markup, $css] = $compile();
if (! $folds($markup)) $failures[] = 'a painted column of one padded block keeps its wrapper';
if (1 !== preg_match('/:where\(:not\(\.[\w-]+\)\)\s*\{\s*display:\s*flex/', $css)) $failures[] = 'the folded block is still laid out as a flex column';
if (1 !== preg_match('/background-color:\s*#fff/', $css)) $failures[] = 'the folded block lost the wrapper colour';

foreach (array(
    'an item with a colour of its own' => array('.filling{background-color:#eee}', array(), array('background-color' => 'rgb(238, 238, 238)')),
    'a background image' => array('.tile{background-image:url(a.png)}', array('background-image' => 'url("a.png")')),
    'an item with a cap wider than the captured widths' => array('.filling{max-width:1600px}'),
    'a row' => array('.tile{flex-direction:row}', array('flex-direction' => 'row')),
    'a column that becomes a row between the captured widths' => array('@media(min-width:600px) and (max-width:900px){.tile{flex-direction:row}}'),
    'a column that centres its item between the captured widths' => array('@media(min-width:600px) and (max-width:900px){.tile{align-items:center}}'),
    'an item with a margin between the captured widths' => array('@media(min-width:600px) and (max-width:900px){.filling{margin:10px}}'),
    'an item whose padding a condition takes away' => array('@media(min-width:600px) and (max-width:900px){.list .tile .filling{padding:0}}'),
    'an item without padding' => array('.list .tile .filling{padding:0}', array(), array('padding-top' => '0px', 'padding-right' => '0px', 'padding-bottom' => '0px', 'padding-left' => '0px')),
    'a column with a generated item' => array('.tile::before{content:"New"}'),
    'a column of a fixed height' => array('.tile{height:200px}'),
    'a column that is itself a flex item between the captured widths' => array('@media(min-width:600px) and (max-width:900px){.list{display:flex}}'),
    'an item that holds a float' => array('.pull{float:left}', array(), array(), '', '<p class="pull" data-blocks-engine-node-id="p">Aside</p>'),
    'a column beside a float' => array('.pull{float:left}', array(), array(), '<p class="pull">Aside</p>'),
) as $case => $arguments) {
    if ($folds($compile(...$arguments)[0])) $failures[] = $case . ' lost its wrapper';
}

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-column-of-one:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-column-of-one: ok\n";
