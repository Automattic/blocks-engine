<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A site builder reserves a strip above its masthead with an empty sized box.
// The masthead claims role="main", so the header shell is the nested chrome
// inside it, and the empty box leads that chrome in document order. A header
// part that leaves the page renders before all page content, so the box must
// leave with it: left in the page, it renders below the header and the header
// moves up by the box's height.
$document = static fn(string $title): string => '<div class="page"><div class="masthead" role="main"><div id="promo"><div style="width: 100%; min-height: 50px;"></div></div>'
    . '<section class="banner"><div class="bar"><nav class="menu"><a href="/">Site Title</a> <a href="/about/">About</a></nav></div><div class="hero"><h1>' . $title . '</h1></div></section></div>'
    . '<div class="body"><p>Body of ' . $title . '</p></div><footer class="site-footer"><p>Footer</p></footer></div>';
$page = static fn(string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $document($title) . '</div>'
    . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $document($title) . '</div></body></html>';
$files = array(
    'site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}body{margin:0}.bar{padding:10px}',
    'index.html' => $page('Home'),
    'about/index.html' => $page('About'),
);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$parts = array();
foreach ($plan['template_parts'] as $part) $parts[$part['slug']] = $part;
$header = $parts['header'] ?? null;
if (!is_array($header) || 'shared_shell' !== ($header['placement']['kind'] ?? null)) {
    throw new RuntimeException('Expected a detached shared header part.');
}
$markup = (string) $header['canonical_block_markup'];
$variants = array();
foreach (array_slice(explode('<!-- wp:group {"className":"data-blocks-engine-capture-', $markup), 1) as $variant) $variants[strtok($variant, '-')] = $variant;
foreach (array('desktop', 'mobile') as $device) {
    if (!isset($variants[$device])) throw new RuntimeException('Missing header capture variant: ' . $device . "\n" . $markup);
    $spacer = strpos($variants[$device], '"minHeight":"50px"');
    $landmark = strpos($variants[$device], '<header');
    if (false === $spacer || false === $landmark || $spacer > $landmark) {
        throw new RuntimeException('The leading spacer must precede the header in its capture variant: ' . $device . "\n" . $markup);
    }
}
foreach ($plan['pages'] as $routePage) {
    $content = (string) $routePage['canonical_block_markup'];
    if (1 !== preg_match('/data-blocks-engine-capture-desktop-document(.*?)data-blocks-engine-capture-mobile-document/s', $content, $desktop)) {
        throw new RuntimeException('Missing page capture document: ' . $routePage['source_path']);
    }
    if (str_contains($desktop[1], 'minHeight') || str_contains($desktop[1], 'wp:navigation')) {
        throw new RuntimeException('The extracted header leaves its spacer in page content: ' . $routePage['source_path'] . "\n" . $content);
    }
}

// A header referenced in place leaves the spacer where it stands.
$single = static fn(string $title): string => '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>' . $document($title) . '</body></html>';
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('site.css' => 'body{margin:0}', 'index.html' => $single('Home'), 'about/index.html' => $single('About'))))->toArray());
foreach ($plan['template_parts'] as $part) {
    if ('header' === $part['area'] && str_contains((string) $part['canonical_block_markup'], 'minHeight')) {
        throw new RuntimeException('An inline header part must not copy the spacer it is rendered after.');
    }
}

echo "leading-spacer-detached-header: passed\n";
