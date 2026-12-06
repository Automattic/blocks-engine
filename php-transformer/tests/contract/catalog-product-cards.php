<?php
declare(strict_types=1);

// A caller-declared product catalog (`generic/products/v1`) is product
// evidence for HTML card recognition: a card with a product image and a name
// linking to a declared product is a product card even without a price or a
// purchase control, so a one-card collection binds as a product grid. Without
// the catalog, or when the link names no declared product, nothing changes.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

// A collection card that shows no price and no purchase control.
$card = static fn (string $slug, string $name): string => '<li class="grid__item"><div class="card-wrapper">'
    . '<div class="card__media"><img src="/media/' . $slug . '.png" alt="' . $name . '"></div>'
    . '<div class="card__content"><h3 class="card__heading"><a href="/products/' . $slug . '">' . $name . '</a></h3>'
    . '<div class="card-information"><span class="visually-hidden">Vendor:</span></div></div>'
    . '</div></li>';
$collection = static fn (string $cards): string => '<!doctype html><html><head><title>All</title></head><body><header><a href="/cart">Cart</a></header>'
    . '<main><h1>All products</h1><ul id="product-grid" class="grid product-grid">' . $cards . '</ul></main></body></html>';
// The site sells: its product page carries an add-to-cart form.
$productPage = '<!doctype html><html><head><title>Classic Grahams</title></head><body><header><a href="/cart">Cart</a></header><main><h1>Classic Grahams</h1>'
    . '<form action="/cart/add" method="post"><input type="hidden" name="id" value="1"><button type="submit" name="add">Add to cart</button></form></main></body></html>';
$catalog = array(
    array('slug' => 'classic-grahams-6-75oz', 'name' => 'Classic Grahams', 'regular_price' => '6.99', 'source_route' => '/products/classic-grahams-6-75oz'),
    array('slug' => 'vanilla-wafers', 'name' => 'Vanilla Wafers', 'regular_price' => '5.99', 'source_route' => '/products/vanilla-wafers'),
);
$compile = static function (string $cards, ?array $rows) use ($collection, $productPage): array {
    $artifact = array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><title>Home</title></head><body><header><a href="/cart">Cart</a></header><main><h1>Home</h1><p>Allergy-friendly snacks.</p></main></body></html>',
            'collections/all/index.html' => $collection($cards),
            'products/classic-grahams/index.html' => $productPage,
        ),
        'provenance' => array('source_url' => 'https://example.test/'),
    );
    if (null !== $rows) {
        $artifact['runtime_declarations'] = array(array('kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'catalog.json', 'payload' => array('schema' => 'generic/products/v1', 'entities' => $rows)));
    }
    $plan = (new ArtifactCompiler())->compile($artifact)->toArray()['source_reports']['wordpress_site_plan'] ?? array();
    $collections = array();
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        if ('entity_collection' === ($declaration['kind'] ?? null)) $collections[$declaration['type']] = $declaration['payload']['entities'] ?? array();
    }
    return array($plan, $collections);
};
$grahams = $card('classic-grahams-6-75oz', 'Classic Grahams');

// 1. One priceless card linking to a declared product binds as a grid.
[$plan, $collections] = $compile($grahams, $catalog);
$grids = array_values(array_filter($collections['product_grids'] ?? array(), static fn (array $grid): bool => 'collections/all/index.html' === ($grid['source_path'] ?? null)));
$assert(1 === count($grids), 'A one-card collection whose card links to a catalog product is a product grid: ' . json_encode(array_keys($collections)));
$grid = $grids[0];
$assert(array('classic-grahams-6-75oz') === array_column($grid['items'] ?? array(), 'product'), 'The grid item references the catalog product: ' . json_encode($grid['items'] ?? null));
$roles = array_count_values(array_column($grid['item_template']['slots'] ?? array(), 'role'));
$assert(1 === ($roles['image'] ?? 0) && 1 === ($roles['name'] ?? 0), 'The card image and name are template slots: ' . json_encode($roles));
$assert(! isset($roles['price']) && ! isset($roles['add_to_cart']), 'A card that shows no price or purchase control has no price or cart slot: ' . json_encode($roles));
$products = array_column($collections['products'] ?? array(), null, 'slug');
$assert('6.99' === ($products['classic-grahams-6-75oz']['regular_price'] ?? null) && 'Classic Grahams' === ($products['classic-grahams-6-75oz']['name'] ?? null), 'The catalog owns the bound product\'s commerce fields: ' . json_encode($products['classic-grahams-6-75oz'] ?? null));
$assert(! empty($products['classic-grahams-6-75oz']['bindings']), 'The catalog product carries the card binding.');
$assert(isset($products['vanilla-wafers']) && empty($products['vanilla-wafers']['bindings']), 'A catalog product without a card stays bindingless.');
WordPressSitePlan::assertValid($plan);

// 2. Without a catalog, the same card stays static.
[, $collections] = $compile($grahams, null);
$assert(array() === ($collections['product_grids'] ?? array()), 'Without a catalog a priceless card is not a product grid: ' . json_encode($collections['product_grids'] ?? null));

// 3. A catalog does not vouch for a card linking elsewhere (a recipe, a collection).
[, $collections] = $compile($card('graham-cracker-pie', 'Graham Cracker Pie'), $catalog);
$assert(array() === ($collections['product_grids'] ?? array()), 'A card linking to an undeclared route is not a product grid: ' . json_encode($collections['product_grids'] ?? null));

// 4. A link carrying only an inline SVG glyph (an announcement bar's arrow)
// is not a product photo, even when it names a catalog product.
$announcement = '<li class="announcement-bar"><a class="announcement-bar__link" href="/products/vanilla-wafers"><p class="announcement-bar__message">'
    . '<span>Announcing Vanilla Wafers - Available Jan 2027</span><svg class="icon icon-arrow" viewBox="0 0 14 10"><path d="M8.5.8l4 4-4 4"/></svg></p></a></li>';
[, $collections] = $compile($announcement, $catalog);
$assert(array() === ($collections['product_grids'] ?? array()), 'An announcement link with an arrow glyph is not a product card: ' . json_encode($collections['product_grids'] ?? null));

// 5. A card that draws its title twice (over the media and in its caption)
// binds both copies to the product name; neither stays a hardcoded name.
$twice = '<li class="grid__item"><div class="card-wrapper"><div class="card__inner">'
    . '<div class="card__media"><img src="/media/classic-grahams.png" alt="Classic Grahams"></div>'
    . '<div class="card__content"><h3 class="card__heading"><a href="/products/classic-grahams-6-75oz">Classic Grahams</a></h3></div></div>'
    . '<div class="card__content"><h3 class="card__heading h5"><a href="/products/classic-grahams-6-75oz">Classic Grahams</a></h3></div>'
    . '</div></li>';
[, $collections] = $compile($twice, $catalog);
$grids = $collections['product_grids'] ?? array();
$assert(1 === count($grids), 'A one-card collection with a doubled title is a product grid: ' . json_encode(array_keys($collections)));
$roles = array_count_values(array_column($grids[0]['item_template']['slots'] ?? array(), 'role'));
$assert(1 === ($roles['image'] ?? 0) && 2 === ($roles['name'] ?? 0) && ! isset($roles['field']), 'Both title copies are name slots: ' . json_encode($roles));

echo "catalog-product-cards: ok (catalog card binds as a one-card grid with image and name slots; no catalog, undeclared link or glyph-only link stays static)\n";
