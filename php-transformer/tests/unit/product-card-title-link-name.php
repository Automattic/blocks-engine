<?php
declare(strict_types=1);

/** A title wrapper's product link names the card; a SKU line beside it does not. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$card = static fn (string $title, string $href): string => '<div class="item"><div class="img"><a href="' . $href . '"><img src="/photo.jpg" alt=""></a></div>'
    . '<div class="info list-title">' . $title . '</div><p><span class="current-price">$16.00</span></p><a href="#" class="btn">Add to cart</a></div>';
$linked = static fn (string $name, string $href, string $after = ''): string => $card('<a class="link" href="' . $href . '">' . $name . '</a>' . $after, $href);
$page = static fn (string $cards): string => '<!doctype html><html><head><title>Catalog</title></head><body><a href="/cart/">Cart</a><main><h1>Catalog</h1><div class="grid" style="display:grid">' . $cards . '</div></main></body></html>';
/** @return list<array<string,mixed>> */
$products = static function (array $files, array $catalog = array()) use ($assert): array {
    $artifact = array('entrypoint' => 'index.html', 'files' => $files, 'provenance' => array('source_url' => 'https://shop.example/'));
    if (array() !== $catalog) $artifact['runtime_declarations'] = array(array('kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'catalog.json', 'payload' => array('schema' => 'generic/products/v1', 'entities' => $catalog)));
    $result = (new ArtifactCompiler())->compile($artifact)->toArray();
    $assert('failed' !== $result['status'], 'The catalog compiles.');
    foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
        if ('products' === ($declaration['type'] ?? null)) return $declaration['payload']['entities'];
    }
    return array();
};
$sorted = static function (array $rows): array {
    $slugs = array_column($rows, 'slug');
    sort($slugs);
    return $slugs;
};
$filler = $linked('Plain Lamp', '/lamps/plain-lamp') . $linked('Desk Lamp', '/lamps/desk-lamp');

// Title markup => the card's product name.
$titles = array(
    'a SKU line repeating the name' => array('<a href="/lamps/oak">Oak Lamp</a><p class="text-uppercase">Oak Lamp</p><table></table>', 'Oak Lamp'),
    'a SKU line that differs' => array('<a href="/lamps/oak">Oak Lamp (2 pack)</a><p>OAK-2</p>', 'Oak Lamp (2 pack)'),
    'a title split across spans in one link' => array('<a href="/lamps/oak"><span>Oak</span> <span>Lamp</span></a>', 'Oak Lamp'),
    'no link' => array('<span>Oak</span> <span>Lamp</span>', 'Oak Lamp'),
    'loose text continuing the link' => array('<a href="/lamps/oak">Oak Lamp</a> in walnut', 'Oak Lamp in walnut'),
    'a category link that is not the product link' => array('<a href="/lamps">Lamps</a> <span>Oak Lamp</span>', 'Lamps Oak Lamp'),
    'a link after the title' => array('<span>Oak Lamp</span> <a href="/lamps/oak">Details</a>', 'Oak Lamp Details'),
    'a title split across two product links' => array('<a href="/lamps/oak">Oak</a> <a href="/lamps/oak"><b>Lamp</b></a>', 'Oak Lamp'),
);
foreach ($titles as $case => list($title, $expected)) {
    $names = array_column($products(array('index.html' => $page($card($title, '/lamps/oak') . $filler))), 'name');
    $assert(3 === count($names) && array($expected) === array_values(array_diff($names, array('Plain Lamp', 'Desk Lamp'))), "With {$case} the name is \"{$expected}\": " . json_encode($names));
}

// A slash in a name splits its URL. Each product stays one product on every
// listing that shows it, and joins the catalog row for either URL.
$names = array('Label White 5000/Roll' => 'label-white-5000/roll', 'Label Pink 5000/Roll' => 'label-pink-5000/roll', 'Ribbon 110mm W/R' => 'ribbon-110mm-w/r');
$slugs = array('label-white-5000-roll', 'label-pink-5000-roll', 'ribbon-110mm-w-r');
$listing = static function (string $prefix) use ($names, $linked, $page): string {
    $cards = '';
    foreach ($names as $name => $path) $cards .= $linked($name, $prefix . $path, '<p>' . $name . '</p>');
    return $page($cards);
};
$files = array('index.html' => $listing('/supplies/'), 'supplies/rolls/index.html' => $listing('/supplies/rolls/'));
sort($slugs);
$found = $sorted($products($files));
$assert($slugs === $found, 'Names with a slash keep distinct products across listings: ' . json_encode($found));
$catalog = array();
foreach ($names as $name => $path) $catalog[] = array('name' => $name, 'slug' => str_replace('/', '-', $path), 'regular_price' => '20.00', 'currency' => 'AUD', 'source_route' => '/supplies/rolls/' . $path);
$merged = $products($files, $catalog);
$assert($slugs === $sorted($merged) && array('20.00') === array_values(array_unique(array_column($merged, 'regular_price'))), 'Catalog rows merge into the detected products: ' . json_encode(array_column($merged, 'slug')));

// Without a slash in the name, the last segment alone is the slug, as before.
$plain = $sorted($products(array('index.html' => $page($linked('Oak Lamp', '/oak/lamp') . $filler))));
$assert(array('desk-lamp', 'lamp', 'plain-lamp') === $plain, 'A parent directory never joins a name without a slash: ' . json_encode($plain));

echo "product-card-title-link-name: ok\n";
