<?php
declare(strict_types=1);

// A page can show one product in a card of its own: a link that holds the
// name, the price and an add-to-cart button, inside a plain box with no grid
// class. It is a one-product grid, so its fields follow the store's product
// and its button buys it. A card inside a grid still belongs to that grid, and
// a linked box that sells nothing stays page content.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$picture = '<div class="media"><svg viewBox="0 0 100 100" width="80" height="80" fill="currentColor"><path d="M0 0h100v100H0z"/></svg></div>';
$card = static fn (string $slug, string $name, string $price = '$15.00', string $button = '<button type="submit"><span>Add to Cart</span></button>'): string => '<a href="/products/' . $slug . '/index.html">' . $picture
    . '<div class="details"><h3>' . $name . '</h3><div><span>' . $price . '</span><span class="hint">Price</span></div>' . $button . '</div></a>';
$catalog = array(
    array('slug' => 'clay-mug', 'name' => 'Clay Mug', 'regular_price' => '15.00', 'source_route' => '/products/clay-mug'),
    array('slug' => 'oak-tray', 'name' => 'Oak Tray', 'regular_price' => '28.00', 'source_route' => '/products/oak-tray'),
);
$compile = static function (string $body) use ($catalog): array {
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<!doctype html><html><head><title>Fair</title><style>a{display:flex}.hint{position:absolute;width:1px;height:1px;overflow:hidden}</style></head><body><main><h1>Spring fair</h1><p>Everything we sell this year.</p>' . $body . '</main></body></html>'),
        'provenance' => array('source_url' => 'https://example.test/'),
        'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'catalog.json', 'payload' => array('schema' => 'generic/products/v1', 'entities' => $catalog))),
    ))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    WordPressSitePlan::assertValid($plan);
    foreach ($plan['runtime_declarations'] ?? array() as $declaration) {
        if ('product_grids' === ($declaration['type'] ?? null)) return $declaration['payload']['entities'];
    }
    return array();
};
$products = static fn (array $grids): array => array_map(static fn (array $grid): array => array_column($grid['items'] ?? array(), 'product'), $grids);

// 1. The card's box is a one-product grid whose fields are all live.
$grids = $compile('<section class="offer">' . $card('clay-mug', 'Clay Mug') . '</section>');
$assert(array(array('clay-mug')) === $products($grids), 'A linked card in a plain box is a one-product grid: ' . json_encode($products($grids)));
$roles = array_column($grids[0]['item_template']['slots'] ?? array(), 'role');
sort($roles);
$assert(array('add_to_cart', 'image', 'name', 'price') === $roles, 'The name, price, picture and button are live: ' . json_encode($roles));
$assert(! empty($grids[0]['bindings']), 'The grid names the blocks it replaces.');

// 2. Each device's copy of the card is live.
$grids = $compile('<div class="phone"><section class="offer">' . $card('clay-mug', 'Clay Mug') . '</section></div><div class="desk"><section class="offer wide">' . $card('clay-mug', 'Clay Mug') . '</section></div>');
$assert(array(array('clay-mug'), array('clay-mug')) === $products($grids), 'Two copies of the card are two grids: ' . json_encode($products($grids)));

// 3. A card's box inside a grid does not take the card from that grid.
$grids = $compile('<ul><li>' . $card('clay-mug', 'Clay Mug') . '</li><li>' . $card('oak-tray', 'Oak Tray', '$28.00') . '</li></ul>');
$assert(array(array('clay-mug', 'oak-tray')) === $products($grids), 'Cards of a list stay one grid: ' . json_encode($products($grids)));

// 4. A box with more than the card, or a card without a price or a cart button, stays page content.
foreach (array(
    'a box with its own text' => '<section class="offer"><p>Pick of the week</p>' . $card('clay-mug', 'Clay Mug') . '</section>',
    'a card without a price' => '<section class="offer">' . $card('clay-mug', 'Clay Mug', 'Handmade') . '</section>',
    'a card without a cart button' => '<section class="offer">' . $card('clay-mug', 'Clay Mug', '$15.00', '<button type="button">Read more</button>') . '</section>',
) as $case => $body) {
    $assert(array() === $compile($body), $case . ' is not a product grid.');
}

echo "lone-linked-product-card: ok\n";
