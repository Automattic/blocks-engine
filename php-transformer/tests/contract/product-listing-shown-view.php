<?php
declare(strict_types=1);

/**
 * Listing controls drive the product view the source shows.
 *
 * A catalog can render the same products twice, as a grid and as a list
 * behind a view switch, and display only one. The sort and pager belong to
 * the displayed view; binding them to the hidden one makes a provider's live
 * loop replace the list while the visible grid stays frozen markup. The
 * hidden view is authored second so that a last-seen choice picks it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$cards = '';
foreach (array('Alpha', 'Beta', 'Gamma') as $name) {
    $cards .= '<li class="product"><article><img src="/media/' . strtolower($name) . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3><p>$20.00</p><a class="button" href="/cart/?add=' . $name . '">Add to Cart</a></article></li>';
}
$html = '<html><head><title>Catalog</title><link rel="stylesheet" href="s.css"></head><body><a href="/cart/">Cart</a><main><h1>Catalog</h1>'
    . '<form method="get"><label for="sort">Sort by</label><select id="sort" name="sort"><option value="featured">Featured</option><option value="price-ascending">Price: low to high</option></select></form>'
    . '<div class="views"><ul class="grid-view">' . $cards . '</ul><ul class="list-view" data-blocks-engine-node-id="list">' . $cards . '</ul></div>'
    . '</main></body></html>';
$css = '.grid-view{display:grid;grid-template-columns:repeat(3,1fr)}';
$hidden = array('box' => array(0, 0, 0, 0), 'styles' => array('display' => 'none'));

foreach (array(
    'source CSS' => array($css . '.list-view{display:none}', null),
    'captured used display' => array($css, box_tree_fixture_sidecar('index.html', $html, array('list' => $hidden))),
) as $case => [$stylesheet, $sidecar]) {
    $files = array_values(array_filter(array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $stylesheet),
        $sidecar,
    )));
    $listings = array();
    foreach ((new ArtifactCompiler())->compile(array('files' => $files))->toArray()['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('product_listings' === ($declaration['type'] ?? null)) $listings = $declaration['payload']['entities'] ?? array();
    }
    $assert(1 === count($listings), $case . ': one listing: ' . json_encode($listings));
    $assert(str_ends_with((string) $listings[0]['grid_selector'], 'ul:nth-of-type(1)'), $case . ': the listing drives the shown grid view: ' . $listings[0]['grid_selector']);
}

echo "PASS listing controls drive the shown product view\n";
