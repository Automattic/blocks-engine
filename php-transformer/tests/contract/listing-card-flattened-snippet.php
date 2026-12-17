<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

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
foreach ($plan['pages'] as $page) {
    if (!preg_match('~^notes/entry-([1-3])/index\.html$~', $page['source_path'], $entry)) continue;
    if ('Plot ' . $entry[1] . ' was dry. Rain arrived…' !== ($page['metadata']['excerpt'] ?? null)) throw new RuntimeException('The post must keep its own captured snippet.');
}
fwrite(STDOUT, "listing-card-flattened-snippet: passed\n");
