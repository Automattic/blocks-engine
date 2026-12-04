<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeEntityManifest;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetConsumers;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$rows = array(array('name' => 'Catalog', 'slug' => 'catalog', 'regular_price' => '10.00', 'image' => 'media/catalog.png', 'images' => array(array('src' => 'media/gallery.png'), array('src' => 'media/shared.png')), 'variants' => array(array('image' => 'media/variant.png')), 'gallery' => array('images' => array(array('src' => 'media/slide.png', 'alt' => 'Detail')))), array('image' => 'missing.png'), array('image' => '../unsafe.png'), array('image' => 'notes.txt'), array('image' => 'script.phtml'), array('image' => 'https://example.test/remote.png'));
// Row paths are relative to the website root: the artifact root, or the entry
// document's directory when the artifact wraps the site in a directory.
foreach (array('', 'website/') as $root) {
    $wrap = static fn(array $files): array => array_combine(array_map(static fn(string $path): string => $root . $path, array_keys($files)), $files);
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => $root . 'index.html',
        'files' => $wrap(array('index.html' => '<!doctype html><html><head><title>Catalog</title></head><body><main><h1>Catalog</h1><img src="media/shared.png" alt="Shared"></main></body></html>', 'media/catalog.png' => $png, 'media/gallery.png' => $png, 'media/variant.png' => $png, 'media/slide.png' => $png, 'media/shared.png' => $png, 'notes.txt' => 'Not an image', 'script.phtml' => 'Not an image')),
        'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'products', 'source_path' => 'data/products.json', 'payload' => array('schema' => 'generic/products/v1', 'entities' => $rows))),
    ))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    $assert(array() !== $plan, 'The neutral catalog composes a plan: ' . json_encode($result['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
    $resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.test/theme'));
    foreach (array('catalog', 'gallery', 'slide', 'variant', 'shared') as $name) {
        $path = $root . 'media/' . $name . '.png';
        $assets = array_values(array_filter($plan['assets'], static fn(array $asset): bool => $path === $asset['source_path']));
        $assert(1 === count($assets), 'Exactly one asset for ' . $path);
        $asset = $assets[0];
        $assert(1 === count(array_filter($plan['reference_tokens'], static fn(array $token): bool => $token['token'] === $asset['token'])), 'A reference token for ' . $path);
        $assert(1 === count(array_filter($resolved['writes'], static fn(array $write): bool => 'theme_asset' === $write['kind'] && $asset['target_path'] === $write['target_path'])), 'A resolved theme asset write for ' . $path);
    }
    $diagnostics = json_encode($plan['diagnostics']);
    foreach (array('missing_image', 'unsafe_path', 'non_image') as $reason) $assert(str_contains((string) $diagnostics, $reason), 'Diagnostic for ' . $reason);
    $assert(!str_contains((string) $diagnostics, 'remote.png'), 'Remote images are untouched.');
    // An ordinary download stays carried; a server-executable one never is.
    $assert(in_array($root . 'notes.txt', array_column($resolved['writes'], 'source_path'), true), 'An ordinary non-image file is still carried as a download.');
    $assert(!in_array($root . 'script.phtml', array_column($resolved['writes'], 'source_path'), true), 'The non-image diagnostic does not make the disallowed file writable.');
    $nonImages = array_column(array_filter($plan['diagnostics'], static fn(array $d): bool => 'non_image' === ($d['reason_code'] ?? null)), 'source_path');
    $assert(in_array('notes.txt', $nonImages, true) && in_array('script.phtml', $nonImages, true), 'Both non-images are diagnosed as non_image: ' . json_encode($nonImages));
    // A catalog over the declaration byte limit is factored into an entity
    // manifest; its images stay declaration consumers.
    foreach ($plan['runtime_declarations'] as &$declaration) {
        if ('products' !== ($declaration['type'] ?? null)) continue;
        $manifest = RuntimeEntityManifest::fromEntities($declaration['payload']['schema'], $declaration['payload']['entities']);
        $declaration['payload'] = $manifest['payload'];
        ksort($declaration['payload']);
        $plan['runtime_entity_records'] = $manifest['records'];
    }
    unset($declaration);
    foreach (AssetConsumers::assign($plan)['assets'] as $asset) {
        if (in_array($asset['source_path'], array($root . 'media/catalog.png', $root . 'media/slide.png'), true)) $assert(in_array('declaration', array_column($asset['consumers'], 'kind'), true) && 'none' !== $asset['destination'], 'A factored catalog keeps its image consumer.');
    }
}
echo "product declaration images contract passed\n";
