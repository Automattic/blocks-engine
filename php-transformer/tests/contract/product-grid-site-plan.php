<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assertFor = static fn (string $name): Closure => static function (bool $condition, string $message) use ($name): void {
    if (! $condition) {
        throw new RuntimeException($name . ': ' . $message);
    }
};
$declaration = static fn (array $plan, string $type): ?array => current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => $type === ($declaration['type'] ?? null))) ?: null;

// Exercise composition, not just HTML detection: ambiguous page-owned anchors
// only surfaced when the WordPress site plan was built (#2026).
$anchorCard = static fn (string $name, string $price, string $image): string => '<div class="card"><img src="https://cdn.example.test/img/' . $image . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3><span class="price">$' . $price . '</span></div>';
$featuredGrid = '<div class="grid featured">'
    . $anchorCard('Alpha Item', '10.00', 'alpha')
    . $anchorCard('Beta Item', '11.00', 'beta')
    . $anchorCard('Gamma Item', '12.00', 'gamma')
    . $anchorCard('Delta Item', '13.00', 'delta')
    . '</div>';
$catalogGrid = '<div class="grid catalog">'
    . $anchorCard('Echo Item', '20.00', 'echo')
    . $anchorCard('Foxtrot Item', '21.00', 'foxtrot')
    . $anchorCard('Golf Item', '22.00', 'golf')
    . $anchorCard('Hotel Item', '23.00', 'hotel')
    . '</div>';
$cartLink = '<a href="/cart/">Cart</a>';

$card = static fn (string $name, string $type, string $finish, string $price): string => '<article class="card"><div class="card-media"><svg viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg><span class="card-cat">' . $type . '</span></div>'
    . '<div class="card-body"><h3 class="card-title">' . $name . '</h3><div class="card-meta"><span class="chip finish-' . $finish . '">' . ucfirst($finish) . '</span></div>'
    . '<div class="card-foot"><span class="price">$' . $price . '</span><button type="button" class="btn" data-add="' . strtolower(strtok($name, ' ')) . '">Add to cart</button></div></div></article>';
$cards = $card('Alpha Lamp', 'Lighting', 'matte', '18.00')
    . $card('Beta Lamp', 'Lighting', 'gloss', '24.00')
    . $card('Gamma Chair', 'Seating', 'matte', '40.00')
    . $card('Delta Stool', 'Seating', 'gloss', '32.00');
$shop = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><section class="layout"><aside class="filters">'
    . '<div class="group"><h4 id="type-label">Type</h4><div class="chips" role="group" aria-labelledby="type-label"><button type="button" data-type="all">All goods</button><button type="button" data-type="Lighting">Lighting</button><button type="button" data-type="Seating">Seating</button></div></div>'
    . '<div class="group"><label for="price">Max price</label><input type="range" id="price" min="10" max="50" step="1" value="50"></div>'
    . '<div class="group"><label for="finish">Finish</label><select id="finish"><option value="all">Any finish</option><option value="matte">Matte</option><option value="gloss">Gloss</option></select></div>'
    . '<div class="group"><label for="ship">Ship to</label><select id="ship"><option value="us">United States</option><option value="ca">Canada</option></select></div>'
    . '</aside><div class="results"><div class="toolbar"><span class="count">4 items</span><label for="sort">Sort by</label><select id="sort"><option value="featured">Featured</option><option value="price-asc">Price: low to high</option><option value="price-desc">Price: high to low</option></select></div>'
    . '<div class="grid" data-grid>' . $cards . '</div></div></section></main><script src="app.js"></script></body></html>';
$script = "var grid = document.querySelector('[data-grid]'); if (grid) { grid.innerHTML = grid.innerHTML; }";
$bare = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid" data-grid>' . $cards . '</div></main><script src="app.js"></script></body></html>';
$jsonLd = '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Omega Desk', 'category' => 'Furniture > Desks', 'offers' => array('@type' => 'Offer', 'price' => '120.00'))) . '</script>';

