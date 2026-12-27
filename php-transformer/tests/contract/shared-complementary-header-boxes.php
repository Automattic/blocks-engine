<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

$visibility = '<style data-blocks-engine-capture-device-visibility="">html:not([data-blocks-engine-capture-selected-document="mobile"]) [data-blocks-engine-capture-device-only="mobile"],html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>';
$chrome = '<header id="masthead--data-blocks-engine-capture-mobile" tabindex="-1" data-blocks-engine-capture-device-only="mobile"><nav><a href="/bread/">Bread</a><a href="/cakes/">Cakes</a></nav></header>'
    . '<header id="masthead" tabindex="-1" data-blocks-engine-capture-device-hide="mobile"><nav><a href="/bread/">Our breads</a><a href="/cakes/">Our cakes</a></nav></header>';
$files = array();
foreach (array('index.html' => 'Bakery', 'bread/index.html' => 'Bread', 'cakes/index.html' => 'Cakes') as $path => $title) {
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title>' . $visibility . '<style>#frame{display:grid}header{padding:12px}</style></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><div id="frame">'
        . $chrome . '<main><h1>' . $title . '</h1><p>Fresh from the oven.</p></main></div></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
if (1 !== count($headers) || 2 !== substr_count($headers[0]['canonical_block_markup'], '<header')) {
    throw new RuntimeException('The two gated header boxes must share one part even when their menus differ.');
}
$markup = $headers[0]['canonical_block_markup'];
$css = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
foreach (array('only' => 'masthead--data-blocks-engine-capture-mobile', 'hide' => 'masthead') as $gate => $id) {
    if (!preg_match('/<header\b(?=[^>]*\bid="' . preg_quote($id, '/') . '")(?=[^>]*(?:device-' . $gate . '="mobile"|device-' . $gate . '-mobile\b))[^>]*>/', $markup)) {
        throw new RuntimeException('Each header must keep its original id and visibility gate.');
    }
    if (!preg_match('/device-' . $gate . '(?:-mobile\b|[^{}]*mobile)[^{}]*\{\s*display\s*:\s*none/', $css)) {
        throw new RuntimeException('Moving the header must retain the CSS for each visibility gate.');
    }
}
$templates = ThemeTemplates::rendered($plan);
foreach ($plan['pages'] as $page) {
    $template = $templates[$page['route_template'] ?? ($page['entrypoint'] ? 'front-page' : 'page')];
    $reference = strpos($template, '"slug":"' . $headers[0]['slug'] . '"');
    $frame = strpos($template, 'id="frame"');
    $content = strpos($template, '<!-- wp:post-content');
    if (false === $frame || false === $reference || false === $content || $frame >= $reference || $reference >= $content
        || str_contains($page['canonical_block_markup'], '<header')) {
        throw new RuntimeException('The template must render the shared masthead inside the authored frame, before the route content, with no page-owned copy.');
    }
}

echo "Complementary device header boxes share one template part in their authored frame.\n";
