<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assertFor = static fn (string $name): Closure => static function (bool $condition, string $message) use ($name): void {
    if (! $condition) {
        throw new RuntimeException($name . ': ' . $message);
    }
};
$declaration = static fn (array $plan, string $type): ?array => current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => $type === ($declaration['type'] ?? null))) ?: null;
$transformer = new HtmlTransformer();

$chipCard = static fn (string $name, string $note, array $chips, string $price, string $tone): string => '<article class="card"><div class="card-art ' . $tone . '">' . strtoupper($name[0]) . '</div>'
    . '<div class="card-body"><h3 class="card-title">' . $name . '</h3><p class="card-note">' . $note . '</p>'
    . '<div class="card-meta">' . implode('', array_map(static fn (string $chip): string => '<span class="chip ' . $tone . '">' . $chip . '</span>', $chips)) . '</div>'
    . '<div class="card-foot"><span class="price">$' . $price . '</span><button type="button" class="btn" data-add="' . strtolower(strtok($name, ' ')) . '">Add to cart</button></div></div></article>';
$chipShop = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><p class="lede">Everything we stock.</p><div class="grid" data-grid>'
    . $chipCard('Alpha Lamp', 'Brass', array('Warm', 'Dimmable'), '10.00', 'tone-a')
    . $chipCard('Beta Chair', 'Oak', array('Seats 1', 'Stackable'), '12.00', 'tone-b')
    . $chipCard('Gamma Rug', 'Wool', array(), '14.00', 'tone-c')
    . '</div></main><script src="app.js"></script></body></html>';
$chipListing = str_replace(
    array('</head>', '<h1>Shop</h1>'),
    array('<link rel="stylesheet" href="shop.css"></head>', '<nav aria-label="Breadcrumb"><a href="/">Studio</a> » <span>Lighting</span></nav><h1>Shop</h1>'),
    $chipShop
);
$script = "var grid = document.querySelector('[data-grid]'); if (grid) { grid.innerHTML = grid.innerHTML; }";
$mixed = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid" data-grid>'
    . $chipCard('Alpha Lamp', 'Brass', array('Warm'), '10.00', 'tone-a')
    . '<article class="card"><h3>Beta Chair</h3><span class="price">$12.00</span><button type="button" class="btn">Add to cart</button><ul><li>Oak</li><li>Ash</li></ul></article>'
    . $chipCard('Gamma Rug', 'Wool', array('Soft'), '14.00', 'tone-c')
    . '</div></main><script src="app.js"></script></body></html>';

// Local media must be tokenized in the plan and published by the resolver.
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$assetCard = static fn (string $name, string $image, string $price): string => '<article class="card"><img src="media/' . $image . '.png" alt="' . $name . '">'
    . '<h3 class="card-title">' . $name . '</h3><div class="card-foot"><span class="price">$' . $price . '</span>'
    . '<button type="button" class="btn" data-add="' . $image . '">Add to cart</button></div></article>';
$assetShop = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid" data-grid>'
    . $assetCard('Alpha Lamp', 'alpha', '10.00')
    . $assetCard('Beta Chair', 'beta', '12.00')
    . $assetCard('Gamma Rug', 'gamma', '14.00')
    . '</div></main><script src="app.js"></script></body></html>';

$blendCard = static fn (string $name, string $note, array $parts, string $price): string => '<div class="card"><a class="card-link" href="/products/' . strtolower(strtok($name, ' ')) . '"><img src="/media/' . strtolower($name[0]) . '.png" alt="' . $name . '" width="200" height="200">'
    . '<div class="card-body"><h3>' . $name . '</h3><div class="sub">' . $note . '</div>'
    . ( array() === $parts ? '' : '<div class="card-blend"><span class="card-blend-label">Blend of</span>' . implode('', array_map(static fn (string $part): string => '<span class="chip">' . $part . '</span>', $parts)) . '</div>' )
    . '<div class="card-foot"><div class="price">$' . $price . '</div></div></div></a>'
    . '<button type="button" class="card-atc" aria-label="Add ' . $name . ' to cart">Add to cart</button></div>';
$blendShop = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid">'
    . $blendCard('Alpha Mix', 'Research blend', array('Rose', 'Iris'), '30.00')
    . $blendCard('Beta Oil', 'Single note', array(), '12.00')
    . $blendCard('Gamma Mix', 'Research blend', array('Oak', 'Moss', 'Amber'), '45.00')
    . $blendCard('Delta Oil', 'Single note', array(), '14.00')
    . '</div></main></body></html>';

// Keep the card structure constant while changing its commerce evidence.
$cardWithControl = '<div class="card">'
    . '<a class="card__link" href="/products/widget"><img src="/media/widget.png" alt="Widget"><div class="card-body"><h3>Widget</h3><div class="price">$65.00</div></div></a>'
    . '<button class="card-atc" aria-label="Add Widget to cart"><span>Add to Cart</span></button>'
    . '</div>';
$page = static fn (string $card): string => '<!doctype html><html><head><title>Compound notes</title></head><body><a href="/cart/">Cart</a><main>'
    . '<h1>Research notes</h1><p>Our lab keeps a short list of the compounds referenced in this article.</p>'
    . '<section class="related"><h2>Compounds referenced in this article</h2><div class="grid">' . $card . '</div></section>'
    . '<p>Contact the front desk to arrange equipment loans.</p></main></body></html>';
