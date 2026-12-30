<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// One framework sheet links from every page of a shop: a product template
// repeated across many products, an about page and a gallery. Each product
// page spells one class the others do not (a per-product badge), so pruning
// each route's copy by the classes its markup carries gives every product
// its own near-full copy of the sheet, differing from the next product's by
// one small rule. On a 41-page import that wrote one ~99 KB copy per product
// variant, a few hundred bytes apart (loop signatures e0097a4a7dd7 and
// 8e41474afb57: 1.43 MB of theme CSS from 122 KB of source CSS). Products
// whose copies differ by less than a copy is worth share one copy holding
// both badges; a page whose copy differs by more keeps its own.
$css = '';
for ($i = 0; $i < 300; ++$i) $css .= '.shared-' . $i . '{padding:' . $i . 'px;margin:' . $i . 'px;border:1px solid #c9a24d}';
for ($i = 0; $i < 150; ++$i) $css .= '.about-only-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}';
for ($i = 0; $i < 60; ++$i) $css .= '.gallery-only-' . $i . '{inset:' . $i . 'px;border:2px dashed #3a6b4f;letter-spacing:' . ($i / 100) . 'px}';
foreach (array('a', 'b', 'c') as $badge) $css .= '.badge-' . $badge . '{background:#f0c419;color:#132435}';

$sharedMarkup = '';
for ($i = 0; $i < 300; ++$i) $sharedMarkup .= '<!-- wp:paragraph {"className":"shared-' . $i . '"} --><p class="shared-' . $i . '">Row</p><!-- /wp:paragraph -->';
$document = static fn(string $source, string $markup): array => array(
    'source_path' => $source,
    'post_type' => 'page',
    'slug' => basename(dirname($source)),
    'route' => array('path' => '/' . dirname($source) . '/'),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => $sharedMarkup . $markup,
    'document_metadata' => array('root_attributes' => array()),
);
$rows = static function (string $prefix, int $count): string {
    $markup = '';
    for ($i = 0; $i < $count; ++$i) $markup .= '<!-- wp:paragraph {"className":"' . $prefix . $i . '"} --><p class="' . $prefix . $i . '">Row</p><!-- /wp:paragraph -->';
    return $markup;
};
$badge = static fn(string $name): string => '<!-- wp:paragraph {"className":"badge-' . $name . '"} --><p class="badge-' . $name . '">New</p><!-- /wp:paragraph -->';
$documents = array(
    'shop/a/index.html' => $document('shop/a/index.html', $badge('a')),
    'shop/b/index.html' => $document('shop/b/index.html', $badge('b')),
    'shop/c/index.html' => $document('shop/c/index.html', $badge('c')),
    'about/index.html' => $document('about/index.html', $rows('about-only-', 150)),
    'gallery/index.html' => $document('gallery/index.html', $rows('gallery-only-', 60)),
);
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents)),
));
$shared = '<!-- wp:template-part {"slug":"header"} /-->';
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), $shared);
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$copy = static function (string $source) use ($deliveries, $byTarget): string {
    $target = $deliveries[$source] ?? null;
    if (!is_string($target) || !isset($byTarget[$target])) throw new RuntimeException("$source is delivered a copy of the sheet");
    return (string) $byTarget[$target]['content'];
};

// The products share one copy.
$assert($deliveries['shop/a/index.html'] === $deliveries['shop/b/index.html'] && $deliveries['shop/b/index.html'] === $deliveries['shop/c/index.html'], 'Products whose copies differ by one badge rule share one copy: ' . json_encode($deliveries));
$product = $copy('shop/a/index.html');
foreach (array('a', 'b', 'c') as $name) $assert(str_contains($product, '.badge-' . $name . '{'), "The shared product copy keeps badge-$name for the product that carries it");
$assert(str_contains($product, '.shared-0{') && str_contains($product, '.shared-299{'), 'The shared product copy keeps the rules every page uses');
$assert(!str_contains($product, 'about-only-') && !str_contains($product, 'gallery-only-'), 'The shared product copy still leaves out rules only other pages carry');

// Pages whose copies differ by more than a copy is worth keep their own.
$assert(count(array_unique($deliveries)) === 3, 'Products, about and gallery each load their own copy: ' . json_encode($deliveries));
$assert(!str_contains($copy('about/index.html'), 'gallery-only-') && !str_contains($copy('gallery/index.html'), 'about-only-'), 'About and gallery copies leave out each other\'s rules');
$assert(!str_contains($copy('about/index.html'), '.badge-'), 'The about copy leaves out the products\' badges');

// Theme bytes: one product copy, not three near-identical ones.
$copies = array_filter($specialized, static fn(array $asset): bool => str_contains((string) $asset['target_path'], '.route-'));
$assert(count($copies) === 3, 'Three route copies are written, not five: ' . count($copies));
$bytes = array_sum(array_map(static fn(array $asset): int => strlen((string) $asset['content']), $copies));
$assert($bytes < strlen($product) + strlen($copy('about/index.html')) + strlen($copy('gallery/index.html')) + 1, "Route copies total one copy per distinct page design ($bytes bytes)");

echo "Route near-copy stylesheet delivery passed\n";
