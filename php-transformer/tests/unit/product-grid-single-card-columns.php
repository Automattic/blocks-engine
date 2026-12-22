<?php
declare(strict_types=1);

// Each card sits in its own column, and only the column's class reads as a grid.
// The row that repeats the columns is the one grid: declaring each column splits
// the listing into grids of one product.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$column = static fn (string $name, string $price, string $stock): string => '<div class="col list-gallery-item"><div class="item"><a href="/' . strtolower($name) . '"><img src="' . strtolower($name) . '.svg" alt="' . $name . '"></a><h2><a href="/' . strtolower($name) . '">' . $name . '</a></h2><p class="price">' . $price . '</p><p class="stock">' . $stock . '</p><a href="#" class="btn">Add to cart</a></div></div>';
$alpha = $column('Alpha', '$10.00', '5 In Stock');
$beta = $column('Beta', '$20.00', '7 In Stock');
$gamma = $column('Gamma', '$30.00', 'Sold out');
$image = static fn (int $width): string => '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="10"><rect width="10" height="10"/></svg>';
$declared = static function (string $listing) use ($image): array {
    $page = '<!doctype html><html><head><title>Catalog</title></head><body><a href="/cart/">Cart</a><main><h1>Catalog</h1><p>3 items</p>' . $listing . '</main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'catalog.html', 'files' => array('catalog.html' => $page, 'alpha.svg' => $image(10), 'beta.svg' => $image(20), 'gamma.svg' => $image(30), 'delta.svg' => $image(40))))->toArray();
    $entities = array('product_grids' => array(), 'product_listings' => array());
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if (isset($entities[$declaration['type'] ?? ''])) $entities[$declaration['type']] = $declaration['payload']['entities'];
    }
    return $entities;
};
$products = static fn (array $entities): array => array_map(static fn (array $grid): array => array_column($grid['items'], 'product'), $entities['product_grids']);

$row = $declared('<div class="row"><meta itemprop="numberOfItems" content="3"><div class="notices"></div>' . $alpha . $beta . $gamma . '</div>');
$assert(array(array('alpha', 'beta', 'gamma')) === $products($row), 'The row is one grid of every product in source order: ' . json_encode($products($row)));
$grid = $row['product_grids'][0];
$assert(1 === count($row['product_listings']) && $grid['selector'] === $row['product_listings'][0]['grid_selector'], 'The listing drives the row.');
$template = $grid['item_template'];
$assert(1 === substr_count($template['block_markup'], 'list-gallery-item"}'), 'The repeated item keeps its column: ' . $template['block_markup']);
$slots = array_column($template['slots'], 'id', 'role');
$assert(isset($slots['image'], $slots['name'], $slots['price']), 'Image, name and price are filled per product.');
$texts = array_map(static fn (array $item): string => implode('|', array_column($item['slots'], 'text')), $grid['items']);
foreach (array(array('Alpha', '$10.00', '5 In Stock'), array('Beta', '$20.00', '7 In Stock'), array('Gamma', '$30.00', 'Sold out')) as $index => $values) {
    foreach ($values as $value) {
        $assert(str_contains($texts[$index], $value), 'Item ' . $index . ' carries its own ' . $value . ': ' . $texts[$index]);
    }
}

$images = array_map(static fn (array $item): string => preg_match('/src="([^"]+)"/', $item['slots'][$slots['image']]['markup'], $match) ? $match[1] : '', $grid['items']);
$assert(3 === count(array_unique(array_filter($images))), 'Each item carries its own image: ' . json_encode($images));

$single = $declared('<div class="row">' . $alpha . '</div>');
$assert(array(array('alpha')) === $products($single), 'A row with one product still declares it: ' . json_encode($products($single)));

// Rows of their own, and columns a heading separates, stay separate grids.
$rows = $declared('<section><h2>New</h2><div class="row">' . $alpha . $beta . '</div></section><section><h2>Sale</h2><div class="row">' . $gamma . $column('Delta', '$40.00', '2 In Stock') . '</div></section>');
$assert(array(array('alpha', 'beta'), array('gamma', 'delta')) === $products($rows), 'Two rows stay two grids: ' . json_encode($products($rows)));
$headed = $declared('<div class="row"><h2>New</h2>' . $alpha . '<h2>Sale</h2>' . $beta . '</div>');
$assert(array(array('alpha'), array('beta')) === $products($headed), 'Separately headed grids stay separate: ' . json_encode($products($headed)));

// A product loop replaces everything in its grid, so a row that shows anything
// beside its columns is not the grid.
foreach (array('<h2>Our range</h2>%s', '%s<p>Prices exclude tax</p>', '%s<div class="col"><img src="delta.svg" alt=""></div>') as $layout) {
    $beside = $products($declared('<div class="row">' . sprintf($layout, $alpha . $beta) . '</div>'));
    $assert(array(array('alpha'), array('beta')) === $beside, 'Content beside the columns stays out of a grid: ' . $layout . ' ' . json_encode($beside));
}

// A sibling of the same kind that holds several products shows they are grids.
$cell = static fn (string $html): string => str_replace('list-gallery-item', 'cell', $html);
$mixed = $products($declared('<div class="page">' . $alpha . $beta . '<div class="list-gallery-item">' . $cell($gamma) . $cell($column('Delta', '$40.00', '2 In Stock')) . '</div></div>'));
$assert(in_array(array('alpha'), $mixed, true) && in_array(array('beta'), $mixed, true), 'Grids beside a grid of several products stay separate: ' . json_encode($mixed));

echo "product-grid-single-card-columns: ok\n";
