<?php
declare(strict_types=1);

/**
 * The wrappers a tabbed list of cards puts around each card and around the
 * tab set fold:
 *
 * - a wrapper in a grid of one column folds into a child with a percentage
 *   width, however many items the grid stacks; one of several columns stays;
 * - the same wrapper inside a panel hidden at capture folds as its
 *   counterpart in the shown panel does, whatever number of items each
 *   holds, and is kept when no counterpart proves what it looks like;
 * - a wrapper around a tab set folds into the native tabs block.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwgi_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-grid-items: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $body, string $css, array $nodes): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>' . $body . '<p>Outro</p></main></body></html>';
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray()['serialized_blocks'];
};
$cards = static fn (string $markup): int => (int) preg_match_all('/<div[^>]*class="(?=[^"]*\bentry\b)(?=[^"]*\bcard\b)[^"]*"/', $markup);

$entry = static fn (string $id): string => '<div class="entry" data-blocks-engine-node-id="w' . $id . '"><div class="card" data-blocks-engine-node-id="c' . $id . '">'
    . '<p data-blocks-engine-node-id="p' . $id . '">Title ' . $id . '</p><p data-blocks-engine-node-id="q' . $id . '">Text ' . $id . '</p></div></div>';
$css = '.stack{display:grid;grid-template-columns:1fr;row-gap:20px}.card{width:100%}.entry .card{padding:0}';
$gridStyles = array('display' => 'grid', 'grid-template-columns' => '1424px', 'grid-template-rows' => '200px 200px', 'row-gap' => '20px');
$item = static fn (string $id, int $x, int $y, int $width): array => array(
    'w' . $id => array('box' => array($x, $y, $width, 200)),
    'c' . $id => array('box' => array($x, $y, $width, 200), 'styles' => array('width' => $width . 'px')),
    'p' . $id => array('box' => array($x, $y, $width, 100)),
    'q' . $id => array('box' => array($x, $y + 100, $width, 100)),
);

// 1. One column, two stacked items.
$stack = '<div class="stack" data-blocks-engine-node-id="g">' . $entry('1') . $entry('2') . '</div>';
$nodes = array('g' => array('box' => array(8, 120, 1424, 420), 'styles' => $gridStyles)) + $item('1', 8, 120, 1424) + $item('2', 8, 340, 1424);
$markup = $compile($stack, $css, $nodes);
rwgi_assert(2 === $cards($markup), 'each wrapper in a one-column grid should fold into its full-width child: ' . $markup);

// 2. Two columns: the column each percentage reads is not the grid's width.
$columns = array('g' => array('box' => array(8, 120, 1424, 200), 'styles' => array('grid-template-columns' => '702px 702px', 'grid-template-rows' => '200px', 'column-gap' => '20px') + $gridStyles))
    + $item('1', 8, 120, 702) + $item('2', 730, 120, 702);
rwgi_assert(0 === $cards($compile($stack, str_replace('columns:1fr', 'columns:1fr 1fr', $css), $columns)), 'a wrapper in a grid of two columns should be kept');

// 3. A child that places itself in the grid would leave the wrapper's row.
$placed = array_replace($nodes, array('c1' => array('box' => array(8, 120, 1424, 200), 'styles' => array('width' => '1424px', 'grid-row-start' => '2'))));
rwgi_assert(1 === $cards($compile($stack, $css, $placed)), 'a child with a grid placement of its own should keep its wrapper');

// 4. Items of a hidden panel fold as those of the shown one, one of them
//    holding fewer items.
$panels = '<div class="panels" data-blocks-engine-node-id="s"><div class="panel open" data-blocks-engine-node-id="a"><div class="stack" data-blocks-engine-node-id="g">' . $entry('1') . $entry('2') . '</div></div>'
    . '<div class="panel" data-blocks-engine-node-id="b"><div class="stack" data-blocks-engine-node-id="h">' . $entry('3') . $entry('4') . $entry('5') . '</div></div></div>';
$panelCss = $css . '.panel{display:none}.panel.open{display:block}';
$none = array(0, 0, 0, 0);
$hidden = array('b' => array('box' => $none, 'styles' => array('display' => 'none')),
    'h' => array('box' => $none, 'styles' => array('grid-template-columns' => '1fr', 'grid-template-rows' => 'none') + $gridStyles));
foreach (array('3', '4', '5') as $id) {
    $hidden += array('w' . $id => array('box' => $none), 'c' . $id => array('box' => $none, 'styles' => array('width' => '100%')), 'p' . $id => array('box' => $none), 'q' . $id => array('box' => $none));
}
$panelNodes = array('s' => array('box' => array(8, 120, 1424, 420)), 'a' => array('box' => array(8, 120, 1424, 420))) + $nodes + $hidden;
$markup = $compile($panels, $panelCss, $panelNodes);
rwgi_assert(5 === $cards($markup), 'items of the hidden panel should fold as those of the shown one: ' . $markup);

// 5. No counterpart: another style on the way down, or no shown panel.
$unlike = array_replace($panelNodes, array('h' => array('box' => $none, 'styles' => array('row-gap' => '4px') + $hidden['h']['styles'])));
rwgi_assert(2 === $cards($compile($panels, $panelCss, $unlike)), 'items of a panel whose grid computes other styles should be kept');
$unlikeItem = array_replace($panelNodes, array('w4' => array('box' => $none, 'styles' => array('padding-top' => '10px'))));
rwgi_assert(4 === $cards($compile($panels, $panelCss, $unlikeItem)), 'a hidden item that computes other styles than any shown one should be kept');
$closed = array('s' => $panelNodes['s'], 'a' => $hidden['b'], 'g' => $hidden['h']) + $hidden;
foreach (array('1', '2') as $id) $closed += array('w' . $id => $hidden['w3'], 'c' . $id => $hidden['c3'], 'p' . $id => $hidden['p3'], 'q' . $id => $hidden['q3']);
rwgi_assert(0 === $cards($compile(str_replace(' open"', '"', $panels), $panelCss, $closed)), 'items should be kept when no panel is shown');

// 6. A wrapper around a tab set folds into the tabs block.
$tabs = '<div class="frame" data-blocks-engine-node-id="f"><div class="tabset" data-blocks-engine-node-id="t">'
    . '<div role="tablist" data-blocks-engine-node-id="l"><button role="tab" id="tab-a" aria-selected="true" aria-controls="one" data-blocks-engine-node-id="ta">One</button><button role="tab" id="tab-b" aria-selected="false" aria-controls="two" tabindex="-1" data-blocks-engine-node-id="tb">Two</button></div>'
    . '<div role="tabpanel" id="one" aria-labelledby="tab-a" data-blocks-engine-node-id="x"><p data-blocks-engine-node-id="p1">First</p></div>'
    . '<div role="tabpanel" id="two" aria-labelledby="tab-b" hidden data-blocks-engine-node-id="y"><p data-blocks-engine-node-id="p2">Second</p></div></div></div>';
$box = array(8, 120, 1424, 140);
$tabNodes = array(
    'f' => array('box' => $box), 't' => array('box' => $box), 'l' => array('box' => array(8, 120, 1424, 40)),
    'ta' => array('box' => array(8, 120, 60, 40), 'styles' => array('display' => 'inline-block')), 'tb' => array('box' => array(68, 120, 60, 40), 'styles' => array('display' => 'inline-block')),
    'x' => array('box' => array(8, 160, 1424, 100)), 'p1' => array('box' => array(8, 160, 1424, 100)),
    'y' => array('box' => $none, 'styles' => array('display' => 'none')), 'p2' => array('box' => $none),
);
$tabCss = '.frame{font-family:serif}.frame .tabset{padding:0}';
$foldedTabs = static fn (string $markup): bool => 1 === preg_match('/<!-- wp:tabs \{[^\n]*"className":"(?=[^"]*\bframe\b)(?=[^"]*\btabset\b)/', $markup);
$markup = $compile($tabs, $tabCss, $tabNodes);
rwgi_assert($foldedTabs($markup), 'a neutral wrapper should fold into the tabs block: ' . $markup);
$painted = array_replace($tabNodes, array('f' => array('box' => $box, 'styles' => array('background-color' => 'rgb(255, 0, 0)'))));
$markup = $compile($tabs, $tabCss, $painted);
rwgi_assert(! $foldedTabs($markup) && str_contains($markup, '<!-- wp:tabs '), 'a painted wrapper should stay around the tabs block: ' . $markup);

echo "restated-wrapper-fold-grid-items: ok\n";
