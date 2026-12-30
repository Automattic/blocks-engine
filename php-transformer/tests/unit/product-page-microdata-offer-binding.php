<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
// A detail page can name its product in JSON-LD and state the price only in
// microdata. Its add-to-cart form still belongs to that product.
$schema = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Garden Hose (20 m)","sku":"GH-20","description":"A long hose."%s}</script>';
$offer = static fn (string $price, string $extra = ''): string => '<div itemprop="offers" itemscope itemtype="http://schema.org/Offer"><meta itemprop="priceCurrency" content="AUD"><meta itemprop="price" content="' . $price . '"><link itemprop="availability" href="http://schema.org/InStock">' . $extra . '</div>';
$item = static fn (string $device, string $offers, string $name = 'Garden Hose (20 m)'): string => '<div class="' . $device . '"><div itemscope itemtype="http://schema.org/Product"><h1 itemprop="name">' . $name . '</h1><link itemprop="url" href="https://example.test/tools/garden-hose">' . $offers
    . '<p>$80.00</p><form id="buy-' . $device . '" action="/Basket/AddItemForm" method="post"><input type="text" name="Quantity" value="1"><input type="hidden" name="ProductId" value="77"><button type="submit">Add to Cart</button></form></div></div>';
$compile = static function (string $body, string $jsonLdOffer = '') use ($schema): array {
    $html = '<!doctype html><html><head><title>Garden Hose</title>' . sprintf($schema, $jsonLdOffer) . '</head><body><main>' . $body . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><title>Home</title><main><h1>Home</h1></main>',
        'tools/garden-hose/index.html' => $html,
    )))->toArray();
    $entities = array('products' => array(), 'forms' => array());
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if (isset($entities[$declaration['type'] ?? ''])) $entities[$declaration['type']] = $declaration['payload']['entities'];
    }
    $markup = array_column($result['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup', 'source_path');
    return array($entities, $markup['tools/garden-hose/index.html'] ?? '');
};

list($entities, $markup) = $compile($item('desktop', $offer('80.0000')) . $item('mobile', $offer('80.0000')));
$assert(1 === count($entities['products']), 'The page declares its product, got ' . count($entities['products']) . '.');
$product = $entities['products'][0];
$assert('garden-hose' === $product['slug'] && 'Garden Hose (20 m)' === $product['name'], 'The product keeps its name and stated route: ' . json_encode($product['slug']));
$assert('80.00' === $product['regular_price'], 'A machine-readable price keeps its decimal point: ' . $product['regular_price']);
$assert('AUD' === $product['currency'] && 'instock' === $product['stock_status'], 'The offer states currency and stock.');
$bindings = array_values(array_filter($product['bindings'] ?? array(), static fn (array $binding): bool => 'commerce_add_to_cart_form' === $binding['role']));
$assert(2 === count($bindings), 'Each device copy is bound to the product, got ' . count($bindings) . '.');
foreach ($bindings as $binding) {
    $assert('tools/garden-hose/index.html' === $binding['source_path'] && str_contains($markup, $binding['search_block_markup']), 'The binding names a placement on its page.');
}
$assert($bindings[0]['search_block_markup'] !== $bindings[1]['search_block_markup'], 'The device copies are distinct placements.');
$assert(array() === $entities['forms'], 'No form provider competes for the purchase form.');

// A price JSON-LD declares itself is not replaced.
list($entities) = $compile($item('desktop', $offer('75.00')), ',"offers":{"@type":"Offer","price":"80.00","priceCurrency":"USD"}');
$assert('80.00' === $entities['products'][0]['regular_price'] && 'USD' === $entities['products'][0]['currency'], 'The JSON-LD offer wins.');

// Without one agreed price for this product, nothing is guessed.
$unclear = array(
    'different prices' => $item('desktop', $offer('80.00')) . $item('mobile', $offer('90.00')),
    'another product' => $item('desktop', $offer('80.00'), 'Watering Can'),
    'price specification' => $item('desktop', $offer('80.00', '<div itemprop="priceSpecification" itemscope itemtype="http://schema.org/UnitPriceSpecification"><meta itemprop="unitCode" content="MTR"></div>')),
    'no offer' => $item('desktop', ''),
);
foreach ($unclear as $case => $body) {
    list($entities) = $compile($body);
    $assert(array() === $entities['products'], $case . ': no product is declared.');
}
echo "product-page-microdata-offer-binding: ok\n";
