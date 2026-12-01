<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\BindingAnchors;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ClassPublisher;

/**
 * A runtime binding's `search_block_markup` is a copy of the block its page
 * ships, not a contract of its own. Publishing renames the engine classes in
 * that block like any other and re-anchors the binding on the published
 * block, instead of pinning every engine class the copy spells (a form's
 * paragraphs and layout groups kept `blocks-engine-*` names site-wide).
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$html = <<<HTML
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Contact</title>
<style>.panel{padding:24px;background:#111;color:#eee}.row{display:flex;gap:12px}.field{padding:8px;border:1px solid #aaa}.btn{background:#c00;color:#fff;padding:8px 16px}</style></head>
<body><main><form class="panel">
<span class="eyebrow">Write to us</span>
<div class="row"><input class="field" name="name" type="text" aria-label="Name"><input class="field" name="email" type="email" aria-label="Email"></div>
<textarea class="field" name="message" aria-label="Message" rows="3"></textarea>
<button class="btn" type="submit">Send</button>
</form></main></body></html>
HTML;

$compile = static fn (array $extra): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)) + $extra)->toWordPressSitePlanView()['wordpress_site_plan'];
$searches = static function (array $plan): array {
    $found = array();
    array_walk_recursive($plan['runtime_declarations'], static function (mixed $value, mixed $key) use (&$found): void {
        if ('search_block_markup' === $key && is_string($value)) $found[] = $value;
    });
    return $found;
};

$internal = $compile(array());
$internalSearches = $searches($internal);
$assert(1 === count($internalSearches), 'The form has one runtime binding.');
$assert(str_contains($internalSearches[0], 'blocks-engine-synthetic-paragraph') && str_contains($internalSearches[0], 'blocks-engine-css-owned-layout'), 'The bound form block carries engine classes before publishing.');

$published = $compile(array('class_namespace' => 'acme'));
$assert(!array_filter($published['diagnostics'], static fn (array $diagnostic): bool => ClassPublisher::DIAGNOSTIC === ($diagnostic['code'] ?? null)), 'The plan publishes without falling back.');
$map = $published[ClassPublisher::MAP_KEY];
foreach (array('blocks-engine-synthetic-paragraph', 'blocks-engine-css-owned-layout') as $engine) {
    $assert(isset($map[$engine]), 'A class only a binding anchor spells is still published: ' . $engine);
}

$publishedSearches = $searches($published);
$assert(1 === count($publishedSearches), 'The form keeps its runtime binding.');
$search = $publishedSearches[0];
$assert(1 !== preg_match('/(?<![A-Za-z0-9_-])(?:blocks-engine-|be-)[A-Za-z0-9_-]+/', $search), 'The binding anchor names no engine class: ' . $search);
$assert(str_contains($search, $map['blocks-engine-synthetic-paragraph']), 'The binding anchor carries the published names.');

// The binding still finds its block in the published page.
$page = $published['pages'][0]['canonical_block_markup'];
$assert(1 === substr_count($page, $search), 'The published page ships the bound block exactly once.');
BindingAnchors::assertAnchored($published['runtime_declarations'], $published['pages'], $published['template_parts'], $published['assets']);

// A form provider renders the fallback's readable blocks in place of the
// page's form, so they carry the names the published stylesheets select.
$readable = array_values(array_filter(array_map(static fn (mixed $fallback): array => is_array($fallback) && is_array($fallback['readable_blocks'] ?? null) ? $fallback['readable_blocks'] : array(), $published['quality']['fallbacks'])));
$assert(1 === count($readable), 'The form has one fallback with readable blocks.');
$readableJson = (string) json_encode($readable, JSON_UNESCAPED_SLASHES);
foreach (array_keys($map) as $engine) {
    $assert(1 !== preg_match('/(?<![A-Za-z0-9_-])' . preg_quote($engine, '/') . '(?![A-Za-z0-9_-])/', $readableJson), 'The readable form blocks name no renamed engine class: ' . $engine);
}
$assert(str_contains($readableJson, $map['blocks-engine-css-owned-layout']), 'The readable form blocks carry the published layout name.');

// A class only an element inside a bound block spells, never a block class
// (a cart opener's icon geometry), is markup the runtime re-renders: it keeps
// its internal name, and the binding still finds its block.
$shop = '<!doctype html><html lang="en"><head><title>Shop</title></head><body><header><nav><a href="/">Shop</a></nav><button class="cart-btn" data-cart-open aria-label="Open cart"><svg viewBox="0 0 24 24"><path d="M5 8h14"/></svg><span class="cart-count" data-cart-count hidden>0</span></button></header><main><h1>Products</h1></main></body></html>';
$shopPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $shop, 'about.html' => str_replace('<h1>Products</h1>', '<h1>About</h1>', $shop)), 'class_namespace' => 'acme'))->toWordPressSitePlanView()['wordpress_site_plan'];
$cartAnchors = array();
array_walk_recursive($shopPlan['runtime_declarations'], static function (mixed $value, mixed $key) use (&$cartAnchors): void {
    if ('search_block_markup' === $key && is_string($value) && str_contains($value, 'cart-btn')) $cartAnchors[] = $value;
});
$assert(1 === count($cartAnchors), 'The cart opener has one runtime binding.');
$assert(1 === preg_match('/<img[^>]*class="(be-inline-geometry-[0-9a-f]+)"/', $cartAnchors[0], $icon), 'The cart opener icon keeps its internal geometry class: ' . $cartAnchors[0]);
$assert(!isset($shopPlan[ClassPublisher::MAP_KEY][$icon[1]]), 'The icon geometry class is not renamed.');
BindingAnchors::assertAnchored($shopPlan['runtime_declarations'], $shopPlan['pages'], $shopPlan['template_parts'], $shopPlan['assets']);

echo "class-publisher-binding-anchors: ok\n";
