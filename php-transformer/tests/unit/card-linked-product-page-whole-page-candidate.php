<?php
declare(strict_types=1);

/**
 * A shop without structured data still names its product pages: one product
 * card links to the page, and the page's only h1 is that card's product name.
 * Its bare add-to-cart button is then the product's purchase placement, so the
 * product claims the page. A price and a button alone also describe a paywall
 * and stay page-owned, without a commerce finding.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$card = static fn (string $name, string $url): string => '<article><a href="' . $url . '"><img src="https://example.com/' . strtolower($name) . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3></a><p>From $100</p><button type="button">Add to Cart</button></article>';
$grid = static fn (string ...$cards): string => '<main><h1>Hats</h1><div style="display:grid;grid-template-columns:repeat(2,1fr)">' . implode('', $cards) . '</div></main>';
$detail = static fn (string $heading, string $extra = ''): string => '<main><div class="columns"><img src="https://example.com/bass.jpg" alt=""><div class="details"><h1>' . $heading . '</h1><p>From $100</p><p>Burned by hand.</p>' . $extra . '<button type="button">Add to Cart</button></div></div></main>';
$home = $grid($card('Bass', '/shop/bass.html'), $card('Hunting', '/shop/hunting.html'));

foreach (array(
    'card and heading name the product' => array($home, $detail('Bass'), true),
    'heading differs only in case and spacing' => array($home, $detail(" BASS\n "), true),
    'button-only quantity stepper' => array($home, $detail('Bass', '<div><span>Quantity</span><button type="button" aria-label="Decrease">-</button><span>1</span><button type="button" aria-label="Increase">+</button></div>'), true),
    'button row laid out as a grid' => array($home, str_replace('<button type="button">Add to Cart</button>', '<div class="grid"><div><button type="button">Add to Cart</button></div><a href="/custom.html">Design one like this</a></div>', $detail('Bass')), true),
    'related products below' => array($home, str_replace('</main>', '<div class="grid">' . $card('Hunting', '/shop/hunting.html') . $card('Trout', '/shop/trout.html') . '</div></main>', $detail('Bass')), true),
    // Each of these lacks one part of the evidence.
    'another heading' => array($home, $detail('Members area'), false),
    'two h1 headings' => array($home, $detail('Bass', '<h1>Also here</h1>'), false),
    'no card links here' => array($grid($card('Trout', '/shop/trout.html'), $card('Hunting', '/shop/hunting.html')), $detail('Bass'), false),
    'two cards link here' => array($grid($card('Bass', '/shop/bass.html'), $card('Trout', '/shop/bass.html')), $detail('Bass'), false),
    'no product grid at all' => array('<main><h1>Hats</h1><a href="/shop/bass.html">Bass</a></main>', $detail('Bass'), false),
) as $case => [$index, $page, $claimed]) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $index, 'shop/bass.html' => $page)))->toArray();
    $assert('failed' !== $result['status'], $case . ': compiles');
    $plan = $result['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $pages = array_column($plan['pages'], null, 'source_path');
    $assert($claimed === !empty($pages['shop/bass.html']['whole_page_candidates']), $case . ': whole-page claim is ' . ($claimed ? 'missing' : 'unexpected'));
    $assert(empty($pages['index.html']['whole_page_candidates']), $case . ': the listing stays page-owned');
    $findings = array_filter($result['fallbacks'], static fn (array $f): bool => 'shop/bass.html' === ($f['source'] ?? null) && 'commerce_add_to_cart_form' === ($f['binding']['role'] ?? null));
    $assert(($claimed ? 1 : 0) === count($findings), $case . ': ' . count($findings) . ' purchase findings');
    $assert(!str_contains((string) json_encode($result), '_requires_card_product'), $case . ': the internal marker is not published');
    $products = array();
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) $products = array_column($declaration['payload']['entities'], null, 'slug');
    }
    $owned = array_filter($products['bass']['bindings'] ?? array(), static fn (array $b): bool => 'commerce_add_to_cart_form' === $b['role']);
    $assert(($claimed ? 1 : 0) === count($owned), $case . ': the product owns the purchase placement');
    if (!$claimed) continue;
    $binding = array_values($owned)[0];
    $assert('shop/bass.html' === $products['bass']['source_path'], $case . ': the product names its page');
    $assert(str_contains($pages['shop/bass.html']['canonical_block_markup'], $binding['search_block_markup']), $case . ': the anchor is in the page');
    $assert(!str_contains($binding['search_block_markup'], '<h1'), $case . ': the anchor leaves the heading alone');
}
echo "card-linked-product-page-whole-page-candidate: ok\n";
