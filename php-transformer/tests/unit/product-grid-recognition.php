<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarationPromotion;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assertFor = static fn (string $name): Closure => static function (bool $condition, string $message) use ($name): void {
    if (! $condition) {
        throw new RuntimeException($name . ': ' . $message);
    }
};

$element = static function (string $html): DOMElement {
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>');
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return $doc->getElementsByTagName('body')->item(0)->firstElementChild;
};

$card = <<<'HTML'
<ul class="grid">
  <li class="columns"><product-card class="product-card">
    <figure class="product-card--featured-image">
      <span class="product-card--badges"><span class="badge">Sale</span></span>
      <a href="/products/pantalon-fausti-marron" title="Pantalón Fausti Marrón"><img src="a.jpg" alt="Pantalón Fausti Marrón"></a>
      <quick-view class="product-card-quickview" data-product-handle="pantalon-fausti-marron"><span>Vista rápida</span></quick-view>
    </figure>
    <div class="product-card-info">
      <a href="/products/pantalon-fausti-marron" title="Pantalón Fausti Marrón" class="product-card-title">Pantalón Fausti Marrón</a>
      <span class="price"><del><span class="amount"><span class="money">$120,900</span></span></del>
        <ins><span class="amount"><span class="money">$48,360</span></span></ins></span>
      <span class="cuotas"> · 6 cuotas sin interés de <span class="money">$8,060</span></span>
    </div>
  </product-card></li>
</ul>
HTML;
$drawer = <<<'HTML'
<div class="side-panel facet-drawer" id="Facet-Drawer" inert="">
  <div class="side-panel-header"><div>
    <h4>FILTRAR <span class="filter-count"><span class="facets__label">0 productos</span></span></h4>
  </div></div>
  <div class="side-panel-content"><form><select name="sort_by">
    <option value="price-ascending">Precio, menor a mayor</option>
  </select></form></div>
  <div class="side-panel-footer"><a href="/collections/x">Borrar</a><button class="button"><span>Aplicar</span></button></div>
</div>
HTML;

// Full document reproduces the document-wrapper false card and lone-ins price.
$regularCard = <<<'HTML'
<li class="columns"><article class="product-card">
  <a href="/products/bolsa-wave-blanco"><img src="b.jpg" alt="Bolsa Wave Blanco"></a>
  <a class="product-card-title" href="/products/bolsa-wave-blanco">Bolsa Wave Blanco</a>
  <span class="price"><ins><span class="amount"><span class="money">$39,000</span></span></ins></span>
  <span class="cuotas"> · 6 cuotas sin interés de <span class="money">$6,500</span></span>
  <span class="cuotas"> · Precio sin impuestos nacionales: <span class="money">$32,231</span></span>
</article></li>
HTML;
$grid = str_replace('<ul class="grid">', '<ul class="grid">' . $regularCard, $card);
// Two cards need authoritative commerce evidence (image-only grids require more repetition).
$grid = str_replace('</li>', '<button>Add to cart</button></li>', $grid);
$identityDocument = '<!doctype html><html><head><meta charset="UTF-8"></head><body class="template-collection"><div id="wrapper">'
    . $drawer . '<aside><a href="/collections/all">Envío desde $200.000</a></aside>' . $grid . '</div></body></html>';
$wrapperHtml = '<div class="template-collection">' . $drawer . '<aside><a href="/collections/all">$200.000</a></aside>' . $grid . '</div>';

$cards = '';
foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $name) {
    $cards .= '<li><a href="/products/' . strtolower($name) . '"><img src="' . strtolower($name)
        . '.jpg" alt=""><h3>' . $name . '</h3></a><span class="price">$10.00</span></li>';
}
$grid = '<ul class="grid">' . $cards . '</ul>';
$lazyMedia = [
    'painted wrapper' => ['<div data-bgset="/m/1_360.webp 360w, /m/1_1080.webp 1080w" style="background-image:url(&quot;/m/1_360.webp&quot;)"><picture><source data-srcset="/cdn/1.png 360w"><img alt="Front"></picture></div>', '/m/1_360.webp'],
    'declared background set' => ['<div data-bgset="/m/2_360.webp 360w, /m/2_1080.webp 1080w"><img alt="Front"></div>', '/m/2_1080.webp'],
    'declared source set' => ['<picture><source data-srcset="/m/3_360.webp 360w, /m/3_720.webp 720w"><img alt="Front"></picture>', '/m/3_720.webp'],
    'placeholder background' => ['<div style="background-image:url(data:image/gif;base64,R0lGODlhAQABAAAAACw=)"><img alt="Front" data-srcset="/m/4.webp 360w"></div>', '/m/4.webp'],
];
$lazyCards = '';
foreach (array_values($lazyMedia) as $i => [$media]) {
    $lazyCards .= '<li><a href="/products/lazy-' . $i . '">' . $media . '<h3>Lazy ' . $i . '</h3></a><span class="price">$10.00</span></li>';
}
$header = '<div class="related-header"><h2>You may also like</h2></div>';
$hostPage = static fn (string $content): string => '<!doctype html><html><head><meta charset="UTF-8"></head><body><a href="/cart/">Cart</a><main><h1>Catalog</h1><section>'
    . $content . '</section></main></body></html>';

