<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\AssetReferenceCanonicalizer;

// A media reference and the captured file it names can differ only by letter
// case: the source served both spellings, or a case-insensitive filesystem
// merged their directories. The file is present, so it is not missing media.
$assert = static function (bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) throw new RuntimeException($message . ': ' . json_encode($actual, JSON_UNESCAPED_SLASHES));
};
$png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    'website/index.html' => '<!doctype html><html><head><link rel="stylesheet" href="/style.css"></head><body><main><h1>Home</h1><img src="/data/media/brand%20mark.png" alt="Mark"></main><footer><a class="mark" href="/index.html"></a><p>Footer</p></footer></body></html>',
    'website/style.css' => ':root{--mark:url(/data/media/brand%20mark.png)}.mark{display:block;width:180px;height:55px;background-image:var(--mark);background-size:contain;background-repeat:no-repeat}',
    'website/Data/Media/brand mark.png' => $png,
)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$assets = array_column($plan['assets'], null, 'source_path');
$assert(isset($assets['website/Data/Media/brand mark.png']), 'The stored image must be a declared asset', array_keys($assets));
$token = '{{wordpress-site-plan:asset:' . $assets['website/Data/Media/brand mark.png']['token'] . '}}';
$assert(str_contains($plan['pages'][0]['canonical_block_markup'], 'src="' . $token . '"'), 'The image element must use the stored file', $plan['pages'][0]['canonical_block_markup']);
$styles = implode("\n", array_map(static fn(array $write): string => (string) ($write['payload']['data'] ?? ''), array_filter($plan['writes'], static fn(array $write): bool => str_ends_with($write['target_path'], '.css'))));
$assert(str_contains($styles, '--mark:url(' . $token . ')'), 'The stylesheet background must use the stored file', $styles);
$assert(!isset($assets['_missing-media/placeholder.svg']), 'A present file must not be replaced with the placeholder', array_keys($assets));

// An exact spelling wins, even through a later lookup root, and an ambiguous
// one is never guessed.
$references = new AssetReferenceCanonicalizer(array(
    array('source_path' => 'site/Img/a.png', 'token' => 'upper'),
    array('source_path' => 'site/img/a.png', 'token' => 'lower'),
    array('source_path' => 'site/Media/b.png', 'token' => 'folded'),
    array('source_path' => 'media/b.png', 'token' => 'exact'),
    array('source_path' => 'site/Media/c.png', 'token' => 'single'),
), 'site');
$expected = array(
    '/Img/a.png' => 'upper',
    '/img/a.png' => 'lower',
    '/IMG/a.png' => null,
    '/media/b.png' => 'exact',
    '/media/c.png?v=1#x' => 'single',
    'media/C.PNG' => 'single',
    '/media/d.png' => null,
    '/../site/media/c.png' => null,
);
foreach ($expected as $reference => $name) {
    $suffix = str_contains($reference, '?') ? '?v=1#x' : '';
    $want = null === $name ? null : '{{wordpress-site-plan:asset:' . $name . '}}' . $suffix;
    $got = $references->reference($reference, 'site/index.html');
    $assert($want === $got, 'Unexpected resolution of ' . $reference, $got);
}
echo "case-variant-asset-reference: ok\n";
