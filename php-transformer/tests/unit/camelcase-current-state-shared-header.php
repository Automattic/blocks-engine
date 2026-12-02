<?php
declare(strict_types=1);

/**
 * BigCommerce marks the served link `activePage`. A camelCase current-state
 * word is route state like `is-active`: a mega menu that stays raw groups rests
 * it, so every route shares one header and no route freezes its current link.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static function (string $served): string {
    $link = static fn (string $href, string $class, string $label): string => '<a class="' . $class . ( $href === $served ? ' activePage' : '' ) . '" href="' . $href . '">' . $label . '</a>';
    return '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body><header class="header"><a class="logo" href="/">Logo</a>'
        . '<nav class="navPages"><ul class="navPages-list"><li class="navPages-item">' . $link('/shop/', 'navPages-action has-subMenu', 'Shop')
        . '<div class="navPage-subMenu"><ul class="navPage-subMenu-list"><li class="navPage-subMenu-item">' . $link('/shop/laptops/', 'navPage-subMenu-action navPages-action', 'Laptops') . '</li>'
        . '<li class="navPage-subMenu-item">' . $link('/shop/servers/', 'navPage-subMenu-action navPages-action', 'Servers') . '</li></ul>'
        . '<div class="navPage-promo"><img src="/promo.png" alt="Deal"><p>Save 20% on refurbished servers</p></div></div></li>'
        . '<li class="navPages-item">' . $link('/policies/', 'navPages-action', 'Policies') . '</li></ul></nav></header>'
        . '<main><h1>' . $served . '</h1><p>Body</p></main><footer><p>© Shop</p></footer></body></html>';
};
$files = array( 'site.css' => '.navPages-action{color:#123}.navPages-action.activePage{color:#c00}.navPage-subMenu{position:absolute;display:none}.navPages-item:hover .navPage-subMenu{display:block}' );
foreach (array( '/', '/policies/', '/shop/laptops/', '/shop/servers/' ) as $route) $files[ltrim($route, '/') . 'index.html'] = $page($route);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray());

$header = array_column($plan['template_parts'], null, 'slug')['header'] ?? null;
if (null === $header) throw new RuntimeException('Every route shares one header part.');
if (array() !== ($header['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('No route keeps its own header: ' . json_encode($header['placement']['excluded_template_slugs']));
foreach (array_merge(array( $header ), $plan['pages']) as $markup) {
    if (preg_match('/\sclass="[^"]*\bactivePage\b/', (string) ($markup['canonical_block_markup'] ?? ''))) throw new RuntimeException('No markup freezes a route\'s current link: ' . ( $markup['source_path'] ?? 'header' ));
}

echo "camelcase-current-state-shared-header: passed\n";