$nestedCard = static fn (string $name, string $price): string => '<div class="product"><h1>' . $name
    . '</h1><span class="price">$' . $price . '</span><form><button type="submit">Add to cart</button></form></div>';
$nestedDocument = '<!doctype html><html><head><title>Product notes</title></head><body><main>'
    . '<div class="small-12 columns"><div class="product-grid-container">' . $nestedCard('Alpha Shorts', '30.00') . '</div></div>'
    . '<ul class="grid"><li>' . $nestedCard('Beta Shirt', '40.00') . '</li><li>' . $nestedCard('Gamma Hat', '20.00') . '</li></ul>'
    . '<div class="grid">' . $nestedCard('Delta Socks', '10.00') . '</div>'
    . '</main></body></html>';

$inertGrid = <<<'HTML'
<ul class="grid">
  <li><a href="/products/beta-item"><img src="b.jpg" alt=""><h3>Beta Item</h3></a><span class="price">$24.00</span><button>Add to cart</button></li>
</ul>
HTML;
$template = '<aside class="drawer"><div><template><div>' . $inertGrid . '</div></template></div></aside>';
$mainPage = static fn (string $content): string => '<!doctype html><html><head><title>Catalog</title></head><body><main>' . $content . '</main></body></html>';
$cart = '<section><h3>Order summary</h3><div><span>Subtotal</span><span>$24.00</span></div><div><span>Total</span><span>$24.00</span></div><button>Proceed to checkout</button></section>';

$svg = '<svg role="img" aria-label="Fern" viewBox="0 0 200 200"><path d="M20 180L100 20L180 180Z" fill="green"/></svg>';
$icon = '<svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24"><path d="M0 0L24 24"/></svg>';

$reportFindings = static fn (array $result, string $code): array => array_values(array_filter(
    $result['source_reports']['conversion_report']['fallback_diagnostics'] ?? array(),
    static fn (array $finding): bool => $code === ($finding['diagnostic_code'] ?? null)
));
$entities = static function (array $result, string $type): array {
    $entities = array();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ($type === ($declaration['type'] ?? null)) {
            $entities = array_merge($entities, $declaration['payload']['entities'] ?? array());
        }
    }
    return $entities;
};
$gridFindings = static fn (array $result): array => array_values(array_filter($result['fallbacks'] ?? [], static fn (array $finding): bool => 'html_product_grid_fallback' === ($finding['diagnostic_code'] ?? null)));
$recognizer = new CommerceStructureRecognizer();
$compiler = new ArtifactCompiler();
$transformer = new HtmlTransformer();
$compile = static fn (string $html, array $options): array => $compiler->compile($options + ['entrypoint' => 'index.html', 'files' => ['index.html' => $html]])->toArray();
$transform = static fn (string $html, array $options): array => $transformer->transform($html, $options)->toArray();

