<?php
declare(strict_types=1);

/**
 * A product page can set its add-to-cart button beside a link in one row. A
 * shop provider replaces the purchase anchor with its own form, so the anchor
 * holds the purchase only: the link stays page content. A label or a quantity
 * control beside the button belongs to the purchase and stays in the anchor.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$card = static fn (string $name): string => '<article><a href="/shop/' . strtolower($name) . '.html"><img src="https://example.com/' . strtolower($name) . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3></a><p>$100</p><button type="button">Add to Cart</button></article>';
$home = '<main><h1>Hats</h1><div style="display:grid;grid-template-columns:repeat(2,1fr)">' . $card('Bass') . $card('Hunting') . '</div></main>';
$button = '<button type="button">Add to Cart</button>';
$link = '<a href="/custom.html">Design one like this</a>';
$row = '<div class="mt-6 grid gap-3">%s</div>';
$stepper = '<div class="qty"><button type="button" aria-label="Decrease">-</button><span>1</span><button type="button" aria-label="Increase">+</button></div>';

foreach (array(
    'link after a wrapped button' => array('<div class="space-y-2">' . $button . '</div>' . $link, array('Design one like this'), array('Add to Cart')),
    'link before the button' => array($link . $button, array('Design one like this'), array('Add to Cart')),
    'link two rows out' => array('<div class="inner"><div>' . $button . '</div><p>' . $link . '</p></div><a href="/sizes.html">Size guide</a>', array('Design one like this', 'Size guide'), array('Add to Cart')),
    'buttons and link in one buttons block' => array($button . '<a role="button" class="button" href="/custom.html">Design one like this</a>', array(), array('Add to Cart')),
    'quantity stepper beside the button' => array($stepper . $button, array(), array('Add to Cart', 'Increase')),
    'label beside the button' => array('<span>Ready to ship</span>' . $button, array(), array('Add to Cart', 'Ready to ship')),
) as $case => [$content, $kept, $anchored]) {
    $page = '<main><div class="details"><h1>Bass</h1><p>$100</p><p>Burned by hand.</p>' . sprintf($row, $content) . '<h2>What is included</h2></div></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $home, 'shop/bass.html' => $page)))->toArray();
    $bindings = array_values(array_column(array_filter($result['fallbacks'], static fn (array $f): bool => 'shop/bass.html' === $f['source'] && 'commerce_add_to_cart_form' === ($f['binding']['role'] ?? null)), 'binding'));
    $assert(1 === count($bindings), $case . ': one purchase binding');
    $anchor = $bindings[0]['search_block_markup'];
    $markup = array_column($result['source_reports']['wordpress_site_plan']['pages'], 'canonical_block_markup', 'source_path')['shop/bass.html'];
    $assert(str_contains($markup, $anchor), $case . ': the anchor is in the page');
    foreach ($anchored as $text) $assert(str_contains($anchor, $text), $case . ': "' . $text . '" is part of the purchase');
    foreach ($kept as $text) {
        $assert(str_contains($markup, $text), $case . ': "' . $text . '" is on the page');
        $assert(!str_contains($anchor, $text), $case . ': "' . $text . '" is outside the anchor');
    }
}
echo "purchase-control-beside-link: ok\n";
