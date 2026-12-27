<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A cart page is usually captured with nothing in the cart: no line items,
// totals or checkout control. Without a cart binding the store's own cart page
// says "empty" forever, whatever the visitor adds.
$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$catalog = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid">' . implode('', array_map(static fn (string $name): string => '<article><h3>' . $name . '</h3><span>$10.00</span><button data-add-to-cart>Add to cart</button></article>', array('Alpha', 'Beta', 'Gamma'))) . '</div></main></body></html>';
$view = static fn (string $title = '<h1>My Cart</h1>', string $message = '<p>Your cart is empty.</p>', string $class = 'cart-items'): string => '<div class="view"><div class="' . $class . '">' . $title . $message . '<div><a href="/index.html">Continue shopping</a></div></div></div>';
$totals = '<div class="cart-totals"><div><span>Subtotal</span><span>$10.00</span></div><div><span>Total</span><span>$10.00</span></div><a href="/checkout">Checkout</a></div>';
$linked = static fn (string $current, string $body): string => '<header><nav><a href="/index.html">Shop</a><a href="/cart/index.html"' . $current . '>Cart <span>(0)</span></a></nav></header><main><section><p>Cart</p><h1>Your selection</h1></section>' . $body . '</main>';
$plain = '<div class="mx-auto"><p class="muted">Your cart is empty. <a href="/index.html">Start shopping</a></p></div>';
foreach (array(
    'current cart link' => array($linked(' aria-current="page"', $plain), 1),
    'cart link on another page' => array($linked('', $plain), 0),
    'current cart link without a message' => array($linked(' aria-current="page"', '<p>Delivery takes <b>two</b> days.</p>'), 0),
    'no main landmark' => array($view(), 1),
    'inside main' => array('<main>' . $view() . '</main>', 1),
    'basket wording' => array($view('<h1>Shopping basket</h1>', '<div><span>Your basket is currently empty</span></div>', 'basket'), 1),
    'other language' => array($view('<h1>Warenkorb</h1>', '<p>Ihr Warenkorb ist leer.</p>'), 1),
    'one per captured device document' => array('<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope>' . $view() . '</div><div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope>' . $view() . '</div>', 2),
    'two titles' => array($view() . '<h1>Our story</h1>', 0),
    'beside a drawer' => array($view() . '<div role="dialog" aria-modal="true"><form><p>Your cart is empty</p>' . $totals . '</form></div>', 2),
    'populated page cart' => array('<main><div class="cart-items"><h1>My Cart</h1><p>Your cart is empty.</p><form>' . $totals . '</form></div></main>', 1),
    'drawer on another page' => array('<main><h1>About us</h1></main><div class="cart-drawer"><p>Your cart is empty.</p></div>', 0),
    'hidden drawer' => array('<main><h1>My Cart</h1></main><div class="cart-drawer" hidden><p>Your cart is empty.</p></div>', 0),
    'dialog drawer' => array('<main><h1>My Cart</h1></main><div class="cart-drawer" role="dialog"><p>Your cart is empty.</p></div>', 0),
    'header drawer' => array('<header><div class="cart-drawer"><p>Your cart is empty.</p></div></header><main><h1>My Cart</h1></main>', 0),
    'article about carts' => array('<main><article><h1>Why your cart is empty</h1><p>Your cart is empty.</p></article></main>', 0),
    'no cart element' => array('<main><article class="post"><h1>Cart care</h1><p>Never push an empty cart.</p></article></main>', 0),
    'long prose' => array($view('<h1>Garden cart</h1>', '<p>This sturdy garden cart weighs only nine kilograms when empty and folds away flat.</p>'), 0),
) as $label => [$body, $expected]) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $catalog,
        'cart/index.html' => '<!doctype html><html><head><title>Page</title></head><body>' . $body . '</body></html>',
    )))->toArray();
    $findings = array_values(array_filter($result['fallbacks'] ?? array(), static fn (array $finding): bool => 'html_cart_view_fallback' === ($finding['diagnostic_code'] ?? null)));
    $assert($expected === count($findings), $label . ': expected ' . $expected . ' cart views: ' . json_encode(array_column($findings, 'selector')));
    $plan = $result['source_reports']['wordpress_site_plan'];
    $carts = current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'carts' === ($declaration['type'] ?? null))) ?: array();
    $entities = $carts['payload']['entities'] ?? array();
    $assert($expected === count($entities), $label . ': every cart view is declared to the shop provider.');
    if (0 === $expected || 'populated page cart' === $label) continue;
    $bound = array_values(array_filter($entities, static fn (array $entity): bool => ! isset($entity['placement'])));
    $assert(('beside a drawer' === $label ? 1 : $expected) === count($bound), $label . ': the empty view belongs to the page, not to a drawer.');
    foreach ($bound as $entity) {
        $markup = $entity['bindings'][0]['search_block_markup'] ?? '';
        $assert(1 === preg_match('/empty|leer/', $markup), $label . ': the empty message anchors the cart: ' . $markup);
        $assert(! str_contains($markup, 'wp:heading') && ! str_contains($markup, 'Continue shopping'), $label . ': the page title and links stay: ' . $markup);
    }
}
echo "empty-cart-page-binding: ok\n";