$namedCard = static fn (string $title): string => '<article>' . $title . '<span class="price">$10</span><button>Add to cart</button></article>';
// Rows: card HTML and the expected name (or null for rejection).
$nameCases = [
    'schema name precedes heading' => [$namedCard('<h3>Heading</h3><span itemprop="name">Schema title</span>'), 'Schema title'],
    'heading precedes title tokens' => [$namedCard('<div class="title">Link title</div><h3>Heading</h3>'), 'Heading'],
    'most specific title carrier' => [$namedCard('<div class="title">Extra <a class="name">Specific title</a></div>'), 'Specific title'],
    'badge heading rejected as title' => [$namedCard('<h3>Bad <span class="badge">Sale</span></h3><div class="title">Safe title</div>'), 'Safe title'],
    'title wrapper with controls rejected' => [$namedCard('<div class="title">Bad <button>Quick view</button></div>'), null],
    'declared price is actually a count' => ['<article itemscope itemtype="https://schema.org/Product"><h3>Filter</h3><span class="price">0 productos</span></article>', null],
    'one card with distinct product links' => ['<article><h3>Group</h3><span class="price">$10</span><button>Buy</button><a href="/products/one">One</a><a href="/products/two">Two</a></article>', null],
    'wrapper with independent cards but no product URLs' => ['<section><h3>Group</h3><article><h4>One</h4><span class="price">$10</span><button>Buy</button></article><article><h4>Two</h4><span class="price">$20</span><button>Buy</button></article></section>', null],
];
foreach ($nameCases as $name => [$html, $expectedName]) {
    $product = $recognizer->productCardData($element($html));
    $actual = null === $expectedName ? $product : ($product['name'] ?? null);
    $assertFor($name)($expectedName === $actual, 'Unexpected card identity: ' . json_encode($product));
}

$domCases = [
    'facet drawer and descendants' => [
        $drawer,
        static function (DOMElement $drawerElement, callable $assert) use ($recognizer): void {
            $assert(! $recognizer->looksLikePriceText('0 productos'), 'A product count is not a price.');
            $assert(null === $recognizer->productCardData($drawerElement), 'Facet drawer yields no product.');
            foreach ($drawerElement->getElementsByTagName('*') as $candidate) {
                $assert(null === $recognizer->productCardData($candidate), 'No facet-drawer descendant is a product.');
            }
        },
    ],
    'document wrapper and body' => [
        $wrapperHtml,
        static function (DOMElement $wrapper, callable $assert) use ($recognizer): void {
            $assert(null === $recognizer->productCardData($wrapper), 'A multi-product wrapper is not a card, regardless of its first heading.');
            $assert(!$recognizer->isProductGridContainer($wrapper), 'A document wrapper around a grid is not another grid.');
            $wrapper->parentNode->setAttribute('class', 'template-collection');
            $assert(!$recognizer->isProductGridContainer($wrapper->parentNode), 'Body is never a product grid.');
        },
    ],
];
foreach ($domCases as $name => [$html, $verify]) {
    $verify($element($html), $assertFor($name));
}

// Reduced card recognition and promotion use the very same detected product.
$identityCases = [
    'reduced card identity and runtime normalization' => [
        $card,
        static function (array $result, callable $assert): void {
            $products = $result;
            $assert(1 === count($products), 'Reduced card yields exactly one product.');
            $assert('Pantalón Fausti Marrón' === ($products[0]['name'] ?? null), 'Name is the title link, not the image or card wrapper.');
            $assert('pantalon-fausti-marron' === ($products[0]['slug'] ?? null), 'The title link supplies the product URL slug.');
            // Exercise name-derived slugs too, rather than only the URL's ASCII spelling.
            unset($products[0]['slug']);
            // Exercise the owning fallback-to-runtime normalization, not a copied closure.
            $declarations = (new RuntimeDeclarationPromotion())->runtimeDeclarationsFromFallbacks(array(), array(array(
                'diagnostic_code' => 'html_product_grid_fallback',
                'products' => $products,
            )), 'index.html', array(), static fn (): bool => false);
            $entities = array();
            foreach ($declarations as $declaration) {
                if ('products' === ($declaration['type'] ?? null)) $entities = $declaration['payload']['entities'] ?? array();
            }
            $assert(1 === count($entities), 'Exactly one product is declared.');
            $assert('Pantalón Fausti Marrón' === ($entities[0]['name'] ?? null), 'Runtime name is exact.');
            $assert('pantalon-fausti-marron' === ($entities[0]['slug'] ?? null), 'Runtime slug transliterates accented Latin letters.');
            $assert('120900' === ($entities[0]['regular_price'] ?? null), 'Regular price normalizes thousands separators.');
            $assert('48360' === ($entities[0]['sale_price'] ?? null), 'Sale price is the inserted amount, not the installment.');
        },
    ],
];
foreach ($identityCases as $name => [$html, $verify]) {
    $verify($recognizer->productCardsForContainer($element($html)), $assertFor($name));
}

