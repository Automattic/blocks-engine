<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$schema = array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Lamp', 'image' => array('/front.jpg', '/back.jpg'), 'offers' => array('@type' => 'Offer', 'price' => '15.00'));
$detail = '<html><head><title>Lamp</title><link rel="stylesheet" href="/shop.css"><script type="application/ld+json">' . json_encode($schema) . '</script></head><body><main>'
    . '<nav aria-label="Breadcrumb"><a href="/">Studio</a> <span>›</span> <a href="/shop.html">Lighting</a> <span>›</span> <span>Lamp</span></nav>'
    . '<section><div class="product-gallery" data-gallery-kind="detail" data-wp-context="ignored"><div class="slides"><img src="../back.jpg" width="600" height="400" alt="Back"><img src="/front.jpg" alt="Front"></div>'
    . '<div class="gallery-thumbnails"><img src="/front.jpg"><img src="/back.jpg"></div></div>'
    . '<div><h1>Lamp</h1><p class="price">From $15.00 per item</p><form action="/cart/add" method="post"><button type="submit">Add to cart</button></form></div></section></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><body><a href="/shop.html">Shop</a></body></html>',
    'shop.html' => '<html><body><h1>Shop</h1><a href="/items/lamp.html">Lamp</a></body></html>',
    'items/lamp.html' => $detail,
    'shop.css' => '@media (max-width: 720px){.product-gallery > .gallery-thumbnails{display:none}}',
)))->toArray()['source_reports']['wordpress_site_plan'];
$product = array_column($plan['runtime_declarations'], 'payload', 'type')['products']['entities'][0];
$page = array_column($plan['pages'], null, 'source_path')['items/lamp.html'];
$assert(str_contains($page['canonical_block_markup'], '<!-- wp:breadcrumbs ') && str_contains($page['canonical_block_markup'], '"separator":"›"'), 'The commerce trail emits Core breadcrumbs with its authored separator.');
$assert(array(array('label' => 'Studio', 'route' => '/'), array('label' => 'Lighting', 'route' => '/shop'), array('label' => 'Lamp', 'route' => null)) === ($page['metadata']['commerce_breadcrumb_trail'] ?? null), 'The commerce trail preserves labels, cross-hierarchy links and the unlinked current item.');
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$assert(str_contains($bootstrap, '$blocks_engine_commerce_breadcrumb_trails') && str_contains($bootstrap, 'block_core_breadcrumbs_items'), 'Core receives the whole commerce trail from the plan.');
$assert(array('prefix' => 'From ', 'suffix' => ' per item') === ($product['price_presentation'] ?? null), 'The detail price retains both affixes, excluding the currency symbol.');
$gallery = $product['gallery'] ?? array();
$assert(array('/back.jpg', '/front.jpg') === array_column($gallery['images'] ?? array(), 'src'), 'Gallery order follows the source, independently of catalog image order.');
$assert(array('data-gallery-kind' => 'detail') === ($gallery['identity_attributes'] ?? null) && 'product-gallery' === ($gallery['class_name'] ?? null), 'Only inert gallery identity is published.');
$assert('(max-width: 720px)' === ($gallery['thumbnail_hide_query'] ?? null), 'A source media rule supplies the thumbnail hide query.');
$assert('600/400' === ($gallery['main_aspect_ratio'] ?? null) && true === ($gallery['reset_outer_margin'] ?? null), 'The gallery describes the main box and its outer spacing reset.');

// A screen-reader label beside the amount is read, not painted: it is no suffix.
$labelled = '<html><head><title>Desk Lamp</title><link rel="stylesheet" href="/shop.css"><script type="application/ld+json">{"@type":"Product","name":"Desk Lamp","offers":{"price":"40.00","priceCurrency":"GBP"}}</script></head><body><main>'
    . '<h1>Desk Lamp</h1><div class="price"><span>£40.00</span><span class="a11y">Price</span></div>'
    . '<div class="purchase"><fieldset><legend>Quantity</legend><button aria-label="Decrement">-</button><input type="number" value="1" min="1"><button aria-label="Increment">+</button></fieldset>'
    . '<div><button type="button">Add to Cart</button></div></div></main></body></html>';
$labelledPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'products/desk-lamp.html', 'files' => array(
    'products/desk-lamp.html' => $labelled,
    'shop.css' => '.a11y{clip:rect(0,0,0,0);border:0;height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;width:1px}',
)))->toArray()['source_reports']['wordpress_site_plan'];
$lamp = array_column($labelledPlan['runtime_declarations'], 'payload', 'type')['products']['entities'][0] ?? array();
$assert('40.00' === ($lamp['regular_price'] ?? null), 'The labelled detail page declares its product: ' . json_encode($lamp));
$assert(!isset($lamp['price_presentation']), 'A visually hidden label is not a visible price suffix: ' . json_encode($lamp['price_presentation'] ?? null));

// The detail page shows whole amounts without decimals.
$wholePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'products/desk-lamp.html', 'files' => array(
    'products/desk-lamp.html' => str_replace('£40.00', '£40', $labelled),
    'shop.css' => '.a11y{clip:rect(0,0,0,0);border:0;height:1px;margin:-1px;overflow:hidden;padding:0;position:absolute;width:1px}',
)))->toArray()['source_reports']['wordpress_site_plan'];
$lamp = array_column($wholePlan['runtime_declarations'], 'payload', 'type')['products']['entities'][0] ?? array();
$assert(array('decimals' => 0, 'prefix' => '', 'suffix' => '') === ($lamp['price_presentation'] ?? null), 'A whole detail price records that it shows no decimals: ' . json_encode($lamp['price_presentation'] ?? null));

// A tax note in its own paragraph stays a block on the page: printing it after the amount too would show it twice.
$noted = static function (string $price) use ($labelled): ?array {
    $html = str_replace('<div class="price"><span>£40.00</span><span class="a11y">Price</span></div>', $price, $labelled);
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'products/desk-lamp.html', 'files' => array('products/desk-lamp.html' => $html, 'shop.css' => '.price{color:#222}')))->toArray()['source_reports']['wordpress_site_plan'];
    return array('markup' => array_column($plan['pages'], null, 'source_path')['products/desk-lamp.html']['canonical_block_markup'], 'fact' => array_column($plan['runtime_declarations'], 'payload', 'type')['products']['entities'][0]['price_presentation'] ?? null);
};
$own = $noted("<div class=\"price-box\"><p class=\"price\"><span>£40.00</span></p>\n<p>Excl tax</p></div>");
$assert(null === $own['fact'] && 1 === substr_count($own['markup'], 'Excl tax'), 'Text in its own paragraph is a block, not a price suffix: ' . json_encode($own['fact']));
$inline = $noted("<div class=\"price-box\"><p class=\"price\">From\n <span>£40.00</span> <small>per item</small></p><p>Excl tax</p></div>");
$assert(array('prefix' => 'From ', 'suffix' => ' per item') === $inline['fact'], 'Text beside the amount in its paragraph stays an affix: ' . json_encode($inline['fact']));

echo "product-detail-presentation: ok\n";
