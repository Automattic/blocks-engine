<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// WordPress, as far as the emitted template hierarchy filters read it: post 1
// is the captured post, post 2 the same post without its identity, post 3 one
// written after the import.
$GLOBALS['filters'] = array();
$GLOBALS['queried'] = 0;
function add_filter(string $hook, mixed $callback, ...$rest): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function get_queried_object_id(): int { return $GLOBALS['queried']; }
function get_page_template_slug(int $id): string { return ''; }
function get_post_meta(int $id, string $key, bool $single): string { return 1 === $id && '_blocks_engine_reconciliation_identity' === $key ? 'captured' : ''; }
function get_post_type(int $id): string { return 'post'; }
function get_posts(array $query): array { return array('captured' => array(1), 'captured-route' => array(2), 'written-later' => array(3))[$query['name']] ?? array(); }
function get_permalink(int $id): string { return 'https://example.test/' . (3 === $id ? 'written-later/' : trim($GLOBALS['captured_path'], '/') . '/'); }
function get_page_uri(int $id): string { return 'written-later'; }
function wp_parse_url(string $url, int $component): mixed { return parse_url($url, $component); }

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) throw new RuntimeException($message . (null === $context ? '' : "\n" . json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))); };

// The home page holds only a heading and the one captured post is empty and
// shows no title, so nothing says how the site lays out a page or an article.
$document = static fn(string $title, string $body): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title><style>body{margin:0}</style></head><body><header class="site-header"><nav aria-label="Main"><a href="/">Home</a> <a href="/2025/01/first.html">First</a></nav></header><main>' . $body . '</main><footer class="site-footer"><p>© Example Journal</p></footer></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $document('Example Journal', '<h1>Example Journal</h1>')),
    array('path' => '2025/01/first.html', 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => 'First', 'slug' => 'first', 'published' => '2025-01-10T00:00:00Z')), 'content' => $document('First', '')),
)))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');

// A new entry shows its title over its content in a padded, centered column
// between the shared header and footer.
$new = $templates['authored-page'] ?? '';
$assert(1 === preg_match('~"slug":"header".*<!-- wp:group (\{.*?\}) --><main class="wp-block-group" style="padding-right:20px;padding-left:20px"><!-- wp:post-title \{"level":1\} /--><!-- wp:post-content /--></main><!-- /wp:group -->.*"slug":"footer"~s', $new, $match), 'a new entry has a title and a padded column inside the shared shell', $templates);
$assert('constrained' === (json_decode($match[1], true)['layout']['type'] ?? null), 'the column is centered at a readable width', $new);
// The captured post keeps its own template, which shows nothing its source lacks.
$assert(isset($templates['single']) && !str_contains($templates['single'], 'wp:post-title'), 'the captured post gains no title', $templates);

$GLOBALS['captured_path'] = (string) array_column($plan['pages'], null, 'post_type')['post']['route']['path'];
foreach ($plan['writes'] as $write) if ('functions.php' === $write['target_path']) eval(substr($write['payload']['data'], 5));
$select = static function (string $type, int $id): string {
    $GLOBALS['queried'] = $id;
    $hierarchy = array("{$type}.php");
    foreach ($GLOBALS['filters']["{$type}_template_hierarchy"] ?? array() as $filter) $hierarchy = $filter($hierarchy);
    return basename($hierarchy[0], '.php');
};
foreach (array('captured post' => array('single', 1, 'single'), 'captured post without its identity' => array('single', 2, 'single'), 'new post' => array('single', 3, 'authored-page'), 'new page' => array('page', 3, 'authored-page')) as $name => [$type, $id, $expected]) {
    $assert($expected === $select($type, $id), "{$name} renders through {$expected}.html", $select($type, $id));
}

// The editor asks for a template by name, with no queried entry. It gets the
// template the published entry renders through, before the first save too.
$GLOBALS['queried'] = 0;
foreach (array(
    'unsaved post' => array('single', array('single-post', 'single', 'singular', 'index'), 'authored-page'),
    'saved new post' => array('single', array('single-post-written-later', 'single-post', 'single', 'singular', 'index'), 'authored-page'),
    'captured post' => array('single', array('single-post-captured', 'single-post', 'single', 'singular', 'index'), 'single'),
    'captured post without its identity' => array('single', array('single-post-captured-route', 'single-post', 'single', 'singular', 'index'), 'single'),
    'unsaved page' => array('page', array('page', 'singular', 'index'), 'authored-page'),
    'saved new page' => array('page', array('page-written-later', 'page', 'singular', 'index'), 'authored-page'),
    'captured page' => array('page', array('page-captured', 'page', 'singular', 'index'), 'page'),
) as $name => [$type, $hierarchy, $expected]) {
    foreach ($GLOBALS['filters']["{$type}_template_hierarchy"] ?? array() as $filter) $hierarchy = $filter($hierarchy);
    $resolved = array_values(array_intersect($hierarchy, array_keys($templates)))[0] ?? null;
    $assert($expected === $resolved, "the editor resolves {$expected}.html for the {$name}", $hierarchy);
}

// Core edits posts outside their template, without the column around them. A
// new post opens inside it; a captured one keeps core's default.
$mode = static function (string $type, int $id): ?string {
    $settings = array();
    foreach ($GLOBALS['filters']['block_editor_settings_all'] ?? array() as $filter) $settings = $filter($settings, (object) array('post' => (object) array('ID' => $id, 'post_type' => $type)));
    return $settings['defaultRenderingMode'] ?? null;
};
$assert('template-locked' === $mode('post', 3), 'a new post opens inside its template');
$assert(null === $mode('post', 1) && null === $mode('post', 2), 'a captured post keeps the default editor mode');

echo "new-entry-plain-layout: ok\n";
