<?php
declare(strict_types=1);

/**
 * #8270: a class-styled wrapper that clips, rounds or sizes a child sharing
 * its border box folds into that child when each declaration lands on it
 * unchanged (Wix `_image3_` over `_imageLayer_`):
 *
 * - `overflow: clip` and the corner radii shaping it transfer when wrapper
 *   and child share a border box and neither has a border; the child clips
 *   nothing of its own. A scroll container (`hidden`), a child border or a
 *   child clip keeps the wrapper.
 * - A border colour or style restates where neither box has a border and
 *   the child declares none; a child border keeps the wrapper.
 * - A declaration the child repeats restates when both boxes use that
 *   value (a size, sizing the box both share, needs no used value); a
 *   different value still contests.
 * - A child percentage resolves alike when the wrapper fills its block
 *   parent's content box without padding or border.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfc_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-clip: {$message}\n");
        exit(1);
    }
}

$box = array(8, 120, 1424, 200);
$html = '<html><head><link rel="stylesheet" href="s.css"></head><body>'
    . '<header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
    . '<div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>'
    . '</div></div><p>Outro</p></main></body></html>';
$compile = static function (string $css, array $nodes) use ($html): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\bcol\b(?![^"]*\binner\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $wrapperKept($markup);
$neutral = array('m' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());

// 1. A clip with rounded corners lands on the child.
$clipCss = '.col{overflow:clip;border-radius:8px}.col .inner{color:blue}';
$clipped = $neutral;
$clipped['w']['styles'] = array('overflow-x' => 'clip', 'overflow-y' => 'clip', 'border-radius' => '8px');
$markup = $compile($clipCss, $clipped);
rwfc_assert($folded($markup), 'a clipping, rounded wrapper sharing its child\'s box should fold: ' . $markup);

$scroller = $neutral;
$scroller['w']['styles'] = array('overflow-x' => 'hidden', 'overflow-y' => 'hidden', 'border-radius' => '8px');
rwfc_assert($wrapperKept($compile('.col{overflow:hidden;border-radius:8px}.col .inner{color:blue}', $scroller)), 'a scroll container must keep its wrapper');

$childBorder = $clipped;
$childBorder['c']['styles'] = array('border-top' => '1px solid rgb(0, 0, 0)');
rwfc_assert($wrapperKept($compile($clipCss . '.inner{border-top:1px solid}', $childBorder)), 'a child border moves the clip edge and must keep the wrapper');

$childClip = $clipped;
$childClip['c']['styles'] = array('overflow-x' => 'clip', 'overflow-y' => 'clip');
rwfc_assert($wrapperKept($compile($clipCss . '.inner{overflow:clip}', $childClip)), 'a child clip of its own must keep the wrapper');

$smaller = $clipped;
$smaller['c']['box'] = array(8, 120, 1400, 200);
rwfc_assert($wrapperKept($compile($clipCss, $smaller)), 'a child box the wrapper clips to must keep the wrapper');

// 2. A border colour on a borderless wrapper restates on a borderless child.
$borderCss = '.col{border-color:var(--edge);border-style:solid;border-width:0}.col .inner{color:blue}';
$markup = $compile($borderCss, $neutral);
rwfc_assert($folded($markup), 'a borderless wrapper\'s border colour should restate: ' . $markup);
$bordered = $neutral;
$bordered['c']['styles'] = array('border-top' => '2px solid rgb(0, 0, 0)');
rwfc_assert($wrapperKept($compile($borderCss . '.inner{border-top:2px solid}', $bordered)), 'a child border must keep the wrapper');

// 3. A declaration the child repeats, at the used value both boxes show, restates; another contests.
$positioned = $neutral;
$positioned['w']['styles'] = $positioned['c']['styles'] = array('position' => 'relative');
rwfc_assert($folded($compile('.col{position:relative}.inner{position:relative}', $positioned)), 'a declaration the child repeats should restate');
$sticky = $positioned;
$sticky['c']['styles'] = array('position' => 'sticky');
rwfc_assert($wrapperKept($compile('.col{position:relative}.inner{position:sticky}', $sticky)), 'a different child value must contest');

// 4. A child percentage resolves against the same box once the wrapper fills its block parent.
// The child is positioned, as Wix's `_imageLayer_` is, so its sizes are its own and not an inset it fills.
$layer = $neutral;
$layer['c']['styles'] = array('position' => 'relative');
rwfc_assert($folded($compile('.col{margin:0}.inner{position:relative;width:100%}', $layer)), 'a child percentage should resolve alike in a filled block parent');
$narrow = $layer;
$narrow['m']['box'] = array(0, 120, 1440, 200);
rwfc_assert($wrapperKept($compile('.col{margin:0 8px}.inner{position:relative;width:100%}', $narrow)), 'a child percentage of a wrapper narrower than its parent must keep it');

echo "restated-wrapper-fold-clip: ok\n";
