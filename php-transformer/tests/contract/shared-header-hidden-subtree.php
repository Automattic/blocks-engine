<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// Five pages with one header. Three of them also print a cart in it that no
// page ever shows.
$cart = '<div class="cart hidden"><a href="/cart/">Cart <span>0</span></a></div>';
$page = static fn (string $title, string $subtree, string $css = '', string $script = ''): string => '<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title>
<style>
body{margin:0;font-family:sans-serif}
.site-header{display:flex;justify-content:space-between;align-items:center;padding:20px;border-bottom:1px solid #ccc}
.site-header nav a{margin-right:16px}
.hidden{display:none}
' . $css . '
.site-footer{padding:20px;border-top:1px solid #ccc}
</style></head><body>
<header class="site-header"><nav><a href="/">Home</a><a href="/about/">About</a><a href="/one/">One</a></nav><a class="title" href="/">Site</a>' . $subtree . '</header>
<main><h1>' . $title . '</h1><p>Content for ' . $title . '.</p></main>
<footer class="site-footer"><p>Footer text</p></footer>' . $script . '
</body></html>';
$compile = static function (array $files) use ($assert): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? null;
    $assert(is_array($plan), 'The fixture compiles to a site plan: ' . json_encode(array_column($result['diagnostics'] ?? array(), 'code')));
    return $plan;
};
$site = static fn (string $css = '', string $script = '', string $subtree = ''): array => array(
    'index.html' => $page('Home', '', $css, $script),
    'about/index.html' => $page('About', '', $css, $script),
    'one/index.html' => $page('One', $subtree ?: $cart, $css, $script),
    'two/index.html' => $page('Two', $subtree ?: $cart, $css, $script),
    'three/index.html' => $page('Three', $subtree ?: $cart, $css, $script),
);
$headers = static fn (array $plan): array => array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));

$plan = $compile($site());
$parts = $headers($plan);
$assert(1 === count($parts), 'Headers apart only by a subtree nothing shows are one part, got ' . implode(', ', array_column($parts, 'slug')));
$assert(str_contains($parts[0]['canonical_block_markup'], 'class="wp-block-group cart hidden') && str_contains($parts[0]['canonical_block_markup'], '>Cart <span>0</span></a>'), 'The shared part keeps the hidden subtree');
$templates = ThemeTemplates::rendered($plan);
foreach ($plan['pages'] as $document) {
    $template = !empty($document['entrypoint']) ? 'front-page' : (isset($templates['page-' . $document['slug']]) ? 'page-' . $document['slug'] : 'page');
    $assert(1 === substr_count($document['canonical_block_markup'] . $templates[$template], '"slug":"' . $parts[0]['slug'] . '","area":"header"'), $document['source_path'] . ' binds the shared header once');
    $assert(! str_contains($document['canonical_block_markup'], 'cart hidden') && str_contains($document['canonical_block_markup'], 'Content for'), $document['source_path'] . ' keeps only its own content');
}
$sources = array();
foreach ($plan['runtime_declarations'] as $declaration) if ('cart_links' === ($declaration['type'] ?? null)) foreach ($declaration['payload']['entities'] as $entity) $sources[] = $entity['source_path'];
$assert(array($parts[0]['source_path']) === $sources, 'The cart link is bound once, in the shared part: ' . json_encode($sources));

// An inline `display:none` compiles to a rule of the routes that had it, which must reach the others.
$plan = $compile($site('', '', '<div class="cart" style="display:none"><a href="/cart/">Cart</a></div>'));
$assert(1 === count($headers($plan)), 'A subtree hidden by its own style joins the shared header');
preg_match('/be-inline-geometry-[a-f0-9-]+/', $headers($plan)[0]['canonical_block_markup'], $class);
$reach = array();
foreach ($plan['assets'] as $asset) if ('css' === $asset['kind'] && isset($class[0]) && str_contains($asset['content'], $class[0])) foreach ($asset['scopes'] as $scope) $reach[$scope['source_path'] ?? $scope['kind']] = true;
$assert(isset($reach['global']) || 5 === count($reach), 'The rule that hides it reaches every route: ' . json_encode(array_keys($reach)));

// Anything that can show the subtree keeps the headers apart.
$separate = array(
    'a media query' => $site('@media (min-width:900px){.cart{display:block}}'),
    'an interaction state' => $site('.site-header:focus-within .cart{display:block}'),
    'a state class' => $site('.cart.open{display:block}'),
    'a script' => $site('', '<script>document.querySelector(".cart").classList.remove("hidden")</script>'),
    'the stylesheet of one route' => array('two/index.html' => $page('Two', $cart, '.cart{display:block}')) + $site(),
    'the stylesheet of a route without it' => array('about/index.html' => $page('About', '', '.cart{display:block}')) + $site(),
);
foreach ($separate as $shown => $files) {
    ksort($files);
    $parts = $headers($compile($files));
    $holding = array_filter($parts, static fn (array $part): bool => str_contains($part['canonical_block_markup'], '>Cart <span>0</span></a>'));
    $assert(2 === count($parts) && 1 === count($holding), "A subtree {$shown} can show keeps its own header, got " . count($parts));
}

echo "Shared header hidden subtree contract passed\n";
