<?php
declare(strict_types=1);

/**
 * A decoration box that holds only more empty boxes emits no block when none
 * of them paints or takes room. It is then no sibling of the wrapper's
 * content, as a childless empty box already is not, so a neutral wrapper
 * around that content still folds. One that paints or takes room keeps it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function edt_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "empty-decoration-tree-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
    . '<div class="outer" data-blocks-engine-node-id="w">'
    . '<div class="edge" data-blocks-engine-node-id="e"><div class="edge-start" data-blocks-engine-node-id="s"></div><div class="edge-end" data-blocks-engine-node-id="t"></div></div>'
    . '<div class="inner" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div>'
    . '</div><p>Outro</p></main></body></html>';
$css = '.outer{font-family:serif}.outer .inner{padding:1px}.edge{position:relative;height:0}.edge .edge-start{float:left;height:100%}.edge .edge-end{float:right;height:100%}';
$box = array(8, 120, 1424, 200);
$nodes = array(
    'w' => array('box' => $box),
    'e' => array('box' => array(8, 120, 1424, 0), 'styles' => array('position' => 'relative')),
    's' => array('box' => array(8, 120, 0, 0), 'styles' => array('float' => 'left')),
    't' => array('box' => array(1432, 120, 0, 0), 'styles' => array('float' => 'right')),
    'c' => array('box' => $box),
    'p1' => array(),
    'p2' => array(),
);
$compile = static function (string $css, array $nodes) use ($html): string {
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray()['serialized_blocks'];
};
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', $markup);

$markup = $compile($css, $nodes);
edt_assert(! str_contains($markup, 'edge'), 'the unpainted decoration should emit no block: ' . $markup);
edt_assert($folded($markup), 'a wrapper around one block and unpainted nested empty boxes should fold: ' . $markup);

// An empty box with no width placed out of flow takes no room either.
$placed = $compile(
    $css . '.edge{position:absolute;right:0;height:100%}',
    array_replace($nodes, array('e' => array('box' => array(1432, 120, 0, 200), 'styles' => array('position' => 'absolute', 'right' => '0px')), 's' => array('box' => array(1432, 120, 0, 200), 'styles' => array('float' => 'left')), 't' => array('box' => array(1432, 120, 0, 200), 'styles' => array('float' => 'right')), 'w' => array('box' => $box, 'styles' => array('position' => 'relative'))))
);
edt_assert($folded($placed), 'an unpainted zero-width box placed out of flow should not keep the wrapper: ' . $placed);

// A painted box inside the decoration is a sibling: it keeps its block.
$painted = $compile(
    $css . '.edge{height:12px}.edge .edge-start{width:12px;background:red}',
    array_replace($nodes, array(
        'e' => array('box' => array(8, 120, 1424, 12), 'styles' => array('position' => 'relative')),
        's' => array('box' => array(8, 120, 12, 12), 'styles' => array('float' => 'left', 'background-color' => 'rgb(255, 0, 0)')),
        'c' => array('box' => array(8, 132, 1424, 188)),
    ))
);
edt_assert(str_contains($painted, 'edge-start') && ! $folded($painted), 'a painted nested box should keep the wrapper: ' . $painted);

// Evidence of an occupied nested box refuses even where the CSS shows none.
$occupied = $compile($css, array_replace($nodes, array('s' => array('box' => array(8, 120, 40, 40), 'styles' => array('float' => 'left')))));
edt_assert(! $folded($occupied), 'a nested box with observed area should keep the wrapper: ' . $occupied);

// An empty box that clears floats is the wrapper's only content: one block
// keeps the id and the clearing. A wrapper that takes room of its own stays.
$clearing = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><div class="post"><p class="l">Side</p>'
    . '<div id="fb" data-blocks-engine-node-id="w"><div style="clear: both" data-blocks-engine-node-id="c"></div></div></div><p>Outro</p></main></body></html>';
foreach (array('' => 1, '#fb{padding:10px 0}' => 2) as $rule => $groups) {
    $pad = '' === $rule ? 0 : 10;
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $clearing),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.l{float:left}' . $rule),
        box_tree_fixture_sidecar('index.html', $clearing, array(
            'w' => array('box' => array(8, 120, 1424, 2 * $pad), 'styles' => array('padding-top' => $pad . 'px', 'padding-bottom' => $pad . 'px')),
            'c' => array('box' => array(8, 120 + $pad, 1424, 0), 'styles' => array('clear' => 'both')),
        )),
    )))->toArray()['serialized_blocks'];
    $kept = substr($markup, (int) strpos($markup, 'Side'));
    edt_assert($groups === substr_count($kept, '<div') && 1 === preg_match('/id="fb"/', $kept) && 1 === preg_match('/be-inline-geometry-/', $kept), "an empty clearing wrapper should leave {$groups} block(s): " . $kept);
}

echo "empty-decoration-tree-wrapper-fold: ok\n";