$schemaCard = '<div class="card" itemscope itemtype="https://schema.org/Product">'
    . '<a class="card__link" href="/products/widget"><img src="/media/widget.png" alt="Widget"><div class="card-body"><h3 itemprop="name">Widget</h3><div class="price" itemprop="price">$65.00</div></div></a>'
    . '</div>';
$loneCard = '<div class="card">'
    . '<a class="card__link" href="/products/widget"><img src="/media/widget.png" alt="Widget"><div class="card-body"><h3>Widget</h3><div class="price">$65.00</div></div></a>'
    . '</div>';

// A Spanish storefront card (#ponte): the price is a styled span whose text is
// "€&nbsp;15,00", beside a non-price count that must stay a literal.
$localeCard = static fn (string $price): string => '<div class="relative flex h-full flex-col bg-white"><div role="button" class="flex flex-1 flex-col"><div class="relative border-b-1"><img alt="" width="512" height="512" class="aspect-square w-full object-contain" src="/media/aretes.webp"></div>'
    . '<div class="flex flex-1 flex-col px-[11px] pt-3"><h3 class="line-clamp-2 text-sm leading-5">Aretes colgantes de mariposa dorados</h3><span class="text-xs text-gray-400">15 opiniones</span>'
    . '<div class="mt-auto flex flex-col justify-end pt-2"><span class="text-lg font-bold leading-[27px] text-pickled-bluewood">' . $price . '</span></div></div></div>'
    . '<div class="px-[11px] pb-[11px]"><div class="w-full"><button class="add-to-cart-button flex w-full items-center justify-center rounded-full text-[12px] uppercase" data-testid="add-to-cart-button"><span>Añadir</span></button></div></div></div>';
$localeShop = static fn (string $price): string => '<!doctype html><html lang="es"><head><title>Tienda</title></head><body><header><a href="/cart/">Su pedido</a></header><main><h2>Productos y promociones</h2><div class="grid grid-cols-1 gap-3">' . $localeCard($price) . '</div></main></body></html>';
$verifyLocalePrice = static function (string $shown): Closure {
    return static function (array $result, array $plan, callable $assert) use ($shown): void {
        $grid = (current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'product_grids' === ($declaration['type'] ?? null))) ?: array())['payload']['entities'][0] ?? array();
        $slots = $grid['item_template']['slots'] ?? array();
        $prices = array_values(array_filter($slots, static fn (array $slot): bool => 'price' === $slot['role']));
        $assert(1 === count($prices), 'The locale-formatted price leaf is the price slot: ' . json_encode($slots));
        $assert($shown === ($grid['items'][0]['slots'][$prices[0]['id']]['text'] ?? null), 'The price slot holds the shown price, not another number: ' . json_encode($grid['items'] ?? array(), JSON_UNESCAPED_UNICODE));
        $assert(! str_contains(json_encode(array_column($grid['items'][0]['slots'] ?? array(), 'text'), JSON_UNESCAPED_UNICODE), 'opiniones'), 'Non-price numeric text stays a template literal: ' . json_encode($grid['items'] ?? array(), JSON_UNESCAPED_UNICODE));
    };
};

$catalogCard = static fn (string $slug, string $name, string $price, string $class = 'card'): string => '<article class="' . $class . '"><a class="card-image" href="/products/' . $slug . '/"><img src="/media/' . $slug . '.png" alt="' . $name . '" width="200" height="200"></a>'
    . '<div class="card-heading"><h3><a href="/products/' . $slug . '/">' . $name . '</a></h3><span>' . $price . '</span></div><p class="card-category">Lighting</p></article>';
$catalogPage = static fn (string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><header><a href="/cart/">Cart</a></header><main>' . $body . '</main></body></html>';
$catalogFiles = array(
    'index.html' => $catalogPage('Home', '<h1>Home</h1><a href="/shop/">Shop</a>'),
    'shop/index.html' => $catalogPage('Shop', '<h1>Shop</h1><div class="grid">'
        . $catalogCard('alpha-lamp', 'Alpha Lamp', '€79.00')
        . $catalogCard('beta-vase', 'Beta Vase', 'Price on request')
        . $catalogCard('gamma-tray', 'Gamma Tray', '€26.90')
        . $catalogCard('delta-bin', 'Delta Bin', '€18.50')
        . $catalogCard('epsilon-bowl', 'Epsilon Bowl', '€42.00')
        . $catalogCard('zeta-note', 'Zeta Note', 'Coming soon', 'note')
        . '</div>'),
);
foreach (array('alpha-lamp' => 'Alpha Lamp', 'beta-vase' => 'Beta Vase', 'gamma-tray' => 'Gamma Tray', 'delta-bin' => 'Delta Bin', 'epsilon-bowl' => 'Epsilon Bowl', 'zeta-note' => 'Zeta Note') as $slug => $name) {
    $catalogFiles['products/' . $slug . '/index.html'] = $catalogPage($name, '<h1>' . $name . '</h1><img src="/media/' . $slug . '.png" alt="' . $name . '">');
}
$pricedCatalogFiles = $catalogFiles;
$pricedCatalogFiles['products/beta-vase/index.html'] = str_replace('<main>', '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Beta Vase', 'url' => '/products/beta-vase/', 'offers' => array('@type' => 'Offer', 'price' => '120.00', 'priceCurrency' => 'EUR'))) . '</script><main>', $pricedCatalogFiles['products/beta-vase/index.html']);

