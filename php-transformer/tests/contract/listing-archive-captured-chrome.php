<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$header = '<header><a href="/">Field journal masthead</a></header>';
$footer = '<footer><p>Field journal colophon</p></footer>';
$cards = '<main><article><h2><a href="/river.html">River</a></h2></article></main>';
$files = array(
    array('path' => 'website/index.html', 'content' => $header . '<main><h1>Field journal</h1></main>' . $footer),
    array('path' => 'website/river.html', 'content' => $header . '<main><article><h1>River</h1><p>The water rose during the storm.</p></article></main>' . $footer),
    array('path' => 'website/collections/Wetlands/index.html', 'content' => $header . $cards . $footer),
    array('path' => 'website/collections/Waterways/index.html', 'content' => $cards . $footer),
);
$index = json_encode(array(
    'schema' => 'capture/content-index/v1',
    'posts' => array(array('path' => '/river.html', 'kind' => 'post', 'permalink' => 'https://example.org/river.html', 'published' => '2026-05-02T12:00:00Z', 'title' => 'River', 'terms' => array('Wetlands', 'Waterways'))),
    'terms' => array(
        array('path' => '/collections/Wetlands/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/collections/Wetlands', 'name' => 'Wetlands'),
        array('path' => '/collections/Waterways/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/collections/Waterways', 'name' => 'Waterways'),
    ),
), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => withContentIndex($files, $index)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
foreach (array('tag-wetlands' => true, 'tag-waterways' => false) as $slug => $hasHeader) {
    $markup = $templates[$slug];
    $markup = preg_replace_callback('/<!-- wp:template-part \{[^\n]*?"slug":"([^"]+)"[^\n]*?\/-->/', static fn(array $match): string => $parts[$match[1]], $markup);
    if (!str_contains($markup, '"inherit":true') || (int) $hasHeader !== substr_count($markup, 'Field journal masthead') || 1 !== substr_count($markup, 'Field journal colophon')) {
        throw new RuntimeException("{$slug} should render a live archive with its own header and footer coverage.");
    }
}
echo "listing-archive-captured-chrome: passed\n";
