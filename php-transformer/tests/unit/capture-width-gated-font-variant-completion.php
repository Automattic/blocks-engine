<?php
declare(strict_types=1);

/**
 * A capture gates a font service's device response in with a `<style>` right
 * after the `<link>` to the default response. Which faces render belongs to
 * the stylesheet URL, so a route the capture left without that gate still
 * renders the device faces at the gated width: normalization completes the
 * gate on it, and it is extracted like every other route's inline sheet.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;

$failures = array();
$link = '<link rel="stylesheet" href="/external/fonts/css2.css" data-blocks-engine-node-id="n5">';
$gate = '<style media="all">@import url("/external/fonts/css2-mobile.css") (max-width:402px);@media (max-width:402px){:root{font-stretch:101%}}</style>';
$page = static fn (string $head, string $title): string => '<!DOCTYPE html><html><head>' . $head . '<link rel="stylesheet" href="/assets/site.css"></head><body><main><h1>' . $title . '</h1></main></body></html>';
$fonts = static fn (string $file): string => "@font-face{font-family:'Manrope';src:url(/media/{$file}) format(\"woff2\")}";

$artifact = static fn (string $variantFonts, string $otherGate): array => array(
    'entrypoints' => array('website/index.html'),
    'files' => array(
        array('path' => 'website/index.html', 'content' => $page($link . $gate, 'Home')),
        array('path' => 'website/product/a/index.html', 'content' => $page($link . $otherGate, 'A')),
        array('path' => 'website/product/b/index.html', 'content' => $page($link, 'B')),
        array('path' => 'website/external/fonts/css2.css', 'content' => $fonts('manrope.woff2')),
        array('path' => 'website/external/fonts/css2-mobile.css', 'content' => $fonts($variantFonts)),
        array('path' => 'website/assets/site.css', 'content' => 'body{font-family:Manrope}'),
    ),
);

$inlineSheets = static function (array $normalized, string $document): array {
    $sheets = array();
    foreach ($normalized['files'] as $file) {
        if ('inline-style' !== ($file['source'] ?? null)) continue;
        foreach ($file['inline_references'] ?? array() as $reference) {
            if ($document === ($reference['source_path'] ?? null)) $sheets[] = array((string) $file['content'], $reference['stylesheet_link_position'] ?? null);
        }
    }
    return $sheets;
};
$documentHtml = static function (array $normalized, string $document): string {
    foreach ($normalized['files'] as $file) if ($document === ($file['path'] ?? null)) return (string) $file['content'];
    return '';
};

$normalized = (new ArtifactNormalizer())->normalize($artifact('manrope-mobile.woff2?blocks-engine-capture-width-gated', $gate));
$expected = $inlineSheets($normalized, 'website/product/a/index.html');
if (1 !== count($expected) || !str_contains($expected[0][0], 'css2-mobile.css') || 1 !== $expected[0][1]) $failures[] = 'A gated route extracts its width-gated font import.';
if ($inlineSheets($normalized, 'website/product/b/index.html') !== $expected) {
    $failures[] = 'A route linking the same font stylesheet without the capture gate receives the gate every other route carries: ' . json_encode($inlineSheets($normalized, 'website/product/b/index.html'));
}
if (!str_contains($documentHtml($normalized, 'website/product/b/index.html'), $link . $gate)) $failures[] = 'The completed gate follows the default response link, at the cascade position the other routes give it.';

// Without the capture's width-gated marker the sheet is author CSS: no route copies it.
$author = (new ArtifactNormalizer())->normalize($artifact('manrope-mobile.woff2', $gate));
if (array() !== $inlineSheets($author, 'website/product/b/index.html')) $failures[] = 'An author @import style without the capture marker is not copied to other routes.';

// Routes that disagree on the gate leave an ungated route alone.
$conflict = (new ArtifactNormalizer())->normalize($artifact('manrope-mobile.woff2?blocks-engine-capture-width-gated', str_replace('402px', '480px', $gate)));
if (array() !== $inlineSheets($conflict, 'website/product/b/index.html')) $failures[] = 'Disagreeing gates are not completed on an ungated route.';

if (array() !== $failures) {
    fwrite(STDERR, "FAIL:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "capture width-gated font variant completion: ok\n";