// Main + hover images compile as a gallery; a lone main image and its
// Quick View control compile as separate leaves in the same media region.
$mediaCatalog = '<a href="/cart/">Cart</a>' . file_get_contents(dirname(__DIR__) . '/fixtures/commerce/media-cardinality-catalog.html');

// Four captured cards from #4462, including opaque classes, paragraph names,
// separate image/details links and screen-reader price labels. No schema/cart.
$linkedCatalog = '<a href="/cart/">Cart</a>' . file_get_contents(dirname(__DIR__) . '/fixtures/commerce/linked-paragraph-catalog.html');
// The new title path must not bypass the existing small-comparison and
// recurring-plan guards, even when every plan has an image and detail link.
$document = new DOMDocument();
@$document->loadHTML($linkedCatalog);
$cards = $document->getElementsByTagName('li');
$cards->item(3)->parentNode->removeChild($cards->item(3));
$smallCatalog = $document->saveHTML();
$recurringCatalog = str_replace(array('$120.00', '$150.00', '$180.00'), array('$120.00 per month', '$150.00 per month', '$180.00 per month'), $linkedCatalog);

$verifyMedia = static function (array $result, array $plan, callable $assert, array $options) use ($declaration): void {
    $namespace = $options['block_namespace'] ?? 'custom';
    $assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The catalog composes cleanly.');
    $entities = $declaration($plan, 'product_grids')['payload']['entities'] ?? [];
    $assert(1 === count($entities), 'The catalog declares one grid.');
    $grid = $entities[0];
    $assert(4 === count($grid['items'] ?? array()), 'All four products belong to the grid.');
    $media = array_values(array_filter($grid['item_template']['slots'] ?? array(), static fn (array $slot): bool => preg_match('~^' . $namespace . '/(?:gallery-|responsive-media)~', $slot['block_name']) === 1 || preg_match('~wp:' . $namespace . '/(?:gallery-|responsive-media)~', $grid['items'][0]['slots'][$slot['id']]['markup'] ?? '') === 1));
    $assert(1 === count($media), 'The template has one product media slot: ' . json_encode($media));
    $assert(false === ($media[0]['optional'] ?? false), 'The media slot is required even with different image counts: ' . json_encode($media));
    foreach ($grid['items'] as $item) {
        $markup = $item['slots'][$media[0]['id']]['markup'] ?? '';
        $assert(preg_match('~wp:' . $namespace . '/(?:gallery-|responsive-media)~', $markup) === 1 && str_contains($markup, '{{wordpress-site-plan:asset:'), 'Every product fills the media slot with its own main image: ' . json_encode($item));
    }
    $assert(str_contains($grid['item_template']['block_markup'], 'wp:' . $namespace . '/gallery-') && str_contains($grid['item_template']['block_markup'], '/product-page/silky-oak-board/'), 'The lone single-image card does not displace the representative hover-image card.');
};

// Tab panels that repeat one card shape. Each card tints its own media area,
// one has a badge before its icon-only add button, and the page has more font
// sizes than its scale holds, so the price's 12px is a preset added for blocks.
$tabbedCard = static fn (string $name, string $kind, string $price, string $badge = ''): string => '<article class="item"><div class="media"><div class="blank tint-' . strtolower($name[0]) . '"><span class="note">No photo yet</span></div>'
    . ('' === $badge ? '' : '<span class="flag">' . $badge . '</span>')
    . '<button class="add" aria-label="Add ' . $name . ' to bag"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg></button></div>'
    . '<div class="details"><div><p class="kind">' . $kind . '</p><h3>' . $name . '</h3></div><div class="foot"><span class="price">$' . $price . '</span><span class="unit">each</span></div></div></article>';
$tabbedCards = array(
    'ash-bowl' => $tabbedCard('Ash Bowl', 'Kitchen', '24.00', 'New'),
    'birch-tray' => $tabbedCard('Birch Tray', 'Dining', '36.00'),
    'cedar-cup' => $tabbedCard('Cedar Cup', 'Dining', '18.00'),
);
$tabbedShop = '<!doctype html><html><head><title>Shop</title><style>body{font-size:16px}.lede{font-size:19px}.fine{font-size:14px}.mid{font-size:22px}.large{font-size:26px}.larger{font-size:34px}.largest{font-size:44px}'
    . '.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}.grid[hidden]{display:none}.media{position:relative}.blank{height:200px;background:#ddd}.blank.tint-a{background:#d9d0c0}.blank.tint-b{background:#bdc9b7}.blank.tint-c{background:#b4c7c7}.note{font-size:10px}'
    . '.flag{position:absolute;top:14px;left:14px;padding:6px 8px;font-size:9px;background:#a54;color:#fff}.add{width:35px;height:35px;border:0;display:grid;place-items:center;position:absolute;bottom:14px;right:14px}'
    . '.tag,.kind{font-weight:700;letter-spacing:.18em;margin:0 0 20px;font-size:10px}.kind{margin-bottom:8px;font-size:9px}.foot{display:flex;justify-content:space-between}.price{font-size:12px}</style></head><body><main><h1>Shop</h1><p class="tag">Small goods</p>'
    . '<p class="lede">An introduction that sets the size of the page.</p><p class="fine">A line of smaller text.</p><p class="mid">A line of medium text.</p><p class="large">A line of large text.</p><p class="larger">A line of larger text.</p><p class="largest">A line of the largest text.</p>'
    . '<div role="tablist"><button role="tab" id="t0" aria-controls="p0" aria-selected="true">All</button><button role="tab" id="t1" aria-controls="p1" aria-selected="false">Dining</button></div>'
    . '<div class="grid" role="tabpanel" id="p0" aria-labelledby="t0">' . implode('', $tabbedCards) . '</div>'
    . '<div class="grid" role="tabpanel" id="p1" aria-labelledby="t1" hidden="">' . $tabbedCards['birch-tray'] . $tabbedCards['cedar-cup'] . '</div></main></body></html>';

