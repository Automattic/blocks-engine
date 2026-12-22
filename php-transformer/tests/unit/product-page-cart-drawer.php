<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$schema = '<head><script type="application/ld+json">{"@type":"Product","name":"Lamp","offers":{"price":"40.00","priceCurrency":"USD"}}</script></head>';
$header = '<h2>Cart</h2><button id="close-cart">Close</button>';
$summary = '<p>Subtotal $0.00</p><button>Checkout</button>';
foreach (array(
    'shared anchor' => '<div>' . $header . '</div><div>' . $summary . '</div>',
    'nested checkout' => $header . '<div><h3>Order</h3>' . $summary . '</div>',
) as $case => $contents) {
    $html = $schema . '<aside id="cart-drawer">' . $contents . '</aside>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'product.html', 'files' => array('product.html' => $html)))->toArray();
    $roles = array();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        foreach ($declaration['payload']['entities'] ?? array() as $entity) {
            foreach ($entity['bindings'] ?? array() as $binding) {
                $roles[] = $binding['role'];
            }
        }
    }
    if (array('commerce_cart') !== $roles) {
        throw new RuntimeException("$case should bind only the cart drawer: " . json_encode(array($result['status'], $roles)));
    }
}
echo "product-page-cart-drawer: ok\n";
