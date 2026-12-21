<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingExcerptProjection;

// A neutral three-card reduction with clipped, flattened article text and
// the per-instance attributes that accompany it in a captured listing.
$cards = '';
$files = array();
for ($n = 3; $n >= 1; --$n) {
    $href = '/tag/field-notes/';
    $route = '/notes/entry-' . $n . '/';
    $title = 'Field note ' . $n;
    $date = '2026-01-0' . $n . 'T15:00:00Z';
    $id = '090' . $n;
    $first = 'Plot ' . $n . ' was dry.';
    $cards .= '<article><div><a name="' . $id . '"></a><h3><a href="' . $route . '">' . $title . '</a></h3>'
        . '<div data-title="' . $title . '"><button id="toggle-' . $id . '" aria-controls="panel-' . $id . '">Options</button><div id="panel-' . $id . '">Print</div></div>'
        . '<p><a href="' . $route . '" rel="bookmark"><time datetime="' . $date . '">January ' . $n . ', 2026</time></a></p>'
        . '<div id="summary-' . $id . '"><div>' . $first . ' &nbsp; Rain arrived…</div></div><p><a href="' . $route . '" title="' . $title . '">Read more</a></p></div></article>';
    $files[ltrim($route, '/') . 'index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . '"><meta name="description" content="Garden journal ' . $n . '"></head><body><main><h1>' . $title . '</h1><p>' . $first . '</p><p>Rain arrived in the afternoon on day ' . $n . '.</p><p><a rel="tag" href="' . $href . '">Field Notes</a></p></main></body></html>';
}
$files['index.html'] = '<main><h1>Garden journal</h1></main>';
$files['tag/field-notes/index.html'] = '<main><h1>Field Notes</h1><section>' . $cards . '</section></main>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$template = array_column($plan['templates'], 'canonical_block_markup', 'slug')['tag-field-notes'] ?? '';
foreach (array('wp:query ', '"inherit":true', 'wp:post-title', 'wp:post-excerpt', 'wp:post-date {"isLink":true', 'wp:read-more') as $binding) {
    if (!str_contains($template, $binding)) throw new RuntimeException('Missing listing binding: ' . $binding);
}
if (str_contains($template, 'summary-090') || str_contains($template, '/notes/entry-') || str_contains($template, 'wp:post-content')) {
    throw new RuntimeException('The query must not retain an instance ID, hard-code a permalink, or render the full body.');
}
if (!str_contains($template, 'blocksEngineListingExcerpt')) {
    throw new RuntimeException('The card must read the captured snippet even when the importer stores its different description in post_excerpt.');
}
$cardMetadata = array();
foreach ($plan['pages'] as $page) {
    if (!preg_match('~^notes/entry-([1-3])/index\.html$~', $page['source_path'], $entry)) continue;
    $excerpt = 'Plot ' . $entry[1] . ' was dry. Rain arrived…';
    if ($excerpt !== ($page['metadata']['excerpt'] ?? null) || $excerpt !== ($page['metadata']['post_meta']['blocks_engine_listing_excerpt'] ?? null)) throw new RuntimeException('The post must keep its own captured snippet.');
    if (!in_array('Garden journal ' . $entry[1], array_column($page['document_metadata']['meta'], 'content'), true)) throw new RuntimeException('The authored page description must remain available for the head.');
    $cardMetadata[(int) $entry[1]] = $page['metadata']['post_meta'];
}

// Exercise the renderer with the importer’s actual precedence: the block
// receives SEO copy from core, but reads the captured text for its query row.
class WP_Block
{
    public array $context = array('postId' => 2);
}
function add_filter(string $name, Closure $callback, int $priority, int $acceptedArgs): void
{
    $GLOBALS['filters'][$name] = $callback;
}
function get_post_meta(int $id, string $key, bool $single): string
{
    return $GLOBALS['cardMetadata'][$id][$key] ?? '';
}
function esc_html(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

eval(ListingExcerptProjection::bootstrap());
$render = $GLOBALS['filters']['render_block_core/post-excerpt'];
$descriptionHtml = '<div class="wp-block-post-excerpt"><p>Garden journal 2</p></div>';
if ($descriptionHtml !== $render($descriptionHtml, array(), new WP_Block())) throw new RuntimeException('Non-card excerpts must render unmodified.');
$cardHtml = $render($descriptionHtml, array('attrs' => array('metadata' => array('blocksEngineListingExcerpt' => true))), new WP_Block());
if (!str_contains($cardHtml, 'Plot 2 was dry. Rain arrived…') || str_contains($cardHtml, 'Garden journal')) throw new RuntimeException('The excerpt on the front end must be the current card’s captured text.');
fwrite(STDOUT, "listing-card-flattened-snippet: passed\n");
