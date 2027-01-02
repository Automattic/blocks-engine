<?php
declare(strict_types=1);

/**
 * #7505 (#7471 stage 2): a geometry- and paint-neutral single-child wrapper
 * kept only because emitted CSS consumes its class or id folds into its
 * child, which takes the wrapper's classes and id.
 *
 * - Without box-tree evidence the wrapper is kept, as before.
 * - With neutral evidence it folds: the child carries the wrapper's class
 *   and anchor, and a selector that reached the child through the wrapper
 *   (`.col .inner`) gains the compound arm (`.col.inner`) in the same rule.
 * - An inherited text declaration the child already overrides folds; one
 *   that would beat the child's own declaration keeps the wrapper, unless
 *   the child's own value shadowed it at every viewport: then the wrapper
 *   rule spares the folded child.
 * - A child rule in a container query folds under a wrapper container when
 *   it changes nothing whichever container the query reads.
 * - Painted evidence and a contested box declaration keep the wrapper, and
 *   each refusal names its condition.
 * - The node-id carrier never reaches an emitted artifact, and a route
 *   whose wrappers do not fold emits what it emits without evidence.
 * - A non-group child takes the class; an inert data attribute, and an
 *   unreferenced id the child cannot take, are dropped; a full-width float
 *   is neutral; only two referenced ids keep the wrapper.
 * - A data attribute only author CSS reads projects to an engine-owned
 *   class on the child, and each rule reading it gains the arm naming it.
 * - A child block converted from a deeper element folds when the elements
 *   between are a sole-child chain already folded into it.
 * - An inline style that only sets custom properties moves onto the child
 *   when nothing inside sets one or one their values read.
 * - A sibling or positional rule that would read the wrapper's neighbours
 *   through the child's names keeps the wrapper, even when it matches
 *   nothing yet; one that names neither, or reads the wrapper alone, does not.
 * - The proof's selector reads grow with the folds, and not with rules that
 *   name neither the wrapper nor its child.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\RestatedWrapperFold;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Elements\WrapperDecision;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

function rwf_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$box = array(8, 120, 1424, 200);
$page = static fn (string $wrapperAttrs, string $leafAttrs): string => '<html><head><link rel="stylesheet" href="s.css"></head><body>'
    . '<header><p>Head</p></header><main><p>Intro</p>'
    . '<div class="col" data-blocks-engine-node-id="w"' . $wrapperAttrs . '><div class="inner" data-blocks-engine-node-id="c"' . $leafAttrs . '>'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>'
    . '</div></div><p>Outro</p></main></body></html>';
$neutral = array('w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$compile = static function (string $html, string $css, ?array $nodes): array {
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    if (null !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    $result = (new ArtifactCompiler())->compile(array('files' => $files))->toArray();
    $styles = '';
    array_walk_recursive($result, static function (mixed $value, mixed $key) use (&$styles): void {
        if (is_string($value) && str_contains($value, '{') && str_contains($value, '.inner')) $styles .= "\n" . $value;
    });
    return array('markup' => (string) $result['serialized_blocks'], 'styles' => $styles);
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\bcol\b(?![^"]*\binner\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $wrapperKept($markup);

// 1. Without evidence the wrapper stays.
$css = '.col{font-family:serif}.col .inner{padding:1px}';
$html = $page('', '');
$before = $compile($html, $css, null);
rwf_assert($wrapperKept($before['markup']), 'without evidence the consumed wrapper should be kept: ' . $before['markup']);

// 2. With neutral evidence it folds; the class moves, the descendant rule gains its compound arm.
$after = $compile($html, $css, $neutral);
rwf_assert($folded($after['markup']), 'a neutral class-only wrapper should fold into its child: ' . $after['markup']);
rwf_assert(1 === preg_match('/\.col\S*\.inner|\.inner\S*\.col/', $after['styles']), 'the descendant rule should gain the compound arm: ' . $after['styles']);

// 3. The id moves onto a child without one.
$withId = $compile($page(' id="section-1"', ''), $css . '#section-1{color:blue}', array_replace($neutral));
rwf_assert($folded($withId['markup']) && str_contains($withId['markup'], '"anchor":"section-1"'), 'the wrapper id should become the child anchor: ' . $withId['markup']);

// 4. Inherited text the child overrides folds; one beating the child's own declaration does not.
$overridden = $compile($html, '.col{color:red}.col .inner{color:blue}', $neutral);
rwf_assert($folded($overridden['markup']), 'an overridden inherited declaration should fold: ' . $overridden['markup']);
$beating = $compile($html, '.col{color:red !important}.inner{color:blue}', $neutral);
rwf_assert($wrapperKept($beating['markup']), 'an inherited declaration that would beat the child should keep the wrapper: ' . $beating['markup']);

// 5. Refusals keep the wrapper.
$painted = array_replace($neutral, array('w' => array('box' => $box, 'styles' => array('background-color' => 'rgb(255, 0, 0)'))));
rwf_assert($wrapperKept($compile($html, $css, $painted)['markup']), 'a painted wrapper should be kept');
rwf_assert($wrapperKept($compile($html, '.col{margin-top:4px}.inner{margin-top:8px}', $neutral)['markup']), 'a contested box declaration should keep the wrapper');

// 6. The capture node-id carrier never reaches an emitted artifact, and a
//    route whose wrappers do not fold emits what it emits without evidence.
$emitted = static function (string $html, string $css, ?array $nodes): array {
    $files = array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), array('path' => 's.css', 'kind' => 'css', 'content' => $css));
    if (null !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    $result = (new ArtifactCompiler())->compile(array('files' => $files))->toArray();
    $strings = array();
    array_walk_recursive($result, static function (mixed $value, mixed $key) use (&$strings, $html): void {
        // The source document itself is echoed as input, not emitted.
        if (is_string($value) && $value !== $html && ! str_contains($value, '"schema":"blocks-engine/box-tree/')) $strings[] = $value;
    });
    return array('markup' => (string) $result['serialized_blocks'], 'strings' => $strings);
};
foreach (array('folded' => $neutral, 'kept' => $painted) as $case => $nodes) {
    foreach ($emitted($html, $css, $nodes)['strings'] as $value) {
        rwf_assert(! str_contains($value, 'data-blocks-engine-node-id'), "the node-id carrier leaked into an emitted artifact ({$case}): " . substr($value, 0, 300));
    }
}
rwf_assert($compile($html, $css, $painted) === $before, 'a route whose wrapper does not fold should emit exactly what it emits without evidence');

// 7. A sole child that is not a group takes the wrapper's class.
$paragraphPage = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
    . '<div class="col" data-blocks-engine-node-id="w"><p class="inner" data-blocks-engine-node-id="c">Lead</p></div><p>Outro</p></main></body></html>';
$paragraph = $compile($paragraphPage, '.col{font-family:serif}.col .inner{padding:1px}', array('w' => array('box' => $box), 'c' => array('box' => $box)));
rwf_assert(1 === preg_match('/<p[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"[^>]*>Lead/', $paragraph['markup']) && ! $wrapperKept($paragraph['markup']), 'a paragraph child should take the wrapper class: ' . $paragraph['markup']);

// 8. An inert data attribute is dropped with the wrapper; one a selector reads keeps it.
$inert = $compile($page(' data-section-label="hero"', ''), $css, $neutral);
rwf_assert($folded($inert['markup']) && ! str_contains($inert['markup'], 'hero'), 'an inert data attribute should be dropped with the wrapper: ' . $inert['markup']);
// A data attribute only author CSS reads is projected to an engine-owned
// class on the child; the rule reading it gains the arm naming that class.
$read = $compile($page(' data-tone="dark"', ''), $css . '[data-tone] .inner{color:red}', $neutral);
rwf_assert($folded($read['markup']) && ! str_contains($read['markup'], 'data-tone'), 'a data attribute only CSS reads should be projected, not keep the wrapper: ' . $read['markup']);
rwf_assert(1 === preg_match('/\.(blocks-engine-attribute-[a-f0-9]+-\d+)\.inner\b/', $read['styles'], $projected) && 1 === preg_match('/class="[^"]*\binner\b[^"]*\b' . $projected[1] . '\b/', $read['markup']), 'the projected class should carry the descendant rule: ' . $read['markup'] . $read['styles']);

// 9. An unreferenced wrapper id is dropped when the child has its own id.
$unreferenced = $compile($page(' id="a"', ' id="b"'), $css, $neutral);
rwf_assert($folded($unreferenced['markup']) && ! str_contains($unreferenced['markup'], '"anchor":"a"'), 'an unreferenced wrapper id should be dropped: ' . $unreferenced['markup']);
// A referenced wrapper id replaces an unreferenced child id. With both referenced the child keeps
// its own, which rules of the wrapper's id name too; one something else reads keeps the wrapper.
$replaced = $compile($page(' id="a"', ' id="b"'), $css . '#a{color:red}', $neutral);
rwf_assert($folded($replaced['markup']) && str_contains($replaced['markup'], '"anchor":"a"'), 'a referenced wrapper id should replace an unreferenced child id: ' . $replaced['markup']);
$both = $compile($page(' id="a"', ' id="b"'), $css . '#a{color:red}#b{color:blue}', $neutral)['markup'];
rwf_assert($folded($both) && str_contains($both, '"anchor":"b"') && ! str_contains($both, '"anchor":"a"'), 'a wrapper only rules name should leave the child its id: ' . $both);
rwf_assert($wrapperKept($compile(str_replace('<main>', '<main><a href="#a">Offer</a>', $page(' id="a"', ' id="b"')), $css . '#a{color:red}#b{color:blue}', $neutral)['markup']), 'a wrapper whose id cannot move should be kept');

// 10. A float that fills its parent's content box, as its child does, is neutral;
//     any other float lands on a child with its box (24), not on one with a margin.
$floatPage = str_replace('<main>', '<main data-blocks-engine-node-id="m">', $html);
$floating = array_replace($neutral, array('m' => array('box' => $box), 'w' => array('box' => $box, 'styles' => array('float' => 'left'))));
rwf_assert($folded($compile($floatPage, '.col{float:left}.col .inner{padding:1px}', $floating)['markup']), 'a full-width float should fold');
$narrowParent = array_replace($floating, array('m' => array('box' => array(8, 120, 1424, 400))));
$narrowParent['c'] = array('box' => $box, 'styles' => array('margin-left' => '4px'));
rwf_assert($wrapperKept($compile($floatPage, '.col{float:left}.col .inner{padding:1px;margin-left:4px}', $narrowParent)['markup']), 'a float that does not fill its parent should be kept around a child with a margin');

// 11. A universal pseudo-element rule that already reached the child does not keep the wrapper.
rwf_assert($folded($compile($html, '*::selection{background:yellow}' . $css, $neutral)['markup']), 'a universal ::selection rule should not keep the wrapper');

// 12. Consumed attribute selectors: a wrapper attribute author CSS reads
//     projects to an engine-owned class even when the child carries the
//     same attribute; the wrapper rule and the child rule both gain the arm.
$both = $compile($page(' data-testid="hero"', ' data-testid="card"'), $css . '[data-testid="hero"]{margin-top:0}[data-testid="hero"]>.inner{color:red}[data-testid="card"]{border:0}', $neutral);
rwf_assert($folded($both['markup']), 'a wrapper attribute the child also carries should be projected: ' . $both['markup']);
preg_match_all('/blocks-engine-attribute-[a-f0-9]+-\d+/', $both['markup'], $classes);
$armed = array_values(array_filter(array_unique($classes[0]), static fn (string $class): bool => 1 === preg_match('/\.' . preg_quote($class, '/') . '\.inner\b/', $both['styles'])));
rwf_assert(1 === count($armed) && 1 === preg_match('/\.' . preg_quote($armed[0], '/') . '(?![\w-])(?!\.inner)[^{,]*\{margin-top:0/', $both['styles']), 'the subject rule and the child rule should gain the projected class arm: ' . $both['styles']);
// A projected attribute read inside a plain `:not()` stays as written there: the
// child answers the negation with its own attributes, as it does in the output.
// The rule leaves with the wrapper when only it could reach the child's children.
// The child's own `static` yields to the relative position it takes over.
// (A comparison with a value the wrapper lacks never reads it, so each
// selector compares the value the wrapper carries.)
$slotPage = $page(' data-slot="row-content"', ' data-slot="row-content-box"');
$slotCss = '.col .inner{padding:1px}[data-slot$=content]{position:relative}.inner{position:static}[data-slot$=content]>:not([data-slot$=-box]){pointer-events:auto}';
$slotNodes = array_replace_recursive($neutral, array('w' => array('styles' => array('position' => 'relative'))));
$slots = $compile($slotPage, $slotCss, $slotNodes);
rwf_assert($folded($slots['markup']), 'a wrapper whose attribute a plain :not() reads should fold: ' . $slots['markup']);
rwf_assert(1 !== preg_match('/\.blocks-engine-attribute-[a-f0-9]+-\d+\s*>\s*:not\(/', $slots['styles']), "the child's children should not gain the rule: " . $slots['styles']);
rwf_assert(1 === preg_match('/\.inner:where\(:not\([^{}]*\{position:static/', $slots['styles']), "the child's static position should be excluded from the folded box: " . $slots['styles']);
// The same holds for rules scoped to a captured device document.
$scope = 'data-blocks-engine-capture-device-document="desktop"';
$scoped = $compile(str_replace('<main>', "<main {$scope}>", $slotPage), str_replace('[data-slot$=content]>', ":where([{$scope}]) [data-slot$=content]>", $slotCss), $slotNodes);
rwf_assert($folded($scoped['markup']), 'a device-scoped rule should not keep the wrapper: ' . $scoped['markup']);
// A position read from a custom property nothing sets is its fallback: it
// places no box against the child.
$pinCss = $slotCss . '.inner p{position:var(--pinned,static)}';
$pinned = $compile($slotPage, $css . $pinCss, $slotNodes);
rwf_assert($folded($pinned['markup']), 'an unset custom property should not keep the wrapper: ' . $pinned['markup']);
foreach (array(
    'the child would start to pass the negation' => array($page(' data-slot="row-content"', ''), '.col:not([data-slot="row-content"]){color:red}', $neutral),
    'the negation relates elements' => array($page(' data-slot="row-content"', ''), '.inner:not([data-slot="row-content"]>.other){color:red}', $neutral),
    'the attribute is read inside :has()' => array($page(' data-slot="row-content"', ''), 'main:has([data-slot="row-content"]){color:red}', $neutral),
    'an offset would start to move the child' => array($slotPage, $slotCss . '.inner{top:4px}', $slotNodes),
    'a condition would place a box against the child' => array($slotPage, $slotCss . '@media (max-width:600px){.inner p{position:absolute}}', $slotNodes),
    'the unset property falls back to an absolute box' => array($slotPage, $slotCss . '.inner p{position:var(--pinned,absolute)}', $slotNodes),
    'a rule sets the property' => array($slotPage, $pinCss . '@media (max-width:600px){main{--pinned:absolute}}', $slotNodes),
    'a device sets the property inline' => array(str_replace('<main>', "<main data-blocks-engine-capture-device-inline='{\"mobile\":{\"--pinned\":\"fixed\"}}'>", $slotPage), $pinCss, $slotNodes),
    'a script cannot be read' => array(str_replace('</main>', '</main><script src="missing.js"></script>', $slotPage), $pinCss, $slotNodes),
    'a script builds the property name' => array(str_replace('</main>', '</main><script>document.body.style.setProperty("--"+"pinned","fixed")</script>', $slotPage), $pinCss, $slotNodes),
    'a script sets the property' => array(str_replace('</main>', '</main><script>document.body.style.setProperty("--pinned","fixed")</script>', $slotPage), $pinCss, $slotNodes),
    'the child is positioned under a condition' => array($slotPage, $slotCss . '@media (max-width:600px){.inner{position:absolute}}', $slotNodes),
) as $case => [$html13, $rule, $nodes]) {
    rwf_assert($wrapperKept($compile($html13, $css . $rule, $nodes)['markup']), "the wrapper should be kept when {$case}");
}

// 13. A child block converted from a deeper element folds when the elements
//     between are a sole-child chain already folded into it; the proof runs
//     against that element.
$chainPage = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
    . '<div class="a" data-blocks-engine-node-id="w1"><div class="b" data-blocks-engine-node-id="w2"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div></div><p>Outro</p></main></body></html>';
$chainNodes = array('w1' => array('box' => $box), 'w2' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$chainCss = '.a{margin-top:0}.b{margin-bottom:0}.a .inner{padding:1px}.b .inner{border:0}';
$chainKept = $compile($chainPage, $chainCss, null);
rwf_assert(1 === preg_match('/class="wp-block-group a"/', $chainKept['markup']), 'without evidence the outer wrapper of a folded chain should be kept: ' . $chainKept['markup']);
$chain = $compile($chainPage, $chainCss, $chainNodes);
rwf_assert(1 === preg_match('/<div[^>]*class="(?=[^"]*\ba\b)(?=[^"]*\bb\b)(?=[^"]*\binner\b)[^"]*"/', $chain['markup']) && ! str_contains($chain['markup'], 'class="wp-block-group a"'), 'the outer wrapper should fold into the block its folded chain produced: ' . $chain['markup']);
rwf_assert(str_contains($chain['styles'], '.a.inner'), 'the outer wrapper rule should gain its compound arm against the deeper element: ' . $chain['styles']);
// The chain proof still refuses what the deeper element cannot take: a
// margin the folded chain declares later, and so would keep.
rwf_assert(str_contains($compile($chainPage, '.a{margin-bottom:4px}' . $chainCss, $chainNodes)['markup'], 'class="wp-block-group a"'), 'a declaration contested by the folded chain should keep the outer wrapper');

// 14. Every refusal is a named, staged reason.
$stages = WrapperDecision::loweringGuardStages()['restated_wrapper_fold'] ?? array();
foreach (array('no_box_tree_evidence', 'geometry_not_neutral', 'child_has_own_id', 'child_block_cannot_take_class', 'child_has_moved_attribute', RestatedWrapperFold::INHERITED_TEXT_OVERRIDE, RestatedWrapperFold::WRAPPER_DECLARATION_CONTESTED, RestatedWrapperFold::SELECTOR_MATCH_CHANGED) as $reason) {
    rwf_assert(in_array($stages[$reason] ?? null, WrapperDecision::STAGES, true), "refusal {$reason} should be a staged guard");
}

// #7517: geometry is restated only when the expanded border box is proven.
$inset = array_replace($neutral, array(
    'w' => array('box' => $box, 'styles' => array('padding-left' => '20px', 'padding-right' => '20px')),
    'c' => array('box' => array(28, 120, 1384, 200)),
));
$insetCss = '.col{padding:0 20px}.col .inner{color:blue}';
rwf_assert($folded($compile($html, $insetCss, $inset)['markup']), 'a proven horizontal inset should fold');
$centered = $inset;
$centered['w']['styles'] += array('max-width' => '1424px', 'margin-left' => 'auto', 'margin-right' => 'auto');
rwf_assert($folded($compile($html, $insetCss . '.col{max-width:1424px;margin-inline:auto}', $centered)['markup']), 'a centered max-width inset should fold');
$childPaint = $inset;
$childPaint['c']['styles'] = array('background-color' => 'rgb(255,0,0)');
rwf_assert($wrapperKept($compile($html, $insetCss . '.inner{background:red}', $childPaint)['markup']), 'a child background must keep its inset wrapper');
$opacity = $neutral;
$opacity['w']['styles'] = array('opacity' => '0.5');
rwf_assert($folded($compile($html, '.col{opacity:.5}.col .inner{color:blue}', $opacity)['markup']), 'a sole wrapper opacity should restate');
$opacity['c']['styles'] = array('opacity' => '0.5');
rwf_assert($wrapperKept($compile($html, '.col{opacity:.5}.inner{opacity:.5}', $opacity)['markup']), 'nested opacity must not collapse');
$mismatch = $inset;
$mismatch['c']['box'][2] -= 10;
rwf_assert($wrapperKept($compile($html, $insetCss, $mismatch)['markup']), 'an unexplained border-box difference must refuse');

// #7521: positioned containing blocks and generated boxes move with the token.
$relative = $inset;
$relative['w']['styles']['position'] = 'relative';
$relative['p1']['styles']['position'] = 'absolute';
rwf_assert($folded($compile($html, $insetCss . '.col{position:relative}', $relative)['markup']), 'relative containing block should transfer with its padding box');
rwf_assert($wrapperKept($compile($html, $insetCss . '.col{position:relative}.inner{position:relative}', $relative)['markup']), 'a child position declaration must contest transfer');
$offset = $relative;
$offset['w']['styles']['left'] = '4px';
rwf_assert($folded($compile($html, $insetCss . '.col{position:relative;left:4px}', $offset)['markup']), 'a nonzero relative offset should transfer with the position');
rwf_assert($wrapperKept($compile($html, $insetCss . '.col{position:relative;left:4px}.inner{left:2px}', $offset)['markup']), 'a child offset must contest a nonzero relative offset');
// A relative wrapper with no padding over a padded child that shares its
// border box: the child's padding lies inside its padding box, which is the
// wrapper's, so positioned descendants keep their containing block. A child
// border, a `z-index` or an offset that would start to apply keeps it.
$paddedChild = $neutral;
$paddedChild['w']['styles'] = array('position' => 'relative');
$paddedChild['c']['styles'] = array('padding-top' => '34px');
$paddedChild['p1']['styles'] = array('position' => 'absolute');
$paddedCss = '.col{position:relative}.col .inner{padding-top:34px}';
rwf_assert($folded($compile($html, $paddedCss, $paddedChild)['markup']), 'a relative wrapper over a padded child sharing its box should fold');
foreach (array(
    'child border' => array('border-top' => '2px solid rgb(0, 0, 0)'),
    'child z-index' => array('z-index' => '3'),
    'child offset' => array('top' => '4px'),
) as $case => $childStyles) {
    $nodes = $paddedChild;
    $nodes['c']['styles'] += $childStyles;
    rwf_assert($wrapperKept($compile($html, $paddedCss, $nodes)['markup']), "relative wrapper over a padded child ({$case}) should be kept");
}
$paddedWrapper = $paddedChild;
$paddedWrapper['w']['styles']['padding-top'] = '4px';
rwf_assert($wrapperKept($compile($html, $paddedCss . '.col{padding-top:4px}', $paddedWrapper)['markup']), 'a padded relative wrapper over a padded child should be kept');
foreach (array(':before', '::after', ':not(.y):after', '::placeholder', ':-moz-placeholder') as $pseudo) {
    rwf_assert($folded($compile($html, '.col{margin:0}.col' . $pseudo . '{content:"";background:red}', $neutral)['markup']), 'generated box should move with host: ' . $pseudo);
}
foreach (array('hover', 'focus', 'focus-visible', 'visited', 'active', 'active-view-transition') as $state) {
    rwf_assert($folded($compile($html, '.col{margin:0}.col:' . $state . ' .inner{color:blue}', $neutral)['markup']), 'dynamic ancestor selector should be proven: ' . $state);
}

// A page frame named for view transitions, relative with zero offsets, folds:
// while one runs is a state like any other, the name lands on the box the
// child shares, and the offset shifts it as far. An offset or a
// placement some rule gives the child, or a box of another size, keeps it.
$frame = $neutral;
$frame['w']['styles'] = array('position' => 'relative', 'left' => '0px', 'right' => '0px');
$frameCss = '.col{position:relative;left:0}:root:active-view-transition .col{view-transition-name:page-group}';
rwf_assert($folded($compile($html, $frameCss, $frame)['markup']), 'a relative page frame named for view transitions should fold');
rwf_assert($folded($compile($html, str_replace('left:0', 'left:1px', $frameCss), $frame)['markup']), 'an offset the child does not contest moves with the frame');
$narrowed = $frame;
$narrowed['c']['box'] = array(8, 120, 712, 200);
$placed = $frame;
$placed['c']['styles'] = array('position' => 'absolute');
foreach (array(
    'the child sets the opposite offset' => array($frameCss . '.inner{right:5px}', $frame),
    'a rule for both sets it' => array($frameCss . '@media (max-width:300px){.col,.inner{right:5px}}', $frame),
    'the child is placed at some width' => array($frameCss . '@media (max-width:300px){.inner{position:sticky}}', $frame),
    'the child is out of flow' => array($frameCss, $placed),
    'the child has another box' => array($frameCss, $narrowed),
    'the child has a transition name' => array($frameCss . '.inner{view-transition-name:card}', $frame),
) as $case => [$caseCss, $nodes]) {
    $markup = $compile($html, $caseCss, $nodes)['markup'];
    rwf_assert($wrapperKept($markup), "page frame where {$case} should be kept: " . $markup);
}

// #7967: a child sizing itself against a wrapper with no padding or border
// whose box is its parent's content box resolves those sizes alike after the
// fold. Padding that moves onto the child, or a wrapper narrower than its
// parent's content box, keeps the wrapper.
$sizedHtml = str_replace('<main>', '<main data-blocks-engine-node-id="m">', $html);
$sizedNodes = $neutral + array('m' => array('box' => $box));
$narrow = $sizedNodes;
$narrow['m']['box'] = array(8, 120, 1600, 200);
foreach (array(
    'min-height length' => array('.col{margin:0}.col .inner{min-height:36px}', $sizedNodes, true),
    'percent width' => array('.col{margin:0}.col .inner{width:100%}', $sizedNodes, true),
    'percent width, narrower wrapper' => array('.col{margin:0}.col .inner{width:100%}', $narrow, false),
    'percent width, no parent evidence' => array('.col{margin:0}.col .inner{width:100%}', $neutral, false),
    'percent margin' => array('.col{margin:0}.col .inner{margin-left:10%}', $sizedNodes, false),
    'min-height under moved padding' => array($insetCss . '.inner{min-height:36px}', $inset + array('m' => array('box' => $box)), false),
) as $case => [$sizedCss, $nodes, $expectFold]) {
    $markup = $compile($sizedHtml, $sizedCss, $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "sized child ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// Padding moves onto a grid or flex child too: its content box, which its
// tracks and items read, stays where it was. That must hold at widths the
// capture did not see, so a child rule in any media block that gives the
// child a box, paint or no display keeps the wrapper, as does anything that
// could give the folded container a height its content does not: a height on
// the wrapper, or a parent that lays the wrapper out as an item.
$containerNodes = static function (string $display) use ($inset, $box): array {
    $nodes = $inset + array('m' => array('box' => $box));
    $nodes['c']['styles'] = array('display' => $display);
    return $nodes;
};
$frameCss = '.col{padding:0 20px;max-width:1424px;margin:0 auto}.inner{display:grid;grid-template-columns:1fr 1fr;gap:16px;align-items:center}';
foreach (array(
    'grid child' => array($frameCss, 'grid', true),
    'flex child' => array('.col{padding:0 20px}.inner{display:flex;flex-direction:column;align-items:center}', 'flex', true),
    'child tracks and initial size change by width' => array($frameCss . '@media(max-width:991px){.inner{grid-template-columns:1fr;min-height:auto}}', 'grid', true),
    'child becomes a flex column on phones' => array($frameCss . '@media(max-width:767px){.inner{display:flex;flex-flow:column}}', 'grid', true),
    'child hidden on phones' => array($frameCss . '@media(max-width:300px){.inner{display:none}}', 'grid', false),
    'child padded on phones' => array($frameCss . '@media(max-width:300px){.inner{padding-top:8px}}', 'grid', false),
    'child margin on phones' => array($frameCss . '@media(max-width:300px){.inner{margin-top:8px}}', 'grid', false),
    'child painted on phones' => array($frameCss . '@media(max-width:300px){.inner{background-color:red}}', 'grid', false),
    'child sized on phones' => array($frameCss . '@media(max-width:300px){.inner{max-width:200px}}', 'grid', false),
    'wrapper min-height' => array($frameCss . '.col{min-height:100px}', 'grid', false),
    'wrapper height on phones' => array($frameCss . '@media(max-width:300px){.col{height:400px}}', 'grid', false),
    'wrapper generated box' => array($frameCss . '.col::before{content:"x"}', 'grid', false),
    'parent becomes a grid on phones' => array($frameCss . '@media(max-width:300px){main{display:grid}}', 'grid', false),
    'rule both boxes take pads them on phones' => array($frameCss . '@media(max-width:300px){div{padding:8px}}', 'grid', false),
    'zero reset both boxes take' => array('*{margin:0;padding:0;border:0 solid #eee}' . $frameCss, 'grid', true),
    'padding relative to the wrapper font' => array($frameCss . '.col{padding:0 2em}.inner{font-size:10px}', 'grid', false),
    'child box sizing changes under a sized wrapper' => array($frameCss . '@media(max-width:300px){.inner{box-sizing:border-box}}', 'grid', false),
    'zero border width and a style both boxes take' => array('*{border-width:0;border-style:solid}' . $frameCss, 'grid', true),
    'positioned wrapper' => array($frameCss . '.col{position:relative}', 'grid', false),
    'float before the wrapper on phones' => array($frameCss . '@media(max-width:300px){header p{float:left}}', 'grid', false),
    'float contained before the wrapper' => array($frameCss . 'header{display:flow-root}header p{float:left}', 'grid', true),
    'float contained only on wide screens' => array($frameCss . '@media(min-width:390px){header{display:flow-root}}header p{float:left}', 'grid', false),
    'inline grid child' => array('.col{padding:0 20px}.inner{display:inline-grid}', 'inline-grid', false),
) as $case => [$containerCss, $display, $expectFold]) {
    $markup = $compile($sizedHtml, $containerCss, $containerNodes($display))['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "padding around a container ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// A block child is held to the same proof at widths the capture did not see.
foreach (array(
    'child painted on phones' => '@media(max-width:300px){.inner{background-color:red}}',
    'rule both boxes take pads them on phones' => '@media(max-width:300px){div{padding:8px}}',
    'padding relative to the wrapper font' => '.col{padding:0 2em}.inner{font-size:10px}',
) as $case => $blockCss) {
    $markup = $compile($html, $insetCss . $blockCss, $inset)['markup'];
    rwf_assert($wrapperKept($markup), "padding around a block ({$case}) should keep the wrapper: {$markup}");
}
// A grid parent: the wrapper's containing block is its grid area. When the
// wrapper is the sole in-flow item of a one-track grid whose area is the
// grid's content box, the child takes over that area and its percentages
// resolve alike. A percentage width reads only the column, so the rows and
// what they stack do not matter to it. More columns, an area narrower than
// the content box, or placement or self-alignment the child does not restate
// keeps the wrapper; so do more rows when the child's height is a percentage.
$gridHtml = static fn (string $sibling = ''): string => str_replace(array('<div class="col"', '</div></div><p>Outro'), array('<section class="g" data-blocks-engine-node-id="g">' . $sibling . '<div class="col"', '</div></div></section><p>Outro'), $html);
$gridStyles = array('display' => 'grid', 'grid-template-columns' => '1424px', 'grid-template-rows' => '200px', 'justify-items' => 'normal', 'align-items' => 'normal');
$gridNodes = $neutral + array('g' => array('box' => $box, 'styles' => $gridStyles));
$gridCss = '.g{display:grid}.col{margin:0}.col .inner{width:100%}';
$gridCase = static function (callable $edit) use ($gridNodes): array {
    $nodes = $gridNodes;
    $edit($nodes);
    return $nodes;
};
$narrowBox = array(8, 120, 1200, 200);
foreach (array(
    'one-track grid area' => array($gridHtml(), $gridNodes, true),
    'one-track grid area, out-of-flow sibling' => array($gridHtml('<i class="x" data-blocks-engine-node-id="s"></i>'), $gridNodes + array('s' => array('box' => array(8, 120, 10, 10), 'styles' => array('position' => 'absolute'))), true),
    'two column tracks' => array($gridHtml(), $gridCase(static function (array &$nodes): void { $nodes['g']['styles']['grid-template-columns'] = '712px 712px'; }), false),
    'area narrower than the content box' => array($gridHtml(), $gridCase(static function (array &$nodes) use ($narrowBox): void {
        $nodes['g']['styles']['grid-template-columns'] = '1200px';
        $nodes['w']['box'] = $nodes['c']['box'] = $narrowBox;
    }), false),
    'row track shorter than the item' => array($gridHtml(), $gridCase(static function (array &$nodes): void { $nodes['g']['styles']['grid-template-rows'] = '150px'; }), true),
    'row track shorter than the item, percentage height' => array($gridHtml(), $gridCase(static function (array &$nodes): void { $nodes['g']['styles']['grid-template-rows'] = '150px'; }), false, 'height:100%'),
    'in-flow sibling' => array($gridHtml('<i class="x" data-blocks-engine-node-id="s"></i>'), $gridNodes + array('s' => array('box' => array(8, 120, 0, 0))), true),
    'in-flow sibling, percentage height' => array($gridHtml('<i class="x" data-blocks-engine-node-id="s"></i>'), $gridNodes + array('s' => array('box' => array(8, 120, 0, 0))), false, 'height:100%'),
    'wrapper placement' => array($gridHtml(), $gridCase(static function (array &$nodes): void { $nodes['w']['styles']['grid-column-start'] = '1'; }), false),
    'wrapper self-alignment' => array($gridHtml(), $gridCase(static function (array &$nodes): void { $nodes['w']['styles']['justify-self'] = 'center'; }), false),
    'child self-alignment' => array($gridHtml(), $gridCase(static function (array &$nodes): void { $nodes['c']['styles']['align-self'] = 'end'; }), false),
) as $case => $gridItem) {
    [$caseHtml, $nodes, $expectFold] = $gridItem;
    $markup = $compile($caseHtml, str_replace('width:100%', $gridItem[3] ?? 'width:100%', $gridCss), $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "grid item wrapper ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// A child drawn smaller by its own transform, which a negative bottom margin
// makes up for, is still laid out as the grid item's whole content: the item
// is the child's margin box, although the captured (drawn) boxes differ. Its
// own percentages (`transform-origin`) read its own box. A margin box or a
// drawn box that does not add up, or a rule that would size or inset the child
// differently on its own, at any width, keeps the wrapper.
$drawnNodes = $neutral + array('g' => array('box' => array(8, 120, 1424, 300), 'styles' => array('display' => 'grid', 'grid-template-columns' => '712px 712px', 'align-items' => 'start')));
$drawnNodes['w'] = array('box' => array(8, 120, 400, 200), 'styles' => array('position' => 'relative', 'width' => '400px', 'height' => '200px', 'box-sizing' => 'border-box'));
$drawnNodes['c'] = array('box' => array(48, 120, 320, 200), 'styles' => array(
    'position' => 'relative', 'width' => '400px', 'height' => '250px', 'margin-bottom' => '-50px', 'box-sizing' => 'border-box',
    'transform' => 'matrix(0.8, 0, 0, 0.8, 0, 0)', 'transform-origin' => '200px 0px',
));
$drawnCss = '.g{display:grid;grid-template-columns:1fr 1fr;align-items:start}.col{position:relative;min-width:0}'
    . '@media(max-width:899px){.col{width:100%;max-width:420px;margin:0 auto}}'
    . '.inner{position:relative;height:250px;transform:scale(.8);transform-origin:50% 0;margin-bottom:-50px}';
$drawnCase = static function (string $id, array $styles) use ($drawnNodes): array {
    $nodes = $drawnNodes;
    $nodes[$id]['styles'] = $styles + $nodes[$id]['styles'];
    return $nodes;
};
foreach (array(
    'child drawn by its transform' => array($drawnCss, $drawnNodes, true),
    'margin box shorter than the wrapper' => array($drawnCss, $drawnCase('c', array('margin-bottom' => '-80px')), false),
    'drawn box the transform does not explain' => array($drawnCss, $drawnCase('c', array('transform' => 'matrix(0.9, 0, 0, 0.9, 0, 0)')), false),
    'transform in depth' => array($drawnCss, $drawnCase('c', array('transform' => 'matrix3d(0.8, 0, 0, 0, 0, 0.8, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1)')), false),
    'block parent, where margins collapse' => array($drawnCss, $drawnCase('g', array('display' => 'block')), false),
    'wrapper bottom margin at another width' => array($drawnCss . '@media(max-width:599px){.col{margin:0 auto 20px}}', $drawnNodes, false),
    'wrapper height at another width' => array($drawnCss . '@media(max-width:599px){.col{min-height:300px}}', $drawnNodes, false),
    'child side margin at another width' => array($drawnCss . '@media(max-width:599px){.inner{margin-left:20px}}', $drawnNodes, false),
) as $case => [$caseCss, $nodes, $expectFold]) {
    $markup = $compile($gridHtml(), $caseCss, $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "grid item of its child's margin box ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// A child taking `box-sizing: inherit` contests the wrapper's `box-sizing`.
// After the fold its `inherit` reads the wrapper's parent. When every
// declaration that could win yields the value the child used, the child and
// every descendant inheriting through it compute what they computed. A
// parent with another value, a child value the wrapper's would override,
// or a parent without evidence keeps the wrapper.
$sizingNodes = static function (string $parent, string $child = 'border-box', bool $withParent = true) use ($neutral, $box): array {
    $nodes = $neutral;
    if ($withParent) $nodes['m'] = array('box' => $box, 'styles' => array('box-sizing' => $parent));
    $nodes['w']['styles'] = array('box-sizing' => 'border-box');
    $nodes['c']['styles'] = array('box-sizing' => $child);
    foreach (array('p1', 'p2') as $id) $nodes[$id]['styles'] = array('box-sizing' => $child, 'padding-left' => '10px', 'padding-right' => '10px');
    return $nodes;
};
$sizingCss = '.col{box-sizing:border-box}.col *{box-sizing:inherit}.inner p{padding:0 10px}';
foreach (array(
    'inherit chain, parent alike' => array('main{box-sizing:border-box}' . $sizingCss, $sizingNodes('border-box'), true),
    'inherit chain, parent content-box' => array($sizingCss, $sizingNodes('content-box'), false),
    'inherit chain, no parent evidence' => array('main{box-sizing:border-box}' . $sizingCss, $sizingNodes('border-box', 'border-box', false), false),
    'child content-box the wrapper would override' => array('main{box-sizing:border-box}.col{box-sizing:border-box !important}.col .inner{box-sizing:content-box}' . $sizingCss, $sizingNodes('border-box', 'content-box'), false),
) as $case => [$caseCss, $nodes, $expectFold]) {
    $markup = $compile($sizedHtml, $caseCss, $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "contested box-sizing ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// An uncontested `box-sizing` lands on a child without padding or border,
// whose box either sizing gives. A descendant may inherit the child's new
// value, so each one must already use it or have no padding or border too:
// padded descendants inheriting through the child keep the wrapper.
$descendantSizing = static function (string $descendant, string $padding) use ($neutral): array {
    $nodes = $neutral;
    $nodes['w']['styles'] = array('box-sizing' => 'border-box');
    foreach (array('p1', 'p2') as $id) $nodes[$id]['styles'] = array('box-sizing' => $descendant, 'padding-left' => $padding, 'padding-right' => $padding);
    return $nodes;
};
foreach (array(
    'unpadded descendants inherit' => array('.col{box-sizing:border-box}.col .inner{margin:0}.inner p{box-sizing:inherit}', $descendantSizing('content-box', '0px'), true),
    'padded descendants size their own border box' => array('.col{box-sizing:border-box}.col .inner{margin:0}.inner p{box-sizing:border-box;padding:0 10px}', $descendantSizing('border-box', '10px'), true),
    'padded descendants inherit' => array('.col{box-sizing:border-box}.col .inner{margin:0}.inner p{box-sizing:inherit;padding:0 10px}', $descendantSizing('content-box', '10px'), false),
) as $case => [$caseCss, $nodes, $expectFold]) {
    $markup = $compile($html, $caseCss, $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "uncontested box-sizing ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// A wrapper's `container-type: inline-size` makes the child the query
// container in its place. Where the child takes the wrapper's place in flow
// with the same content box, every query and container unit below it reads
// the same width. Padding on the child, a parent without evidence, or a
// child that reads a container itself, sizes from its content, changes its
// writing mode or names itself keeps the wrapper; so does `size`.
$containerNodes = static function (array $childStyles = array()) use ($sizedNodes): array {
    $nodes = $sizedNodes;
    $nodes['c']['styles'] = $childStyles;
    return $nodes;
};
$containerCss = '.col{container-type:inline-size}.col .inner{margin:0}';
foreach (array(
    'inline-size' => array($containerCss, $containerNodes(), true),
    'normal' => array('.col{container-type:normal}.col .inner{margin:0}', $containerNodes(), true),
    'size' => array('.col{container-type:size}.col .inner{margin:0}', $containerNodes(), false),
    'padded child' => array($containerCss . '.col .inner{padding:0 10px}', $containerNodes(array('padding-left' => '10px', 'padding-right' => '10px')), false),
    'no parent evidence' => array($containerCss, $neutral, false),
    'child rule in a container query' => array($containerCss . '@container (width < 480px){.inner{color:red}}', $containerNodes(), false),
    'child rule in a container query restating its values' => array($containerCss . '@container (width < 480px){.inner{margin:0}}', $containerNodes(), true),
    'child rule in a style query restating its values' => array($containerCss . '@container style(--x: 1){.inner{margin:0}}', $containerNodes(), false),
    'child rule in a container query clearing a block' => array($containerCss . '@container (width < 480px){.inner{clear:both}}', $containerNodes(), false),
    'child container unit' => array($containerCss . '.col .inner{font-size:4cqw}', $containerNodes(), false),
    'child sized from its content' => array($containerCss . '.col .inner{width:fit-content}', $containerNodes(), false),
    'child writing mode' => array($containerCss . '.col .inner{writing-mode:vertical-rl}', $containerNodes(), false),
    'child container name' => array($containerCss . '.col .inner{container-name:card}', $containerNodes(), false),
) as $case => [$caseCss, $nodes, $expectFold]) {
    $markup = $compile($sizedHtml, $caseCss, $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "container-type ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}
// A container-queried `clear` on a child the fold makes a grid item does
// nothing whichever container the query reads.
foreach (array(
    'grid item' => array($gridCss . '.col{container-type:inline-size}@container (width < 480px){.inner{clear:both}}', $gridNodes, true),
    'grid item, queried margin' => array($gridCss . '.col{container-type:inline-size}@container (width < 480px){.inner{clear:both;margin-top:4px}}', $gridNodes, false),
) as $case => [$caseCss, $nodes, $expectFold]) {
    $markup = $compile($gridHtml(), $caseCss, $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "container-queried clear ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}

// An inherited wrapper declaration that would beat the child's own value
// on the folded child is kept off the child when that value shadowed it
// everywhere: the child declares it at every viewport, in a value that
// resolves to what the child used and does not read its parent. The rule
// splits, the declaration sparing the marked child at the same specificity.
$shadowNodes = static function (string $font = '28px', string $line = '36px') use ($neutral): array {
    $nodes = $neutral;
    $nodes['w']['styles'] = array('font-size' => '16px', 'line-height' => '24px');
    $nodes['c']['styles'] = array('font-size' => $font, 'line-height' => $line);
    foreach (array('p1', 'p2') as $id) $nodes[$id]['styles'] = $nodes['c']['styles'];
    return $nodes;
};
$shadowCss = '.inner{font-size:28px;line-height:36px}.col{font-size:16px;line-height:1.5}.col .inner{margin:0}';
$shadowed = $compile($html, $shadowCss, $shadowNodes());
rwf_assert($folded($shadowed['markup']), 'a wrapper declaration the child shadowed should fold: ' . $shadowed['markup']);
$shadowedStyles = implode("\n", $emitted($html, $shadowCss, $shadowNodes())['strings']);
rwf_assert(1 === preg_match('/class="[^"]*\binner\b[^"]*\b(blocks-engine-attribute-[a-f0-9]+-\d+)\b/', $shadowed['markup'], $spared)
    && 1 === preg_match('/\.col:where\(:not\(\.' . preg_quote($spared[1], '/') . '\)\)\{[^}]*font-size:16px;line-height:1\.5/', $shadowedStyles)
    && 1 !== preg_match('/\.col\{[^}]*(?:font-size|line-height):/', $shadowedStyles), 'the wrapper rule should spare the folded child: ' . $shadowed['markup'] . $shadowedStyles);
// The marker names what is spared, not where the child sits: a shared part
// at another depth on another page carries the same marker its sheet names.
$deeperHtml = str_replace('<p>Intro</p>', '<p>Intro</p><div><p>More</p></div>', $html);
$deeper = $compile($deeperHtml, $shadowCss, $shadowNodes());
rwf_assert(str_contains($deeper['markup'], $spared[1]), 'the spared child marker should not depend on its document position: ' . $deeper['markup']);
foreach (array(
    'relative child font size' => array('.inner{font-size:1.75em;line-height:36px}.col{font-size:16px;line-height:1.5}', $shadowNodes(), false),
    'child value that is not the used value' => array('.inner{font-size:20px;line-height:36px}.col{font-size:16px;line-height:1.5}', $shadowNodes(), false),
    'child value only at some widths' => array('@media (min-width: 800px){.inner{font-size:28px}}.inner{line-height:36px}.col{font-size:16px;line-height:1.5}', $shadowNodes(), false),
    'child value in a container query' => array('@container (width > 0px){.inner{font-size:28px}}.inner{line-height:36px}.col{font-size:16px;line-height:1.5}', $shadowNodes(), false),
    'unitless child line height' => array('.inner{font-size:28px;line-height:1.5}.col{font-size:16px;line-height:24px}', $shadowNodes('28px', '42px'), true),
) as $case => [$caseCss, $nodes, $expectFold]) {
    $markup = $compile($html, $caseCss . '.col .inner{margin:0}', $nodes)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "shadowed inherited declaration ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}

// A vendor-prefixed alias of an inherited property (`-moz-tab-size`) is
// inherited like the property it names. It competes with the child's own
// declaration of that property: one the wrapper's alias would beat keeps
// the wrapper.
foreach (array(
    'prefixed aliases' => array('.col{-moz-tab-size:40px;-o-tab-size:40px;tab-size:40px}', true),
    'child declaration wins over the alias' => array('.col{-moz-tab-size:40px}.col .inner{tab-size:8}', true),
    'alias would beat the child declaration' => array('.col{-moz-tab-size:40px !important}.inner{tab-size:8}', false),
) as $case => [$caseCss, $expectFold]) {
    $markup = $compile($html, '.col{font-family:serif}.col .inner{padding:1px}' . $caseCss, $neutral)['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "vendor-prefixed inherited declaration ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}

// 15. An inline style that only sets custom properties moves onto the child
//     with the wrapper's classes: custom properties inherit, so every element
//     that inherited them from the wrapper inherits the same values from the
//     child. Something inside setting one to other text, or one a value reads
//     (inline, by rule, or in a device style the capture replays), a registered property,
//     any other declaration, or a device style replayed on the wrapper itself
//     keeps the wrapper.
$customPage = static fn (string $wrapperAttrs, string $leafAttrs = ''): string => str_replace('<p data-blocks-engine-node-id="p1">', '<p class="lead" data-blocks-engine-node-id="p1"' . $leafAttrs . '>', $page($wrapperAttrs, ''));
$customCss = ':root{--base:#123456}.col .inner{border:0}.lead{color:var(--tone);background:var(--edge)}';
$customStyle = ' style="--tone: rgb(1, 2, 3); --edge: var(--base)"';
$deviceStyle = static fn (string $style): string => ' ' . CaptureEvidence::DEVICE_INLINE . '="' . htmlspecialchars((string) json_encode(array('mobile' => $style)), ENT_QUOTES) . '"';
$customFold = $compile($customPage($customStyle), $customCss, $neutral)['markup'];
rwf_assert($folded($customFold), 'a wrapper whose inline style only sets custom properties should fold: ' . $customFold);
rwf_assert(1 === preg_match('/<div[^>]*class="[^"]*\binner\b[^"]*\b(be-inline-geometry-[a-f0-9]+)\b/', $customFold, $carrier) || 1 === preg_match('/<div[^>]*class="[^"]*\b(be-inline-geometry-[a-f0-9]+)\b[^"]*\binner\b/', $customFold, $carrier), 'the folded child should take the wrapper carrier: ' . $customFold);
$customStyles = implode("\n", $emitted($customPage($customStyle), $customCss, $neutral)['strings']);
rwf_assert(1 === preg_match('/\.' . preg_quote($carrier[1], '/') . '\s*\{[^}]*--tone:\s*rgb\(1,\s*2,\s*3\)/', $customStyles), 'the carrier on the child should set the wrapper custom property: ' . $customStyles);
foreach (array(
    'the child sets one' => array($customPage($customStyle), $customCss . '.inner{--tone:red}'),
    'a descendant sets one inline' => array($customPage($customStyle, ' style="--tone: red"'), $customCss),
    'something inside sets one a value reads' => array($customPage($customStyle), $customCss . '.inner{--base:red}'),
    'a descendant device style sets one' => array($customPage($customStyle, $deviceStyle('--tone: red')), $customCss),
    'registered' => array($customPage($customStyle), '@property --tone{syntax:"<color>";inherits:false;initial-value:black}' . $customCss),
    'a non-custom declaration' => array($customPage(' style="--tone: red; color: blue"'), $customCss),
    'a device style replayed on the wrapper' => array($customPage($customStyle . $deviceStyle('--tone: red')), $customCss),
) as $case => [$customHtml, $caseCss]) {
    rwf_assert($wrapperKept($compile($customHtml, $caseCss, $neutral)['markup']), "custom-property style ({$case}) should keep the wrapper");
}
rwf_assert($folded($compile($customPage($customStyle, $deviceStyle('margin-top: 4px')), $customCss, $neutral)['markup']), 'a descendant device style that sets none of them should not keep the wrapper');
// Text identical to the wrapper's resolves alike wherever it lands.
rwf_assert($folded($compile($customPage($customStyle, ' style="--tone: rgb(1, 2, 3)"'), $customCss, $neutral)['markup']), 'a descendant restating the same text should not keep the wrapper');

// 15. The proof reads each selector once per truth assignment of the dynamic
//     states it names: a fold whose rules name none is proven once, so its
//     reads of the shared selector cache are half those of a fold over the
//     same page with a state rule, which is proven under both assignments.
$proofReads = static function (string $css, bool $withEvidence) use ($neutral, $folded): int {
    $items = '';
    $nodes = $neutral;
    for ($i = 0; $i < 12; $i++) {
        $items .= '<p class="item" data-blocks-engine-node-id="i' . $i . '">Item ' . $i . '</p>';
        $nodes['i' . $i] = array();
    }
    $html = '<html><body><main><p>Intro</p><div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">' . $items . '</div></div></main></body></html>';
    $options = array('source' => 'proof-reads', 'static_css' => $css);
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, $nodes)['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    rwf_assert(! $withEvidence || $folded((string) $result['serialized_blocks']), 'the proof-read wrapper should fold: ' . $result['serialized_blocks']);
    return (int) $result['metrics']['selector_match_cache_hits'];
};
$stateless = '.col{margin:0}.col .inner{padding:1px}.inner{color:red}';
$stateful = $stateless . '.col:hover .inner{color:blue}';
$statelessReads = $proofReads($stateless, true) - $proofReads($stateless, false);
$statefulReads = $proofReads($stateful, true) - $proofReads($stateful, false);
rwf_assert($statelessReads > 0 && 2 * $statelessReads <= $statefulReads, "a fold naming no dynamic state should be proven once ({$statelessReads} reads, {$statefulReads} with a state rule)");

// 16. An empty sibling that converts to no block and has no observed area
//     (an app's unused live region beside its root) does not keep the
//     wrapper from folding into its other child (#8742). The same sibling
//     with an observed box, or with paint, keeps it.
$siblingPage = static fn (string $siblingAttrs = ''): string => str_replace('<div class="inner"', '<section aria-label="Notifications" tabindex="-1" aria-live="polite" data-blocks-engine-node-id="s"' . $siblingAttrs . '></section><div class="inner"', $page('', ''));
$zeroBox = array(8, 120, 1424, 0);
foreach (array(
    'zero-area sibling' => array(array('s' => array('box' => $zeroBox)), true),
    'sibling with an observed box' => array(array('s' => array('box' => array(8, 120, 1424, 40))), false),
    'painted zero-area sibling' => array(array('s' => array('box' => $zeroBox, 'styles' => array('box-shadow' => 'rgb(0, 0, 0) 0px 4px 8px 0px'))), false),
) as $case => [$siblingNodes, $expectFold]) {
    $markup = $compile($siblingPage(), $css, array_replace($neutral, $siblingNodes))['markup'];
    rwf_assert($expectFold ? $folded($markup) : $wrapperKept($markup), "empty sibling ({$case}) should " . ($expectFold ? 'fold' : 'keep the wrapper') . ': ' . $markup);
}

// 17. The proof's selector reads grow with the folds, not with folds times
//     document: peer wrappers restate the same arms, and an element checked
//     against an arm for one fold is not checked again for the next. Rules
//     that can name neither the wrapper nor its child add no reads, and one
//     that names the wrapper is not read for an element it cannot style.
$peerReads = static function (int $peers, int $unrelatedRules, bool $withEvidence, string $unrelatedRule = '.page .item{color:blue}', bool $keyedSubjects = false, bool $projectAttribute = false): int {
    $body = '';
    $nodes = array();
    for ($i = 0; $i < $peers; $i++) {
        $key = $keyedSubjects ? ' data-card="card-' . $i . '"' : '';
        $tone = $projectAttribute ? ' data-tone="warm"' : '';
        $body .= '<div class="col" data-blocks-engine-node-id="w' . $i . '"' . $tone . '><div class="inner" data-blocks-engine-node-id="c' . $i . '"' . $key . '>'
            . str_repeat('<p class="item">Item</p>', 6) . '</div></div>';
        $nodes['w' . $i] = $nodes['c' . $i] = array('box' => array(8, 120 + 200 * $i, 1424, 200));
    }
    $css = '.col{margin:0}.col .inner{padding:1px}.col .inner .item{color:red}';
    if ($projectAttribute) $css .= '[data-tone="warm"]{margin:0}';
    for ($i = 0; $i < $unrelatedRules; $i++) {
        $css .= $keyedSubjects ? '@media (max-width:640px){:is(#card-hook-' . $i . ',[data-card="card-' . $i . '"]){padding:1px}}' : $unrelatedRule;
    }
    $html = '<html><body><main class="page"><p>Intro</p>' . $body . '</main></body></html>';
    $options = array('source' => 'peer-reads', 'static_css' => $css);
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, $nodes)['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    $projection = $withEvidence && $projectAttribute ? '(?=[^"]*\bblocks-engine-attribute-)' : '';
    rwf_assert($peers === preg_match_all('/<div[^>]*class="(?=[^"]*\binner\b)' . ($withEvidence ? '(?=[^"]*\bcol\b)' : '') . $projection . '[^"]*"/', (string) $result['serialized_blocks']), 'every peer child should be emitted, folded and carrying the projected attribute when requested: ' . $result['serialized_blocks']);
    return (int) $result['metrics']['selector_match_cache_hits'] + (int) $result['metrics']['selector_match_cache_misses'];
};
$proofCost = static fn (int $peers, int $unrelatedRules, string ...$rule): int => $peerReads($peers, $unrelatedRules, true, ...$rule) - $peerReads($peers, $unrelatedRules, false, ...$rule);
$tenPeers = $proofCost(10, 0);
$fortyPeers = $proofCost(40, 0);
rwf_assert($fortyPeers <= 5 * max(1, $tenPeers), "four times the peer wrappers should cost about four times the proof reads ({$tenPeers} for 10, {$fortyPeers} for 40)");
$unrelated = $proofCost(10, 50);
rwf_assert($unrelated <= $tenPeers, "rules naming neither the wrapper nor its child should add no proof reads ({$tenPeers} without, {$unrelated} with 50)");
// Per fold and rule: the wrapper and its child are read, the six items are not.
$otherSubject = $proofCost(10, 50, '.col .inner main{color:blue}') - $tenPeers;
rwf_assert($otherSubject <= 10 * 50 * 2, "a rule naming the wrapper should not be read for each descendant it cannot style ({$otherSubject} more reads for 50 rules and 10 folds)");

// Each child shares the attribute name but matches only its own generated
// media rule. Doubling both folds and rules must not quadruple proof reads.
$keyedCost = static fn (int $peers): int => $peerReads($peers, $peers, true, keyedSubjects: true) - $peerReads($peers, $peers, false, keyedSubjects: true);
$keyedSmall = $keyedCost(20);
$keyedLarge = $keyedCost(40);
rwf_assert($keyedLarge <= 2.6 * max(1, $keyedSmall), "value-keyed media rules should scale with the folds ({$keyedSmall} reads for 20, {$keyedLarge} for 40)");

// Projecting a wrapper attribute must not broaden the candidates for all
// the unrelated media rules that address the children by exact value.
$projectedCost = static fn (int $peers): int => $peerReads($peers, $peers, true, keyedSubjects: true, projectAttribute: true)
    - $peerReads($peers, $peers, false, keyedSubjects: true, projectAttribute: true);
$projectedSmall = $projectedCost(20);
$projectedLarge = $projectedCost(40);
rwf_assert($projectedSmall > 0 && $projectedLarge <= 2.6 * $projectedSmall, "an attribute projection should not widen unrelated media rules ({$projectedSmall} reads for 20, {$projectedLarge} for 40)");

// 18. The child takes the wrapper's place among its siblings (#9254). A
//     rule that would read them through the child's names keeps the wrapper,
//     whether it would start to match (`+`) or stop (`:only-child`), and the
//     refusal names it. Rules that read the same before and after do not, nor
//     do rules that match nothing because they put a box before the root.
foreach (array('.inner + p', 'p + .inner', '.inner:only-child', '.inner:last-child', 'main > .inner ~ p', 'main .inner + p', 'main .inner + .inner', '.inner:has(+ p)') as $selector) {
    $markup = $compile($page('', ''), $css . $selector . '{outline:3px solid red}', $neutral)['markup'];
    rwf_assert($wrapperKept($markup), "a rule reading the child's neighbours ({$selector}) should keep the wrapper: {$markup}");
}
foreach (array('.other + p', '.other:only-child', '.col + p', '.inner p + p', '.other > .inner + p', '.other .inner + .inner', '.other > .inner ~ .inner + .inner', '*:first-child+html .other', '* ~ :root .other') as $selector) {
    $markup = $compile($page('', ''), $css . $selector . '{outline:3px solid red}', $neutral)['markup'];
    rwf_assert($folded($markup), "a sibling rule the fold cannot change ({$selector}) should not keep the wrapper: {$markup}");
}
$loneWrapper = str_replace(array('<p>Intro</p>', '<p>Outro</p>'), '', $page('', ''));
$loneMarkup = $compile($loneWrapper, $css . '.inner:only-child,.inner + p{outline:3px solid red}', $neutral)['markup'];
rwf_assert($folded($loneMarkup), 'a wrapper without siblings leaves its child an only child: ' . $loneMarkup);

$neighbourHtml = $page('', '');
$neighbourRun = (new HtmlTransformer())->transform($neighbourHtml, array(
    'static_css' => $css . '.inner + p{outline:3px solid red}',
    'box_tree' => json_decode(box_tree_fixture_sidecar('index.html', $neighbourHtml, $neutral)['content'], true, 512, JSON_THROW_ON_ERROR),
))->toArray();
rwf_assert(1 === preg_match('/"reason":"' . WrapperDecision::NEIGHBOUR_RULE_CHANGED . '","stage":"restatement","detail":"\.inner \+ p"/', json_encode($neighbourRun, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), 'the refusal should name the sibling rule');

// 19. The issue's page: a chain whose wrappers hold only inherited text
//     declarations folds through another path, under the same guard.
$chainHtml = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><div class="spot" data-blocks-engine-node-id="s">'
    . '<div class="outer" data-blocks-engine-node-id="w"><div class="middle" data-blocks-engine-node-id="f"><div class="inner" data-blocks-engine-node-id="c"><img src="/a.jpg" alt="A tent" data-blocks-engine-node-id="i"></div></div></div>'
    . '<p class="note" data-blocks-engine-node-id="n">Note</p></div><p>After</p></main></body></html>';
$chainNodes = array_fill_keys(array('w', 'f', 'c', 'i'), array('box' => array(0, 100, 400, 300))) + array('s' => array('box' => array(0, 100, 400, 330)), 'n' => array('box' => array(0, 400, 400, 30)));
$chainCss = '.outer,.middle{width:100%;height:100%;color:red}.inner{width:100%;height:100%}';
$outerKept = static fn (string $markup): bool => 1 === preg_match('/<div class="wp-block-group[^"]*\bouter\b(?![^"]*\binner\b)[^"]*"/', $markup) && ! preg_match('/class="[^"]*\binner\b[^"]*\bouter\b/', $markup);
foreach (array('' => false, '.inner + .note' => true, '.inner:only-child' => true, '.other + .note' => false) as $selector => $kept) {
    $markup = $compile($chainHtml, $chainCss . ('' === $selector ? '' : $selector . '{outline:3px solid red}'), $chainNodes)['markup'];
    rwf_assert($kept === $outerKept($markup), "the outer wrapper should " . ($kept ? 'stay' : 'fold') . " under '{$selector}': {$markup}");
}

// 20. A rule that refused one fold is read first for the next. Peers kept by
//     the same rule (`.col > .item`, which would come to match once the child
//     is the `.col`) do not each read every other rule that reaches inside.
$refusedReads = static function (int $peers, bool $withEvidence): int {
    $body = '';
    $nodes = array();
    for ($i = 0; $i < $peers; $i++) {
        $body .= '<div class="col" data-blocks-engine-node-id="w' . $i . '"><div class="inner" data-blocks-engine-node-id="c' . $i . '">' . str_repeat('<p class="item">Item</p>', 6) . '</div></div>';
        $nodes['w' . $i] = $nodes['c' . $i] = array('box' => array(8, 120 + 200 * $i, 1424, 200));
    }
    $css = '.col{margin:0}' . str_repeat('.col .inner .item{color:red}', 50) . '.col > .item{outline:3px solid red}';
    $html = '<html><body><main class="page"><p>Intro</p>' . $body . '</main></body></html>';
    $options = array('source' => 'refused-reads', 'static_css' => $css);
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, $nodes)['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    $refusals = substr_count(json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), '"detail":"gained:.col > .item"');
    rwf_assert(! $withEvidence || $refusals >= $peers, "each of {$peers} wrappers should be refused by the same rule, got {$refusals}");
    return (int) $result['metrics']['selector_match_cache_hits'] + (int) $result['metrics']['selector_match_cache_misses'];
};
$oneRefused = $refusedReads(1, true) - $refusedReads(1, false);
$tenRefused = $refusedReads(10, true) - $refusedReads(10, false);
rwf_assert($tenRefused <= 5 * max(1, $oneRefused), "ten wrappers refused by one rule should not cost ten full proofs ({$oneRefused} reads for one, {$tenRefused} for ten)");

// 21. What the wrapper declares is judged on the wrapper and its child alone:
//     a wrapper it keeps costs no reads of the rules for what is inside.
$contestedReads = static function (int $items, bool $withEvidence): int {
    $html = '<html><body><main><p>Intro</p><div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">' . str_repeat('<p class="item">Item</p>', $items) . '</div></div></main></body></html>';
    $options = array('source' => 'contested-reads', 'static_css' => '.col{overflow:hidden}.inner{overflow:visible}' . str_repeat('.col .inner .item{color:red}', 50));
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, array('w' => array('box' => array(8, 120, 1424, 200)), 'c' => array('box' => array(8, 120, 1424, 200))))['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    rwf_assert(! $withEvidence || str_contains(json_encode($result, JSON_THROW_ON_ERROR), '"' . RestatedWrapperFold::WRAPPER_DECLARATION_CONTESTED . '"'), 'the wrapper declaration should be contested');
    return (int) $result['metrics']['selector_match_cache_hits'] + (int) $result['metrics']['selector_match_cache_misses'];
};
$fewInside = $contestedReads(2, true) - $contestedReads(2, false);
$manyInside = $contestedReads(20, true) - $contestedReads(20, false);
rwf_assert($manyInside <= $fewInside + 50, "a contested wrapper should not read the rules for what is inside it ({$fewInside} reads with 2 items, {$manyInside} with 20)");

// 22. A parent-only rule for the child cannot change the matches of deeper
//     descendants. Keep checking the immediate children and preserve the fold.
$parentOnlyReads = static function (int $items, bool $withEvidence, bool $withRule) use ($folded): int {
    $html = '<html><body><main><p>Intro</p><div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c"><p>Direct</p><section>'
        . str_repeat('<p>Nested</p>', $items) . '</section></div></div></main></body></html>';
    $options = array('source' => 'parent-only-proof', 'static_css' => '.col{margin:0}.col .inner{padding:1px}' . ($withRule ? '.inner > p{color:navy}' : ''));
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, array('w' => array('box' => array(8, 120, 1424, 200)), 'c' => array('box' => array(8, 120, 1424, 200))))['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    rwf_assert(! $withEvidence || $folded((string) $result['serialized_blocks']), 'the parent-only rule should not prevent the fold');
    return (int) $result['metrics']['selector_match_cache_hits'] + (int) $result['metrics']['selector_match_cache_misses'];
};
$parentOnlyCost = static fn (int $items): int => $parentOnlyReads($items, true, true) - $parentOnlyReads($items, true, false)
    - ($parentOnlyReads($items, false, true) - $parentOnlyReads($items, false, false));
$shortParentProof = $parentOnlyCost(2);
$longParentProof = $parentOnlyCost(40);
rwf_assert($longParentProof <= $shortParentProof + 4, "a parent-only rule should not be checked against deeper descendants ({$shortParentProof} reads with 2, {$longParentProof} with 40)");

// 23. A chain of child combinators has a finite reach as well. Keep its
//     depth-two match and don't recheck it for every deeper paragraph.
$boundedChainReads = static function (int $items, bool $withEvidence, bool $withRule) use ($folded): int {
    $html = '<html><body><main><p>Intro</p><div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c"><section><p>Within reach</p><article>'
        . str_repeat('<p>Beyond reach</p>', $items) . '</article></section></div></div></main></body></html>';
    $options = array('source' => 'bounded-child-chain', 'static_css' => '.col{margin:0}.col .inner{padding:1px}' . ($withRule ? '.inner > section > p{color:navy}' : ''));
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, array('w' => array('box' => array(8, 120, 1424, 200)), 'c' => array('box' => array(8, 120, 1424, 200))))['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    rwf_assert(! $withEvidence || $folded((string) $result['serialized_blocks']), 'the bounded child chain should not prevent the fold');
    return (int) $result['metrics']['selector_match_cache_hits'] + (int) $result['metrics']['selector_match_cache_misses'];
};
$boundedChainCost = static fn (int $items): int => $boundedChainReads($items, true, true) - $boundedChainReads($items, true, false)
    - ($boundedChainReads($items, false, true) - $boundedChainReads($items, false, false));
$shortChainProof = $boundedChainCost(2);
$longChainProof = $boundedChainCost(40);
rwf_assert($longChainProof <= $shortChainProof + 4, "a bounded child chain should not be checked beyond its reach ({$shortChainProof} reads with 2, {$longChainProof} with 40)");

// 24. The same holds for a rule naming the wrapper's own class, which moves
//     to the child: child combinators still take it to one depth only.
$movedClassReads = static function (int $items, bool $withEvidence, bool $withRule) use ($folded): int {
    $html = '<html><body><main><p>Intro</p><div class="col" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c"><p>Within reach</p><section><article>'
        . str_repeat('<p>Beyond reach</p>', $items) . '</article></section></div></div></main></body></html>';
    $options = array('source' => 'moved-class-chain', 'static_css' => '.col{margin:0}.col .inner{padding:1px}' . ($withRule ? '.col > .inner > p{color:navy}' : ''));
    if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, array('w' => array('box' => array(8, 120, 1424, 200)), 'c' => array('box' => array(8, 120, 1424, 200))))['content'], true, 512, JSON_THROW_ON_ERROR);
    $result = (new HtmlTransformer())->transform($html, $options)->toArray();
    rwf_assert(! $withEvidence || $folded((string) $result['serialized_blocks']), 'the moved class should not prevent the fold');
    return (int) $result['metrics']['selector_match_cache_hits'] + (int) $result['metrics']['selector_match_cache_misses'];
};
$movedClassCost = static fn (int $items): int => $movedClassReads($items, true, true) - $movedClassReads($items, true, false)
    - ($movedClassReads($items, false, true) - $movedClassReads($items, false, false));
$shortMovedProof = $movedClassCost(2);
$longMovedProof = $movedClassCost(40);
rwf_assert($longMovedProof <= $shortMovedProof + 4, "a rule naming the moved class should not be checked beyond its reach ({$shortMovedProof} reads with 2, {$longMovedProof} with 40)");

// 25. A listing card: a flat wrapper around a floated card, and a float or a
//     stacking order that lands on a child with the wrapper's own box. Each
//     stays when the child would be placed or ordered differently.
$card = array(8, 120, 385, 350);
$flat = array('w' => array('box' => array(8, 120, 1424, 0)), 'c' => array('box' => $card, 'styles' => array('float' => 'left', 'margin-right' => '15px', 'margin-bottom' => '15px')), 'p1' => array(), 'p2' => array());
$flatCss = '.col{border:0;padding-bottom:0}.inner{float:left;width:385px;margin:0 15px 15px 0;border-radius:0}';
$float = array('w' => array('box' => $card, 'styles' => array('float' => 'left')), 'c' => array('box' => $card), 'p1' => array(), 'p2' => array());
$order = array('w' => array('box' => $box, 'styles' => array('position' => 'relative', 'z-index' => '3')), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$with = static fn (array $nodes, string $id, array $edit): array => array_replace($nodes, array($id => array_replace_recursive($nodes[$id], $edit)));
foreach (array(
    'a flat wrapper around a float' => array($flatCss, $flat, true),
    'a wrapper with a height around a float' => array($flatCss, $with($flat, 'w', array('box' => array(8, 120, 1424, 40))), false),
    'a wrapper that clears around a float' => array($flatCss . '.col{clear:both}', $with($flat, 'w', array('styles' => array('clear' => 'both'))), false),
    'a float around a block with its box' => array('.col{float:left}', $float, true),
    'a float around a child with a margin' => array('.col{float:left}.inner{margin-left:10px}', $with($float, 'c', array('styles' => array('margin-left' => '10px'))), false),
    'a shrunk float around a child sized by it' => array('.col{float:left}.inner{width:100%}', $float, false),
    'a float around a float to the other side' => array('.col{float:left}.inner{float:right}', $with($float, 'c', array('styles' => array('float' => 'right'))), false),
    'a float around a child that clears' => array('.col{float:left}.inner{clear:both}', $float, false),
    'a float around a child floated to the other side at another width' => array('.col{float:left}@media(max-width:300px){.inner{float:right}}', $float, false),
    'a shrunk float around a child limited by it at another width' => array('.col{float:left}@media(max-width:300px){.inner{max-width:50%}}', $float, false),
    'a stacking order on the child\'s box' => array('.col{position:relative;z-index:3}', $order, true),
    'a stacking order around another one' => array('.col{position:relative;z-index:3}.inner{position:relative;z-index:1}', $with($order, 'c', array('styles' => array('position' => 'relative', 'z-index' => '1'))), false),
    'a stacking order around a lower one' => array('.col{position:relative;z-index:3}.inner{background:#eee}.inner p{position:relative;z-index:-1}', $order, false),
    'a stacking order around a lower generated box' => array('.col{position:relative;z-index:3}.inner{background:#eee}.inner::before{content:"";position:absolute;z-index:-1}', $order, false),
    'a border the child also declares' => array('.col{border:0}.inner{border:2px solid red}', $neutral, false),
) as $case => [$caseCss, $caseNodes, $folds]) {
    $markup = $compile($floatPage, $caseCss . '.col .inner{color:navy}', $caseNodes + array('m' => array('box' => array(8, 0, 1424, 900))))['markup'];
    rwf_assert($folds ? $folded($markup) : $wrapperKept($markup), "{$case} should " . ($folds ? 'fold' : 'stay') . ": {$markup}");
}

// 26. What the boxes hold is asked about the rules the fold can reach. Rules
//     that name neither box are not looked up there, and the second run, for
//     a dynamic state, matches only the rules naming one.
$foldReads = static function (int $items, string $wrapperAttrs, string $css, string $metric) use ($folded): int {
    $html = '<html><body><main><p>Intro</p><div class="col"' . $wrapperAttrs . ' data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
        . str_repeat('<p>Text</p>', $items) . '</div></div></main></body></html>';
    $reads = array();
    foreach (array(false, true) as $withEvidence) {
        $options = array('source' => 'fold-reads', 'static_css' => $css);
        if ($withEvidence) $options['box_tree'] = json_decode(box_tree_fixture_sidecar('index.html', $html, array('w' => array('box' => array(8, 120, 1424, 200)), 'c' => array('box' => array(8, 120, 1424, 200))))['content'], true, 512, JSON_THROW_ON_ERROR);
        $result = (new HtmlTransformer())->transform($html, $options)->toArray();
        rwf_assert(! $withEvidence || $folded((string) $result['serialized_blocks']), 'a rule the fold cannot reach should not prevent it');
        $reads[] = (int) $result['metrics'][$metric . '_hits'] + (int) $result['metrics'][$metric . '_misses'];
    }
    return $reads[1] - $reads[0];
};
foreach (array(
    'rules out of reach' => array('', '.col{margin:0}.col .inner{padding:1px}.far p{color:navy}.inner:hover{color:navy}', 'style_rule_candidate_cache', 0),
    'rules without a state, asked again for one' => array(' data-tone="1"', '.col{margin:0}.col .inner{padding:1px}[data-tone="1"] p{color:navy}.inner:hover{color:navy}', 'selector_match_cache', 1),
) as $case => [$attrs, $css, $metric, $perElement]) {
    $short = $foldReads(4, $attrs, $css, $metric);
    $long = $foldReads(44, $attrs, $css, $metric);
    rwf_assert($long - $short <= 40 * $perElement, "{$case} should not be read for what the boxes hold ({$short} reads with 4, {$long} with 44)");
}

echo "restated-wrapper-fold: ok\n";
