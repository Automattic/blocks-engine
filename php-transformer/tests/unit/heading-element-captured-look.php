<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A source whose bare heading rules name a font it never loads, and whose
// pages override them with classes. The theme's heading elements state what
// the pages render, and the few headings that follow the bare rule keep it.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$css = '@font-face{font-family:Brand;src:url(brand.woff2) format("woff2")}'
    . 'body{font-family:Brand,sans-serif;font-size:16px;color:#000;background:#fff}'
    . 'h1{font-family:Phantomhead;font-size:67px;font-weight:400;line-height:1.1}'
    . 'h2{font-family:Phantomhead;font-size:41px;font-weight:400;line-height:1.2}'
    . 'h5{font-family:Phantomhead;font-size:22px;font-weight:500}'
    . '.page-title{font-family:Brand,sans-serif;font-size:56px;font-weight:600;color:#0152db;text-align:center}'
    . '.section-title{font-family:Brand,sans-serif;font-weight:600}'
    . '@media (max-width:767px){h1{font-size:48px}.page-title{font-size:35px}}'
    . '@media (max-width:991px){.lead{padding:4px}.lead-b{margin:3px}}@media (max-width:767px){.lead{padding:2px}.lead-b{margin:1px}}';
$page = static fn(string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body><main>' . $body . '<p class="lead lead-b">Some words about the topic of this page.</p></main></body></html>';
$files = array('site.css' => $css, 'brand.woff2' => 'wOF2');
$files['index.html'] = $page('Home', '<h1 class="page-title">Home</h1><h2 class="section-title">First</h2><h5>Note</h5>');
foreach (array('about', 'team', 'terms') as $slug) $files[$slug . '/index.html'] = $page(ucfirst($slug), '<h1 class="page-title">' . ucfirst($slug) . '</h1><h2 class="section-title">More</h2>');
$files['plain/index.html'] = $page('Plain', '<h1>Plain</h1>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$theme = null;
foreach ($plan['writes'] as $write) if ('theme.json' === ($write['target_path'] ?? '')) $theme = json_decode($write['payload']['data'], true);
$elements = $theme['styles']['elements'];
$families = array_column($theme['settings']['typography']['fontFamilies'], 'fontFamily', 'slug');
$presets = array_column($theme['settings']['typography']['fontSizes'] ?? array(), 'size', 'slug') + $families + array_column($theme['settings']['color']['palette'], 'color', 'slug');
$value = static fn(?string $written): ?string => null === $written ? null : ($presets[preg_replace('/^var:preset\|[^|]+\||^var\(--wp--preset--(?:font-size|font-family|color)--|\)$/', '', $written)] ?? $written);

$h1 = $elements['h1'] ?? array();
$assert('Brand,sans-serif' === str_replace(', ', ',', (string) $value($h1['typography']['fontFamily'] ?? null)), 'h1 states the family pages render: ' . json_encode($h1));
$assert('56px' === $value($h1['typography']['fontSize'] ?? null), 'h1 states the size pages render: ' . json_encode($h1));
$assert('600' === ($h1['typography']['fontWeight'] ?? null), 'h1 states the weight pages render: ' . json_encode($h1));
$assert('#0152db' === $value($h1['color']['text'] ?? null), 'h1 states the colour pages render: ' . json_encode($h1));
$assert('35px' === $value($h1['@mobile']['typography']['fontSize'] ?? null), 'h1 states the phone size pages render: ' . json_encode($h1));
$assert('600' === ($elements['h2']['typography']['fontWeight'] ?? null), 'h2 states the weight pages render: ' . json_encode($elements['h2'] ?? null));
foreach ($elements as $element => $styles) $assert(!str_contains((string) $value($styles['typography']['fontFamily'] ?? null), 'Phantomhead'), $element . ' names no font the pages cannot paint: ' . json_encode($styles));

$markup = array_column($plan['pages'], 'canonical_block_markup', 'title');
$heading = static function (string $page, string $text) use ($markup): array {
    preg_match('/<!-- wp:heading (\{(?:(?!-->).)*\}) -->\s*<h\d[^>]*>' . $text . '</s', $markup[$page], $match);
    return json_decode($match[1] ?? '[]', true);
};
$plain = $heading('Plain', 'Plain');
$assert('67px' === $value($plain['style']['typography']['fontSize'] ?? $plain['fontSize'] ?? null) || '67px' === $presets[$plain['fontSize'] ?? ''], 'A heading without a class keeps its size on its block: ' . json_encode($plain));
$assert('48px' === ($plain['style']['@mobile']['typography']['fontSize'] ?? null), 'and its phone size: ' . json_encode($plain));
$assert('400' === ($plain['style']['typography']['fontWeight'] ?? null), 'and its weight: ' . json_encode($plain));
$family = $plain['fontFamily'] ?? null;
$assert('Phantomhead' === ($families[$family] ?? $plain['style']['typography']['fontFamily'] ?? null), 'and its family: ' . json_encode($plain));
$assert('#000000' === $value($plain['textColor'] ?? $plain['style']['color']['text'] ?? null) || str_starts_with((string) ($presets[$plain['textColor'] ?? ''] ?? ''), '#000'), 'and the colour it inherited: ' . json_encode($plain));
$assert(!isset($heading('About', 'About')['style']['typography']), 'A heading its class styles is left alone: ' . json_encode($heading('About', 'About')));
echo "Heading element captured look passed\n";
