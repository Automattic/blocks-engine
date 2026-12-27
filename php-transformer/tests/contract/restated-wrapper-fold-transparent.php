<?php
declare(strict_types=1);

/**
 * A wrapper that adds no box of its own folds although its child's box
 * differs from it, because the child lands in the same place without it.
 *
 * - A plain block around a grid with negative side gutters, or around a
 *   centred column, folds; so does an inline `span` around a block, and a
 *   chain of both.
 * - Kept: a wrapper whose rules would size, place, pad or float the child, at
 *   any width; one laid out as a flex item, at any width; one that paints or
 *   is a formatting context; a child narrower than its margins explain; a
 *   span with text beside the block or with an independent inline-block box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwft_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-transparent: {$message}\n");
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
$folded = static fn (string $markup, string $class = 'outer'): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\b' . $class . '\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $kept($markup, $class);

$still = array('animation-name' => 'none');
$page = static fn (string $open = '<div class="outer" data-blocks-engine-node-id="w">', string $close = '</div>'): string => '<main class="page" data-blocks-engine-node-id="m"><p data-blocks-engine-node-id="i">Intro</p>'
    . $open . '<div class="inner" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div>' . $close . '</main>';
/** Boxes per viewport: [x, y, width, height] on desktop and mobile. */
$at = static fn (array $desktop, array $mobile, array $styles = array()): array => array('styles' => $styles + array('animation-name' => 'none'), 'viewports' => array('desktop' => array('box' => $desktop), 'mobile' => array('box' => $mobile)));
$gutters = array('display' => 'flex', 'flex-wrap' => 'wrap', 'margin-left' => '-24px', 'margin-right' => '-24px');
$nodes = static fn (array $wrapper = array(), array $more = array()): array => array_replace(array(
    'm' => $at(array(100, 0, 1000, 600), array(24, 0, 342, 600)), 'i' => array(),
    'w' => $at(array(100, 100, 1000, 500), array(24, 100, 342, 500), $wrapper),
    'c' => $at(array(76, 100, 1048, 500), array(0, 100, 390, 500), $gutters),
    'p1' => array(), 'p2' => array(),
), $more);
$css = '.outer{font-size:16px}.outer .inner{color:blue}.inner{display:flex;flex-wrap:wrap;margin-left:-24px;margin-right:-24px}';

$markup = $compile($page(), $css, $nodes());
rwft_assert($folded($markup), 'a plain wrapper around a grid with side gutters should fold: ' . $markup);

$column = $nodes(array(), array('c' => $at(array(300, 100, 600, 500), array(24, 100, 342, 500), array('max-width' => '600px')) ));
$column['c']['viewports']['desktop']['styles'] = array('margin-left' => '200px', 'margin-right' => '200px');
$markup = $compile($page(), '.outer .inner{color:blue}.inner{max-width:600px;margin-left:auto;margin-right:auto}', $column);
rwft_assert($folded($markup), 'a plain wrapper around a centred column should fold: ' . $markup);

$span = $page('<span class="shell" data-blocks-engine-node-id="w">', '</span>');
$inline = array('display' => 'inline');
$same = array('c' => $at(array(100, 100, 1000, 500), array(24, 100, 342, 500), array('display' => 'flex')));
$markup = $compile($span, '.shell .inner{color:blue}.inner{display:flex}', $nodes($inline, $same));
rwft_assert($folded($markup, 'shell'), 'an inline span around a block should fold: ' . $markup);

// A span explicitly laid out as a block can take the same fold as a div.
$block = $nodes(array('display' => 'block'), array('c' => $at(array(100, 100, 1000, 500), array(24, 100, 342, 500))));
$blockCss = '.shell,.inner{display:block}.shell .inner{color:blue}';
$markup = $compile($span, $blockCss, $block);
rwft_assert($folded($markup, 'shell'), 'a span with a redundant block box should fold: ' . $markup);
rwft_assert(! $folded($compile($span, $blockCss . '@media(min-width:600px) and (max-width:700px){.shell{display:inline-block}}', $block), 'shell'), 'a block span that creates an inline-block box between captures must stay');
$namedSpan = $page('<span class="shell" role="group" aria-label="Workshop details" data-blocks-engine-node-id="w">', '</span>');
rwft_assert(! $folded($compile($namedSpan, $blockCss, $block), 'shell'), 'a separately named block span must not fold onto the child');

$chain = $page('<div class="outer" data-blocks-engine-node-id="o"><span class="shell" data-blocks-engine-node-id="s"><div class="mid" data-blocks-engine-node-id="w">', '</div></span></div>');
$chainNodes = $nodes(array(), array('o' => $nodes()['w'], 's' => $nodes($inline)['w']));
$markup = $compile($chain, $css . '.mid{line-height:1.5}.shell{color:red}', $chainNodes);
rwft_assert($folded($markup) && $folded($markup, 'shell') && $folded($markup, 'mid'), 'the whole chain should fold onto the grid: ' . $markup);

$narrow = array('c' => $at(array(100, 100, 700, 500), array(24, 100, 342, 500), array('display' => 'flex')));
$keeps = array(
    'a width' => array($page(), $css . '.outer{width:100%}', $nodes()),
    'a width at an uncaptured width' => array($page(), $css . '@media (min-width:600px) and (max-width:700px){.outer{max-width:300px}}', $nodes()),
    'padding at an uncaptured width' => array($page(), $css . '@media (min-width:600px) and (max-width:700px){.outer{padding-left:20px}}', $nodes()),
    'a flex parent at an uncaptured width' => array($page(), $css . '@media (min-width:600px) and (max-width:700px){.page{display:flex}}', $nodes()),
    'a float' => array($page(), $css . '.outer{float:left}', $nodes(array('float' => 'left'))),
    'a background' => array($page(), $css . '.outer{background:red}', $nodes(array('background-color' => 'rgb(255, 0, 0)'))),
    'a formatting context' => array($page(), $css . '.outer{display:flow-root}', $nodes(array('display' => 'flow-root'))),
    'a narrower child' => array($page(), '.outer .inner{color:blue}.inner{display:flex;width:700px}', $nodes(array(), $narrow)),
    'a flex item' => array($page(), $css . '.page{display:flex;flex-direction:column}', $nodes(array(), array('m' => $at(array(100, 0, 1000, 600), array(24, 0, 342, 600), array('display' => 'flex'))))),
);
foreach ($keeps as $case => [$body, $rules, $evidence]) rwft_assert($kept($compile($body, $rules, $evidence), 'outer'), "{$case} must keep the wrapper");

$spanKeeps = array(
    'text beside the block' => array(str_replace('<span class="shell" data-blocks-engine-node-id="w">', '<span class="shell" data-blocks-engine-node-id="w">Label ', $span), '.shell .inner{color:blue}.inner{display:flex}', $nodes($inline, $same)),
    'an inline-block span' => array($span, '.shell{display:inline-block}.shell .inner{color:blue}.inner{display:flex}', $nodes(array('display' => 'inline-block'), $same)),
    'a span width that starts to apply' => array($span, '.shell{width:50%}.shell .inner{color:blue}.inner{display:flex}', $nodes($inline, $same)),
);
foreach ($spanKeeps as $case => [$body, $rules, $evidence]) rwft_assert(! $folded($compile($body, $rules, $evidence), 'shell'), "{$case} must not fold the span");

echo "restated-wrapper-fold-transparent: ok\n";
