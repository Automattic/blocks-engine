<?php
declare(strict_types=1);

/**
 * A store menu marks the served page `activePage` on its shop routes and marks
 * nothing on the front page, where its Home link names the served URL. Home is
 * not current there: the menu never marks it, so on the front page it rests as
 * on every other route instead of adopting its wider peers' classes, and every
 * route shares one header. Each capture holds a desktop and a mobile document;
 * a shop page's own sidebar navigation does not shift the mobile header's.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static function (string $served): string {
    $link = static fn (string $class, string $href, string $label): string => '<a class="' . $class . (str_starts_with($served, '/shop/') && in_array($href, array( '/shop-1/index.html', $served ), true) ? ' activePage' : '') . '" href="' . $href . '">' . $label . '</a>';
    $section = static fn (string $href, string $label, array $items): string => '<li class="navPages-item menu-4-columns">' . $link('show navPages-action has-subMenu', $href, $label) . '<div class="navPage-subMenu"><ul class="navPage-subMenu-list">'
        . implode('', array_map(static fn (string $child, string $name): string => '<li class="navPage-subMenu-item">' . $link('navPage-subMenu-action navPages-action', $child, $name) . '</li>', array_keys($items), $items)) . '</ul></div></li>';
    $list = static fn (string $kind): string => '<ul class="navPages-list ' . $kind . '">'
        . '<li class="navPages-item">' . $link('navPages-action', '/index.html', 'Home') . '</li>'
        . $section('/shop-1/index.html', 'Shop', array( '/shop/laptops/index.html' => 'Laptops', '/shop/storage/index.html' => 'Storage' ))
        . '<li class="navPages-item menu-4-columns">' . $link('navPages-action', '/support/index.html', 'Support') . '</li>'
        . '<li class="navPages-item menu-4-columns">' . $link('navPages-action', '/contact-us/index.html', 'Contact') . '</li></ul>';
    $chrome = '<header class="header" role="banner"><a class="logo" href="/index.html">Logo</a><div class="navPages-container" id="menu"><nav class="navPages"><div class="navPages-quickSearch"><form action="/search.php"><label for="q">Search</label><input id="q" name="search_query"><input type="submit" value="Go"></form></div>'
        . $list('desktop-menu') . $list('mobile-menu') . '</nav></div></header>'
        . '<main><h1>' . $served . '</h1>' . (str_starts_with($served, '/shop/') ? '<nav class="sidebar"><a href="/shop/laptops/index.html">Laptops</a><a href="/shop/storage/index.html">Storage</a></nav>' : '') . '<p>Body</p></main><footer><p>© Store</p></footer>';
    return '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $chrome . '</div>'
        . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $chrome . '</div></body></html>';
};
$files = array( 'website/site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}.navPages-list{display:flex}@media (min-width:801px){.mobile-menu{display:none}}.navPage-subMenu{display:none}.navPages-item:hover .navPage-subMenu{display:block}.navPages-action{color:#123}.navPages-action.activePage{color:#c00}' );
foreach (array( 'index.html', 'policies/index.html', 'shop/laptops/index.html', 'shop/storage/index.html' ) as $path) $files['website/' . $path] = $page('/' . $path);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'website/index.html', 'files' => $files ))->toArray());

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
if (1 !== count($headers)) throw new RuntimeException('Every route shares one header part: ' . json_encode(array_column($headers, 'slug')));
if (array() !== ($headers[0]['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('No route keeps its own header.');

echo "unmarked-home-shared-header: passed\n";
