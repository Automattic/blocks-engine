<?php
declare(strict_types=1);

/**
 * An empty solid fill that covers a paint-free layer is the layer's paint.
 *
 * Site builders paint a box background with `<div class="layer"><div
 * class="fill"></div></div>`: the layer covers its box and paints nothing,
 * and its only child fills the same box with one colour. When the box tree
 * proves that at every viewport, the layer takes the colour and the fill is
 * dropped, so the editor shows one Group instead of a Group holding an empty
 * Group.
 *
 * - Proven: the layer carries the fill's captured colour; the fill is gone.
 * - The fill's box differs from the layer's, the layer paints, the fill
 *   paints an image or a painting generated box, the colour changes between
 *   viewports, an interaction-state rule repaints the fill, a link names the
 *   fill, a selector on the layer or an ancestor matches differently
 *   without the fill, or there is no evidence: both are kept. A `:has()`
 *   rule whose match the fill does not decide does not keep it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function sfl_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "solid-fill-layer-lowering: {$message}\n");
        exit(1);
    }
}

/**
 * @param array<string, array<string, mixed>> $overrides Per node id, merged over the proven case.
 */
$compile = static function (array $overrides = array(), string $css = '', string $extra = '', bool $evidence = true, string $attributes = ''): string {
    $box = array(40, 0, 600, 200);
    $fill = array('box' => $box, 'styles' => array('position' => 'relative', 'overflow-x' => 'clip', 'overflow-y' => 'clip', 'background-color' => 'color(srgb 0.894118 0.94902 0.831373)'));
    $nodes = array(
        's' => array('box' => $box, 'styles' => array('position' => 'relative')),
        'l' => array('box' => $box, 'styles' => array('position' => 'absolute', 'top' => '0px', 'right' => '0px', 'bottom' => '0px', 'left' => '0px', 'overflow-x' => 'clip', 'overflow-y' => 'clip', 'border-radius' => '12px')),
        'f' => $fill,
        'p' => array('box' => array(40, 0, 600, 24)),
    );
    foreach ($overrides as $id => $override) $nodes[$id] = array_replace_recursive($nodes[$id], $override);
    $html = '<!doctype html><html><head><style>'
        . '.box{position:relative;min-height:200px;max-width:600px;margin:0 40px}'
        . '.layer{position:absolute;inset:0;overflow:clip;border-radius:12px}'
        . '.fill{--tint:#e4f2d4;position:relative;width:100%;height:100%;overflow:clip;background-color:var(--tint)}'
        . 'p{margin:0;position:relative}' . $css
        . '</style></head><body>'
        . '<section class="box" data-blocks-engine-node-id="s"><div class="layer"' . $attributes . ' data-blocks-engine-node-id="l">'
        . '<div id="bg-1" class="fill" data-blocks-engine-node-id="f"></div></div>'
        . '<p data-blocks-engine-node-id="p">Quality care</p></section>' . $extra . '</body></html>';
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html));
    if ($evidence) {
        $sidecar = box_tree_fixture_sidecar('index.html', $html, $nodes);
        $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
        foreach (($nodes['f']['pseudo'] ?? array()) as $pseudo => $observation) {
            foreach (array_keys($tree['nodes']['f']['viewports']) as $viewport) {
                $tree['nodes']['f']['viewports'][$viewport]['pseudo'][$pseudo] = array('content' => $observation['content'], 'used_styles' => array_replace(box_tree_fixture_styles(), $observation['styles']));
            }
        }
        $sidecar['content'] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
        $files[] = $sidecar;
    }
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};

$folded = static fn (string $blocks): bool => ! str_contains($blocks, 'fill')
    && 1 === preg_match('/<div class="[^"]*\blayer\b[^"]*" style="[^"]*background-color:rgb\(228, 242, 212\)[^"]*"><\/div>/', $blocks);
$kept = static fn (string $blocks): bool => 1 === preg_match('/<div class="[^"]*\blayer\b[^"]*">\s*<!-- wp:group \{[^}]*"className":"[^"]*\bfill\b/', $blocks);

// 1. Proven: the layer paints the fill's colour and the fill is dropped.
$proven = $compile();
sfl_assert($folded($proven), 'a proven solid fill should become its layer\'s background: ' . $proven);
// A blank generated box that paints nothing does not keep the fill.
$blank = $compile(array('f' => array('pseudo' => array('before' => array('content' => '" "', 'styles' => array('position' => 'absolute'))))));
sfl_assert($folded($blank), 'a blank, paint-free generated box should not keep the fill: ' . $blank);
// An ancestor `:has()` rule whose match does not depend on the fill does not keep it.
$unrelatedHas = $compile(array(), 'section:has(>input){outline:1px solid red}.box:has(:focus-visible){outline:2px solid blue}');
sfl_assert($folded($unrelatedHas), 'a `:has()` rule the fill does not decide should not keep the fill: ' . $unrelatedHas);

// A device whose inline style replaces the layer's shows the colour too.
$replaced = $compile(array(), '', '', true, ' style="direction:ltr" ' . CaptureEvidence::DEVICE_INLINE . '="{&quot;mobile&quot;:&quot;&quot;}"');
sfl_assert($folded($replaced), 'a layer with a style per device should still take the colour: ' . $replaced);
$attrs = 1 === preg_match('/<!-- wp:group (\{"className":"layer\b.*?\}) -->/', $replaced, $match) ? json_decode($match[1], true) : array();
sfl_assert('{"mobile":"background-color:rgb(228, 242, 212)"}' === ($attrs['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_INLINE] ?? null), 'every device\'s style should state the colour: ' . $replaced);

// 2. Anything the fold cannot prove keeps the fill.
$cases = array(
    'fill box differs' => $compile(array('f' => array('box' => array(40, 0, 600, 180)))),
    'layer paints' => $compile(array('l' => array('styles' => array('background-color' => 'rgb(0, 0, 0)')))),
    'fill paints an image' => $compile(array('f' => array('styles' => array('background-image' => 'url("x.png")')))),
    'generated box paints' => $compile(array('f' => array('pseudo' => array('before' => array('content' => '" "', 'styles' => array('background-color' => 'rgb(0, 0, 0)')))))),
    'colour varies' => $compile(array('f' => array('viewports' => array('mobile' => array('styles' => array('background-color' => 'rgb(1, 2, 3)')))))),
    'hover repaints' => $compile(array(), '.fill:hover{background-color:red}'),
    'link names the fill' => $compile(array(), '', '<a href="#bg-1">Background</a>'),
    'selector reads emptiness' => $compile(array(), '.layer:empty{display:none}'),
    'ancestor reads the fill' => $compile(array(), '.box:has(.fill){outline:1px solid red}'),
    'a later element reads the fill' => $compile(array(), '.box:has(> div > div:hover) p{color:red}'),
    'no evidence' => $compile(array(), '', '', false),
);
foreach ($cases as $case => $blocks) {
    sfl_assert($kept($blocks), $case . ': the fill should be kept: ' . $blocks);
}

// 3. A fill that shows no colour gives the box none: the empty layer is unseen, and not saved.
$unseen = $compile(array('f' => array('styles' => array('background-color' => 'rgba(0, 0, 0, 0)'))));
sfl_assert(! $kept($unseen) && ! str_contains($unseen, '"background"'), 'a transparent fill should neither be saved nor lend its colour: ' . $unseen);

echo "solid-fill-layer-lowering: ok\n";
