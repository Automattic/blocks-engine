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
$css = '*{box-sizing:border-box}.container{max-width:1280px;margin-left:auto;margin-right:auto;padding-left:20px;padding-right:20px}@font-face{font-family:Brand;src:url(brand.woff2) format("woff2")}'
    . 'body{font-family:Brand,sans-serif;font-size:16px;color:#000;background:#fff}'
    . 'h1{font-family:Phantomhead;font-size:67px;font-weight:400;line-height:1.1}'
    . 'h2{font-family:Phantomhead;font-size:41px;font-weight:400;line-height:1.2}'
    . 'h5{font-family:Phantomhead;font-size:22px;font-weight:500}'
    . 'h4{font-size:30px;line-height:1.3}'
    . '.page-title{font-family:Brand,sans-serif;font-size:56px;font-weight:600;color:#0152db;text-align:center}'
    . '.section-title{font-family:Brand,sans-serif;font-weight:600}'
    . '@media (max-width:767px){h1{font-size:48px}h4{font-size:22px}.page-title{font-size:35px}}'
    . '@media (max-width:991px){.cards{grid-template-columns:1fr 1fr;gap:20px;padding:12px}.split{flex-direction:column;width:100%}}@media (max-width:767px){.cards{grid-template-columns:1fr;gap:10px;padding:8px}.split{display:block;margin:0}}';
$page = static fn(string $title, string $body): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body><main><section><div class="container">' . $body . '<div class="cards"><p>One</p><p>Two</p></div><p class="split">Some words about the topic of this page.</p></div></section></main></body></html>';
$files = array('site.css' => $css, 'brand.woff2' => 'wOF2');
$files['index.html'] = $page('Home', '<h1 class="page-title">Home</h1><h2 class="section-title">First</h2><h5>Note</h5>');
foreach (array('about', 'team', 'terms') as $slug) $files[$slug . '/index.html'] = $page(ucfirst($slug), '<h1 class="page-title">' . ucfirst($slug) . '</h1><h2 class="section-title">More</h2>');
$files['mixed/index.html'] = $page('Mixed', '<h1 class="page-title">Mixed</h1><h4>Shrinks</h4>');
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
// WordPress prints no `@mobile` state of an element, so the size itself spans both.
$assert(1 === preg_match('/^clamp\(35px, calc\((-?[\d.]+)px \+ ([\d.]+)vw\), 56px\)$/', (string) $value($h1['typography']['fontSize'] ?? null), $ramp), 'h1 states the phone and desktop sizes pages render: ' . json_encode($h1));
$assert(abs($ramp[1] + $ramp[2] * 7.67 - 35) < 0.1 && abs($ramp[1] + $ramp[2] * 9.91 - 56) < 0.1, 'the size changes between the theme\'s phone and tablet bounds: ' . json_encode($h1));
foreach ($elements as $element => $styles) $assert(!isset($styles['@mobile']) && !isset($styles['@tablet']), $element . ' states nothing WordPress does not print: ' . json_encode($styles));
$assert('600' === ($h1['typography']['fontWeight'] ?? null), 'h1 states the weight pages render: ' . json_encode($h1));
$assert('#0152db' === $value($h1['color']['text'] ?? null), 'h1 states the colour pages render: ' . json_encode($h1));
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
// Its page is the only one with an h4, so the element states exactly its sizes; the ramp between them is not what it rendered.
$shrinks = $heading('Mixed', 'Shrinks');
$assert('30px' === $value($shrinks['style']['typography']['fontSize'] ?? $shrinks['fontSize'] ?? null) || '30px' === $presets[$shrinks['fontSize'] ?? ''], 'A heading that follows a size with a phone value keeps both on its block: ' . json_encode($shrinks) . json_encode($elements['h4'] ?? null));
$assert('22px' === ($shrinks['style']['@mobile']['typography']['fontSize'] ?? null), 'and its phone size: ' . json_encode($shrinks));
$assert(array() === array_intersect_key($heading('About', 'About')['style']['typography'] ?? array(), array('fontSize' => true, 'fontWeight' => true, 'lineHeight' => true, 'fontFamily' => true)), 'A heading its class styles is left alone: ' . json_encode($heading('About', 'About')));

// Titles the source never had take the look its page titles share.
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug') + array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$assert(1 === preg_match('/<!-- wp:heading (\{.*?\}) --><h1 class="([^"]*)"[^>]*>Page not found</s', $templates['404'], $match), 'The 404 has a title: ' . $templates['404']);
$captured = $heading('About', 'About');
$assert($captured['className'] === json_decode($match[1], true)['className'] && in_array('page-title', explode(' ', $match[2]), true), 'The 404 title takes the class page titles share: ' . $match[0]);
$assert(1 === preg_match('/<!-- wp:post-title (\{.*?\}) \/-->/s', $templates['authored-page'] . ($templates['authored-title'] ?? ''), $match), 'A new page has a title: ' . $templates['authored-page']);
$title = json_decode($match[1], true);
$assert(1 === $title['level'] && $captured['className'] === ($title['className'] ?? null) && ($captured['style'] ?? null) === ($title['style'] ?? null), 'A new page title takes the look page titles share: ' . $match[1]);
echo "Heading element captured look passed\n";