// A catalog page that repeats one category-group shape (heading, count,
// grid) under one wrapper: a grid whose own count label does not match its
// card count must not claim the sibling group's count, or the two listings
// would bind the same count block and the plan would be ambiguous.
$catalogGroup = static fn (string $heading, string $count, array $cards): string => '<div class="group"><div class="head"><h3>' . $heading . '</h3><span class="count">' . $count . '</span></div><div class="grid">' . implode('', $cards) . '</div></div>';
$catalogCards = array(
    $card('Epsilon Lamp', 'Lighting', 'matte', '18.00'),
    $card('Zeta Lamp', 'Lighting', 'gloss', '24.00'),
    $card('Eta Chair', 'Seating', 'matte', '40.00'),
    $card('Theta Lamp', 'Lighting', 'matte', '21.00'),
    $card('Iota Lamp', 'Lighting', 'gloss', '27.00'),
    $card('Kappa Chair', 'Seating', 'matte', '44.00'),
);
$catalog = '<!doctype html><html><head><title>Catalog</title></head><body><main><section><div class="catalog">'
    . $catalogGroup('Strips', '3 products', array_slice($catalogCards, 0, 3))
    . $catalogGroup('Merch', '6 products', array_slice($catalogCards, 3))
    . '</div></section></main></body></html>';

