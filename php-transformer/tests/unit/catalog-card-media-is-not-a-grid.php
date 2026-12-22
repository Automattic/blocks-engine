<?php
declare(strict_types=1);

/**
 * A declared catalog vouches for any box that shows a product's photo, name
 * and link. Inside a listing card that box is only the card's media: the card
 * around it is not a second, one-product grid, and the page the card links to
 * is still linked by one card.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$document = new DOMDocument();
$document->loadHTML('<div class="flex blocks-engine-collection-item-6cc2f45abaffc03a-0"></div><div class="product collection"></div>');
$boxes = $document->getElementsByTagName('div');
$assert(!(new CommerceStructureRecognizer())->isProductGridContainer($boxes->item(0)), 'an engine marker does not name a collection');
$assert((new CommerceStructureRecognizer())->isProductGridContainer($boxes->item(1)), 'an author class does');

// The engine marks each item of a captured collection with a class of its own.
$cardClasses = array('column card' => 'flex flex-col', 'grid card' => 'row-span-4 grid grid-rows-subgrid', 'captured collection item' => 'flex flex-col blocks-engine-collection-item-6cc2f45abaffc03a-0');
$names = array('bass' => 'Bass', 'hunting' => 'Hunting', 'trout' => 'Trout');
foreach ($cardClasses as $layout => $class) {
    $cards = '';
    foreach ($names as $slug => $name) {
        $cards .= '<article class="' . $class . '"><div class="media"><a href="/shop/' . $slug . '.html"><img src="/' . $slug . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3></a><button type="button" aria-label="Enlarge photo">+</button></div><p>$100</p><div class="buy"><button type="button">Add to Cart</button></div></article>';
    }
    $files = array('index.html' => '<style>.grid{display:grid;grid-template-columns:repeat(3,1fr)}.flex{display:flex}.flex-col{flex-direction:column}</style><main><h1>Hats</h1><div class="grid">' . $cards . '</div></main>');
    foreach ($names as $slug => $name) {
        $files['shop/' . $slug . '.html'] = '<main><div class="columns"><img src="/' . $slug . '.jpg" alt=""><div><h1>' . $name . '</h1><p>$100</p><p>Burned by hand.</p><button type="button">Add to Cart</button></div></div></main>';
    }
    foreach (array('no catalog' => array(), 'one catalogued card' => array('bass'), 'every card catalogued' => array_keys($names)) as $case => $catalogued) {
        $rows = array_map(static fn (string $slug): array => array('name' => $names[$slug], 'slug' => $slug, 'source_route' => '/shop/' . $slug, 'regular_price' => '100.00'), $catalogued);
        $declarations = array() === $rows ? array() : array(array('kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'catalog.json', 'payload' => array('schema' => 'generic/products/v1', 'entities' => $rows)));
        $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files, 'runtime_declarations' => $declarations))->toArray();
        $grids = array_values(array_filter($result['fallbacks'], static fn (array $f): bool => 'html_product_grid_fallback' === ($f['kind'] ?? null)));
        $assert(array(3) === array_column($grids, 'product_count'), $layout . ', ' . $case . ': one grid of three products, got ' . json_encode(array_column($grids, 'product_count')));
        foreach ($result['source_reports']['wordpress_site_plan']['pages'] as $page) {
            if (str_starts_with($page['source_path'], 'shop/')) $assert(!empty($page['whole_page_candidates']), $layout . ', ' . $case . ': ' . $page['source_path'] . ' belongs to its product');
        }
    }
}
echo "catalog-card-media-is-not-a-grid: ok\n";
