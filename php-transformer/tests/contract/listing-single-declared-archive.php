<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$files = array(
    array('path' => 'website/index.html', 'content' => '<main><h1>Field journal</h1></main>'),
    array('path' => 'website/river.html', 'content' => '<main><h1>River</h1><p>The water rose during the storm.</p></main>'),
    array('path' => 'website/collections/River%20Notes/index.html', 'content' => '<main><h1>River Notes</h1><article id="river-card"><h2><a href="/river.html">River</a></h2><p>The banks were flooded.</p></article></main>'),
    array('path' => 'website/collections/Review/index.html', 'content' => '<main><h1>Review</h1><article><p><a href="/river.html">Review this entry</a></p></article></main>'),
);
$index = json_encode(array(
    'schema' => 'capture/content-index/v1',
    'posts' => array(array('path' => '/river.html', 'kind' => 'post', 'permalink' => 'https://example.org/river.html', 'published' => '2026-05-02T12:00:00Z', 'title' => 'River', 'terms' => array('River Notes', 'Review'))),
    'terms' => array(
        array('path' => '/collections/River%20Notes/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/collections/River%20Notes', 'name' => 'River Notes'),
        array('path' => '/collections/Review/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/collections/Review', 'name' => 'Review'),
    ),
), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => withContentIndex($files, $index)))->toWordPressSitePlanView()['wordpress_site_plan'];
$terms = array_column($plan['taxonomy_entities'], null, 'slug');
$template = $terms['river-notes']['archive']['presentation_markup'] ?? '';
if (array('website/river.html') !== ($terms['river-notes']['membership_source_paths'] ?? null) || !str_contains($template, '"inherit":true') || !str_contains($template, 'wp:post-title') || str_contains($template, 'river-card')) throw new RuntimeException('The sole declared card must become a post template without its instance ID.');
foreach ($plan['diagnostics'] as $diagnostic) {
    if ('wordpress_site_plan_listing_query_declined' === $diagnostic['code'] && 'website/collections/Review/index.html' === $diagnostic['source_path'] && 'unsafe_card_template:title' === $diagnostic['reason_code']) {
        echo "listing-single-declared-archive: passed\n";
        return;
    }
}
throw new RuntimeException('A single card without a proven title must report its decline.');
