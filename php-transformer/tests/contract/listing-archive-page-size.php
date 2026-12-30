<?php
declare(strict_types=1);

// @blocks-engine-test own-process
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$files = array(array('path' => 'website/index.html', 'content' => '<main><h1>Field journal</h1></main>'));
$posts = $cards = array();
foreach (array(3 => 'Estuary', 2 => 'Pond', 1 => 'Stream') as $day => $title) {
    $path = '/' . strtolower($title) . '.html';
    $date = '2026-05-0' . $day;
    $time = '<time datetime="' . $date . 'T12:00:00Z">' . $date . '</time>';
    $terms = array(3 => array('Waterways', 'Wetlands', 'Fieldwork'), 2 => array('Wetlands', 'Fieldwork'), 1 => array('Fieldwork'))[$day];
    $posts[] = array('path' => $path, 'kind' => 'post', 'permalink' => 'https://example.org' . $path, 'published' => $date . 'T12:00:00Z', 'title' => $title, 'terms' => $terms);
    $files[] = array('path' => 'website' . $path, 'content' => '<main><article><h1>' . $title . '</h1>' . $time . '<p>A journal entry about water.</p></article></main>');
    $cards[] = '<article><h2><a href="' . $path . '">' . $title . '</a></h2>' . $time . '</article>';
}
$files[] = array('path' => 'website/2026/05/index.html', 'content' => '<main>' . implode('', array_slice($cards, 0, 2)) . '</main>');
$termArchives = array();
$form = '<aside><form action="https://example.org/contact" method="post"><label>Email <input type="email" name="email" required></label><button type="submit">Send</button></form></aside>';
foreach (array('Waterways' => array($cards[0]), 'Wetlands' => array_slice($cards, 0, 2), 'Fieldwork' => $cards) as $name => $listing) {
    $route = '/collections/' . $name;
    $extra = 'Fieldwork' === $name ? '<aside><p>Field notes</p></aside>' : '';
    $files[] = array('path' => 'website' . $route . '/index.html', 'content' => '<main><p>Entries about <span class="archive-label" style="color:#235789">' . $name . '</span></p>' . implode('', $listing) . $extra . $form . '</main>');
    $termArchives[] = array('path' => $route . '/index.html', 'kind' => 'term-archive', 'sourceUrl' => 'https://example.org' . $route, 'name' => $name);
}
$index = json_encode(array('schema' => 'capture/content-index/v1', 'posts' => $posts, 'terms' => $termArchives), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'class_namespace' => 'field-journal', 'files' => withContentIndex($files, $index)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$shared = $templates['tag'] ?? '';
if (isset($templates['tag-waterways']) || isset($templates['tag-wetlands']) || !str_contains($shared, '<!-- wp:query-title ') || !str_contains($shared, 'archive-label') || !str_contains($shared, '"showPrefix":false') || !str_contains($shared, '"inherit":true') || str_contains($shared, 'Waterways') || str_contains($shared, 'Wetlands')) {
    throw new RuntimeException('Equivalent converted archives must share a styled native tag template without captured term data.');
}
$resolved = (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.org/wp-content/themes/field-journal'));
$resolvedTemplates = array_column($resolved['templates'], 'resolved_block_markup', 'slug');
if ($shared !== ($resolvedTemplates['tag'] ?? null) || !str_contains($resolvedTemplates['tag-fieldwork'] ?? '', 'Field notes')) throw new RuntimeException('Resolution preserves the shared design and the distinct archive.');

// Mirror the importer's preflight: only actual plan documents are addressable,
// and only one provider can claim a given source occurrence.
$documents = array();
foreach (array('pages', 'templates', 'template_parts', 'synced_patterns') as $group) {
    foreach ($resolved[$group] ?? array() as $document) {
        if (isset($document['source_path'])) $documents[$document['source_path']] ??= $document;
    }
}
$claims = $forms = array();
foreach (array_merge($resolved['runtime_declarations'], $resolved['runtime_entity_resolution']) as $declaration) {
    foreach ($declaration['payload']['entities'] ?? $declaration['entities'] ?? array() as $entity) {
        foreach ($entity['bindings'] ?? array() as $binding) {
            $source = $binding['source_path'];
            $markup = $documents[$source]['resolved_block_markup'] ?? '';
            $search = $binding['search_block_markup'];
            $occurrence = $binding['occurrence'];
            $claim = $source . "\n" . hash('sha256', $search) . "\n" . $occurrence;
            if ($occurrence < 1 || substr_count($markup, $search) < $occurrence || isset($claims[$claim])) {
                throw new RuntimeException('Every provider binding must claim a unique occurrence in an emitted document: ' . $source);
            }
            $claims[$claim] = true;
            if ('forms' === $declaration['type']) $forms[$documents[$source]['slug']][] = $entity;
        }
    }
}
if (1 !== count($forms['tag'] ?? array()) || 1 !== count($forms['tag-fieldwork'] ?? array()) || 2 !== count($forms['tag'][0]['replaced_fallback_identities'] ?? array())) {
    throw new RuntimeException('The shared form must cover both captured fallbacks without changing the form on the distinct archive.');
}
// The date archive lists two of its three posts. The tag lists all it has, so
// its three cards are no page size: a fourth post belongs beside them.
foreach (array('date-2026-05' => 2, 'tag-fieldwork' => 10) as $slug => $count) {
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
function add_filter(string $name, mixed $callback): void { $GLOBALS['hooks'][$name][] = $callback; }
function is_singular(): bool { return false; }
function is_category(): bool { return false; }
function is_tag(): bool { return true; }
function get_queried_object(): object { return (object) array('taxonomy' => 'post_tag', 'slug' => $GLOBALS['activeTerm']); }
function wp_kses_post(string $html): string { return $html; }
function get_term_link(object $term): string { return 'https://example.org/tag/' . $term->slug . '/'; }
function wp_make_link_relative(string $url): string { return (string) parse_url($url, PHP_URL_PATH); }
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

$GLOBALS['activeTerm'] = 'new-term';
if ('collections/waterways' !== blocks_engine_archive_path(true) || 'tag/new-term' !== blocks_engine_archive_path()) throw new RuntimeException('New tags should borrow the captured styling context without borrowing the source route identity.');
$GLOBALS['activeTerm'] = 'wetlands';
if ('collections/wetlands' !== blocks_engine_archive_path()) throw new RuntimeException('Captured tags retain their own styling context.');
$titleAttrs = PostBlocks::sourceAttributes(strstr($shared, '<!-- wp:query-title '));
$titleHook = $hooks['render_block_core/query-title'][0] ?? null;
if (!is_callable($titleHook) || !preg_match('~Entries about <[^>]+class="[^\"]*archive-label[^\"]*"[^>]*>New Term</[^>]+>~', $titleHook('<p>New Term</p>', array('attrs' => $titleAttrs)))) throw new RuntimeException('The title block uses the queried name inside the captured inline label carrier.');

$date = array('year' => 2026, 'monthnum' => 5);
$term = (object) array('taxonomy' => 'post_tag', 'slug' => 'waterways');
foreach (array(
    array(new WP_Query($date, 'date'), 2, 1),
    array(new WP_Query($date + array('paged' => 2), 'date'), 2, 2),
    array(new WP_Query(array(), 'term', $term), 10, 1),
    array(new WP_Query(array('paged' => 2), 'term', (object) array('taxonomy' => 'post_tag', 'slug' => 'wetlands')), 10, 1),
    array(new WP_Query(array(), 'term', (object) array('taxonomy' => 'post_tag', 'slug' => 'fieldwork')), 10, 1),
    array(new WP_Query(array(), 'term', (object) array('taxonomy' => 'post_tag', 'slug' => 'new-term')), 10, 1),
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
        if (array('Stream') !== $remaining) throw new RuntimeException('Pagination must continue at the captured boundary.');
    }
}
echo "listing-archive-page-size: passed\n";
