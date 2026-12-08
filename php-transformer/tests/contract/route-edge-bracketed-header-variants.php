<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// A storefront theme's header is an announcement bar, a header section and a
// notice bar before main. The header section's <header> sits inside a custom
// element (a layout shell, not a landmark block) and its menu is a details
// mega menu, so only the route edge finds it. Every route repeats the bars
// around the section; the section itself differs by route presentation: the
// home page's logo is its heading, and pages render the account link with a
// modifier. The bracketing bars prove each route's section is its header, so
// no route keeps the header in post content and every template renders one.
$page = static function (string $brand, string $account, string $title): string {
    return '<!doctype html><html><head><title>' . $title . '</title><style>.announce{background:#123;color:#fff}.banner{display:flex;justify-content:space-between}.notice{font-size:12px}</style></head><body>'
        . '<div class="announce"><p>Free shipping on orders over $40</p><a href="/shop.html">Shop now</a><a href="/faq.html">FAQ</a></div>'
        . '<div class="section-header"><sticky-header class="header-wrapper"><header class="banner">' . $brand
        . '<ul class="list-menu"><li><details><summary>Shop</summary><ul><li><a href="/shop.html">Shop all snacks</a></li><li><a href="/cookies.html">Cookies</a></li></ul></details></li><li><a href="/about.html">Our story</a></li><li><a href="/blog.html">Recipes</a></li><li><a href="/find.html">Find us</a></li></ul>'
        . $account . '<a href="/cart.html" class="cart">Cart</a></header></sticky-header></div>'
        . '<div class="notice"><p>By using this site you accept our terms.</p><a href="/terms.html">Terms</a><a href="/privacy.html">Privacy</a></div>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' body copy.</p></main>'
        . '<footer><p>Example Foods</p><a href="/privacy.html">Privacy</a><a href="/terms.html">Terms</a></footer></body></html>';
};
$brand = '<div class="brand"><a href="/index.html">Example Foods</a></div>';
$account = '<a href="/account.html" class="account">Account</a>';
$files = array();
foreach (array('a', 'b', 'c', 'd') as $slug) $files['website/blog-' . $slug . '.html'] = $page($brand, $account, 'Blog ' . $slug);
foreach (array('a', 'b') as $slug) $files['website/page-' . $slug . '.html'] = $page($brand, '<a href="/account.html" class="account account--page">Account</a>', 'Page ' . $slug);
$files['website/index.html'] = $page('<h1 class="brand"><a href="/index.html">Example Foods</a></h1>', $account . '<button type="button" class="close">Close</button>', 'Home');

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$headers = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)), null, 'slug');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
foreach ($plan['pages'] as $row) {
    $markup = (string) $row['canonical_block_markup'];
    $assert(!str_contains($markup, 'Free shipping') && !str_contains($markup, 'Shop all snacks') && !str_contains($markup, 'accept our terms'), "{$row['source_path']} keeps no header chrome in post content: {$markup}");
}
foreach ($plan['diagnostics'] as $diagnostic) {
    if ('header' !== ($diagnostic['area'] ?? null)) continue;
    $assert(array() === ($diagnostic['exclusions'] ?? array()), 'No route is excluded from a header part: ' . json_encode($diagnostic));
}
foreach ($templates as $slug => $markup) {
    if (in_array($slug, array('search', 'archive'), true)) continue;
    preg_match_all('/wp:template-part \{"slug":"([^"]+)","area":"header"/', $markup, $referenced);
    $assert(1 === count($referenced[1]) && isset($headers[$referenced[1][0]]), "The {$slug} template renders one header part: {$markup}");
}
preg_match('/wp:template-part \{"slug":"([^"]+)","area":"header"/', $templates['front-page'], $front);
$home = (string) ($headers[$front[1]]['canonical_block_markup'] ?? '');
$assert(str_contains($home, '<h1') && str_contains($home, 'Example Foods') && str_contains($home, 'Free shipping') && str_contains($home, 'accept our terms') && str_contains($home, 'Close'), "The front page renders its own header presentation, bars included: {$home}");
$assert(array('website/index.html') === ($headers[$front[1]]['placement']['source_paths'] ?? null), 'The home header is a route variant of the front page.');
foreach (array_diff_key($headers, array($front[1] => true)) as $part) $assert(!str_contains((string) $part['canonical_block_markup'], '<h1'), "Only the home header keeps the heading logo: {$part['slug']}");
$cart = array_values(array_filter($plan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => str_contains(json_encode($declaration), 'cart')));
foreach ($cart as $declaration) $assert(!str_contains((string) json_encode($declaration), 'website/index.html#'), 'Cart bindings move with the header part.');

// The home page also has its own footer design holding a bound newsletter
// form. Its header variant leaves it inside the page population, which renames
// that part in the route; the route's bindings must follow the new markup so
// the footer variant can still take the form with it.
$form = '<form action="/contact" method="post" class="newsletter"><div class="newsletter-field"><input type="email" name="contact[email]" placeholder="Email"><button type="submit">Subscribe</button></div></form>';
$footer = static fn(string $class, string $copy, string $extra = ''): string => '<footer class="site-footer' . $class . '"><p>' . $copy . '</p>' . $form . '<a href="/privacy.html">Privacy</a><a href="/terms.html">Terms</a>' . $extra . '</footer>';
$article = static fn(string $title): string => '<script type="application/ld+json">{"@context":"https://schema.org","@type":"BlogPosting","headline":"' . $title . '","datePublished":"2024-01-02T10:00:00Z"}</script>';
$withFooter = static fn(string $html, string $markup, string $head = ''): string => str_replace(array('<footer><p>Example Foods</p><a href="/privacy.html">Privacy</a><a href="/terms.html">Terms</a></footer>', '</title>'), array($markup, '</title>' . $head), $html);
$files = array();
foreach (array('a', 'b', 'c', 'd') as $slug) $files['website/blogs/news/post-' . $slug . '/index.html'] = $withFooter($page($brand, $account, 'Blog ' . $slug), $footer('', 'Example Foods'), $article('Blog ' . $slug));
foreach (array('a', 'b') as $slug) $files['website/pages/page-' . $slug . '/index.html'] = $withFooter($page($brand, '<a href="/account.html" class="account account--page">Account</a>', 'Page ' . $slug), $footer('', 'Example Foods'));
$files['website/index.html'] = $withFooter($page('<h1 class="brand"><a href="/index.html">Example Foods</a></h1>', $account . '<button type="button" class="close">Close</button>', 'Home'), $footer(' site-footer--home', 'Example Foods for everyone', '<a href="/press.html">Press</a>'));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$parts = array_column($plan['template_parts'], null, 'slug');
$front = array_column($plan['templates'], 'canonical_block_markup', 'slug')['front-page'] ?? '';
preg_match_all('/wp:template-part \{"slug":"([^"]+)","area":"(header|footer)"/', $front, $frontParts);
$frontAreas = array_combine($frontParts[2], $frontParts[1]);
foreach (array('header', 'footer') as $area) $assert(array('website/index.html') === ($parts[$frontAreas[$area] ?? '']['placement']['source_paths'] ?? null), "The front page renders its own {$area} variant: {$front}");
$assert(str_contains((string) $parts[$frontAreas['footer']]['canonical_block_markup'], 'Example Foods for everyone'), 'The home footer variant keeps its own copy.');
$home = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['website/index.html'];
$assert(!str_contains($home, 'Example Foods for everyone') && !str_contains($home, 'Free shipping'), "The home page keeps neither shell in post content: {$home}");

echo "route-edge-bracketed-header-variants: ok\n";
