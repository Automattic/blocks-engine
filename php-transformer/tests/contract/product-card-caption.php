<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #9399: a text every product card shows is the card's caption. Bound as the
// product description, it gave way to the real description wherever one exists.
$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
$card = static fn (string $name, string $text): string => '<article class="card"><img src="/media/' . strtolower(strtok($name, ' ')) . '.png" alt=""><h3>' . $name . '</h3><p class="price">$36.00</p><p class="note">' . $text . '</p><button type="button">Add to cart</button></article>';
$page = static fn (string $cards): string => '<!doctype html><html><head><title>Shop</title></head><body><main><h1>Shop</h1><div class="grid">' . $cards . '</div></main></body></html>';
$compile = static function (array $files): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files + array('index.html' => '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1></main></body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
    $entities = array('products' => array(), 'product_grids' => array());
    foreach ($plan['runtime_declarations'] as $declaration) {
        if (isset($declaration['type'], $entities[$declaration['type']])) {
            $entities[$declaration['type']] = array_merge($entities[$declaration['type']], $declaration['payload']['entities']);
        }
    }

    return array(array_column($entities['products'], null, 'slug'), array_column($entities['product_grids'], null, 'source_path'));
};
$roles = static fn (array $grid): array => array_column($grid['item_template']['slots'], 'role');

$detail = '<!doctype html><html><head><title>Yellow Tickets</title><script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Yellow Tickets', 'url' => '/yellow-tickets.html', 'description' => '200 sheets per pack.', 'offers' => array('@type' => 'Offer', 'price' => '36.00', 'priceCurrency' => 'USD'))) . '</script></head><body><main><h1>Yellow Tickets</h1><p>$36.00</p><form action="/cart" method="post"><button type="submit">Add to cart</button></form></main></body></html>';
[$products, $grids] = $compile(array(
    'tickets.html' => $page($card('Yellow Tickets', 'Excl. tax') . $card('White Tickets', 'Excl. tax')),
    'drawers.html' => $page($card('Cash Drawer', 'Excl. tax')),
    'yellow-tickets.html' => $detail,
));
foreach (array('tickets.html' => 'every card of the grid', 'drawers.html' => 'the only card, as on the other grid') as $path => $where) {
    $grid = $grids[$path] ?? null;
    $assert(null !== $grid, $path . ': declares its product grid');
    $assert(! in_array('description', $roles($grid), true), $path . ': the caption shown on ' . $where . ' is not a description slot: ' . json_encode($roles($grid)));
    $assert(in_array('name', $roles($grid), true) && in_array('price', $roles($grid), true), $path . ': the other slots stay');
    $assert(str_contains($grid['item_template']['block_markup'], 'Excl. tax'), $path . ': the caption stays in the card template');
    $slotIds = array_column($grid['item_template']['slots'], 'id');
    foreach ($grid['items'] as $item) {
        $assert(array() === array_diff(array_keys($item['slots']), $slotIds), $path . ': items only fill the slots that are left');
    }
}
$assert('200 sheets per pack.' === ($products['yellow-tickets']['description'] ?? null), 'A product keeps the description of its own page');
$assert(! isset($products['white-tickets']['description']) && ! isset($products['cash-drawer']['description']), 'The caption is no product\'s description');

// A card with a text of its own before the caption does not hide the caption,
// and a description after the caption is still the description.
[$products, $grids] = $compile(array('tickets.html' => $page(
    str_replace('<p class="price">', '<p>New shade.</p><p class="price">', $card('Yellow Tickets', 'Excl. tax'))
    . str_replace('<button', '<p>Plain shelf tickets.</p><button', $card('White Tickets', 'Excl. tax'))
    . $card('Green Tickets', 'Excl. tax')
)));
$assert(
    array('New shade.', 'Plain shelf tickets.', null) === array($products['yellow-tickets']['description'] ?? null, $products['white-tickets']['description'] ?? null, $products['green-tickets']['description'] ?? null),
    'Each product is described by its own text only: ' . json_encode(array_column($products, 'description', 'slug'))
);

// Texts that differ, or the only card of a site, still describe the product.
[$products, $grids] = $compile(array('tickets.html' => $page($card('Yellow Tickets', 'Bright shelf tickets.') . $card('White Tickets', 'Plain shelf tickets.'))));
$assert(in_array('description', $roles($grids['tickets.html']), true) && 'Plain shelf tickets.' === ($products['white-tickets']['description'] ?? null), 'Cards with their own texts keep the description slot');
[$products, $grids] = $compile(array('drawers.html' => $page($card('Cash Drawer', 'Steel drawer with two locks.'))));
$assert(in_array('description', $roles($grids['drawers.html']), true) && 'Steel drawer with two locks.' === ($products['cash-drawer']['description'] ?? null), 'A lone card keeps its description');

echo "Product card caption contract passed\n";