$mediaGrid = static function (string $media) use ($icon): string {
    $cards = '';
    foreach (array('Fern', 'Palm', 'Moss', 'Ivy') as $index => $name) {
        $cards .= '<li><span class="card-cat">' . ($index % 2 ? 'Outdoor' : 'Indoor') . '</span>'
            . '<div class="media">' . $icon . $media . '</div><h3>' . $name . '</h3><span>$20</span>'
            . '<button>Add to cart' . $icon . '</button></li>';
    }
    return '<main><ul>' . $cards . '</ul></main>';
};

// Rows: HTML, transformer options, and expected accessible name and asset source.
$mediaCases = [
    'inline SVG' => [$mediaGrid($svg), [], ['Fern', true]],
    'img priority' => [$mediaGrid($svg . '<img src="fern.jpg" alt="Photo">'), [], ['Photo', false]],
    'SVG title name' => [$mediaGrid(str_replace(' aria-label="Fern"', '', str_replace('<path', '<title>Fern title</title><path', $svg))), [], ['Fern title', true]],
    'icons only' => [$mediaGrid($icon), [], [null, false]],
];
foreach ($mediaCases as $name => [$html, $options, [$alt, $materialized]]) {
    $assert = $assertFor($name);
    $result = $transform($html, $options);
    $findings = $gridFindings($result);
    $assets = array_column($result['assets'] ?? array(), null, 'path');
    $products = $findings[0]['products'] ?? array();
    $assert(4 === count($products), 'four products');
    foreach ($products as $index => $product) {
        $assert(($index % 2 ? 'Outdoor' : 'Indoor') === $product['category'], 'category');
        if (null === $alt) {
            $assert(null === $product['image'], 'decorative icons rejected');
            continue;
        }
        $image = $product['image'];
        $assert($alt === ($image['alt'] ?? null), 'accessible name');
        if (!$materialized) {
            $assert('fern.jpg' === $image['src'], 'img wins');
            continue;
        }
        $assert(1 === preg_match('~^assets/materialized-svg/inline-svg-[a-f0-9]{16}\.svg$~', $image['src']), 'content-addressed path');
        $assert(isset($assets[$image['src']]), 'generated asset present');
        $assert(str_contains($result['serialized_blocks'], 'src="' . $image['src'] . '"'), 'block and evidence share the asset path');
        $assert(!str_contains($assets[$image['src']]['content'], 'onload'), 'sanitized');
    }
}

$verifyHost = static function (array $result, callable $assert) use ($gridFindings): void {
    $plan = $result['source_reports']['wordpress_site_plan'] ?? [];
    $findings = $gridFindings($result);
    $assert(1 === count($findings), 'exactly one product-grid finding.');
    $assert(4 === ($findings[0]['product_count'] ?? null), 'all four cards are recognized.');
    $assert(!in_array('runtime_product_grid_binding_declined', array_column($result['diagnostics'] ?? [], 'code'), true), 'no declined grid binding.');
    $assert('failed' !== ($result['status'] ?? 'failed'), 'compilation succeeds.');
    $canonical = $plan['pages'][0]['canonical_block_markup'] ?? '';
    $declarations = array_column($plan['runtime_declarations'] ?? [], 'payload', 'type');
    $products = $declarations['products']['entities'] ?? [];
    $grids = $declarations['product_grids']['entities'] ?? [];
    $assert(4 === count($products), 'four products are declared.');
    $assert(1 === count($grids), 'the grid is declared.');
    $gridBinding = $grids[0]['bindings'][0] ?? [];
    $gridSearch = $gridBinding['search_block_markup'] ?? '';
    $assert('commerce_product_grid' === ($gridBinding['role'] ?? null), 'declared grid has its own binding.');
    $assert('' !== $gridSearch && 1 === substr_count($canonical, $gridSearch), 'declared grid anchor resolves uniquely.');
    foreach ($products as $product) {
        $binding = $product['bindings'][0] ?? [];
        $search = $binding['search_block_markup'] ?? '';
        $assert('commerce_collection' === ($binding['role'] ?? null), 'product has a collection binding.');
        $assert('' !== $search && 1 === substr_count($canonical, $search), 'collection anchor resolves uniquely.');
        $position = $binding['position'] ?? [];
        $assert('' !== $search && $search === substr($canonical, (int) ($position['offset'] ?? 0), (int) ($position['length'] ?? 0)), 'binding position resolves exactly.');
        $assert(str_starts_with($search, '<!-- wp:group '), 'collection emits its own layout block.');
    }
};

