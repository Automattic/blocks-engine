<?php
declare(strict_types=1);

/** A Product under `WebPage.mainEntity` keeps one identity whatever the spelling of its route segments (#5417). */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (mixed $expected, mixed $actual, string $message) use (&$failures): void {
    if ($expected === $actual) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual) . PHP_EOL);
};
$product = static fn (string $name, array $extra = array()): array => array('@type' => 'Product', 'name' => $name, 'offers' => array('@type' => 'Offer', 'price' => '20', 'priceCurrency' => 'USD')) + $extra;
$page = static fn (string $name, array $schema, string $language = 'en', string $head = ''): string => '<html lang="' . $language . '"><head><title>' . $name . '</title>' . $head
    . '<script type="application/ld+json">' . json_encode($schema) . '</script></head><body><main><section class="product"><img src="/a.jpg" alt="' . $name . '"><h1>' . $name . '</h1><p class="price">$20.00</p><button type="button" class="cart-button">Add to cart</button></section></main></body></html>';
$home = '<html lang="en"><head><title>Home</title></head><body><main><h1>Home</h1><p>Workshops.</p></main></body></html>';
/** @return array{0:array<string,array<string,mixed>>,1:list<string>} Products by slug, and the product each grid item names. */
$compile = static function (array $files, string $root = ''): array {
    $rooted = array();
    foreach ($files as $path => $content) $rooted[$root . $path] = $content;
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => $root . 'index.html', 'files' => $rooted))->toArray();
    $products = $items = array();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) $products = array_column($declaration['payload']['entities'], null, 'slug');
        if ('product_grids' !== ($declaration['type'] ?? null)) continue;
        foreach ($declaration['payload']['entities'] as $grid) $items = array_merge($items, array_column($grid['items'] ?? array(), 'product'));
    }
    ksort($products, SORT_STRING);
    return array($products, $items);
};

// Each detail page declares its own product, whichever node carries it.
$wrappers = array(
    'top level' => static fn (array $node): array => $node,
    'WebPage' => static fn (array $node): array => array('@type' => 'WebPage', 'mainEntity' => $node),
    'ItemPage list' => static fn (array $node): array => array('@type' => 'ItemPage', 'mainEntity' => array($node)),
    '@graph' => static fn (array $node): array => array('@graph' => array(array('@type' => 'WebPage', 'mainEntity' => $node))),
);
foreach ($wrappers as $wrapper => $wrap) {
    foreach (array('item/first/abc123', 'item/first/ABC123', 'item/first-/ABC123') as $route) {
        [$products] = $compile(array(
            'index.html' => $home,
            $route . '/index.html' => $page('First Thing', $wrap($product('First Thing', array('@id' => 'https://shop.example/' . $route . '#product')))),
            'item/second/DEF456/index.html' => $page('Second Thing', $wrap($product('Second Thing'))),
        ));
        $assert(array('first-thing', 'second-thing'), array_keys($products), $wrapper . ' ' . $route . ' declares both products');
        $assert(2, count(array_column($products, 'whole_page_candidate')), $wrapper . ' ' . $route . ' hands off both detail pages');
    }
}

// Language alternates and listing cards name the same route as the page.
foreach (array('', 'site/') as $root) {
    foreach (array(
        'lowercase' => array('item/first/abc', 'fr/item/premier/xyz'),
        'uppercase' => array('item/first/ABC', 'fr/item/premier/XYZ'),
        'trailing dash' => array('item/first-/abc', 'fr/item/premier-/xyz'),
    ) as $spelling => [$english, $french]) {
        $alternates = '<link rel="alternate" hreflang="x-default" href="/' . $english . '"><link rel="alternate" hreflang="en" href="/' . $english . '"><link rel="alternate" hreflang="fr" href="/' . $french . '">';
        $detail = static fn (string $name, string $route, string $language, string $head): string => $page($name, $wrappers['WebPage']($product($name, array('url' => 'https://shop.example/' . $route))), $language, $head);
        $listing = '<html><head><title>Catalog</title></head><body><main><h1>Catalog</h1><div style="display:grid"><article><h2>Premier Truc</h2><img src="/a.jpg" alt="Premier Truc"><p>$20.00</p><a href="/' . $french . '">View</a><button>Add to Cart</button></article></div></main></body></html>';
        $files = array('index.html' => $listing, $english . '/index.html' => $detail('First Thing', $english, 'en', $alternates), $french . '/index.html' => $detail('Premier Truc', $french, 'fr', $alternates));
        $label = $root . ' ' . $spelling;
        [$products, $items] = $compile($files, $root);
        $assert(array('abc'), array_keys($products), $label . ' translations are one product');
        $assert('Premier Truc', $products['abc']['translations']['fr']['name'] ?? null, $label . ' keeps the translated name');
        $assert('https://shop.example/' . $english, $products['abc']['url'] ?? null, $label . ' keeps the source URL');
        $assert(array('abc'), $items, $label . ' card names the merged product');

        // Without alternates nothing says the two pages are one product.
        [$products] = $compile(str_replace($alternates, '', $files), $root);
        $assert(array('abc', 'xyz'), array_keys($products), $label . ' unlinked pages stay separate');
    }
}

// A page about two products is not either one's detail page.
[$products] = $compile(array('index.html' => $home, 'item/pair/ABC123/index.html' => $page('Pair', array('@type' => 'WebPage', 'mainEntity' => array($product('First Thing'), $product('Second Thing'))))));
$assert(array('first-thing', 'second-thing'), array_keys($products), 'Two products on one page are both declared');
$assert(array(), array_column($products, 'whole_page_candidate'), 'Two products on one page yield no candidate');

if ($failures > 0) exit(1);
echo "schema-product-main-entity-route: ok\n";