// Rows: artifact files, compiler options, and the expected product/template contract.
$cases = [
    'script-redrawn cards with optional chips' => [
        ['shop.html' => $chipListing, 'app.js' => $script, 'shop.css' => '.grid>*:not(:last-child){border-bottom:1px solid red}'],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The store composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
            $assert(null !== $declaration($plan, 'products'), 'The products collection is declared.');

            $grids = $declaration($plan, 'product_grids');
            $assert(null !== $grids, 'A generic/product-grids/v1 entity collection is declared beside the products.');
            $entities = $grids['payload']['entities'] ?? array();
            $assert(1 === count($entities) && 'shop.html' === ($entities[0]['source_path'] ?? null), 'Exactly one product grid entity is declared for the shop page.');
            $grid = $entities[0];
            $layout = $grid['collection_layout'] ?? array();
            $assert('contents' === ($layout['wrapper_display'] ?? null) && 3 === count($layout['wrapper_classes'] ?? array()) && isset($layout['wrapper_classes']['collection'], $layout['wrapper_classes']['item'], $layout['wrapper_classes']['items']), 'The collection describes its three transparent transport boxes.');
            $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
            $assert(str_contains($bootstrap, '.blocks-engine-collection-item-transport{display:contents!important'), 'The plan makes the collection transport transparent on the front end and in the editor.');
            $css = implode("\n", array_column($plan['assets'], 'content'));
            $assert(str_contains($css, ':where(.blocks-engine-collection-transport)>:where(.blocks-engine-collection-items-transport)>:where(.blocks-engine-collection-item-transport):not(:last-child)') && str_contains($css, '>:where(.blocks-engine-collection-items-transport)>:where(.blocks-engine-collection-item-transport):not(:last-child)'), 'Source child selectors replay across both selected and inherited collection transports.');

            $binding = $grid['bindings'][0] ?? array();
            $assert('generic/block-binding/v1' === ($binding['schema'] ?? null) && 'commerce_product_grid' === ($binding['role'] ?? null), 'The grid carries a commerce_product_grid block binding.');
            $assert(array('[data-grid]') === ($binding['superseded_runtime_selectors'] ?? null), 'The binding supersedes the script hook that redraws the grid: ' . json_encode($binding['superseded_runtime_selectors'] ?? null));
            $shopPage = current(array_filter($plan['pages'] ?? array(), static fn (array $page): bool => 'shop.html' === ($page['source_path'] ?? null)));
            $assert(str_contains($shopPage['canonical_block_markup'], '<!-- wp:breadcrumbs ') && str_contains($shopPage['canonical_block_markup'], '"separator":"»"'), 'A listing trail also emits Core breadcrumbs with its source separator.');
            $search = (string) ($binding['search_block_markup'] ?? '');
            $assert('' !== $search && 1 === substr_count((string) ($shopPage['canonical_block_markup'] ?? ''), $search), 'The grid anchor appears exactly once in the shop page markup.');
            $assert(str_contains($search, 'Alpha Lamp') && str_contains($search, 'Gamma Rug') && ! str_contains($search, 'Everything we stock.'), 'The anchor covers the cards and nothing outside the grid.');

            $template = $grid['item_template'] ?? array();
            $assert('generic/collection-item-template/v1' === ($template['schema'] ?? null), 'The grid carries a generic item template.');
            $templateMarkup = (string) ($template['block_markup'] ?? '');
            $assert(str_starts_with($templateMarkup, '<!-- wp:') && str_contains($search, $templateMarkup) && str_contains($templateMarkup, 'Dimmable'), 'The template is one card from the page, chosen with its chips present.');

            $slots = array();
            foreach ($template['slots'] ?? array() as $slot) {
                $slots[$slot['role'] . ':' . implode('.', $slot['path'])] = $slot;
            }
            $roles = array_count_values(array_column($template['slots'] ?? array(), 'role'));
            $assert(1 === ($roles['name'] ?? 0) && 1 === ($roles['price'] ?? 0) && 1 === ($roles['add_to_cart'] ?? 0) && 1 === ($roles['description'] ?? 0), 'The name, price, description and add-to-cart leaves are recognized slots: ' . json_encode(array_keys($slots)));
            $chipSlots = array_values(array_filter($template['slots'] ?? array(), static fn (array $slot): bool => 'field' === $slot['role'] && true === ($slot['optional'] ?? false)));
            $assert(2 === count($chipSlots) && true === ($chipSlots[0]['varies_class_name'] ?? false), 'The chips are optional generic fields whose class names vary per item: ' . json_encode($chipSlots));
            $artSlot = array_values(array_filter($template['slots'] ?? array(), static fn (array $slot): bool => 'field' === $slot['role'] && ! isset($slot['optional'])));
            $assert(1 === count($artSlot) && array(0) === $artSlot[0]['path'], 'The varying card art is a required generic field: ' . json_encode($artSlot));

            $items = $grid['items'] ?? array();
            $assert(array('alpha-lamp', 'beta-chair', 'gamma-rug') === array_column($items, 'product'), 'Each item names its product by slug, in grid order: ' . json_encode(array_column($items, 'product')));
            $nameSlot = current(array_filter($template['slots'], static fn (array $slot): bool => 'name' === $slot['role']))['id'];
            $chipSlot = $chipSlots[0]['id'];
            $assert('Beta Chair' === ($items[1]['slots'][$nameSlot]['text'] ?? null), 'An item carries its product name.');
            $assert(! isset($items[1]['slots'][$nameSlot]['markup']), 'A product field slot does not repeat markup the provider fills from product data.');
            $assert('Seats 1' === ($items[1]['slots'][$chipSlot]['text'] ?? null) && str_contains((string) ($items[1]['slots'][$chipSlot]['markup'] ?? ''), 'Seats 1') && str_contains((string) ($items[1]['slots'][$chipSlot]['class_name'] ?? ''), 'tone-b'), 'A generic field carries its text, markup and per-item class.');
            $assert(! isset($items[2]['slots'][$chipSlot]), 'The card without chips has no value for the optional chip slots.');
        },
    ],
    'incompatible card shapes' => [
        ['shop.html' => $mixed, 'app.js' => $script],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $assert(null !== $declaration($plan, 'products'), 'Mixed-shape cards still declare their products.');
            $assert(null === $declaration($plan, 'product_grids'), 'Cards with no shared shape declare no product grid.');
        },
    ],
    'template and slots reference published assets' => [
        ['shop.html' => $assetShop, 'app.js' => $script, 'media/alpha.png' => $png, 'media/beta.png' => $png . 'b', 'media/gamma.png' => $png . 'c'],
        [],
        static function (array $result, array $plan, callable $assert): void {
            $assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The store composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));

            $gridEntities = static function (array $declarations, array $records): array {
                foreach ($declarations as $declaration) {
                    if ('product_grids' !== ($declaration['type'] ?? null)) continue;
                    return RuntimeEntityManifest::SCHEMA === ($declaration['payload']['schema'] ?? null) ? RuntimeEntityManifest::resolve($declaration['payload'], $records) : ($declaration['payload']['entities'] ?? array());
                }
                return array();
            };
            /** Every markup an item template carries: the template card, then each slot value. */
            $templateMarkups = static function (array $grid): array {
                $markups = array((string) ($grid['item_template']['block_markup'] ?? ''));
                foreach ($grid['items'] ?? array() as $item) foreach ($item['slots'] ?? array() as $slot) if (is_string($slot['markup'] ?? null)) $markups[] = $slot['markup'];
                return $markups;
            };
            $imageMarkups = static fn (array $markups): array => array_values(array_filter($markups, static fn (string $markup): bool => str_contains($markup, '<img')));

            $grids = $gridEntities($plan['runtime_declarations'] ?? array(), $plan['runtime_entity_records'] ?? array());
            $assert(1 === count($grids) && is_array($grids[0]['item_template'] ?? null), 'The shop grid is declared with an item template.');
            $canonical = $imageMarkups($templateMarkups($grids[0]));
            // The template card plus one image slot value per product.
            $assert(4 === count($canonical), 'The template card and every product image slot carry an image: ' . count($canonical));
            foreach ($canonical as $markup) {
                $assert(! str_contains($markup, 'src="media/'), 'Canonical item template markup holds no capture-relative media path: ' . $markup);
                $assert(str_contains($markup, WordPressSitePlan::TOKEN_PREFIX), 'Canonical item template markup references media through a declared token: ' . $markup);
            }

            $resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.test/theme'));
            $resolvedGrids = array();
            foreach ($resolved['runtime_entity_resolution'] ?? array() as $resolution) if ('product_grids' === ($resolution['type'] ?? null)) $resolvedGrids = $resolution['entities'];
            if (array() === $resolvedGrids) $resolvedGrids = $gridEntities($resolved['runtime_declarations'] ?? array(), $resolved['runtime_entity_records'] ?? array());
            $assert(1 === count($resolvedGrids), 'The resolved plan carries the product grid.');
            $images = $imageMarkups($templateMarkups($resolvedGrids[0]));
            $assert(4 === count($images), 'The resolved item template keeps every image.');
            foreach (array('alpha', 'beta', 'gamma') as $name) {
                $assert(array() !== array_filter($images, static fn (string $markup): bool => (bool) preg_match('~src="https://example\.test/theme/[^"]*' . $name . '[^"]*\.png"~', $markup)), 'The ' . $name . ' slot image resolves to its published theme asset: ' . json_encode($images));
            }
            foreach ($images as $markup) $assert(! str_contains($markup, WordPressSitePlan::TOKEN_PREFIX) && ! str_contains($markup, 'src="media/'), 'Resolved item template markup holds neither tokens nor capture paths: ' . $markup);
        },
    ],
    'optional row between required fields' => [
        ['shop.html' => $blendShop],
        [],
        static function (array $result, array $plan, callable $assert): void {
            $grid = (current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'product_grids' === ($declaration['type'] ?? null))) ?: array())['payload']['entities'][0] ?? array();
            $assert(4 === count($grid['items'] ?? array()), 'Cards with and without the optional row form one grid: ' . count($grid['items'] ?? array()));

            $slots = $grid['item_template']['slots'] ?? array();
            $byRole = static fn (string $role): array => array_values(array_filter($slots, static fn (array $slot): bool => $role === $slot['role']));
            $assert(1 === count($byRole('price')) && ! isset($byRole('price')[0]['optional']), 'The price is one required slot in every card: ' . json_encode($slots));
            $assert(1 === count($byRole('name')) && 1 === count($byRole('add_to_cart')), 'Name and add-to-cart stay recognized slots: ' . json_encode($slots));
            $priceSlot = $byRole('price')[0]['id'];
            foreach ($grid['items'] as $item) {
                $assert(isset($item['slots'][$priceSlot]), 'Every card fills the price slot: ' . json_encode($item));
            }
            $optional = array_values(array_filter($slots, static fn (array $slot): bool => true === ($slot['optional'] ?? false)));
            $assert(array() !== $optional, 'The blend row is optional: ' . json_encode($slots));
            $betaHasBlend = array() !== array_intersect(array_column($optional, 'id'), array_keys($grid['items'][1]['slots']));
            $assert(! $betaHasBlend, 'A card without the row fills none of its slots.');
            $gammaText = implode(' ', array_column($grid['items'][2]['slots'], 'text'));
            $assert(str_contains($gammaText, 'Moss'), 'A card with the row carries its own chips: ' . $gammaText);
        },
    ],
    'default media namespace' => [
        ['shop.html' => $mediaCatalog],
        [],
        $verifyMedia,
    ],
    'importer media namespace' => [
        ['shop.html' => $mediaCatalog],
        ['block_namespace' => 'ssi-example'],
        $verifyMedia,
    ],
    'lone card with add-to-cart' => [
        ['article.html' => $page($cardWithControl)],
        [],
        static function (array $result, array $plan, callable $assert, array $options, array $files) use ($declaration, $transformer): void {
            $assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The page composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));

            $findings = array_column($transformer->transform($files['article.html'], array())->fallbacks, 'product_count', 'diagnostic_code');
            $assert(1 === ($findings['html_product_grid_fallback'] ?? 0), 'The grid finding carries exactly one product: ' . json_encode($findings));

            $grids = $declaration($plan, 'product_grids');
            $assert(null !== $grids, 'A one-product grid is declared: ' . json_encode(array_column($plan['runtime_declarations'] ?? array(), 'type')));
            $entities = $grids['payload']['entities'] ?? array();
            $assert(1 === count($entities) && 'article.html' === ($entities[0]['source_path'] ?? null), 'Exactly one product grid entity is declared.');
            $grid = $entities[0];

            $items = $grid['items'] ?? array();
            $assert(1 === count($items) && 'widget' === ($items[0]['product'] ?? null), 'The grid declares exactly one product: ' . json_encode($items));

            $template = $grid['item_template'] ?? array();
            $assert('generic/collection-item-template/v1' === ($template['schema'] ?? null), 'The grid carries a generic/collection-item-template/v1 item template.');
            $templateMarkup = (string) ($template['block_markup'] ?? '');
            $assert(str_starts_with($templateMarkup, '<!-- wp:') && str_contains($templateMarkup, 'Widget') && str_contains($templateMarkup, 'Add to Cart'), "The template is the card's final block markup.");
            $roles = array_count_values(array_column($template['slots'] ?? array(), 'role'));
            $assert(1 === ($roles['name'] ?? 0) && 1 === ($roles['price'] ?? 0) && 1 === ($roles['image'] ?? 0) && 1 === ($roles['add_to_cart'] ?? 0), 'The name, price, image and add-to-cart leaves are the named slots, and every other leaf stays a literal: ' . json_encode(array_column($template['slots'] ?? array(), 'role')));
            $nameSlot = current(array_filter($template['slots'], static fn (array $slot): bool => 'name' === $slot['role']))['id'];
            $priceSlot = current(array_filter($template['slots'], static fn (array $slot): bool => 'price' === $slot['role']))['id'];
            $assert('Widget' === ($items[0]['slots'][$nameSlot]['text'] ?? null) && '$65.00' === ($items[0]['slots'][$priceSlot]['text'] ?? null), "The item carries the product's name and price.");

            // The card's add-to-cart control is bound the way every multi-card grid's is.
            $products = array_column($declaration($plan, 'products')['payload']['entities'] ?? array(), null, 'slug');
            $assert(1 === count($products) && 'Widget' === ($products['widget']['name'] ?? null) && '65.00' === ($products['widget']['regular_price'] ?? null), 'The products collection declares the one product: ' . json_encode(array_keys($products)));
            $control = $products['widget']['bindings'][0] ?? array();
            $assert('generic/block-binding/v1' === ($control['schema'] ?? null) && 'commerce_controls' === ($control['role'] ?? null) && str_contains((string) ($control['search_block_markup'] ?? ''), 'Add to Cart'), "The card's add-to-cart control carries a commerce_controls binding: " . json_encode($control));

            $gridBinding = $grid['bindings'][0] ?? array();
            $assert('commerce_product_grid' === ($gridBinding['role'] ?? null), 'The grid carries a commerce_product_grid binding.');
            $pageMarkup = (string) (current(array_filter($plan['pages'] ?? array(), static fn (array $compiledPage): bool => 'article.html' === ($compiledPage['source_path'] ?? null)))['canonical_block_markup'] ?? '');
            $search = (string) ($gridBinding['search_block_markup'] ?? '');
            $assert('' !== $search && 1 === substr_count($pageMarkup, $search) && str_contains($search, 'Widget'), 'The grid anchor appears exactly once in the page markup.');
        },
    ],
    'lone card with schema.org evidence' => [
        ['article.html' => $page($schemaCard)],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $schemaGrid = $declaration($plan, 'product_grids')['payload']['entities'][0] ?? array();
            $assert(1 === count($schemaGrid['items'] ?? array()) && 'generic/collection-item-template/v1' === ($schemaGrid['item_template']['schema'] ?? null), 'A lone schema.org Product card is a one-product grid with an item template: ' . json_encode($schemaGrid));
        },
    ],
    'lone image-only card' => [
        ['article.html' => $page($loneCard)],
        [],
        static function (array $result, array $plan, callable $assert, array $options, array $files) use ($declaration, $transformer): void {
            $assert(null === $declaration($plan, 'product_grids') && null === $declaration($plan, 'products'), 'A lone image-only card declares no grid and no products: ' . json_encode(array_column($plan['runtime_declarations'] ?? array(), 'type')));
            $controlFindings = array_column($transformer->transform($files['article.html'], array())->fallbacks, 'diagnostic_code');
            $assert(! in_array('html_product_grid_fallback', $controlFindings, true), 'A lone image-only card yields no grid finding: ' . json_encode($controlFindings));
        },
    ],
    'locale price with a leading symbol and no-break space' => [
        ['index.html' => $localeShop('€&nbsp;15,00')],
        [],
        $verifyLocalePrice('€ 15,00'),
    ],
    'locale price with a trailing symbol and no-break space' => [
        ['index.html' => $localeShop('15,00&nbsp;€')],
        [],
        $verifyLocalePrice('15,00 €'),
    ],
    'price-on-request card among priced siblings' => [
        $catalogFiles,
        [],
        static function (array $result, array $plan, callable $assert): void {
            $assert(array() !== $plan, "A site plan is produced: " . json_encode($result["source_reports"]["wordpress_site_plan_diagnostics"] ?? array()));
            $products = array();
            foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
                if ('products' === ($declaration['type'] ?? null)) {
                    foreach ($declaration['payload']['entities'] ?? array() as $entity) {
                        $products[$entity['slug']] = $entity;
                    }
                }
            }

            $assert(isset($products['alpha-lamp'], $products['gamma-tray']) && '79.00' === ($products['alpha-lamp']['regular_price'] ?? null), 'Priced cards stay priced products: ' . json_encode(array_keys($products)));
            $assert(isset($products['beta-vase']), 'A price-on-request card of the same kind is a product: ' . json_encode(array_keys($products)));
            $assert(! array_key_exists('regular_price', $products['beta-vase']) && 'Beta Vase' === $products['beta-vase']['name'] && 'Price on request' === ($products['beta-vase']['price_label'] ?? null), 'The price-on-request product keeps its captured label and no invented price: ' . json_encode($products['beta-vase']));
            $assert('/products/beta-vase/' === ($products['beta-vase']['url'] ?? null) && '/media/beta-vase.png' === ($products['beta-vase']['image'] ?? null), 'The price-on-request product keeps its detail route and image: ' . json_encode(array_diff_key($products['beta-vase'], array('bindings' => true))));
            $assert(! isset($products['zeta-note']), 'An unpriced card of another kind is not a product: ' . json_encode(array_keys($products)));

            $grid = (current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'product_grids' === ($declaration['type'] ?? null))) ?: array())['payload']['entities'][0] ?? array();
            $assert(array('alpha-lamp', 'beta-vase', 'gamma-tray', 'delta-bin', 'epsilon-bowl') === array_column($grid['items'] ?? array(), 'product'), 'The grid repeats every card, including the price-on-request one: ' . json_encode(array_column($grid['items'] ?? array(), 'product')));
        },
    ],
    'published detail price overrides card label' => [
        $pricedCatalogFiles,
        [],
        static function (array $result, array $plan, callable $assert): void {
            $beta = array();
            foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
                foreach ('products' === ($declaration['type'] ?? null) ? $declaration['payload']['entities'] : array() as $entity) {
                    if ('beta-vase' === $entity['slug']) $beta = $entity;
                }
            }
            $assert('120.00' === ($beta['regular_price'] ?? null) && ! isset($beta['price_label']), 'A published detail price replaces the label: ' . json_encode(array_diff_key($beta, array('bindings' => true))));
        },
    ],
    'tabbed cards with their own tint and an optional badge' => [
        ['shop.html' => $tabbedShop],
        [],
        static function (array $result, array $plan, callable $assert) use ($declaration): void {
            $unanchored = array_filter($result['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_entity_binding_unanchored' === ($diagnostic['code'] ?? null));
            $assert(array() === $unanchored, 'Every grid binding finds its page markup: ' . json_encode(array_values($unanchored)));
            $grids = $declaration($plan, 'product_grids')['payload']['entities'] ?? array();
            $assert(array(array('ash-bowl', 'birch-tray', 'cedar-cup'), array('birch-tray', 'cedar-cup')) === array_map(static fn (array $grid): array => array_column($grid['items'] ?? array(), 'product'), $grids), 'Each panel declares its own product grid: ' . json_encode(array_column($grids, 'items')));
            $page = (string) ($plan['pages'][0]['canonical_block_markup'] ?? '');
            foreach ($grids as $grid) {
                $binding = $grid['bindings'][0] ?? array();
                $assert('commerce_product_grid' === ($binding['role'] ?? null) && 1 === substr_count($page, (string) ($binding['search_block_markup'] ?? '')), 'The grid binding quotes the page as it is written: ' . json_encode($binding));
                $assert(array() === array_diff(array('name', 'price', 'add_to_cart'), array_column($grid['item_template']['slots'] ?? array(), 'role')), 'Name, price and add button are live in every panel: ' . json_encode($grid['item_template']['slots'] ?? null));
            }

            $slots = $grids[0]['item_template']['slots'];
            $items = array_column($grids[0]['items'], 'slots', 'product');
            $button = array_column($slots, null, 'role')['add_to_cart'];
            $assert(array(0, 2) === $button['path'] && ! isset($button['optional']), 'The add button is one slot on every card, with or without a badge before it: ' . json_encode($slots));
            $byPath = array();
            foreach ($slots as $slot) $byPath[implode('.', $slot['path'])] = $slot;
            $assert(true === ($byPath['0.1']['optional'] ?? null) && str_contains($items['ash-bowl'][$byPath['0.1']['id']]['markup'] ?? '', 'New') && ! isset($items['birch-tray'][$byPath['0.1']['id']]), 'The whole badge belongs to the card that has it, so no other card keeps its empty box: ' . json_encode($slots));
            foreach (array('ash-bowl' => 'tint-a', 'birch-tray' => 'tint-b', 'cedar-cup' => 'tint-c') as $product => $tint) {
                $assert(str_contains($items[$product][$byPath['0.0']['id'] ?? '']['markup'] ?? '', $tint), 'Each card keeps its own tint: ' . json_encode($items[$product]));
            }
        },
    ],
];

