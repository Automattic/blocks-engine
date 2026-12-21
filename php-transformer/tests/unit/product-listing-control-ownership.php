<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};

$card = static fn (string $name, int $price): string => '<article><img src="' . strtolower($name) . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3><p>$' . $price . '.00</p><button type="button">View Details</button></article>';
$html = '<!doctype html><html><head><title>Catalog</title></head><body><a href="/cart/">Cart</a><main>'
    . '<section><h2>Shop by budget</h2><label for="budget">Maximum price</label><input id="budget" type="range" min="0" max="100" value="50">'
    . '<div id="budget-grid" class="budget-grid" style="display:grid">' . $card('Mug', 12) . $card('Bowl', 18) . '</div></section>'
    . '<section><h2>Featured products</h2><div id="featured-grid" class="featured-grid" style="display:grid">'
    . $card('Plate', 24) . $card('Vase', 32) . $card('Tray', 40) . $card('Pitcher', 48) . '</div></section>'
    . '</main></body></html>';

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'catalog.html', 'files' => array('catalog.html' => $html)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$assert('failed' !== $result['status'] && array() !== $plan, 'Catalog composes successfully: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? $result['status']));

$entities = array();
foreach ( $plan['runtime_declarations'] as $declaration ) {
    if ( isset($declaration['type'], $declaration['payload']['entities']) ) {
        $entities[$declaration['type']] = $declaration['payload']['entities'];
    }
}
$grids = $entities['product_grids'] ?? array();
$assert(2 === count($grids), 'Both product grids survive composition.');
$sliderOwners = array();
foreach ( $entities['product_listings'] ?? array() as $listing ) {
    foreach ( $listing['bindings'] as $binding ) {
        if ( 'commerce_listing_control' === $binding['role'] && str_contains($binding['search_block_markup'], 'id="budget"') ) {
            $assert(isset($binding['position']['offset']), 'The slider binding resolves to a source-page position.');
            $controls = array_column($listing['controls'], 'kind', 'id');
            $assert('range' === ($controls[$binding['control']] ?? null), 'The binding retains the price range control.');
            $sliderOwners[] = $listing['grid_selector'];
        }
    }
}
$budgetGrids = array_values(array_filter($grids, static fn (array $grid): bool => str_contains($grid['bindings'][0]['search_block_markup'], 'id="budget-grid"')));
$assert(1 === count($budgetGrids) && array($budgetGrids[0]['selector']) === $sliderOwners, 'Only the budget grid claims the slider, with exactly one binding.');

echo "product-listing-control-ownership: ok\n";
