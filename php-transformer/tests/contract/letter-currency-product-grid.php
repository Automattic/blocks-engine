<?php

declare(strict_types=1);

// A shop whose cards are links with paragraph names becomes products with
// numeric prices and the currency its letters name.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$products = static function (array $prices, string $photo = '<img src="/media/%s.jpg" alt="%s" width="80" height="60">'): array {
    $cards = '';
    // Two more cards repeat the last price: photos alone need four cards.
    foreach (array_pad($prices, 4, end($prices)) as $index => $price) {
        $name = 'Item ' . chr(65 + $index);
        $cards .= '<a class="card" href="/product/item-' . $index . '/">' . sprintf($photo, $index, $name) . '<div><p>Maker</p><p>' . $name . '</p><p>' . $price . '</p></div></a>';
    }
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<main><h1>Shop</h1><div class="grid">' . $cards . '</div></main>',
        'product/item-0/index.html' => '<main><h1>Item A</h1><button>Add to cart</button></main>',
    )))->toArray();
    $found = array();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] as $declaration) {
        if ('products' !== ($declaration['type'] ?? '')) continue;
        foreach ($declaration['payload']['entities'] as $product) {
            $found[] = trim($product['name'] . ' ' . ($product['regular_price'] ?? '') . ' ' . ($product['currency'] ?? ''));
        }
    }
    return array_slice($found, 0, 2);
};

$cases = array(
    'letter before, spaces between thousands' => array(array("R 3\u{a0}499,00", "R 48\u{a0}999,00"), array('Item A 3499.00 ZAR', 'Item B 48999.00 ZAR')),
    'letters after' => array(array('1 249 kr', '80 kr'), array('Item A 1249', 'Item B 80')),
    'symbol after' => array(array('1.249,50 zł', '80,00 zł'), array('Item A 1249.50 PLN', 'Item B 80.00 PLN')),
    'symbol ending in a period' => array(array('Fr. 48.50', 'Fr. 9.90'), array('Item A 48.50 CHF', 'Item B 9.90 CHF')),
    'currency code' => array(array('SGD 1,200.00', 'SGD 85.00'), array('Item A 1200.00 SGD', 'Item B 85.00 SGD')),
    'currency sign, spaces between thousands' => array(array('$3 499,00', '$48 999,00'), array('Item A 3499.00', 'Item B 48999.00')),
    'letters on one card only' => array(array('R 3 499,00', 'Ask us'), array()),
    'other letters' => array(array('Level 3', 'Level 4'), array()),
);
foreach ($cases as $name => [$prices, $expected]) {
    $actual = $products($prices);
    if ($expected !== $actual) throw new RuntimeException($name . ': ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
}
if (array() !== $products(array('R 3 499,00', 'R 48 999,00'), '<b>%s %s</b>')) throw new RuntimeException('Letters beside amounts without photos are not a shop.');

// A product page shows its price once, so the page's own heading and cart
// button vouch for the letters, and a card that links to the page proves it. A
// product listed on two pages still has one detail page.
$card = static fn (string $slug, string $name, string $price): string => '<a class="card" href="/product/' . $slug . '/"><img src="/media/' . $slug . '.jpg" alt="' . $name . '" width="80" height="60"><div><p>Maker</p><p>' . $name . '</p><p>' . $price . '</p></div></a>';
$cards = $card('cap', 'Cap', 'R 3 499,00') . $card('mug', 'Mug', 'R 48 999,00') . $card('pen', 'Pen', 'R 80,00') . $card('bag', 'Bag', 'R 90,00');
$page = static fn (string $name): string => '<main><div class="detail"><h1>' . $name . '</h1><p>R 3 499,00</p><div><button>Add to cart</button><a href="/fit/">Book</a></div></div></main>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main><h1>Shop</h1><div class="grid">' . $cards . '</div></main>',
    'sale/index.html' => '<main><h1>Sale</h1><div class="grid">' . $cards . '</div></main>',
    'product/cap/index.html' => $page('Cap'),
    'visit/index.html' => $page('Visit us'),
)))->toArray();
$placements = array();
foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] as $declaration) {
    foreach ('products' === ($declaration['type'] ?? '') ? $declaration['payload']['entities'] : array() as $product) {
        foreach ($product['bindings'] ?? array() as $binding) if ('commerce_add_to_cart_form' === $binding['role']) $placements[] = $product['slug'] . ' ' . $binding['source_path'];
    }
}
if (array('cap product/cap/index.html') !== $placements) throw new RuntimeException('product page purchase: ' . json_encode($placements));
// Rows named by plain text are a list, not one product named by their heading.
$rows = '';
foreach (array('Mini A' => '$10.90', 'Mini B' => '$11.90', 'Mini C' => '$12.90') as $name => $price) {
    $rows .= '<div class="flex row"><div><img src="/media/' . $name . '.jpg" alt="' . $name . '"></div><div><span>' . $name . '</span><span>' . $price . '</span><button type="button">Add to Order</button></div></div>';
}
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<main><h1>Menu</h1><section class="grid"><div><h2>Combo Menus</h2>' . $rows . '</div></section></main>',
)))->toArray();
if (in_array('products', array_column($result['source_reports']['wordpress_site_plan']['runtime_declarations'], 'type'), true)) throw new RuntimeException('A menu section became one product.');
echo "letter-currency-product-grid ok\n";
