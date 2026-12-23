<?php
declare(strict_types=1);

/**
 * A wrapper that is a flex item around a box of a fixed size (an icon beside
 * a label) folds onto that box, which takes its place in the line and is kept
 * from shrinking: the wrapper's automatic minimum size kept it from that.
 *
 * Kept: whatever could size, clip, grow or baseline-align the wrapper, size
 * the child relatively, or make the parent something else than a flex
 * container, at any width.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfr_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-rigid-flex-item: {$message}\n");
        exit(1);
    }
}

$svg = '<svg data-blocks-engine-node-id="g" viewBox="0 0 24 24" width="100%" height="100%"><path d="M0 0h24v24H0z"/></svg>';
$body = '<main data-blocks-engine-node-id="m"><p data-blocks-engine-node-id="i">Intro</p><div class="item" data-blocks-engine-node-id="r"><div class="icon-wrapper" data-blocks-engine-node-id="w"><div class="icon" data-blocks-engine-node-id="c">' . $svg . '</div></div>'
    . '<div class="label" data-blocks-engine-node-id="l"><p data-blocks-engine-node-id="t">A long label that takes all the room of the line</p></div></div></main>';
$compile = static function (string $body, string $css, array $nodes): array {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header>' . $body . '<footer><p>Foot</p></footer></body></html>';
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray();
    return array((string) $result['serialized_blocks'], (string) json_encode($result, JSON_UNESCAPED_SLASHES));
};
$still = array('animation-name' => 'none');
$nodes = static fn (array $more = array()): array => array_replace_recursive(array(
    'm' => array('box' => array(0, 0, 390, 200), 'styles' => $still), 'i' => array('box' => array(0, 0, 390, 50)),
    'r' => array('box' => array(0, 100, 390, 60), 'styles' => $still + array('display' => 'flex')),
    'w' => array('box' => array(0, 100, 24, 29), 'styles' => $still + array('margin-right' => '12px', 'align-self' => 'flex-start')),
    'c' => array('box' => array(0, 105, 24, 24), 'styles' => $still + array('margin-top' => '5px')),
    'g' => array('box' => array(0, 105, 24, 24), 'styles' => $still + array('display' => 'inline')),
    'l' => array('box' => array(36, 100, 354, 60), 'styles' => $still), 't' => array('box' => array(36, 100, 354, 60), 'styles' => $still),
), $more);
$css = '.item{display:flex}.icon-wrapper{align-self:flex-start;margin-right:12px}.icon{width:24px;height:24px;margin-top:5px}';
$folded = static fn (string $markup): bool => 1 === preg_match('/class="(?=[^"]*\bicon-wrapper\b)(?=[^"]*\bicon(?![\w-]))[^"]*"/', $markup);

[$markup, $result] = $compile($body, $css, $nodes());
rwfr_assert($folded($markup), 'the wrapper of a fixed-size icon should fold: ' . $markup);
rwfr_assert(1 === preg_match('/\.([\w-]+)\{flex-shrink:0\}/', $result, $rule), 'the folded icon should be kept from shrinking');
rwfr_assert(1 === preg_match('/class="(?=[^"]*\bicon-wrapper\b)[^"]*\b' . preg_quote($rule[1], '/') . '\b/', $markup), 'the no-shrink rule should name the folded icon: ' . $markup);

$narrow = '@media (min-width:600px) and (max-width:700px)';
$keeps = array(
    'a wrapper width at an uncaptured width' => $narrow . '{.icon-wrapper{width:40px}}',
    'a wrapper that may shrink below its child' => $narrow . '{.icon-wrapper{min-width:0}}',
    'a wrapper that clips' => $narrow . '{.icon-wrapper{overflow:hidden}}',
    'a wrapper that grows' => $narrow . '{.icon-wrapper{flex:1}}',
    'wrapper padding' => $narrow . '{.icon-wrapper{padding:4px}}',
    'a baseline-aligned wrapper' => $narrow . '{.icon-wrapper{align-self:baseline}}',
    'a baseline-aligned line' => $narrow . '{.item{align-items:baseline}}',
    'a parent that is a grid at an uncaptured width' => $narrow . '{.item{display:grid}}',
    'lines in reverse order' => $narrow . '{.item{flex-wrap:wrap-reverse}}',
    'a relative child width' => $narrow . '{.icon{width:50%}}',
    'a child width limit' => $narrow . '{.icon{max-width:100%}}',
    'a child with an auto margin' => $narrow . '{.icon{margin-left:auto}}',
    'a child flex property that starts to apply' => $narrow . '{.icon{flex-grow:1}}',
    'a child hidden at an uncaptured width' => $narrow . '{.icon{display:none}}',
    'an image margin' => $narrow . '{.icon svg{display:block;margin-top:9px}}',
);
foreach ($keeps as $case => $rule) rwfr_assert(! $folded($compile($body, $css . $rule, $nodes())[0]), "{$case} must keep the wrapper");
rwfr_assert(! $folded($compile($body, '.item{display:flex}.icon-wrapper{margin-right:12px}@media (min-width:300px){.icon{width:24px;height:24px}}.icon{margin-top:5px}', $nodes())[0]), 'a child sized only under a condition must keep the wrapper');
rwfr_assert(! $folded($compile($body, $css, $nodes(array('w' => array('box' => array(0, 100, 80, 60)))))[0]), 'a wrapper larger than its child on both axes must stay');

echo "restated-wrapper-fold-rigid-flex-item: ok\n";