$compiler = new ArtifactCompiler();
foreach ($cases as $name => [$files, $options, $verify]) {
    $result = $compiler->compile(['entrypoint' => array_key_first($files), 'files' => $files] + $options)->toArray();
    $verify($result, $result['source_reports']['wordpress_site_plan'] ?? [], $assertFor($name), $options, $files);
}

// Rows: HTML, transformer options, and the expected product identities.
$findingCases = [
    'linked paragraph catalog' => [$linkedCatalog, [], array(
        array('Silky Oak Serving Board', '$120.00', 'silky-oak-serving-board'),
        array('Corwie and Bluegum Cutting & Serving Board', '$150.00', 'corwie-and-bluegum-cutting-serving-board'),
        array('Blugum Chopping Board', '$150.00', 'blugum-chopping-board'),
        array('Bluegum & Tallow Chopping board', '$180.00', 'copy-of-aussy-bush-charcuterie-board'),
    )],
    'small linked comparison' => [$smallCatalog, [], []],
    'linked recurring plans' => [$recurringCatalog, [], []],
];
foreach ($findingCases as $name => [$html, $options, $products]) {
    $assert = $assertFor($name);
    $report = $transformer->transform($html, $options);
    $grids = array_values(array_filter($report->fallbacks, static fn (array $finding): bool => 'html_product_grid_fallback' === ($finding['diagnostic_code'] ?? null)));
    $assert(([] === $products ? 0 : 1) === count($grids), 'Unexpected number of product grid findings: ' . count($grids));
    if ([] === $products) {
        continue;
    }
    $assert(count($products) === ($grids[0]['product_count'] ?? 0), 'The grid reports all four products.');
    foreach ($products as $index => [$title, $price, $slug]) {
        $product = $grids[0]['products'][$index] ?? [];
        $assert($title === ($product['name'] ?? null) && $price === ($product['price'] ?? null)
            && '/media/p.png' === ($product['image']['src'] ?? null)
            && '/product-page/' . $slug . '/index.html' === ($product['url'] ?? null), 'Captured identity for ' . $slug . ': ' . json_encode($product));
    }
}

echo "product-grid-item-templates: ok\n";
