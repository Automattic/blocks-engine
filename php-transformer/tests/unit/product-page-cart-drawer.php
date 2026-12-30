<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$schema = '<head><script type="application/ld+json">{"@type":"Product","name":"Lamp","offers":{"price":"40.00","priceCurrency":"USD"}}</script></head>';
$header = '<h2>Cart</h2><button id="close-cart">Close</button>';
$summary = '<p>Subtotal $0.00</p><button>Checkout</button>';
$product = '<div class="product"><h1>Lamp</h1><p class="price">$40.00</p><button>Add to cart</button></div>';
$drawer = '<div class="cart-drawer" hidden><h2>Cart</h2>' . $summary . '</div>';
foreach (array(
    'shared anchor' => array('<aside id="cart-drawer"><div>' . $header . '</div><div>' . $summary . '</div></aside>', array('commerce_cart')),
    'nested checkout' => array('<aside id="cart-drawer">' . $header . '<div><h3>Order</h3>' . $summary . '</div></aside>', array('commerce_cart')),
    'shared boundary' => array('<main>' . $product . $drawer . '</main>', array('commerce_add_to_cart_form', 'commerce_cart')),
    'localized product' => array('<main>' . str_replace('Add to cart', 'In den Warenkorb', $product) . $drawer . '</main>', array('commerce_add_to_cart_form', 'commerce_cart')),
    'drawer note' => array('<aside id="cart-drawer"><div><h2>Cart</h2><button>Add order note to cart</button></div><div>' . $summary . '</div></aside>', array('commerce_cart')),
    'product total' => array('<main><div class="product-cart"><h1>Lamp</h1><p class="price">$40.00</p><div><span>Total</span><span>$40.00</span></div><button>Add to cart</button></div>' . $drawer . '</main>', array('commerce_add_to_cart_form', 'commerce_cart')),
    'declined cart' => array('<div id="app"><header>Shop</header><main>' . $product . '</main>' . $drawer . '</div><script>document.getElementById("app").classList.add("ready");</script>', array('commerce_add_to_cart_form')),
) as $case => [$contents, $expected]) {
    $html = $schema . $contents;
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'product.html', 'files' => array('product.html' => $html)))->toArray();
    $roles = array();
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        foreach ($declaration['payload']['entities'] ?? array() as $entity) {
            foreach ($entity['bindings'] ?? array() as $binding) {
                $roles[] = $binding['role'];
            }
        }
    }
    sort($roles);
    if ($expected !== $roles) {
        throw new RuntimeException("$case unexpected bindings: " . json_encode(array($result['status'], $roles)));
    }
}
echo "product-page-cart-drawer: ok\n";