// Rows: artifact files, compiler options, and the expected site-plan contract.
$cases = [
    'two distinct grids on one page' => [
        ['index.html' => $cartLink . '<main><h1>Featured</h1>' . $featuredGrid . '<h1>Catalog</h1>' . $catalogGrid . '</main>'],
        [],
        static function (array $result, array $plan, callable $assert): void {
            $assert(
                'failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']),
                'A page with two distinct cart-control-less product grids composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array())
            );
            $assert(array() !== $plan, 'Two distinct product grids still produce a WordPress site plan.');
            $page = current(array_filter($plan['pages'] ?? array(), static fn (array $page): bool => 'index.html' === ($page['source_path'] ?? null)));
            $canonical = (string) ($page['canonical_block_markup'] ?? '');
            $products = current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'products' === ($declaration['type'] ?? null)))['payload']['entities'] ?? array();
            $assert(8 === count($products), 'Both grids contribute all of their products to the products entity collection.');

            $bindingsBySlug = array();
            foreach ($products as $entity) {
                $bindingsBySlug[$entity['slug']] = $entity['bindings'][0] ?? array();
            }
            foreach ($bindingsBySlug as $slug => $binding) {
                $assert('generic/block-binding/v1' === ($binding['schema'] ?? null) && 'commerce_collection' === ($binding['role'] ?? null) && 1 === ($binding['occurrence'] ?? null), "Product {$slug} carries a commerce_collection binding at occurrence 1.");
                $assert(
                    1 === substr_count($canonical, (string) ($binding['search_block_markup'] ?? '###')),
                    "Product {$slug}'s binding search markup appears exactly once in the page's canonical block markup."
                );
            }
            $gridASearch = $bindingsBySlug['alpha-item']['search_block_markup'] ?? '';
            $gridBSearch = $bindingsBySlug['echo-item']['search_block_markup'] ?? '';
            $assert('' !== $gridASearch && '' !== $gridBSearch && $gridASearch !== $gridBSearch, 'The two grids resolve to two distinct anchors, not the same one.');
            foreach (array('alpha-item', 'beta-item', 'gamma-item', 'delta-item') as $slug) {
                $assert($gridASearch === ($bindingsBySlug[$slug]['search_block_markup'] ?? null), "Every product in grid A shares grid A's anchor ({$slug}).");
            }
            foreach (array('echo-item', 'foxtrot-item', 'golf-item', 'hotel-item') as $slug) {
                $assert($gridBSearch === ($bindingsBySlug[$slug]['search_block_markup'] ?? null), "Every product in grid B shares grid B's anchor ({$slug}).");
            }
            $distinctGridsBlockIndexes = array($bindingsBySlug['alpha-item']['position']['block_index'] ?? null, $bindingsBySlug['echo-item']['position']['block_index'] ?? null);
            $assert(count(array_unique($distinctGridsBlockIndexes)) === 2, 'The two grids resolve to two distinct emitted block positions.');
        },
    ],
    'repeated grid with a distinct sibling' => [
        ['index.html' => $cartLink . '<main><h1>Featured</h1>' . $featuredGrid . '<h1>Featured (repeated)</h1>' . $featuredGrid . '<h1>Catalog</h1>' . $catalogGrid . '</main>'],
        [],
        static function (array $result, array $plan, callable $assert): void {
            $assert(
                'failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']),
                'A page with a byte-duplicated product grid still composes -- no ambiguous canonical source-page anchor: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array())
            );
            $assert(array() !== $plan, 'A page with a byte-duplicated product grid still produces a WordPress site plan.');
            $page = current(array_filter($plan['pages'] ?? array(), static fn (array $page): bool => 'index.html' === ($page['source_path'] ?? null)));
            $canonical = (string) ($page['canonical_block_markup'] ?? '');
            $products = current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'products' === ($declaration['type'] ?? null)))['payload']['entities'] ?? array();

            // One deduplicated product must keep both bindings, proving neither
            // grid's claim clobbered the other.
            $duplicatedGridBindings = current(array_filter($products, static fn (array $entity): bool => 'alpha-item' === ($entity['slug'] ?? null)))['bindings'] ?? array();
            $assert(2 === count($duplicatedGridBindings), 'The duplicated product resolved two distinct grid-occurrence bindings, not one clobbering the other.');
            $duplicatedGridOccurrences = array_map(static fn (array $binding): mixed => $binding['occurrence'] ?? null, $duplicatedGridBindings);
            sort($duplicatedGridOccurrences);
            $assert(array(1, 2) === $duplicatedGridOccurrences, 'The duplicated grid pair resolves to deterministic occurrence indexes 1 and 2, not an ambiguous shared claim.');
            foreach ($duplicatedGridBindings as $binding) {
                $assert(
                    'commerce_collection' === ($binding['role'] ?? null) && is_array($binding['position'] ?? null) && is_string($binding['search_block_markup'] ?? null),
                    'Every duplicated-grid binding still carries a full, resolved position and search markup.'
                );
                $range = substr($canonical, (int) $binding['position']['offset'], (int) $binding['position']['length']);
                $assert($range === $binding['search_block_markup'], 'Every duplicated-grid binding position resolves to its exact canonical block markup.');
            }
            $duplicatedGridBlockIndexes = array_map(static fn (array $binding): mixed => $binding['position']['block_index'] ?? null, $duplicatedGridBindings);
            $assert(count(array_unique($duplicatedGridBlockIndexes)) === 2, 'The two duplicated-grid occurrences resolve to two distinct emitted blocks.');

            // The unrelated third grid is completely unaffected by the duplicate pair.
            $catalogBinding = current(array_filter($products, static fn (array $entity): bool => 'echo-item' === ($entity['slug'] ?? null)))['bindings'][0] ?? array();
            $assert(1 === count(current(array_filter($products, static fn (array $entity): bool => 'echo-item' === ($entity['slug'] ?? null)))['bindings'] ?? array()), 'The unrelated third grid keeps exactly one binding per product.');
            $assert(1 === ($catalogBinding['occurrence'] ?? null), 'The unrelated third grid is anchored at its own, unambiguous first occurrence.');
        },
    ],
    'distinct grids on separate pages' => [
        [
            'index.html' => $cartLink . '<main><h1>Featured</h1>' . $featuredGrid . '</main>',
            'catalog.html' => '<main><h1>Catalog</h1>' . $catalogGrid . '</main>',
        ],
        [],
        static function (array $result, array $plan, callable $assert): void {
            $assert(
                'failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']),
                'Two distinct product grids on two separate pages compose cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array())
            );
            $assert(2 === count($plan['pages'] ?? array()), 'Both pages materialize in the site plan.');
            $products = current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'products' === ($declaration['type'] ?? null)))['payload']['entities'] ?? array();
            $multiPageAlpha = current(array_filter($products, static fn (array $entity): bool => 'alpha-item' === ($entity['slug'] ?? null)))['bindings'][0] ?? array();
            $multiPageEcho = current(array_filter($products, static fn (array $entity): bool => 'echo-item' === ($entity['slug'] ?? null)))['bindings'][0] ?? array();
            $assert('index.html' === ($multiPageAlpha['source_path'] ?? null) && 'catalog.html' === ($multiPageEcho['source_path'] ?? null), 'Each page-owned grid anchors on its own page, not the other page.');
        },
    ],
    'shop with filters, sort, range and count' => [
        ['shop.html' => $shop, 'app.js' => $script],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The store composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
            $shopPage = (string) (current(array_filter($plan['pages'] ?? array(), static fn (array $page): bool => 'shop.html' === ($page['source_path'] ?? null)))['canonical_block_markup'] ?? '');

            $listing = $declaration($plan, 'product_listings')['payload']['entities'][0] ?? array();
            $grid = $declaration($plan, 'product_grids')['payload']['entities'][0] ?? array();
            $assert('shop.html' === ($listing['source_path'] ?? null) && ($grid['selector'] ?? '') === ($listing['grid_selector'] ?? null), 'A product listing is declared for the shop grid: ' . json_encode(array_keys($listing)));

            $bindings = $listing['bindings'] ?? array();
            $region = (string) ($bindings[0]['search_block_markup'] ?? '');
            $assert('commerce_listing' === ($bindings[0]['role'] ?? null) && ! isset($bindings[0]['control']), 'The first binding is the commerce_listing region.');
            $assert(1 === substr_count($shopPage, $region) && str_contains($region, 'Alpha Lamp') && str_contains($region, 'Any finish') && str_contains($region, '4 items') && ! str_contains($region, '<h1'), 'The region anchor is emitted once and holds the grid and every control, and nothing outside them.');

            $controls = array_column($listing['controls'] ?? array(), null, 'id');
            $controlBindings = array_column(array_slice($bindings, 1), null, 'control');
            foreach ($controls as $id => $control) {
                $anchor = (string) ($controlBindings[$id]['search_block_markup'] ?? '');
                $assert('commerce_listing_control' === ($controlBindings[$id]['role'] ?? null) && '' !== $anchor && str_contains($region, $anchor), 'Every control is bound to its own block inside the region: ' . $id);
            }
            $assert(array('facet:type', 'facet:finish', 'sort', 'range:price', 'result_count') === array_keys($controls), 'The type and finish facets, sort, price range and count are recognized, and the shipping select is not: ' . json_encode(array_keys($controls)));

            $type = $controls['facet:type'];
            $assert('buttons' === $type['shape'] && 'category' === $type['role'] && 'Type' === $type['label'], 'The button group is a category facet labelled by its heading.');
            $assert(array('all', 'Lighting', 'Seating') === array_column($type['options'], 'value') && true === ($type['options'][0]['reset'] ?? false), 'The facet lists its options, the first resetting it.');
            $finish = $controls['facet:finish'];
            $assert('select' === $finish['shape'] && 'attribute' === $finish['role'] && array('Any finish', 'Matte', 'Gloss') === array_column($finish['options'], 'label'), 'The finish select is an attribute facet matched by the chip class.');
            $range = $controls['range:price'];
            $assert('max' === $range['bound'] && 10.0 === $range['min'] && 50.0 === $range['max'], 'The range bounds the maximum price and keeps its source bounds.');
            $assert(array('default', 'price_asc', 'price_desc') === array_column($controls['sort']['options'], 'order'), 'The sort options are read as orderings.');
            $assert('4 items' === $controls['result_count']['label'], 'The count is the text whose number is the card count.');

            $products = array_column($declaration($plan, 'products')['payload']['entities'] ?? array(), null, 'slug');
            $assert('Seating' === ($products['delta-stool']['category'] ?? null), 'A category facet names the product category: ' . json_encode($products['delta-stool'] ?? null));
            $assert(array(array('key' => 'finish', 'label' => 'Finish', 'value' => 'gloss', 'value_label' => 'Gloss')) == ($products['delta-stool']['attributes'] ?? null), 'Any other facet is a product attribute with its labels: ' . json_encode($products['delta-stool']['attributes'] ?? null));
        },
    ],
    'shop without filter controls' => [
        ['shop.html' => $bare, 'app.js' => $script],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $products = array_column($declaration($plan, 'products')['payload']['entities'] ?? array(), null, 'slug');
            $assert('Lighting' === ($products['alpha-lamp']['category'] ?? null) && ! isset($products['alpha-lamp']['attributes']), 'The card category label names the category on its own.');
            $assert(null !== $declaration($plan, 'product_grids') && null === $declaration($plan, 'product_listings'), 'A grid with no controls declares no listing.');
        },
    ],
    'unfiltered home page before filtered shop' => [
        ['index.html' => $bare, 'shop.html' => $shop, 'app.js' => $script],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $products = array_column($declaration($plan, 'products')['payload']['entities'] ?? array(), null, 'slug');
            $assert('gloss' === ($products['delta-stool']['attributes'][0]['value'] ?? null) && 'Seating' === ($products['delta-stool']['category'] ?? null), 'Attributes survive the same product shown first elsewhere: ' . json_encode($products['delta-stool'] ?? null));
        },
    ],
    'schema.org category path' => [
        ['shop.html' => '<!doctype html><html><head><title>Desk</title>' . $jsonLd . '</head><body><a href="/cart/">Cart</a><main><h1>Omega Desk</h1></main></body></html>'],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $products = array_column($declaration($plan, 'products')['payload']['entities'] ?? array(), null, 'slug');
            $assert('Desks' === ($products['omega-desk']['category'] ?? null), 'A schema.org category path names its leaf: ' . json_encode($products));
        },
    ],
    'neighboring groups with mismatched result counts' => [
        ['catalog.html' => $catalog],
        ['entrypoint' => 'shop.html'], // Preserve the missing entrypoint from the original capture case.
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The catalog composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));

            // The repeated shape puts each group at a fixed position, so the source
            // selectors tell the two groups' grids and counts apart.
            $catalogPrefix = 'main:nth-of-type(1) > section:nth-of-type(1) > div:nth-of-type(1) > ';
            $gridA = $catalogPrefix . 'div:nth-of-type(1) > div:nth-of-type(2)';
            $gridB = $catalogPrefix . 'div:nth-of-type(2) > div:nth-of-type(2)';
            $countA = $catalogPrefix . 'div:nth-of-type(1) > div:nth-of-type(1) > span:nth-of-type(1)';

            $catalogGrids = array_column($declaration($plan, 'product_grids')['payload']['entities'] ?? array(), null, 'selector');
            $assert(isset($catalogGrids[$gridA], $catalogGrids[$gridB]), 'Both category groups are recognized as product grids: ' . json_encode(array_keys($catalogGrids)));

            $listingsByGrid = array_column($declaration($plan, 'product_listings')['payload']['entities'] ?? array(), null, 'grid_selector');
            $countControls = array_values(array_filter($listingsByGrid[$gridA]['controls'] ?? array(), static fn (array $control): bool => 'result_count' === ($control['id'] ?? null)));
            $assert(1 === count($countControls) && $countA === ($countControls[0]['selector'] ?? null) && '3 products' === ($countControls[0]['label'] ?? null), 'Group A\'s listing counts its own cards, not the sibling group\'s: ' . json_encode($listingsByGrid[$gridA]['controls'] ?? array()));
            $countBindings = array_values(array_filter($listingsByGrid[$gridA]['bindings'] ?? array(), static fn (array $binding): bool => 'result_count' === ($binding['control'] ?? null)));
            $countBinding = $countBindings[0] ?? array();
            $countAnchor = (string) ($countBinding['search_block_markup'] ?? '');
            $assert(1 === count($countBindings) && str_contains($countAnchor, '3 products') && ! str_contains($countAnchor, '6 products'), 'The result_count binding anchors on group A\'s own count block: ' . json_encode($countBinding));
            $assert(! isset($listingsByGrid[$gridB]), 'Group B, whose count label does not match its card count, declares no listing that could bind group A\'s count.');
        },
    ],
];

$compiler = new ArtifactCompiler();
foreach ($cases as $name => [$files, $options, $verify]) {
    $result = $compiler->compile($options + ['entrypoint' => array_key_first($files), 'files' => $files])->toArray();
    $verify($result, $result['source_reports']['wordpress_site_plan'] ?? [], $assertFor($name));
}

echo "product-grid-site-plan: ok\n";
