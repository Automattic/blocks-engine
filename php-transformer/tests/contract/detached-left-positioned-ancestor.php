<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

// A detached header and footer that left a positioned ancestor regain their
// paint layer. Every part reads the same positioning rules from the same
// assets, which route projections repeat: they are collected once, one parse
// per distinct selector, and only when a route element carries a hook.
$part = static fn(string $area, string $anchor): array => array(
    'area' => $area,
    'placement' => array('kind' => 'shared_shell'),
    'ancestor_context' => array('classes' => array('frame'), 'ids' => array()),
    'canonical_block_markup' => '<!-- wp:group {"anchor":"' . $anchor . '"} --><div id="' . $anchor . '" class="wp-block-group"></div><!-- /wp:group -->',
);
$parts = array($part('header', 'site-header'), $part('footer', 'site-footer'));
$pages = array(array('source_path' => 'index.html', 'canonical_block_markup' => '<div class="frame"><main>Content</main></div>'));
$asset = static fn(string $css): array => array('kind' => 'css', 'content' => $css);
$projection = $asset('.left-positioned-noise{color:red}.frame,  .frame {position:relative}');
$assets = array_fill(0, 100, $projection);

$context = static function (array $assets): string {
    foreach (array_reverse($assets) as $asset) if (str_ends_with((string) ($asset['source_path'] ?? ''), '.shared-chrome-context')) return (string) $asset['content'];
    return '';
};
$css = $context(SharedChromeStylesheets::projectDetachedPaintOrder($assets, $parts, $pages));
foreach (array('#site-header', '#site-footer') as $root) {
    if (!str_contains($css, ':where(' . $root . '){position:relative}')) throw new RuntimeException('A part that left a positioned ancestor must restore its paint layer: ' . $root);
}

// One collection serves every part, keyed by distinct selector.
$ancestor = new ReflectionMethod(SharedChromeStylesheets::class, 'leftPositionedAncestor');
$rules = null;
if (true !== $ancestor->invokeArgs(null, array($parts[0], $assets, $pages, &$rules))) throw new RuntimeException('A positioned ancestor rule must be found.');
if (array('.frame') !== array_keys($rules ?? array())) throw new RuntimeException('Repeated route projections must collect each positioning selector once.');
if (true !== $ancestor->invokeArgs(null, array($parts[1], array(), $pages, &$rules))) throw new RuntimeException('Later parts must reuse the collected positioning rules.');

// Without a hooked route element, no positioning rule is parsed.
$unhooked = $asset('.left-positioned-unhooked{position:absolute}');
$none = $context(SharedChromeStylesheets::projectDetachedPaintOrder(array($unhooked), $parts, array(array('source_path' => 'index.html', 'canonical_block_markup' => '<main>Content</main>'))));
if ('' !== $none) throw new RuntimeException('Routes without a hooked ancestor must emit no paint-order rule.');
$parse = new ReflectionMethod(CssSelectorMatcher::class, 'parse');
if (isset($parse->getStaticVariables()['cache']['.left-positioned-unhooked'])) throw new RuntimeException('Positioning rules must not be parsed when no route element carries a hook.');

echo "detached left positioned ancestor contract passed\n";
