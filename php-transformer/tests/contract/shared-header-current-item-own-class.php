<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One header on every route, after a fixed cart link that every route
// repeats; two routes give their header a route-specific id, so the routes
// share the header through their aligned edge, not one identical landmark.
// The menu's Home item carries an authored class its peers lack
// (`menu-item--homepage`), so the engine names a different item marker for it
// than for its peers. Each page marks its own item current; the post marks
// none. Where Home is current it rests with its own class, as on every route
// where it is not: the routes share one header part and its menu keeps the
// class, every template frames its page with it, and no page keeps a header
// or template part of its own.
$files = array('website/style.css' => 'header{line-height:1}.floating-cart{position:fixed;right:0}.menu{display:flex;gap:1rem}.menu-item a{color:#222}.menu-item--homepage a{font-weight:700}.menu-item--active a{text-decoration:underline}.button{background:#222;color:#fff;padding:.5rem 1rem}');
$routes = array(
    'website/index.html' => array('/', 'site-header-home'),
    'website/about/index.html' => array('/about/', 'site-header-about'),
    'website/contact/index.html' => array('/contact/', 'header'),
    'website/news/post-a/index.html' => array('/news/post-a/', 'header'),
);
foreach ($routes as $source => [$path, $id]) {
    $item = static fn(string $href, string $label, string $class = ''): string => '<div class="container menu-item menu-item--collection' . ($href === $path ? ' menu-item--active' : '') . $class . '"><a href="' . $href . '"' . ($href === $path ? ' aria-current="page"' : '') . '><div class="menu-item-content">' . $label . '</div></a></div>';
    $files[$source] = '<!doctype html><html><head><title>' . $source . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<div class="site-wrapper"><div class="floating-cart"><a href="/cart/" class="cart-link"><span class="cart-count">0</span></a></div>'
        . '<header id="' . $id . '"><a class="site-title" href="/">Site</a><nav class="menu"><div class="menu-wrapper">'
        . $item('/', 'Home', ' menu-item--homepage') . $item('/about/', 'About') . $item('/contact/', 'Contact') . $item('/news/', 'News')
        . '</div><div class="menu-cta"><a class="button" href="https://example.com/videos">Videos</a></div></nav></header>'
        . '<main><h1>Page ' . $source . '</h1><p>Body of ' . $source . '</p></main>'
        . '<footer><p>Footer</p></footer></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Every route shares one header part, got: ' . implode(', ', array_column($headers, 'slug')));
$header = $headers[0];
$menus = array_values(array_filter($plan['menus'], static fn(array $menu): bool => $header['slug'] === ($menu['target_slug'] ?? null)));
$assert(1 === count($menus), 'The shared header owns one menu.');
$assert(1 === preg_match('/<!-- wp:navigation-link \{"className":"[^"]*menu-item\\\\u002d\\\\u002dhomepage[^"]*"[^>]*"label":"Home"/', $menus[0]['block_markup']), 'The shared menu keeps the Home item\'s own class.');
$assert(!str_contains($menus[0]['block_markup'], 'blocks-engine-current-navigation-item'), 'The shared menu does not freeze one route\'s current item.');
foreach (ThemeTemplates::rendered($plan) as $template => $markup) {
    $assert(str_contains($markup, 'wp:template-part {"slug":"' . $header['slug'] . '"'), $template . ' references the shared header.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'wp:template-part'), $page['source_path'] . ' keeps no template part in post content.');
    $assert(!str_contains($page['canonical_block_markup'], '<header'), $page['source_path'] . ' keeps no header in post content.');
}

echo "shared-header-current-item-own-class contract passed\n";
