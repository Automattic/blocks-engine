<?php
declare(strict_types=1);

/**
 * An out-of-stock product's detail page may show its stock state in place of
 * the add-to-cart action ("Out of stock" beside the quantity stepper, plus a
 * restock notification button) instead of disabling that action. When the
 * page's single Product declaration states it is out of stock, that panel is
 * the product's purchase placement, so the product claims its detail page.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$schema = static fn (string $availability, string $name = 'Desk Lamp', string $slug = 'desk-lamp'): string => '<script type="application/ld+json">' . json_encode(array(
    '@context' => 'https://schema.org/',
    '@type' => 'Product',
    'name' => $name,
    'sku' => strtoupper($slug),
    'offers' => array('@type' => 'Offer', 'url' => 'https://example.test/products/' . $slug, 'priceCurrency' => 'USD', 'price' => '40.00', 'availability' => 'https://schema.org/' . $availability),
)) . '</script>';
$stepper = '<fieldset><legend>Quantity</legend><button type="button" aria-label="Decrement">-</button><input type="number" value="1" min="1" aria-label="Quantity"><button type="button" aria-label="Increment">+</button></fieldset>';
$status = '<div class="stock-state">Out of Stock</div>';
$notify = '<div class="actions"><button type="button" aria-haspopup="dialog">Notify When Available</button></div>';
$panel = static fn (string $inner): string => '<div class="details"><h1>Desk Lamp</h1><p class="price">$40.00</p><div class="purchase"><div class="options">' . $inner . '</div>' . '</div></div>';
$soldOut = $panel($stepper . $status) . $notify;

foreach (array(
    'declared out of stock, quantity and stated state' => array($schema('OutOfStock'), $soldOut, 1),
    'declared sold out' => array($schema('SoldOut'), str_replace('Out of Stock', 'Sold out', $soldOut), 1),
    // The schema's stock state is required evidence.
    'declared in stock' => array($schema('InStock'), $soldOut, 0),
    'no availability declared' => array(str_replace(',"availability":"https:\/\/schema.org\/OutOfStock"', '', $schema('OutOfStock')), $soldOut, 0),
    'no schema' => array('', $soldOut, 0),
    // So are the quantity control and the stated state on the page.
    'no quantity control' => array($schema('OutOfStock'), $panel($status) . $notify, 0),
    'disabled quantity control' => array($schema('OutOfStock'), $panel(str_replace('<input type="number"', '<input type="number" disabled', $stepper) . $status) . $notify, 0),
    'no stated sold-out state' => array($schema('OutOfStock'), $panel($stepper) . $notify, 0),
    'sold-out words inside prose' => array($schema('OutOfStock'), $panel($stepper . '<p>This lamp is out of stock until spring.</p>') . $notify, 0),
) as $case => [$jsonLd, $body, $expected]) {
    $files = array(
        'index.html' => '<main><h1>Shop</h1></main>',
        // The store's in-stock product, sold through its add-to-cart action.
        'products/tray/index.html' => '<html><head><title>Tray</title>' . $schema('InStock', 'Tray', 'tray') . '</head><body><main><div class="details"><h1>Tray</h1><p class="price">$40.00</p><div class="purchase">' . $stepper . '<button type="button">Add to Cart</button></div></div></main></body></html>',
        'products/desk-lamp/index.html' => '<html><head><title>Desk Lamp</title>' . $jsonLd . '</head><body><main>' . $body . '</main></body></html>',
    );
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    $assert('failed' !== $result['status'], $case . ': compiles.');
    $plan = $result['source_reports']['wordpress_site_plan'] ?? throw new RuntimeException($case . ': no site plan: ' . json_encode($result['diagnostics'] ?? null));
    WordPressSitePlan::assertValid($plan);
    $rows = array();
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) $rows = array_column($declaration['payload']['entities'], null, 'slug');
    }
    $row = $rows['desk-lamp'] ?? array();
    $bindings = array_values(array_filter($row['bindings'] ?? array(), static fn (array $binding): bool => 'commerce_add_to_cart_form' === ($binding['role'] ?? null)));
    $assert($expected === count($bindings), $case . ': expected ' . $expected . ' purchase bindings, got ' . count($bindings) . '.');
    $candidates = array();
    foreach ($plan['pages'] as $page) {
        foreach ($page['whole_page_candidates'] ?? array() as $candidate) $candidates[$page['source_path']] = $candidate;
    }
    $assert('blocks-engine/whole-page-candidate/v1' === ($rows['tray']['whole_page_candidate'] ?? null), $case . ': the in-stock product claims its page.');
    unset($candidates['products/tray/index.html']);
    if (0 === $expected) {
        $assert(array() === $candidates, $case . ': the page stays page-owned.');
        continue;
    }
    $assert('blocks-engine/whole-page-candidate/v1' === ($row['whole_page_candidate'] ?? null), $case . ': the product claims its detail page.');
    $assert(array('products/desk-lamp/index.html') === array_keys($candidates), $case . ': the detail page carries the candidate.');
    $assert('outofstock' === ($row['stock_status'] ?? null), $case . ': the product stays out of stock.');
    $anchor = $bindings[0]['search_block_markup'];
    $assert(str_contains($anchor, 'Quantity') && 1 === preg_match('/Out of Stock|Sold out/', $anchor), $case . ': the anchor is the quantity and stock-state panel.');
    foreach (array('Desk Lamp', '$40.00', 'Notify When Available') as $text) {
        $assert(!str_contains($anchor, $text), $case . ': the anchor excludes ' . $text . '.');
    }
    foreach ($plan['pages'] as $page) {
        if ('products/desk-lamp/index.html' === $page['source_path']) $assert(str_contains($page['canonical_block_markup'], $anchor), $case . ': the anchor occurs in canonical markup.');
    }
}
echo "product-sold-out-panel-whole-page-candidate: ok\n";