$expectTemplate = static fn (int $expectedGrids, int $expectedTemplates): Closure => static function (array $result, callable $assert) use ($entities, $reportFindings, $expectedGrids, $expectedTemplates): void {
    $grids = $reportFindings($result, 'html_product_grid_fallback');
    $assert($expectedGrids === count($grids), 'only authored grids are reported');
    $assert($expectedGrids === count($reportFindings($result, 'html_commerce_controls_fallback')), 'only authored commerce controls are reported');
    $assert($expectedTemplates === count($reportFindings($result, 'html_template_metadata')), 'template is accounted for exactly once');
    foreach ($grids as $finding) {
        $assert(!str_contains($finding['selector'] ?? '', 'template'), 'no template grid finding');
        $assert(1 === ($finding['product_count'] ?? null), 'grid has exactly one product');
}
    $products = $entities($result, 'products');
    $assert($expectedGrids === count($products), 'only authored products are declared');
    $assert($expectedGrids === count($entities($result, 'product_grids')), 'only authored grids are declared');
    foreach ($products as $product) {
        $assert('Beta Item' === ($product['name'] ?? null) && '24.00' === ($product['regular_price'] ?? null), 'product data is preserved');
}
    $assert(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'runtime_product_grid_binding_declined'), 'no declined grid bindings');
    $assert(!str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'page_owned_collection_anchor_unresolved'), 'no unresolved collection anchors');
};

