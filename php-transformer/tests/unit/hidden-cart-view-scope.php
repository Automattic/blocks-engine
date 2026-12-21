<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$totals = '<span>Subtotal</span><span>$0.00</span><button name="checkout">Checkout</button>';
$cards = '<main><div class="grid">' . implode('', array_map(static fn (string $name): string => '<article><h3>' . $name . '</h3><span>$10.00</span><button data-add-to-cart>Add to cart</button></article>', array('Alpha', 'Beta', 'Gamma'))) . '</div></main>';
// A reduced Shopify theme cart drawer (#8011): the drawer element sits in the
// page body with no hidden ancestor; its panel is a modal dialog.
$shopifyDrawer = static fn (string $wrap = '%s'): string => sprintf($wrap, '<cart-drawer class="drawer is-empty"><div id="CartDrawer" class="cart-drawer"><div class="cart-drawer__overlay"></div>'
    . '<div class="drawer__inner" role="dialog" aria-modal="true" aria-label="Your cart" tabindex="-1"><h2>Your cart is empty</h2>'
    . '<form action="/cart" id="CartDrawer-Form"><div class="drawer__footer"><span>Estimated total</span><span>$0.00 USD</span></div>'
    . '<button type="submit" id="CartDrawer-Checkout" name="checkout">Check out</button></form></div></div></cart-drawer>');
foreach (array(
    'issue fixture' => array('<div aria-hidden="true"><form action="/cart">' . $totals . '</form></div>', '', true, true),
    'hidden attribute' => array('<div hidden><form>' . $totals . '</form></div>', '', true, true),
    'runtime boundary' => array('<div aria-hidden="true" data-basket>' . $totals . '</div>', "document.querySelector('[data-basket]');", true, true),
    'page cart' => array('<main><form>' . $totals . '</form></main>', '', true, false),
    'main landmark role' => array('<div role="main"><div hidden><form>' . $totals . '</form></div></div>', '', true, false),
    'two checkout controls' => array('<div aria-hidden="true"><form>' . $totals . '<button>Checkout</button></form></div>', '', true, true),
    'landmark boundary' => array('<aside><button>Checkout</button></aside><span>Total</span><span>$0.00</span>', '', false, false),
    'no local totals' => array('<div aria-hidden="true"><form><button name="checkout">Checkout</button></form></div>', '', false, false),
    'unbounded checkout' => array('<button name="checkout">Checkout</button>', '', false, false),
    'shopify drawer in page content' => array($shopifyDrawer(), '', true, true),
    'shopify drawer inside a header' => array($shopifyDrawer('<header><div class="header__icons">%s</div></header>'), '', true, true),
    'modal cart dialog inside main' => array('<main><div role="dialog" aria-modal="true"><form>' . $totals . '</form></div></main>', '', true, true),
) as $label => [$drawer, $script, $expected, $chrome]) {
    $html = '<!doctype html><html><head><title>Shop</title></head><body>' . $cards . $drawer . ($script ? '<script src="app.js"></script>' : '') . '</body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'app.js' => $script)))->toArray();
    $findings = array_values(array_filter($result['fallbacks'] ?? array(), static fn (array $finding): bool => 'html_cart_view_fallback' === ($finding['diagnostic_code'] ?? null)));
    $assert(($expected ? 1 : 0) === count($findings), $label . ': exactly one local cart, or none without local totals: ' . json_encode(array_column($findings, 'selector')));
    foreach ($findings as $finding) {
        $assert('body' !== ($finding['tag'] ?? '') && '' !== ($finding['selector'] ?? ''), $label . ': cart has a bounded selector');
        $binding = $finding['binding'] ?? array();
        $assert('commerce_cart' === ($binding['role'] ?? '') && '' !== ($binding['search_block_markup'] ?? ''), $label . ': cart is bindable');
        $assert($chrome === ('site_chrome' === ($finding['placement'] ?? '')), $label . ': only drawers and hidden carts outside main are site chrome');
    }
    // The cart entity carries the finding's placement, so a shop provider can
    // lower a drawer to its drawer surface wherever the drawer lands.
    $carts = current(array_filter($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'carts' === ($declaration['type'] ?? null))) ?: array();
    $entities = $carts['payload']['entities'] ?? array();
    $assert(count($findings) === count($entities), $label . ': one cart entity per cart finding: ' . json_encode($entities));
    foreach ($entities as $entity) {
        $assert(($chrome ? 'site_chrome' : null) === ($entity['placement'] ?? null), $label . ': the cart entity carries the drawer placement: ' . json_encode($entity['placement'] ?? null));
    }
}
echo "hidden-cart-view-scope: ok\n";
