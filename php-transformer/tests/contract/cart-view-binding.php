<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarationPromotion;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;

/**
 * Contract coverage for a client-side cart page: a script-owned region with an
 * order summary (amount rows, a total and a checkout control) and an empty
 * line-items mount the script fills from storage.
 *
 * The producer must recognize the cart view, never read its order summary as
 * a product, and declare a `generic/carts/v1` entity whose binding anchors on
 * the region the script looks up — so a shop provider replacing that anchor
 * also retires the source cart rendering. A cart is declared only beside a
 * products collection. Runs the full `ArtifactCompiler` -> `WordPressSitePlan`
 * pipeline because bindings are projected at site-plan composition.
 */

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};

$card = static fn (string $name, string $price): string => '<article class="card"><h3>' . $name . '</h3><span class="price">$' . $price . '</span><button type="button" class="btn" data-add-to-cart>Add to cart</button></article>';
$shop = '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid">'
    . $card('Alpha Item', '10.00') . $card('Beta Item', '12.00') . $card('Gamma Item', '14.00')
    . '</div></main><script src="app.js"></script></body></html>';
$cart = '<!doctype html><html><head><title>Cart</title></head><body><main>'
    . '<section class="hero"><h1>Your cart</h1><p>Review your order.</p></section>'
    . '<section class="section" data-cart-root><div class="wrap">'
    . '<div class="cart-empty" data-cart-empty hidden><h2>Your cart is empty</h2><a href="shop.html">Start shopping</a></div>'
    . '<div class="cart-grid"><div class="cart-lines" data-cart-lines></div>'
    . '<aside class="cart-summary" data-cart-summary hidden><h3>Order summary</h3>'
    . '<div class="row"><span>Subtotal</span><span data-subtotal>$0.00</span></div>'
    . '<div class="row"><span>Shipping</span><span>Free</span></div>'
    . '<div class="row total"><span>Total</span><span data-total>$0.00</span></div>'
    . '<button class="btn" data-checkout>Proceed to checkout</button></aside></div>'
    . '</div></section></main><script src="app.js"></script></body></html>';
$script = "var root = document.querySelector('[data-cart-root]'); if (root) { root.querySelector('[data-cart-lines]').textContent = ''; root.querySelector('[data-cart-summary]').hidden = false; }";

$compile = static fn (array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'shop.html', 'files' => $files))->toArray();
$findings = static function (array $result, string $code): array {
    $found = array();
    $walk = static function (mixed $node) use (&$walk, &$found, $code): void {
        if (! is_array($node)) {
            return;
        }
        if ($code === ($node['diagnostic_code'] ?? null) && 'cart.html' === ($node['source_path'] ?? $node['source'] ?? null)) {
            $found[($node['selector'] ?? '') . "\n" . ($node['id'] ?? '')] = $node;
        }
        foreach ($node as $child) {
            $walk($child);
        }
    };
    $walk($result['source_reports']['html_diagnostics'] ?? $result);
    return array_values($found);
};
$declaration = static fn (array $plan, string $type): ?array => current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => $type === ($declaration['type'] ?? null))) ?: null;

// A payment link and a price estimate are not a cart when "total" labels no
// amount row: here it is a trust badge elsewhere in the same app root.
$landing = '<!doctype html><html><head><title>Cart</title></head><body><div id="root"><main>'
    . '<section class="hero"><h1>Academic help</h1><div class="badge"><div>Total privacy</div><div>100% confidential</div></div></section>'
    . '<section class="quote"><h2>Estimate</h2><div class="range">$410 to <span>$500</span></div><p>Slides add $120.</p>'
    . '<a class="btn" href="https://pay.example/link">Pay now via checkout</a></section>'
    . '</main></div><script src="app.js"></script></body></html>';
$landingScript = "document.getElementById('root').dataset.ready = '1';";
$assert(array() === $findings($compile(array('shop.html' => $shop, 'cart.html' => $landing, 'app.js' => $landingScript)), 'html_cart_view_fallback'), 'A page whose "total" labels no amount row carries no cart view finding.');

