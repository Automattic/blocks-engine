<?php
declare(strict_types=1);

// Blog posts whose theme prints no date heading share one sidebar design.
// They differ only in what belongs to the entry: a bookmark anchor and body id
// named after the post, and a pager with one direction on the oldest and
// newest post. single.html holds that design, so a new post gets the sidebar.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$document = static fn(string $title, string $column, string $aside = 'Guides'): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><div class="content"><header><h1><a href="/index.html">Field Journal</a></h1></header>'
    . '<div class="columns"><div class="main section">' . $column . '</div><aside class="sidebar"><h2>' . $aside . '</h2><ul><li><a href="/index.html">All walks</a></li></ul></aside>' . ('Field Journal' === $title ? '' : '<ul><li>About the journal</li>' . str_repeat('<li>Walks, tools and weather, noted by hand on the day.</li>', 6) . '</ul>') . '</div><footer><p>Written outdoors.</p></footer></div></body></html>';
$entry = static fn(string $id, string $title, string $body): string => '<div class="post hentry"><a name="' . $id . '"></a><h3 class="post-title entry-title">' . $title . '</h3><div class="post-body entry-content" id="post-body-' . $id . '"><p>' . $body . '</p><p>The path ends at the gate.</p></div></div>';
$pager = static fn(?string $newer, ?string $older): string => '<div class="blog-pager">' . (null === $newer ? '' : '<span id="blog-pager-newer-link"><a href="' . $newer . '">Newer</a></span>') . (null === $older ? '' : '<span id="blog-pager-older-link"><a href="' . $older . '">Older</a></span>') . '<a class="home-link" href="/index.html">Home</a></div>';
$post = static fn(string $path, string $title, string $html): array => array('path' => $path, 'content' => $html, 'metadata' => array('route_path' => '/' . basename($path, '.html'), 'post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => basename($path, '.html'), 'published' => '2026-04-10T08:00:00Z')));

$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    // The home page prints whole entries, so each post keeps its captured frame.
    array('path' => 'index.html', 'content' => $document('Field Journal', $entry('101', '<a href="/north-field">North field</a>', 'Light moves over the hills.') . $entry('102', '<a href="/old-mill">Old mill</a>', 'The wheel still turns.'))),
    $post('north-field.html', 'North field', $document('North field', $entry('101', 'North field', 'Light moves over the hills.') . $pager(null, '/old-mill'))),
    $post('old-mill.html', 'Old mill', $document('Old mill', $entry('102', 'Old mill', 'The wheel still turns.') . $pager('/north-field', null))),
    $post('notes.html', 'Notes', $document('Notes', $entry('103', 'Notes', 'A list of tools.') . $pager(null, null), 'Tools')),
)))->toArray());

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$pages = array_column($plan['pages'], null, 'source_path');
$single = $templates['single'] ?? '';
foreach (array('Guides', 'All walks', '<!-- wp:post-title', '<!-- wp:post-content') as $part) $assert(1 === substr_count($single, $part), 'single.html holds ' . $part . ' once', $single);
foreach (array('North field', 'Old mill', '101', '102', 'Newer', 'Older') as $own) $assert(!str_contains($single, $own), 'single.html holds nothing of one post: ' . $own, $single);
$assert(!str_contains($single, '<!-- wp:html'), 'the slots for one post\'s own chrome are native blocks', $single);
foreach (array('north-field.html', 'old-mill.html') as $path) $assert(!isset($pages[$path]['route_template']), $path . ' renders through single.html', $pages[$path]['route_template'] ?? null);

// An importer drops protected (underscore) fields, so the key is public.
$chrome = json_decode($pages['north-field.html']['metadata']['post_meta']['blocks_engine_single_chrome'] ?? '{}', true);
$assert(str_contains($chrome['blog-pager'] ?? '', 'Older') && !str_contains($chrome['blog-pager'], 'Newer') && str_contains($chrome['bookmark'] ?? '', '101'), 'a post keeps its own pager and anchor', $chrome);
$own = $pages['notes.html']['route_template'] ?? 'single';
$assert('single' !== $own && str_contains($templates[$own], 'Tools'), 'a post with another sidebar keeps its own template', $own);

// The two designs still print the same list: it is stored once.
$holders = array_filter(array_merge($templates, array_column($plan['template_parts'], 'canonical_block_markup', 'slug')), static fn(string $markup): bool => str_contains($markup, 'About the journal'));
$assert(!isset($holders['single'], $holders[$own]) && 1 === count(array_filter(array_keys($holders), static fn(string $slug): bool => str_starts_with($slug, 'article-chrome'))), 'chrome two designs share is one part', array_keys($holders));

fwrite(STDOUT, "shared post design serves new posts: passed\n");
