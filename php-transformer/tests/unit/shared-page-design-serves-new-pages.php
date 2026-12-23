<?php
declare(strict_types=1);

// Pages of a blog are entries like its posts: a titled article body beside the
// sidebar. The layout they share is the new-page template, so a page added
// later gets the sidebar, and each captured page stores only its own article.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$document = static fn(string $title, string $column): string => '<!doctype html><html><head><title>' . $title . '</title></head><body><div class="content"><header><h1><a href="/index.html">Field Journal</a></h1></header>'
    . '<div class="columns"><div class="main section">' . $column . '</div><aside class="sidebar"><h2>Guides</h2><ul><li><a href="/index.html">All walks</a></li></ul></aside></div><footer><p>Written outdoors.</p></footer></div></body></html>';
$entry = static fn(string $id, string $title, string $body): string => '<div class="post hentry"><a name="' . $id . '"></a><h3 class="post-title entry-title">' . $title . '</h3><div class="post-body entry-content" id="post-body-' . $id . '"><p>' . $body . '</p><p>Write any time.</p></div></div>';
$page = static fn(string $slug, string $id, string $title, string $body): array => array('path' => $slug . '.html', 'content' => $document('Field Journal: ' . $title, $entry($id, $title, $body)), 'metadata' => array('route_path' => '/' . $slug));

$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $document('Field Journal', '<p>Walks around the valley.</p>')),
    $page('contact', '201', 'Contact', 'Send a letter.'),
    $page('about', '202', 'About', 'A walker who writes.'),
)))->toArray());

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$new = $templates['authored-page'] ?? '';
foreach (array('Guides', 'All walks', '<!-- wp:post-title', '<!-- wp:post-content') as $part) $assert(1 === substr_count($new, $part), 'the new-page template holds ' . $part . ' once', $new);
foreach (array('Contact', 'About', '201', '202') as $own) $assert(!str_contains($new, $own), 'the new-page template holds nothing of one page: ' . $own, $new);
$pages = array_column($plan['pages'], null, 'source_path');
foreach (array('contact.html' => 'Send a letter.', 'about.html' => 'A walker who writes.') as $path => $body) {
    $assert('authored-page' === ($pages[$path]['route_template'] ?? null), $path . ' renders through the shared design', $pages[$path]['route_template'] ?? null);
    $assert(str_contains($pages[$path]['canonical_block_markup'], $body) && !str_contains($pages[$path]['canonical_block_markup'], 'All walks'), $path . ' stores only its article', $pages[$path]['canonical_block_markup']);
}
$names = array_column($plan['theme']['customTemplates'] ?? $plan['theme']['theme_json']['customTemplates'] ?? array(), 'name');
$assert($names === array_values(array_unique($names)), 'each custom template is registered once', $names);

fwrite(STDOUT, "shared page design serves new pages: passed\n");
