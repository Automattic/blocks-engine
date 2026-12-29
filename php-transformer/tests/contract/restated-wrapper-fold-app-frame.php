<?php
declare(strict_types=1);

/**
 * The full-height frames an app shell nests around its page fold into the box
 * they repeat; the boxes that do something stay.
 *
 * - A `position: relative` wrapper folds onto a flex child sharing its box,
 *   also one that clips when no absolute box escapes it, and also with an
 *   unobserved descendant a positioned element encloses.
 * - A `transform-origin` no transform reads folds.
 * - An anonymous `width: 100%; height: 100%` frame between a scroll container
 *   and its taller content is dropped with its sizes; the scroller stays.
 * - A stacking order moves with the position onto a child with none.
 * - Kept: scroll containers, a clip an absolute box escapes, a stacking
 *   context around another, a transformed or transformable child, and a frame that has a
 *   hook, a sibling, a padded scroller, or content whose margins escape it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfa_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-app-frame: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $body, string $css, array $nodes): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header>' . $body . '<footer><p>Foot</p></footer></body></html>';
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray()['serialized_blocks'];
};
$kept = static fn (string $markup, string $class): bool => 1 === preg_match('/<div[^>]*class="(?![^"]*\binner\b)[^"]*\b' . $class . '\b[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $kept($markup, 'outer');

$box = array(0, 100, 1440, 800);
$still = array('animation-name' => 'none');
$pair = static fn (string $extra = ''): string => '<main data-blocks-engine-node-id="m"><p data-blocks-engine-node-id="i">Intro</p><div class="outer" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>' . $extra . '</div></div></main>';
$nodes = static fn (array $outer, array $inner, array $more = array()): array => array_replace(array(
    'm' => array('box' => $box), 'i' => array(),
    'w' => array('box' => $box, 'styles' => $outer + $still),
    'c' => array('box' => $box, 'styles' => $inner + $still),
    'p1' => array(), 'p2' => array(),
), $more);

// 1. A relative wrapper around a flex column.
$relative = array('position' => 'relative', 'top' => '0px', 'right' => '0px', 'bottom' => '0px', 'left' => '0px');
$flex = array('display' => 'flex', 'flex-direction' => 'column');
$css = '.outer{position:relative}.inner{display:flex;flex-direction:column}';
$markup = $compile($pair(), $css, $nodes($relative, $flex));
rwfa_assert($folded($markup), 'a relative wrapper should fold onto a flex child sharing its box: ' . $markup);

$clip = $flex + array('overflow-x' => 'hidden', 'overflow-y' => 'hidden');
$clipCss = $css . '.inner{overflow:hidden}';
$markup = $compile($pair(), $clipCss, $nodes($relative, $clip));
rwfa_assert($folded($markup), 'a clipping child nothing escapes should take the position: ' . $markup);

$badge = '<div class="badge" data-blocks-engine-node-id="b">Badge</div>';
$absolute = array('b' => array('box' => array(0, 100, 50, 20), 'styles' => array('position' => 'absolute', 'top' => '0px', 'left' => '0px')));
$badgeCss = '.badge{position:absolute;top:0;left:0}';
rwfa_assert($kept($compile($pair($badge), $clipCss . $badgeCss, $nodes($relative, $clip, $absolute)), 'outer'), 'an absolute box escaping the child\'s clip must keep the containing block');

$panel = '<div class="panel" data-blocks-engine-node-id="q"><p data-blocks-engine-node-id="q1">Panel</p><p>Unseen</p></div>';
$panelNodes = static fn (string $position): array => array('q' => array('styles' => array('position' => $position)), 'q1' => array());
$markup = $compile($pair($panel), $css . '.panel{position:relative}', $nodes($relative, $flex, $panelNodes('relative')));
rwfa_assert($folded($markup), 'an unobserved box inside a positioned one does not depend on the wrapper: ' . $markup);
rwfa_assert($kept($compile($pair($panel), $css, $nodes($relative, $flex, $panelNodes('static'))), 'outer'), 'an unobserved box nothing encloses must keep the wrapper');

rwfa_assert($folded($compile($pair(), $css . '.outer{z-index:0}', $nodes(array('z-index' => '0') + $relative, $flex))), 'a stacking order should move onto a child with none');
rwfa_assert($kept($compile($pair(), $css . '.outer{z-index:0}@media (min-width:700px) and (max-width:900px){.inner{z-index:2}}', $nodes(array('z-index' => '0') + $relative, $flex)), 'outer'), 'a stacking context around another one, at any width, must keep its wrapper');
rwfa_assert($kept($compile($pair(), $css . '.inner{z-index:2}', $nodes($relative, array('z-index' => '2') + $flex)), 'outer'), 'a flex child whose z-index would start to apply must keep the wrapper');
rwfa_assert($kept($compile($pair(), '.outer{overflow:auto}.outer .inner{color:blue}', $nodes(array('overflow-x' => 'auto', 'overflow-y' => 'auto'), array())), 'outer'), 'a scroll container must stay');

// 2. A transform origin.
$origin = '.outer{transform-origin:0 0}.outer .inner{color:blue}';
$markup = $compile($pair(), $origin, $nodes(array(), array()));
rwfa_assert($folded($markup), 'a transform origin nothing reads should fold: ' . $markup);
rwfa_assert($kept($compile($pair(), $origin . '.inner{transform:scale(.9)}', $nodes(array(), array('transform' => 'matrix(0.9, 0, 0, 0.9, 0, 0)'))), 'outer'), 'a transformed child must not take the origin');
rwfa_assert($kept($compile($pair(), $origin . '.inner:hover{transform:scale(1.1)}', $nodes(array(), array())), 'outer'), 'a child transformed in another state must not take the origin');

// 3. A frame between a scroller and its taller content.
$scrollCss = '.scroller{height:800px;overflow-y:auto}.inner{display:flex;flex-direction:column;min-height:100%}';
$tall = array(0, 100, 1440, 2400);
$scroll = array('overflow-x' => 'auto', 'overflow-y' => 'auto');
$page = static fn (string $frameAttrs = '', string $after = ''): string => '<main data-blocks-engine-node-id="m"><p data-blocks-engine-node-id="i">Intro</p><div class="scroller" data-blocks-engine-node-id="s"><div' . $frameAttrs . ' style="width:100%;height:100%" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div>' . $after . '</div></main>';
$frameNodes = static fn (array $scroller, array $inner, array $more = array()): array => array_replace($nodes(array(), array()), array(
    's' => array('box' => $box, 'styles' => $scroller),
    'c' => array('box' => $tall, 'styles' => $inner),
), $more);
$framed = static fn (string $markup): bool => 1 === preg_match('/height:\s*100%|be-inline-geometry/', $markup);
$markup = $compile($page(), $scrollCss, $frameNodes($scroll, $flex));
rwfa_assert(! $framed($markup) && $kept($markup, 'scroller') && 1 === preg_match('/<div[^>]*\binner\b/', $markup), 'the frame should go, the scroller and its content stay: ' . $markup);
rwfa_assert(3 === preg_match_all('/<!-- wp:group/', $markup) - 2, 'main, scroller and content should be the only groups between the landmarks: ' . $markup);

$keeps = array(
    'an id' => array($page(' id="stage"'), $scrollCss . '#stage{color:blue}', $frameNodes($scroll, $flex)),
    'a rule reaching the frame' => array($page(), $scrollCss . '.scroller > div{color:blue}', $frameNodes($scroll, $flex)),
    'a sibling' => array($page('', '<p data-blocks-engine-node-id="n">Next</p>'), $scrollCss, $frameNodes($scroll, $flex, array('n' => array()))),
    'an out-of-flow sibling at its static position' => array($page('', '<p class="badge" data-blocks-engine-node-id="n">Next</p>'), $scrollCss . '.badge{position:absolute}', $frameNodes($scroll, $flex, array('n' => array('styles' => array('position' => 'absolute'))))),
    'padding under the frame' => array($page(), $scrollCss . '.scroller{padding-bottom:20px}', $frameNodes($scroll + array('padding-bottom' => '20px'), $flex)),
    'content whose margins escape' => array($page(), '.scroller{height:800px;overflow-y:auto}.inner{min-height:100%}', $frameNodes($scroll, array())),
    'content smaller than the frame' => array($page(), $scrollCss, $frameNodes($scroll, $flex, array('c' => array('box' => array(0, 100, 1440, 300), 'styles' => $flex)))),
    'a flex scroller' => array($page(), $scrollCss . '.scroller{display:flex}', $frameNodes($scroll + array('display' => 'flex'), $flex)),
);
foreach ($keeps as $case => [$body, $css, $evidence]) {
    $markup = $compile($body, $css, $evidence);
    rwfa_assert($framed($markup), $case . ' must keep the frame: ' . $markup);
}

echo "restated-wrapper-fold-app-frame: ok\n";
