<?php
declare(strict_types=1);

/**
 * The wrappers around a tab set fold into their only child:
 *
 * - padding moves onto a `position: relative` child, unless some rule, at any
 *   width, may place an absolute box against that child;
 * - a declaration another wrapper rule always overrules moves with it;
 * - a panel hidden at capture folds as its shown peer does, and is kept
 *   when no shown peer proves what it looks like;
 * - a `tabpanel` or `listitem` role core/group never saves does not keep the
 *   wrapper, unless a selector reads it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rpwf_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-panel-wrapper-fold: {$message}\n");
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
$folded = static fn (string $markup, string $outer, string $inner): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\b' . $outer . '\b)(?=[^"]*\b' . $inner . '\b)[^"]*"/', $markup);

// 1. Padding moves onto a relative child.
$padded = '<div class="shell wide" data-blocks-engine-node-id="w"><div class="tabs" data-blocks-engine-node-id="c">'
    . '<p class="one" data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div>';
$css = '.shell{position:relative;z-index:1;padding:20px 60px;max-width:1440px;margin:0 auto}.shell.wide{z-index:auto}.tabs{position:relative}';
$padding = array('padding-top' => '20px', 'padding-right' => '60px', 'padding-bottom' => '20px', 'padding-left' => '60px', 'position' => 'relative');
$nodes = array(
    'w' => array('box' => array(0, 100, 1440, 240), 'styles' => $padding),
    'c' => array('box' => array(60, 120, 1320, 200), 'styles' => array('position' => 'relative')),
    'p1' => array('box' => array(60, 120, 1320, 100)),
    'p2' => array('box' => array(60, 220, 1320, 100)),
);
$markup = $compile($padded, $css, $nodes);
rpwf_assert($folded($markup, 'shell', 'tabs'), 'padding should move onto a relative child nothing is placed against: ' . $markup);
$absolute = array_replace($nodes, array('p1' => array('box' => array(60, 120, 10, 10), 'styles' => array('position' => 'absolute'))));
rpwf_assert(! $folded($compile($padded, $css . '.one{position:absolute;top:0}', $absolute), 'shell', 'tabs'), 'an absolute box placed against the child should keep the wrapper');
rpwf_assert(! $folded($compile($padded, $css . '@media(max-width:600px){.one{position:absolute;top:0}}', $nodes), 'shell', 'tabs'), 'a box placed against the child at another width should keep the wrapper');
rpwf_assert(! $folded($compile($padded, $css . '@media(max-width:600px){.tabs::after{content:"";position:absolute;inset:0}}', $nodes), 'shell', 'tabs'), 'a generated box placed against the child at another width should keep the wrapper');

// 2. A `z-index` that applies at some width moves with the position, unless
//    the child has one of its own at some width.
$sometimes = str_replace('.shell.wide{z-index:auto}', '@media(min-width:700px){.shell.wide{z-index:auto}}', $css);
rpwf_assert($folded($compile($padded, $sometimes, $nodes), 'shell', 'tabs'), 'a z-index should move onto a child without one');
rpwf_assert(! $folded($compile($padded, $sometimes . '@media(max-width:600px){.tabs{z-index:2}}', $nodes), 'shell', 'tabs'), 'a z-index around another one at some width should keep the wrapper');

// 3. A hidden panel folds as the shown one does.
$panel = static fn (string $id, string $class): string => '<div class="panel' . $class . '" role="tabpanel" aria-labelledby="tab-' . $id . '" data-blocks-engine-node-id="w' . $id . '">'
    . '<div class="list" data-blocks-engine-node-id="c' . $id . '"><p data-blocks-engine-node-id="p' . $id . '">One ' . $id . '</p><p data-blocks-engine-node-id="q' . $id . '">Two ' . $id . '</p></div></div>';
$panels = '<div class="panels" data-blocks-engine-node-id="s">' . $panel('a', ' open') . $panel('b', '') . '</div>';
$panelCss = '.panels{overflow:hidden}.panel{display:none;position:relative}.open{display:block}.list{margin-top:60px}';
$relative = array('position' => 'relative');
$shownChild = array('margin-top' => '60px');
$panelNodes = array(
    's' => array('box' => array(8, 100, 1424, 260), 'styles' => array('overflow-x' => 'hidden', 'overflow-y' => 'hidden')),
    'wa' => array('box' => array(8, 160, 1424, 200), 'styles' => $relative),
    'ca' => array('box' => array(8, 160, 1424, 200), 'styles' => $shownChild),
    'pa' => array('box' => array(8, 160, 1424, 100)), 'qa' => array('box' => array(8, 260, 1424, 100)),
    'wb' => array('box' => array(0, 0, 0, 0), 'styles' => $relative + array('display' => 'none')),
    'cb' => array('box' => array(0, 0, 0, 0), 'styles' => $shownChild),
    'pb' => array('box' => array(0, 0, 0, 0)), 'qb' => array('box' => array(0, 0, 0, 0)),
);
$foldedPanels = static fn (string $markup): int => (int) preg_match_all('/<div[^>]*class="(?=[^"]*\bpanel\b)(?=[^"]*\blist\b)[^"]*"/', $markup);
$markup = $compile($panels, $panelCss, $panelNodes);
rpwf_assert(2 === $foldedPanels($markup), 'the shown and the hidden panel should fold: ' . $markup);
$alone = str_replace(' open"', '"', $panels);
rpwf_assert(0 === $foldedPanels($compile($alone, $panelCss, array_replace($panelNodes, array('wa' => $panelNodes['wb'], 'ca' => $panelNodes['cb'], 'pa' => $panelNodes['pb'], 'qa' => $panelNodes['qb'])))), 'hidden panels with no shown peer should be kept');
$unlike = array_replace($panelNodes, array('wb' => array('box' => array(0, 0, 0, 0), 'styles' => $relative + array('display' => 'none', 'padding-top' => '10px'))));
rpwf_assert(1 === $foldedPanels($compile($panels, $panelCss, $unlike)), 'a hidden panel that computes other styles than the shown one should be kept');

// 4. A selector reading the role keeps the wrapper.
rpwf_assert(0 === $foldedPanels($compile($panels, $panelCss . '[role="tabpanel"] .list{color:red}', $panelNodes)), 'a role a selector reads should keep the wrapper');

echo "restated-panel-wrapper-fold: ok\n";
