<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$schema = '<head><script type="application/ld+json">{"@type":"Product","name":"Lamp","url":"https://example.org/product.html","offers":{"price":"40.00","priceCurrency":"USD"}}</script></head>';
$button = '<button type="button" data-add-cart="lamp">Ajouter</button>';
$detail = static fn (string $action): string => $schema . '<main><div style="display:grid"><div>Gallery</div><section><h1>Lamp</h1><p>$40.00</p>' . $action . '</section></div></main>';
foreach (array($button, '<div>' . $button . '</div>') as $action) {
    $html = $detail($action);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'product.html', 'files' => array('product.html' => $html)))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    if (empty($plan['pages'][0]['whole_page_candidates'])) {
        throw new RuntimeException('Expected a product page handoff for ' . $action);
    }
}

$card = '<article data-id="item-1"><h2><a href="/product.html">Lamp</a></h2><p>$40.00</p><button data-add-cart="item-1">Ajouter</button></article>';
$grid = static fn (string $first): string => '<main><div style="display:grid">' . $first
    . str_replace(array('item-1', 'product.html', 'Lamp'), array('item-2', 'other.html', 'Chair'), $first) . '</div></main>';
$catalog = $grid($card);
$plain = static fn (string $buttons): string => '<main><div><div>Gallery</div><section><h1>Lamp</h1><p>$40.00</p>' . $buttons . '</section></div></main>';
$buy = static fn (string $key): string => '<button data-add-cart="' . $key . '">Buy</button>';
$drawer = '<aside id="cart-drawer"><h2>Cart</h2><div><h3>Lamp</h3><p>$40.00</p><button data-add-cart="lamp">+</button></div><p>Subtotal $40.00</p><button>Checkout</button></aside>';
$translated = str_replace(array('Lamp', 'product.html'), array('Lampe', 'lampe.html'), $schema);
$sku = static fn (string $html): string => str_replace('"@type":"Product"', '"@type":"Product","sku":"shared"', $html);
$localized = static fn (string $key): string => str_replace('data-add-cart="lamp"', 'data-add-cart="' . $key . '"', $button);
$mini = '<div><span>Panier</span><button data-add-cart="lamp">+</button></div>';
$stepper = '<div><button data-add-cart="lamp"><span>Diminuer</span></button><input type="number" value="1"><button data-add-cart="lamp"><span>Augmenter</span></button></div>';
$cardWithStepper = str_replace('<button', str_replace('lamp', 'item-1', $stepper) . '<button', $card);
$cases = array(
    'catalog only' => array($catalog, '<main>Home</main>', array()),
    'catalog stepper' => array($grid($cardWithStepper), '<main>Home</main>', array()),
    'wrapped secondary' => array('', $schema . $plain($buy('lamp') . '<div><button data-add-cart="lamp">Favoris</button></div>'), array('product')),
    'sticky before detail' => array('', $schema . '<div><div><span>Lamp</span>' . $button . '</div>' . $plain($button) . '</div>', array('product')),
    'worded quantity controls' => array('', $schema . $plain($stepper . $button), array()),
    'leading flag' => array('', $schema . $plain('<button data-add-to-cart>Buy it now</button>' . $buy('123')), array('product')),
    'other product quantity' => array('', $schema . $plain($buy('lamp') . str_replace('lamp', 'chair', $mini)), array('product')),
    'quantity before purchase' => array('', $schema . $plain($mini . $button), array('product')),
    'secondary flag' => array('', $schema . $plain($buy('123') . '<button data-add-to-cart>Buy it now</button>'), array('product')),
    'alternate catalog URL' => array(str_replace('/product.html', '/collections/product.html', $catalog), $schema . $plain($buy('item-1')), array('product')),
    'shared flag on other pages' => array(str_replace(array('item-1', 'item-2', '/product.html'), array('true', 'true', '/third.html'), $catalog), $schema . $plain($buy('true')), array('product')),
    'shared flag' => array(str_replace(array('item-1', 'item-2'), 'true', $catalog), $schema . $plain($buy('true')), array('product')),
    'canonical permalink' => array('', str_replace('/product.html', '/products/lamp', $schema) . $plain($buy('123')), array('lamp')),
    'translated drawer' => array('', $schema . $plain($button) . str_replace(array('cart-drawer', 'Cart', 'Subtotal', 'Checkout'), array('panier', 'Panier', 'Sous-total', 'Commander'), $drawer), array('product')),
    'independent translations' => array($catalog, $detail($localized('item-1')), array('lampe', 'product'), array(
        'fr.html' => str_replace(array('Lamp', '/product.html', 'item-2', '/other.html'), array('Lampe', '/lampe.html', 'item-3', '/chaise.html'), $catalog),
        'lampe.html' => $translated . str_replace('Lamp', 'Lampe', $plain($localized('item-1'))),
    )),
    'catalog match' => array($catalog, $detail($localized('item-1')), array('product')),
    'copied schema' => array($catalog, str_replace('/product.html', '/other.html', $detail($localized('item-1'))), array()),
    'stale action' => array($catalog, $detail($localized('item-2')), array()),
    'unknown action' => array($catalog, $detail($localized('unknown')), array()),
    'unknown key in detail grid' => array($catalog, $detail($buy('unknown')), array()),
    'adjacent different products' => array($catalog, $detail($buy('item-1') . $buy('item-2')), array()),
    'one route for different keys' => array(str_replace('/other.html', '/product.html', $catalog), $detail($localized('item-2')), array()),
    'flag on established action' => array('', $schema . $plain('<button data-add-to-cart>Add to cart</button>'), array('product')),
    'opaque established action' => array('', $schema . $plain($buy('12345')), array('product')),
    'drawer quantity' => array('', $schema . $plain('<button data-add-cart="lamp">Add to cart</button>') . $drawer, array('product')),
    'copied name without URL' => array('', str_replace(array(',"url":"https://example.org/product.html"', '<h1>Lamp'), array('', '<h1>Chair'), $detail($button)), array()),
    'translated placements' => array($catalog, $sku($detail($localized('item-1'))), array('lampe', 'lampe'), array(
        'fr.html' => str_replace(array('Lamp', '/product.html', 'item-2', '/other.html'), array('Lampe', '/lampe.html', 'item-3', '/chaise.html'), $catalog),
        'lampe.html' => $sku($translated) . str_replace('Lamp', 'Lampe', $plain($localized('item-1'))),
    )),
);
foreach ($cases as $case => $fixture) {
    [$home, $page, $expected] = $fixture;
    $files = array('index.html' => $home ?: '<main>Home</main>', 'product.html' => $page) + ($fixture[3] ?? array());
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? throw new RuntimeException("$case failed to compile.");
    $products = array();
    $roles = array();
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        foreach ($declaration['payload']['entities'] ?? array() as $entity) {
            foreach ($entity['bindings'] ?? array() as $binding) {
                $roles[] = $binding['role'];
                if ('commerce_add_to_cart_form' === $binding['role']) {
                    $products[] = $entity['slug'];
                    if (str_contains($binding['search_block_markup'], '>+</button>')) throw new RuntimeException('Drawer quantity bound as purchase.');
                }
            }
        }
    }
    if ($expected !== $products) throw new RuntimeException("$case unexpected bindings " . json_encode($products));
    if ('catalog only' === $case && 2 !== (array_count_values($roles)['commerce_controls'] ?? 0)) throw new RuntimeException('Expected both catalog controls.');
    if ('catalog stepper' === $case && in_array('commerce_controls', $roles, true)) throw new RuntimeException('Catalog quantity bound as purchase.');
    if ('drawer quantity' === $case && !in_array('commerce_cart', $roles, true)) throw new RuntimeException('Lost the cart drawer.');
}
echo "product-page-cart-action: ok\n";
