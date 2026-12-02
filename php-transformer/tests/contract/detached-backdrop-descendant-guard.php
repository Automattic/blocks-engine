<?php
declare(strict_types=1);

/**
 * A page background layer that sat in a positioned site wrapper must still
 * paint behind a detached footer, even when the stylesheets carry a rule for
 * a focused descendant of that wrapper.
 *
 * The wrapper hands its containing-block role to the template root only when
 * no rule gives the wrapper a box of its own (a z-index, say). A focus-ring
 * rule such as `#site.focus-ring-active :not(.ignore):focus{z-index:1}` gives
 * that z-index to the focused descendant, not to `#site`. Once the engine
 * scopes it, the subject compound carries a guard that names the wrapper
 * inside `:where(:not(...))`. The selector matcher cannot read the guard, and
 * the hook check used to search the whole subject compound, so the guard
 * counted as "this rule styles #site". The transfer was dropped, the
 * background stayed sized to the post-content wrapper, and the footer
 * template part rendered on the bare white canvas.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

$rules = new ReflectionMethod(SharedChromeStylesheets::class, 'detachedChromeBackdropRules');
$subject = new ReflectionMethod(SharedChromeStylesheets::class, 'subjectNamesAny');

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
};

$footer = '<!-- wp:group {"anchor":"site-footer","tagName":"footer"} --><footer id="site-footer" class="wp-block-group"><!-- wp:paragraph --><p>Example footer</p><!-- /wp:paragraph --></footer><!-- /wp:group -->';
$parts = array(array(
    'area' => 'footer',
    'placement' => array('kind' => 'shared_shell'),
    'canonical_block_markup' => $footer,
    'ancestor_context' => array('ids' => array('site'), 'classes' => array(), 'backdrop_ids' => array('site')),
));
$pages = array(array('canonical_block_markup' => '<div data-device="desktop"><div id="site" class="wp-block-group"><div class="page-bg"></div><main><h1>Example Page</h1></main></div></div>'));
$asset = static fn(string $css): array => array('kind' => 'css', 'content' => $css);
$positioning = $asset(':where([data-device="desktop"]) :where(#site){position:relative}');
$transfer = '.wp-site-blocks #site{position:static}';

// 1. Baseline: a positioned full-width wrapper hands its role to the template root.
$css = $rules->invoke(null, $parts, array($positioning), $pages);
$assert(str_contains($css, $transfer), '1: the positioned wrapper hands its containing-block role to the template root: ' . $css);

// 2. A focus-ring rule for a descendant, with the engine's scope guard naming
// the wrapper inside :where(:not(...)), does not give the wrapper its own box.
$focus = $asset(':where([data-device="desktop"]) :is(#site,:where(.site-mobile-anchor):not(#x)).focus-ring-active :not(.has-custom-focus):not(.ignore-focus):where(:not(:where([data-device="desktop"]) :is(#site,#site-mobile).focus-ring-active :not(.has-custom-focus):not(.ignore-focus):focus)):focus{box-shadow:0 0 0 2px #116dff;z-index:1}');
$css = $rules->invoke(null, $parts, array($positioning, $focus), $pages);
$assert(str_contains($css, $transfer), '2: a guarded rule for a focused descendant must not keep the wrapper from handing over: ' . $css);

// 3. A real z-index on the wrapper (even one the matcher cannot model) still blocks it.
foreach (array(
    '#site{z-index:2}',
    ':where([data-device="desktop"]) :is(#site):focus-within:where(:not(.x)){z-index:2}',
    ':where([data-device="desktop"]) :where(#site, .other):hover{max-width:960px}',
) as $own) {
    $css = $rules->invoke(null, $parts, array($positioning, $asset($own)), $pages);
    $assert(!str_contains($css, $transfer), '3: a rule that boxes the wrapper itself keeps its role (' . $own . '): ' . $css);
}

// 4. The subject check reads only what the subject must be.
$hooks = array('site');
foreach (array(
    '#site' => true,
    '.a#site:hover' => true,
    ':is(#site, .b)' => true,
    ':where(.x :is(.y, #site))' => true,
    ':not(#site)' => false,
    '.a:not(#site .b)' => false,
    '.a:has(#site)' => false,
    '.a:where(:not(:where(.x) :is(#site) .a))' => false,
    ':is(#site .a)' => false,
    '.a[title="#site"]' => false,
    '#site-footer' => false,
) as $compound => $expected) {
    $assert($expected === $subject->invoke(null, $compound, $hooks), '4: subject of `' . $compound . '` ' . ($expected ? 'names' : 'does not name') . ' #site');
}

if ($failures > 0) {
    fwrite(STDERR, "{$failures} failure(s)\n");
    exit(1);
}
echo "detached backdrop descendant guard contract passed\n";