// Case A: a store with products and a cart page.
$result = $compile(array('shop.html' => $shop, 'cart.html' => $cart, 'app.js' => $script));
$assert('failed' !== $result['status'] && ! isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The store composes cleanly: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();

$assert(array() === $findings($result, 'html_commerce_controls_fallback'), 'The order summary is not read as a product card with commerce controls.');
$cartView = $findings($result, 'html_cart_view_fallback');
$assert(1 === count(array_unique(array_map(static fn (array $finding): string => (string) ($finding['selector'] ?? ''), $cartView))), 'The cart page carries exactly one cart view finding: ' . json_encode(array_column($cartView, 'selector')));
$assert('main:nth-of-type(1) > section:nth-of-type(2)' === ($cartView[0]['selector'] ?? null), 'The cart view scope is the script-owned region, not the summary: ' . json_encode($cartView[0]['selector'] ?? null));

$carts = $declaration($plan, 'carts');
$assert(null !== $carts, 'A generic/carts/v1 entity collection is declared beside the products.');
$cartEntities = $carts['payload']['entities'] ?? array();
$assert(1 === count($cartEntities) && 'cart.html' === ($cartEntities[0]['source_path'] ?? null), 'Exactly one cart entity is declared for the cart page.');
$binding = $cartEntities[0]['bindings'][0] ?? array();
$assert('generic/block-binding/v1' === ($binding['schema'] ?? null) && 'commerce_cart' === ($binding['role'] ?? null) && 1 === ($binding['occurrence'] ?? null), 'The cart entity carries a commerce_cart block binding.');
$assert(array('[data-cart-root]') === ($binding['superseded_runtime_selectors'] ?? null), 'The binding supersedes the script lookup of the cart region: ' . json_encode($binding['superseded_runtime_selectors'] ?? null));

$cartPage = current(array_filter($plan['pages'] ?? array(), static fn (array $page): bool => 'cart.html' === ($page['source_path'] ?? null)));
$canonical = (string) ($cartPage['canonical_block_markup'] ?? '');
$search = (string) ($binding['search_block_markup'] ?? '');
$assert('' !== $search && 1 === substr_count($canonical, $search), 'The binding anchor appears exactly once in the cart page markup.');
$assert(str_contains($search, 'data-cart-root') && str_contains($search, 'data-cart-lines') && str_contains($search, 'Order summary') && str_contains($search, 'Your cart is empty'), 'The anchor covers the whole script-owned region: empty state, line items and summary.');
$assert(! str_contains($search, 'Review your order.'), 'The page hero outside the cart region stays outside the anchor.');

$shopDependency = current(array_filter($plan['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'dependency' === ($declaration['kind'] ?? null) && 'shop' === ($declaration['capability'] ?? null)));
$assert(false !== $shopDependency, 'The shop dependency is declared.');

// Case B: the same cart page with no products anywhere declares no cart.
$cartOnly = $compile(array('shop.html' => '<!doctype html><html><body><main><h1>Shop</h1><p>Coming soon.</p></main></body></html>', 'cart.html' => $cart, 'app.js' => $script));
$cartOnlyPlan = $cartOnly['source_reports']['wordpress_site_plan'] ?? array();
$assert(1 <= count($findings($cartOnly, 'html_cart_view_fallback')), 'The cart view is still reported without products.');
$assert(null === $declaration($cartOnlyPlan, 'carts') && null === $declaration($cartOnlyPlan, 'products'), 'Without products no cart is declared, so no store is requested for nothing to sell.');

// A dedicated cart page (#7573): `<main>` holds the line items, the totals and
// the checkout submit. The cart binding covers `<main>`, and the native cart
// block renders its own checkout, so the checkout control must not also be
// emitted as an overlapping cart-link binding on the same page.
$cartPageShop = '<!doctype html><html><head><title>Shop</title></head><body><header><a href="/">Store</a></header><main><h1>Shop</h1><div class="grid">'
    . $card('Canvas tote', '20.00') . $card('Cotton cap', '15.00') . $card('Wool scarf', '30.00')
    . '</div></main><footer>Our store</footer></body></html>';
$cartPage = <<<'HTML'
<!doctype html><html><head><title>Your cart</title></head><body>
<header><a href="/">Store</a></header>
<main id="MainContent">
 <h1>Your cart</h1>
 <div class="cart-item"><h2>Canvas tote</h2><span>$20.00</span></div>
 <div class="cart-item"><h2>Cotton cap</h2><span>$15.00</span></div>
 <div class="totals"><span>Subtotal</span> <strong>$35.00</strong></div>
 <button type="submit" id="checkout" name="checkout" class="cart__checkout-button">Check out</button>
</main>
<footer>Our store</footer>
</body></html>
HTML;
$cartPageResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $cartPageShop, 'cart/index.html' => $cartPage)))->toArray();
$assert('failed' !== $cartPageResult['status'], 'The site compiles.');

// Only the cart page's bindings: a product grid on the shop page nests its
// item controls by design.
$cartPageBindings = array();
foreach ($cartPageResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $cartPageDeclaration) {
    foreach ($cartPageDeclaration['payload']['entities'] ?? array() as $entity) {
        foreach ($entity['bindings'] ?? array() as $binding) {
            if (is_array($binding['position'] ?? null) && 'cart/index.html' === ($binding['source_path'] ?? null)) $cartPageBindings[] = $binding;
        }
    }
}
$cartPageCarts = array_values(array_filter($cartPageBindings, static fn (array $binding): bool => 'commerce_cart' === ($binding['role'] ?? null)));
$assert(1 === count($cartPageCarts), 'The cart page still emits its cart binding, got ' . count($cartPageCarts) . '.');
$assert(str_contains($cartPageCarts[0]['search_block_markup'] ?? '', 'id="checkout"'), 'The cart binding covers the checkout control.');
foreach ($cartPageBindings as $cartPageIndex => $binding) {
    $start = $binding['position']['offset'];
    $end = $start + $binding['position']['length'];
    foreach (array_slice($cartPageBindings, $cartPageIndex + 1) as $other) {
        $otherStart = $other['position']['offset'];
        $otherEnd = $otherStart + $other['position']['length'];
        $assert($end <= $otherStart || $otherEnd <= $start, sprintf('Plan bindings %s %d-%d and %s %d-%d overlap.', $binding['role'], $start, $end, $other['role'], $otherStart, $otherEnd));
    }
}
$cartPageDeclined = array_filter($cartPageResult['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_binding_declined' === ($diagnostic['code'] ?? null) && 'cart_link_inside_cart_scope' === ($diagnostic['context']['reason'] ?? null));
$assert(1 === count($cartPageDeclined), 'The dropped cart link records one runtime_binding_declined diagnostic.');

// The same overlap is declined however each collection is stored (#9627). A
// large collection moves its entities into records, and those records reach the
// check whether they belong to the cart or to an unrelated form.
$entity = static fn (string $role, string $selector, int $offset, int $length): array => array('selector' => $selector, 'source_path' => 'index.html', 'bindings' => array(array('schema' => 'generic/block-binding/v1', 'source_path' => 'index.html', 'role' => $role, 'occurrence' => 1, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'offset' => $offset, 'length' => $length, 'block_index' => 0), 'search_block_markup' => str_repeat('x', $length))));
foreach (array('inline' => array(), 'beside a stored form' => array('forms'), 'a stored scope' => array('scope')) as $label => $stored) {
    foreach (array('carts' => 'commerce_cart', 'checkouts' => 'commerce_checkout') as $scopeType => $scopeRole) {
        $records = $rows = array();
        foreach (array(
            array($scopeType, 'scope', array($entity($scopeRole, 'aside', 100, 50))),
            array('cart_links', 'links', array($entity('commerce_cart_link', 'aside button', 110, 10), $entity('commerce_cart_link', 'header button', 0, 10))),
            array('forms', 'forms', array(array('source_path' => 'contact.html', 'selector' => 'form', 'bindings' => array()))),
        ) as [$type, $name, $entities]) {
            $schema = 'generic/' . str_replace('_', '-', $type) . '/v1';
            $payload = array('schema' => $schema, 'entities' => $entities);
            if (in_array($name, $stored, true)) {
                $manifest = RuntimeEntityManifest::fromEntities($schema, $entities);
                $payload = $manifest['payload'];
                $records = $manifest['records'];
            }
            $rows[] = array('kind' => 'entity_collection', 'type' => $type, 'source_path' => 'index.html', 'payload' => $payload);
        }
        $declined = array();
        $kept = array_column((new RuntimeDeclarationPromotion())->withoutCartLinksInsideCartScopes(RuntimeDeclarations::normalizeList($rows), $records, $declined), 'payload', 'type');
        $assert(isset($kept[$scopeType], $kept['forms']) && array('header button') === array_column($kept['cart_links']['entities'] ?? array(), 'selector'), "$scopeType, $label: only the link outside the scope is kept.");
        $assert(array('aside button') === array_column(array_column($declined, 'context'), 'selector'), "$scopeType, $label: the nested link is declined once.");
    }
}

echo "cart-view-binding: ok\n";
