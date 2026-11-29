<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * A category page's own pagination is part of its listing, not page chrome.
 *
 * A BigCommerce Stencil category page puts the result count and a
 * `<nav class="pagination">` beside the sort bar, then wraps the grid in the
 * product-compare form. The region holding the grid and its sort contains that
 * pagination nav, which must not stop the region from widening: the sort and
 * the count are the listing's controls. Each card's compare checkbox, in the
 * grid or in the alternate list view, selects that card, including an unpriced
 * configure-to-order card, so it is not a facet.
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$card = static fn (int $id, string $name, string $price): string => '<li class="product"><article class="card" data-product-id="' . $id . '"><figure class="card-figure"><a href="/' . $id . '/"><img src="/p' . $id . '.jpg" alt="' . $name . '"></a></figure>'
    . '<div class="card-body"><h4 class="card-title"><a href="/' . $id . '/">' . $name . '</a></h4><div class="card-text product-price"><span class="price price--withoutTax">$' . $price . '</span></div>'
    . '<label class="form-label card-compare" for="compare-' . $id . '">Compare <input type="checkbox" name="products[]" value="' . $id . '" id="compare-' . $id . '"></label>'
    . '<div class="card-buttons"><a href="/cart.php?action=add&amp;product_id=' . $id . '" class="button card-figcaption-button" data-button-type="add-cart">Add to Cart</a></div></div></article></li>';
// Configure-to-order products list no price and no cart button; their compare checkboxes still select cards.
$unpriced = preg_replace('#<span class="price price--withoutTax">\$0\.00</span>|<div class="card-buttons">.*?</div>#', '', $card(5, 'PowerEdge M640 Blade (configure)', '0.00') . $card(6, 'PowerEdge M630 Blade (configure)', '0.00'));
$page = '<!doctype html><html><head><title>Servers</title></head><body><header><nav class="navPages"><a href="/shop/">Shop</a></nav></header><main class="page"><h1 class="page-heading">Servers</h1>'
    . '<div class="product-listing-filter-section"><div class="product-listing-filter-left"><div class="pagination-count">4 Items</div>'
    . '<nav class="pagination" aria-label="pagination"><ul class="pagination-list"><li class="pagination-item pagination-item--current"><a class="pagination-link" href="/shop/servers/" aria-current="page">1</a></li><li class="pagination-item"><a class="pagination-link" href="/shop/servers/?page=2">2</a></li></ul></nav></div>'
    . '<div class="product-listing-filter-right"><form class="actionBar" method="get" data-sort-by="product"><fieldset class="form-fieldset"><label class="form-label" for="sort">Sort By:</label><select class="form-select" name="sort" id="sort">'
    . '<option value="featured" selected>Featured Items</option><option value="newest">Newest Items</option><option value="bestselling">Best Selling</option><option value="alphaasc">A to Z</option><option value="alphadesc">Z to A</option><option value="priceasc">Price: Ascending</option><option value="pricedesc">Price: Descending</option></select></fieldset></form></div></div>'
    . '<form action="/compare" method="POST" data-product-compare><ul class="productGrid">' . $card(1, 'PowerEdge R640', '899.00') . $card(2, 'PowerEdge R740', '1299.00') . $card(3, 'PowerEdge R440', '649.00') . $card(4, 'PowerEdge T640', '999.00') . $unpriced . '</ul>'
    . '<ul class="productList">' . str_replace(array('class="card"', 'id="compare-'), array('class="listItem"', 'id="list-compare-'), $card(1, 'PowerEdge R640', '899.00') . $card(2, 'PowerEdge R740', '1299.00') . $card(3, 'PowerEdge R440', '649.00') . $card(4, 'PowerEdge T640', '999.00') . $unpriced) . '</ul></form>'
    . '</main><footer><nav><a href="/contact/">Contact</a></nav></footer></body></html>';

$fallbacks = (new HtmlTransformer())->transform($page)->toArray()['fallbacks'] ?? array();
$grid = current(array_filter($fallbacks, static fn (array $fallback): bool => 'html_product_grid_fallback' === ($fallback['diagnostic_code'] ?? null))) ?: array();
$assert(4 === ($grid['product_count'] ?? null), 'The compare-form grid is the product listing: ' . json_encode($grid['product_count'] ?? null));
$listing = $grid['listing'] ?? array();
$kinds = array_column($listing['controls'] ?? array(), 'kind');
sort($kinds);

$assert(array('result_count', 'sort') === $kinds, 'The sort and the result count beside the pagination nav are the listing controls, and compare checkboxes are not facets: ' . json_encode($kinds));
$sort = current(array_filter($listing['controls'], static fn (array $control): bool => 'sort' === $control['kind']));
$assert(array('default', 'newest', 'popularity', 'name_asc', 'name_desc', 'price_asc', 'price_desc') === array_column($sort['options'], 'order'), 'Every Stencil sort option reads as an ordering: ' . json_encode($sort['options']));

echo "Listing pagination nav is not chrome contract passed.\n";
