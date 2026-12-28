<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Two device headers are one masthead. A link target captured inside the second
// leaves the header, because it belongs to one route. It must not end up
// between the two: then only the first is shared, and the second stays in the
// page below the shared part that already renders both.

$visibility = '<style data-blocks-engine-capture-device-visibility="">html:not([data-blocks-engine-capture-selected-document="mobile"]) [data-blocks-engine-capture-device-only="mobile"],html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>';
$phone = '<header id="masthead--data-blocks-engine-capture-mobile" tabindex="-1" data-blocks-engine-capture-device-only="mobile"><nav><a href="/bread/">Bread</a><a href="/cakes/">Cakes</a></nav></header>';
$desktop = '<header id="masthead" tabindex="-1" data-blocks-engine-capture-device-hide="mobile"><nav><a href="/bread/">Our breads</a><a href="/cakes/">Our cakes</a></nav></header>';
$files = array();
foreach (array('index.html' => 'Bakery', 'bread/index.html' => 'Bread', 'cakes/index.html' => 'Cakes', 'hours/index.html' => 'Hours') as $path => $title) {
    $target = 'hours/index.html' === $path ? '<span id="opening" data-blocks-engine-capture-anchor-target="opening" aria-hidden="true" style="position:absolute;width:0;height:0"></span>' : '';
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title>' . $visibility . '<style>#frame{display:grid}header{padding:12px}</style></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><div id="frame">'
        . $phone . str_replace('</header>', $target . '</header>', $desktop) . '<main><h1>' . $title . '</h1><p>Fresh from the oven.</p><a href="#opening">Up</a></main></div></div></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$templates = ThemeTemplates::rendered($plan);
foreach ($plan['pages'] as $page) {
    $template = $templates[$page['route_template'] ?? ($page['entrypoint'] ? 'front-page' : 'page')];
    $rendered = $template . $page['canonical_block_markup'];
    foreach ($parts as $slug => $markup) {
        $rendered .= str_repeat($markup, substr_count($template, '"slug":"' . $slug . '"'));
    }
    if ('hours/index.html' === $page['source_path']) {
        if (1 !== substr_count($rendered, 'id="opening"')) throw new RuntimeException('The route must keep its link target.');
    }
    foreach (array('masthead', 'masthead--data-blocks-engine-capture-mobile') as $id) {
        $count = preg_match_all('/<header\b[^>]*\bid="' . preg_quote($id, '/') . '"/', $rendered);
        if (1 !== $count) {
            throw new RuntimeException($page['source_path'] . ' must render the header ' . $id . ' once, not ' . $count . ' times.');
        }
    }
}

echo "Device header boxes with a link target inside render once each.\n";