// Rows: HTML, compiler options, and expected findings and declarations.
$cases = [
    'full document product identity and pricing' => [
        $identityDocument,
        [],
        static function (array $result, callable $assert) use ($entities): void {
            $products = $entities($result, 'products');
            $assert(2 === count($products), 'Full document declares exactly the two grid products.');
            $bySlug = array_column($products, null, 'slug');
            foreach (array(
                'bolsa-wave-blanco' => array('Bolsa Wave Blanco', '39000', null),
                'pantalon-fausti-marron' => array('Pantalón Fausti Marrón', '120900', '48360'),
            ) as $slug => [$name, $price, $sale]) {
                $entity = $bySlug[$slug] ?? array();
                $assert($name === ($entity['name'] ?? null), 'Compiled product name: ' . $slug);
                $assert($price === ($entity['regular_price'] ?? null), 'Compiled regular price: ' . $slug);
                $assert($sale === ($entity['sale_price'] ?? null), 'Compiled sale price: ' . $slug);
            }
            foreach ($products as $entity) {
                $assert(!str_contains(strtolower($entity['name'] ?? ''), 'filtrar'), 'Facet heading never names a product.');
            }
        },
    ],
    'photos a lazy loader has not placed in src' => [
        $hostPage('<ul class="grid">' . $lazyCards . '</ul>'),
        [],
        static function (array $result, callable $assert) use ($entities, $lazyMedia): void {
            $images = array_map(static fn (array $product): string => $product['image'] ?? '', $entities($result, 'products'));
            $assert(array_column($lazyMedia, 1) === $images, 'Each card is a product with its lazy photo, found ' . json_encode($images, JSON_UNESCAPED_SLASHES));
        },
    ],
    'related-items host' => [
        $hostPage('<related-items class="related">' . $header . $grid . '</related-items>'),
        [],
        $verifyHost,
    ],
    'neutral host without grid class' => [
        $hostPage('<catalog-panel>' . $header . str_replace(' class="grid"', '', $grid) . '</catalog-panel>'),
        [],
        $verifyHost,
    ],
    'ordinary container' => [
        $hostPage('<div>' . $header . $grid . '</div>'),
        [],
        $verifyHost,
    ],
    'non-commerce custom element' => [
        $hostPage('<catalog-panel>' . $header . str_replace('<span class="price">$10.00</span>', '', $grid) . '</catalog-panel>'),
        [],
        static function (array $result, callable $assert): void {
            $assert(str_contains($result['serialized_blocks'] ?? '', '<!-- wp:custom/'), 'A safe custom-element host without a product grid still generates its component.');
            $assert(!in_array('html_product_grid_fallback', array_column($result['fallbacks'] ?? [], 'diagnostic_code'), true), 'The non-commerce control has no product-grid finding.');
        },
    ],
    'nested single card with independent sibling grids' => [
        $nestedDocument,
        [],
        static function (array $result, callable $assert) use ($entities, $gridFindings): void {
            $assert('failed' !== $result['status'], 'Compilation succeeds.');
            $findings = $gridFindings($result);
            $assert(3 === count($findings), 'Exactly three grids: inner single-card, two-card control, and sibling single-card.');
            $alpha = array_values(array_filter($findings, static fn (array $finding): bool => in_array('Alpha Shorts', array_column($finding['products'], 'name'), true)));
            $assert(1 === count($alpha), 'Exactly one finding claims Alpha Shorts.');
            $innerSelector = 'main:nth-of-type(1) > div:nth-of-type(1) > div:nth-of-type(1)';
            $assert($innerSelector === ($alpha[0]['container_selector'] ?? null), 'The innermost qualifying container owns Alpha Shorts.');
            $assert($innerSelector . ' > div:nth-of-type(1)' === ($alpha[0]['products'][0]['source_selector'] ?? null), 'The finding identifies the actual product card.');
            $multi = array_values(array_filter($findings, static fn (array $finding): bool => 2 === ($finding['product_count'] ?? null)));
            $assert(1 === count($multi) && ['Beta Shirt', 'Gamma Hat'] === array_column($multi[0]['products'] ?? [], 'name'), 'The separate two-card list is unchanged.');
            $delta = array_values(array_filter($findings, static fn (array $finding): bool => ['Delta Socks'] === array_column($finding['products'], 'name')));
            $assert(1 === count($delta), 'A sibling single-card grid remains independent.');
            $grids = $entities($result, 'product_grids');
            $assert(3 === count($grids), 'Exactly three product grids are declared.');
            $items = array_map(static fn (array $grid): array => array_column($grid['items'] ?? [], 'product'), $grids);
            usort($items, static fn (array $a, array $b): int => strcmp($a[0] ?? '', $b[0] ?? ''));
            $assert([['alpha-shorts'], ['beta-shirt', 'gamma-hat'], ['delta-socks']] === $items, 'Declared grids claim each product exactly once, preserving the controls.');
            foreach ($grids as $grid) {
                $assert('commerce_product_grid' === ($grid['bindings'][0]['role'] ?? null), 'Each declared grid has a commerce grid binding.');
                $assert('generic/collection-item-template/v1' === ($grid['item_template']['schema'] ?? null), 'Each grid retains its item template.');
            }
            $products = $entities($result, 'products');
            $assert(4 === count($products), 'Exactly four products are declared.');
            $bySlug = array_column($products, null, 'slug');
            foreach (['alpha-shorts' => ['Alpha Shorts', '30.00'], 'beta-shirt' => ['Beta Shirt', '40.00'], 'gamma-hat' => ['Gamma Hat', '20.00'], 'delta-socks' => ['Delta Socks', '10.00']] as $slug => [$name, $price]) {
                $assert($name === ($bySlug[$slug]['name'] ?? null) && $price === ($bySlug[$slug]['regular_price'] ?? null), 'Declared product name and price: ' . $slug);
            }
        },
    ],
    'plain and template' => [
        $mainPage($inertGrid . $template),
        [],
        $expectTemplate(1, 1),
    ],
    'template only' => [
        $mainPage($template),
        [],
        $expectTemplate(0, 1),
    ],
    'plain only' => [
        $mainPage($inertGrid),
        [],
        $expectTemplate(1, 0),
    ],
    'hidden but authored drawer' => [
        $mainPage('<aside hidden aria-hidden="true">' . $inertGrid . '</aside>'),
        [],
        $expectTemplate(1, 0),
    ],
    'authored cart and cart template' => [
        $mainPage($inertGrid . $cart . '<template><div>' . $cart . '</div></template>'),
        [],
        static function (array $result, callable $assert) use ($entities, $reportFindings): void {
            $assert(1 === count($reportFindings($result, 'html_cart_view_fallback')), 'Only the authored cart view is reported');
            $assert(1 === count($entities($result, 'carts')), 'Only the authored cart is declared');
            $assert(1 === count($reportFindings($result, 'html_template_metadata')), 'Cart template is accounted for exactly once');
        },
    ],
];

foreach ($cases as $name => [$html, $options, $verify]) {
    $verify($compile($html, $options), $assertFor($name));
}

echo "product-grid-recognition: ok\n";
