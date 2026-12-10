<?php
declare(strict_types=1);

/**
 * A bound cart leads the shared header on every route, and the home route
 * renders its own header variant. The cart still joins each header part, so
 * the site wrapper frame moves to the templates.
 *
 * Every route places a floating cart, the header, `main` and the footer in one
 * site wrapper, and the cart link carries a runtime binding. Routes under the
 * Media folder mark the folder item current in the mobile menu, so their
 * header edges do not group with the other routes' edges, and the header part
 * comes from the landmark clusters instead. The home header adds a class of
 * its own and becomes a route variant part. The pages keep no template part
 * reference in post content: the page templates frame them with the shared
 * header and footer, the front page with its own header variant, and the
 * fallback templates with the shared header rather than the home variant.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$routes = array(
    'website/index.html' => array('/', 'Home'),
    'website/about/index.html' => array('/about', 'About'),
    'website/services/index.html' => array('/services', 'Services'),
    'website/team/index.html' => array('/team', 'Team'),
    'website/press/index.html' => array('/press', 'Press'),
    'website/media/one/index.html' => array('/media/one', 'One'),
    'website/media/two/index.html' => array('/media/two', 'Two'),
);
$files = array(array('path' => 'website/style.css', 'content' => '.header-menu-nav-item--active a{color:red}.header-menu-nav-folder{display:none}.header-menu-nav-folder--active{display:block}.visually-hidden{position:absolute;clip:rect(0 0 0 0)}.header-nav-item--active>a{font-weight:700}'));
foreach ($routes as $path => [$url, $title]) {
    $inFolder = str_starts_with($url, '/media/');
    $current = static fn(string $href): string => $href === $url ? ' aria-current="page"' : '';
    $item = static fn(string $href, string $label): string => '<div class="header-nav-item' . ($href === $url ? ' header-nav-item--active' : '') . '"><a href="' . $href . '"' . $current($href) . '>' . $label . '</a></div>';
    $menuItem = static fn(string $href, string $label): string => '<div class="container header-menu-nav-item header-menu-nav-item--collection"><a href="' . $href . '"' . $current($href) . '><div class="header-menu-nav-item-content">' . $label . '</div></a></div>';
    $folderItem = static fn(string $href, string $label): string => '<div class="container header-menu-nav-item' . ($href === $url ? ' header-menu-nav-item--active' : '') . '"><a href="' . $href . '"' . $current($href) . ' tabindex="-1"><div class="header-menu-nav-item-content">' . $label . '</div></a></div>';
    $mobile = '<div class="header-menu"><div class="header-menu-nav"><nav class="header-menu-nav-list">'
        . '<div data-folder="root" class="header-menu-nav-folder header-menu-nav-folder--active"><div class="header-menu-nav-folder-content"><div class="header-menu-nav-wrapper">'
        . $menuItem('/services', 'Services') . $menuItem('/team', 'Team') . $menuItem('/press', 'Press')
        . '<div class="container header-menu-nav-item' . ($inFolder ? ' header-menu-nav-item--active' : '') . '"><a data-folder-id="/media" href="/media/one"' . ($inFolder ? ' aria-current="true"' : '') . '><div class="header-menu-nav-item-content header-menu-nav-item-content-folder"><span class="visually-hidden">Folder:</span><span class="header-nav-folder-title-text">Media</span></div></a></div>'
        . '</div></div></div>'
        . '<div data-folder="/media" class="header-menu-nav-folder"><div class="header-menu-nav-folder-content">' . $folderItem('/media/one', 'One') . $folderItem('/media/two', 'Two') . '</div></div>'
        . '</nav></div></div>';
    $cart = '<div id="floatingCart" class="floating-cart hidden"><a href="/cart" class="icon--cart sqs-custom-cart"><span class="Cart-inner"><svg class="icon icon--cart" viewBox="0 0 24 24" width="24" height="24"><path d="M4 4h16l-2 10H6z"></path></svg><span class="sqs-cart-quantity">0</span></span></a></div>';
    $header = '<header id="header" class="header' . ('/' === $url ? ' header--home' : '') . '"><div class="header-inner"><div class="header-title"><a href="/">Salon</a></div><nav class="header-nav">'
        . $item('/', 'Home') . $item('/services', 'Services') . $item('/team', 'Team') . $item('/press', 'Press')
        . '</nav></div>' . $mobile . '</header>';
    $files[] = array('path' => $path, 'content' => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<div id="siteWrapper" class="site-wrapper">' . $cart . $header
        . '<main id="page"><article><section><h1>' . $title . '</h1><p>Body text for ' . $title . '.</p></section></article></main>'
        . '<footer id="footer-sections" class="sections"><p>30 Main Street | Open Tuesday to Saturday</p></footer></div></body></html>');
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$parts = array_column($plan['template_parts'], null, 'slug');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$refs = static fn(string $markup): array => preg_match_all('/wp:template-part\s+\{[^}]*"slug":"([^"]+)"/', $markup, $matches) ? $matches[1] : array();
$headers = array_keys(array_filter($parts, static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(isset($parts['header'], $parts['footer']), 'The routes share one header and one footer part: ' . implode(',', array_keys($parts)));
$homeHeaders = array_values(array_filter($headers, static fn(string $slug): bool => array('website/index.html') === ($parts[$slug]['placement']['source_paths'] ?? null)));
$assert(1 === count($homeHeaders), 'The home route renders its own header variant: ' . implode(',', $headers));
foreach (array('header', $homeHeaders[0]) as $slug) {
    $assert(str_contains($parts[$slug]['canonical_block_markup'], 'floatingCart'), "The bound cart leading the header travels with {$slug}.");
}
foreach ($plan['pages'] as $page) {
    $markup = (string) $page['canonical_block_markup'];
    $assert(array() === $refs($markup), 'Page content carries no template-part reference: ' . $page['source_path'] . ' ' . implode(',', $refs($markup)));
    if (!in_array($page['source_path'], $parts['header']['placement']['source_paths'], true)) continue;
    $assert(!str_contains($markup, 'floatingCart') && !str_contains($markup, 'siteWrapper'), 'Page content keeps no site chrome: ' . $page['source_path']);
}
foreach (array('page', 'index', '404') as $slug) {
    $assert(isset($templates[$slug]), "The plan renders the {$slug} template.");
    $assert(array('header', 'footer') === array_values(array_intersect($refs($templates[$slug]), array('header', 'footer', $homeHeaders[0]))), "The {$slug} template frames content with the shared header and footer: " . implode(',', $refs($templates[$slug])));
}
$assert(isset($templates['front-page']) && in_array($homeHeaders[0], $refs($templates['front-page']), true) && in_array('footer', $refs($templates['front-page']), true), 'The front page template frames the home route with its header variant and the shared footer: ' . implode(',', $refs($templates['front-page'] ?? '')));

echo "Leading bound chrome header variant: passed\n";
