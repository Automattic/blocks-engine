<?php
declare(strict_types=1);

// @blocks-engine-test own-process
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$files = array(array('path' => 'website/index.html', 'content' => '<main><h1>Field journal</h1></main>'));
$posts = $cards = array();
foreach (array(3 => 'Estuary', 2 => 'Pond', 1 => 'Stream') as $day => $title) {
    $path = '/' . strtolower($title) . '.html';
    $date = '2026-05-0' . $day;
    $time = '<time datetime="' . $date . 'T12:00:00Z">' . $date . '</time>';
    $posts[] = array('path' => $path, 'kind' => 'post', 'permalink' => 'https://example.org' . $path, 'published' => $date . 'T12:00:00Z', 'title' => $title, 'terms' => array('Waterways'));
    $files[] = array('path' => 'website' . $path, 'content' => '<main><article><h1>' . $title . '</h1>' . $time . '<p>A journal entry about water.</p></article></main>');
    $cards[] = '<article><h2><a href="' . $path . '">' . $title . '</a></h2>' . $time . '</article>';
}
$files[] = array('path' => 'website/2026/05/index.html', 'content' => '<main>' . implode('', array_slice($cards, 0, 2)) . '</main>');
$files[] = array('path' => 'website/collections/Waterways/index.html', 'content' => '<main>' . $cards[0] . '</main>');
$index = json_encode(array('schema' => 'capture/content-index/v1', 'posts' => $posts, 'terms' => array(
    array('path' => '/collections/Waterways/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org/collections/Waterways', 'name' => 'Waterways'),
)), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'class_namespace' => 'field-journal', 'files' => withContentIndex($files, $index)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
foreach (array('date-2026-05' => 2, 'tag-waterways' => 1) as $slug => $count) {
    $template = $templates[$slug] ?? '';
    if (!str_contains($template, '"inherit":true') || !str_contains($template, '"perPage":' . $count) || !str_contains($template, 'wp:query-pagination-next')) {
        throw new RuntimeException("{$slug} must retain an inherited, paginated query for {$count} cards.");
    }
}

// Exercise the generated theme hook against the WP_Query contract. Core
// reads posts_per_archive_page after pre_get_posts, before issuing SQL and
// computing LIMIT and max_num_pages for the inherited post template/pager.
$hooks = array();
function add_action(string $name, mixed $callback): void { $GLOBALS['hooks'][$name][] = $callback; }
function add_filter(string $name, mixed $callback): void {}
function remove_action(string $name, mixed $callback): void {}
final class WP_Query
{
    public function __construct(public array $vars, private readonly string $kind, private readonly ?object $object = null, private readonly bool $main = true) {}
    public function is_main_query(): bool { return $this->main; }
    public function is_archive(): bool { return in_array($this->kind, array('date', 'term'), true); }
    public function is_feed(): bool { return !empty($this->vars['feed']); }
    public function is_date(): bool { return 'date' === $this->kind; }
    public function is_author(): bool { return false; }
    public function is_tag(): bool { return 'term' === $this->kind; }
    public function is_tax(): bool { return false; }
    public function is_category(): bool { return false; }
    public function get_queried_object(): ?object { return $this->object; }
    public function get(string $key): mixed { return $this->vars[$key] ?? ''; }
    public function set(string $key, mixed $value): void { $this->vars[$key] = $value; }
}
$bootstrap = array_column($plan['writes'], null, 'kind')['theme_bootstrap'];
eval('?>' . ($bootstrap['canonical_payload'] ?? $bootstrap['payload']['data']));

$date = array('year' => 2026, 'monthnum' => 5);
$term = (object) array('taxonomy' => 'post_tag', 'slug' => 'waterways');
foreach (array(
    array(new WP_Query($date, 'date'), 2, 1),
    array(new WP_Query($date + array('paged' => 2), 'date'), 2, 2),
    array(new WP_Query(array(), 'term', $term), 1, 1),
    array(new WP_Query(array('paged' => 2), 'term', $term), 1, 2),
    array(new WP_Query($date + array('day' => 1), 'date'), 10, 1),
    array(new WP_Query(array(), 'term', (object) array('taxonomy' => 'category', 'slug' => 'waterways')), 10, 1),
    array(new WP_Query($date, 'date', main: false), 10, 1),
    array(new WP_Query($date + array('feed' => 'rss2'), 'date'), 10, 1),
    array(new WP_Query(array(), 'home'), 10, 1),
) as [$query, $perPage, $page]) {
    $original = $query->vars;
    foreach ($hooks['pre_get_posts'] ?? array() as $hook) $hook($query);
    $actual = $query->get('posts_per_archive_page') ?: ($query->get('posts_per_page') ?: 10);
    if ($perPage !== $actual || $original !== array_diff_key($query->vars, array('posts_per_archive_page' => true, 'posts_per_page' => true))) {
        throw new RuntimeException('Use the captured size only on matching main archive queries, without altering their scope or page number.');
    }
    if (2 === $page) {
        $remaining = array_slice(array_column($posts, 'title'), $actual, $actual);
        if (array(2 => array('Stream'), 1 => array('Pond'))[$perPage] !== $remaining) throw new RuntimeException('Pagination must continue at the captured boundary.');
    }
}
echo "listing-archive-page-size: passed\n";
