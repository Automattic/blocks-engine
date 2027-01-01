<?php
declare(strict_types=1);

/**
 * Page builders put every section in a grid of one cell, inside a frame that
 * is as tall as its parent. The section takes the grid's place, and the grid
 * that holds the page's sections takes the frame's: what made the wrapper a
 * grid is kept off the child, and the size the child only filled gives way to
 * the wrapper's. Whatever would lay out, paint or place something differently
 * without the wrapper, at any width or on any device, keeps both boxes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$box = array(0, 120, 1440, 400);
$compile = static function (string $css, array $wrapper, array $child, string $style = '', string $devices = '', array $inner = array('display' => 'grid'), string $childAttributes = '') use ($box): string {
    $html = '<html><head><link rel="stylesheet" href="s.css">' . $devices . '</head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="around" data-blocks-engine-node-id="h"><div class="outer"' . $style . ' data-blocks-engine-node-id="w"><div class="inner"' . $childAttributes . ' data-blocks-engine-node-id="c">'
        . '<div class="rows" data-blocks-engine-node-id="r"><h2 class="head" data-blocks-engine-node-id="t">Prices</h2><p class="text" data-blocks-engine-node-id="p">One session</p></div></div></div></div></main><footer><p>Foot</p></footer></body></html>';
    $boxes = array('box' => $box, 'viewports' => array('mobile' => array('box' => array(0, 120, 390, 400))));
    $tracks = array('grid-template-columns' => '1440px', 'grid-template-rows' => '400px');
    $grid = static function (array $styles) use ($boxes, $tracks): array {
        $node = $boxes + array('styles' => $styles + ('grid' === ($styles['display'] ?? '') ? $tracks : array()));
        if ('grid' === ($styles['display'] ?? '')) $node['viewports']['mobile']['styles'] = array('grid-template-columns' => '390px');
        return $node;
    };
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'div,h2,p{margin:0;padding:0}.rows{display:grid}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => $boxes, 'h' => $boxes, 'w' => $grid($wrapper), 'c' => $grid($child), 'r' => $grid($inner),
            't' => array('box' => array(0, 120, 390, 40), 'styles' => array('align-self' => 'start')), 'p' => array('box' => array(0, 160, 390, 40), 'styles' => array('align-self' => 'start')),
        )),
    )))->toArray();
    return (string) $result['serialized_blocks'];
};
$folds = static fn (string $markup): bool => 1 === preg_match('/<div class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', $markup);
$failures = array();
$between = '@media(min-width:600px) and (max-width:900px)';

// A section in a grid of one cell.
$cell = '.outer{display:grid;grid-template-columns:100%;grid-template-rows:1fr;height:auto;width:100%;position:static}'
    . '.outer>.inner{grid-area:1/1/2/2;justify-self:start;align-self:start;position:relative;left:0}.around .outer .inner{width:100%}';
$section = array('position' => 'relative', 'left' => '0px', 'align-self' => 'start', 'justify-self' => 'start');
$grid = array('display' => 'grid');
if (! $folds($compile($cell, $grid, $section))) $failures[] = 'the only item of a grid of one cell keeps its wrapper';
if (! $folds($compile($cell . '.outer{min-height:300px}.rows{grid-template-rows:min-content 1fr}', $grid + array('min-height' => '300px'), $section))) $failures[] = 'a minimum height an unpainted item can take keeps its wrapper';
foreach (array(
    'a grid that gets a second column between the captured widths' => array($between . '{.outer{grid-template-columns:1fr 1fr}}'),
    'a grid that centres its item between the captured widths' => array($between . '{.outer{justify-items:center}}'),
    'a grid with a gap' => array('.outer{gap:10px}'),
    'a grid with a generated item' => array('.outer::before{content:"New"}'),
    'an item as wide as its content between the captured widths' => array($between . '{.around .outer .inner{width:auto}}'),
    'an item with a margin above it between the captured widths' => array($between . '{.around .outer .inner{margin-top:10px}}'),
    'an item whose first line has a margin' => array('.rows{display:block}.head{margin-top:20px}', array(), array(), array('display' => 'block')),
    'a minimum height over rows that would share it' => array('.outer{min-height:300px}', array('min-height' => '300px')),
    'a minimum height under a painted item' => array('.outer{min-height:300px}.rows{grid-template-rows:min-content 1fr}.inner{background-color:#eee}', array('min-height' => '300px'), array('background-color' => 'rgb(238, 238, 238)')),
) as $case => $arguments) {
    [$css, $wrapper, $child, $inner] = $arguments + array('', array(), array(), array('display' => 'grid'));
    if ($folds($compile($cell . $css, $wrapper + $grid, $child + $section, '', '', $inner))) $failures[] = $case . ' lost its wrapper';
}

// The grid of a page's sections in a frame as tall as its parent.
$frame = '.around>.outer{height:100%;width:auto;position:relative;left:0}.inner{display:grid;grid-template-rows:min-content 1fr;grid-template-columns:100%;width:100%;height:auto;position:static}.rows{display:contents}'
    . '.inner>.rows{align-self:start}';
$page = array('position' => 'relative', 'left' => '0px', 'top' => '0px', 'right' => '0px', 'bottom' => '0px');
if (! $folds($compile($frame, $page, array('display' => 'grid'), '', '', array('display' => 'grid', 'align-self' => 'start')))) $failures[] = 'a frame as tall as its parent stays around the grid that fills it';
$moved = array('left' => '63px') + $page;
$offset = '.around>.outer{position:relative;left:63px}.inner{display:grid;grid-template-rows:min-content 1fr;position:static}.inner>.rows{align-self:start}';
if (! $folds($compile($offset, $moved, array('display' => 'grid', 'position' => 'static')))) $failures[] = 'an offset box stays around the grid of its size';
if ($folds($compile($offset . '.head{position:absolute}', $moved, array('display' => 'grid', 'position' => 'static')))) $failures[] = 'an offset box left the box a rule places against it';
foreach (array(
    'a grid whose first row would grow' => $frame . '.inner{grid-template-rows:auto min-content}',
    'a grid whose item fills its cell' => $frame . $between . '{.inner>.rows{align-self:stretch}}',
) as $case => $css) {
    if ($folds($compile($css, $page, array('display' => 'grid'), '', '', array('display' => 'grid', 'align-self' => 'start')))) $failures[] = $case . ' lost the frame that sizes it';
}

// A colour behind a box whose minimum height its wrapper takes with it.
$colour = array('background-color' => 'rgb(1, 2, 3)');
if (! $folds($compile('.inner{min-height:300px;width:100%}', $colour, array('min-height' => '300px'), ' style="background-color:rgb(1, 2, 3)"'))) $failures[] = 'a colour stays on a box of its own behind a box with a minimum height';
$phone = '<style data-blocks-engine-capture-device-style="mobile">.inner{min-height:150px}</style>';
$swapped = $compile('.inner{min-height:300px;width:100%}', $colour, array('min-height' => '300px'), ' style="background-color:rgb(1, 2, 3)"', $phone, array('display' => 'grid'), ' data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;grid-template-rows:min-content 1fr&quot;}"');
if (! $folds($swapped) || ! str_contains($swapped, 'grid-template-rows:min-content 1fr;background-color:rgb(1, 2, 3)')) $failures[] = 'a box whose inline style a phone replaces loses the colour that moved to it there';
if ($folds($compile('.inner{max-height:300px;width:100%}', $colour, array(), ' style="background-color:rgb(1, 2, 3)"'))) $failures[] = 'a colour moved to a box that can be smaller';

// Each device loads its own rules: a size of one never meets a size of the other.
$device = static fn (string $name, string $css): string => '<style data-blocks-engine-capture-device-style="' . $name . '">' . $css . '</style>';
$both = $device('mobile', '.outer{min-height:200px}.inner{min-height:200px}') . $device('desktop tablet', '.outer{min-height:300px}.inner{min-height:300px}');
if (! $folds($compile('', array('min-height' => '300px'), array('min-height' => '300px'), '', $both))) $failures[] = 'the same sizes on every device keep a wrapper';

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-one-item:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-one-item: ok\n";
