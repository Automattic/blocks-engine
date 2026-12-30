<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

function add_action(...$args): void {}
function remove_action(...$args): void {}
function add_filter(string $hook, mixed $callback, int $priority = 10, int $acceptedArgs = 1): void { $GLOBALS['omitCurrentFilters'][$hook][] = $callback; }
function is_singular(): bool { return $GLOBALS['omitCurrentPermalink'] !== null; }
function wp_parse_url(string $url, int $component): mixed { return parse_url($url, $component); }
function home_url(string $path): string { return 'https://example.test' . $path; }
function get_queried_object_id(): int { return 1; }
function get_permalink(int $id): ?string { return $GLOBALS['omitCurrentPermalink']; }
function get_post_meta(int $id, string $key, bool $single): string { return '_blocks_engine_reconciliation_identity' === $key ? $GLOBALS['omitCurrentIdentity'] : ''; }

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (array $lists, bool $feed = false, bool $device = false): array {
    $files = array(array('path' => 'index.html', 'content' => '<html><title>Home</title><body><p>Welcome</p></body></html>'));
    foreach ($lists as $post => $items) {
        $title = 'Article ' . $post;
        $tag = $feed ? 'article' : 'li';
        $items = implode('', array_map(static fn(string $item): string => '<' . $tag . '><a href="/2026/12/' . $item . '.html">Item ' . $item . '</a></' . $tag . '>', $items));
        $list = $feed ? '<div role="feed">' . $items . '</div>' : '<ul>' . $items . '</ul>';
        $body = '<main><article><h1>' . $title . '</h1><div class="entry-content"><p>Unique body for ' . $post . '.</p><p>More about ' . $post . '.</p><p>End of ' . $post . '.</p></div></article><aside><h2>Popular reading</h2>' . $list . '</aside></main>';
        if ($device) $body = implode('', array_map(static fn(string $profile): string => '<div class="data-blocks-engine-capture-' . $profile . '-document" data-blocks-engine-capture-document-scope="" data-blocks-engine-capture-device-document="' . $profile . '">' . $body . '</div>', array('desktop', 'mobile')));
        $files[] = array('path' => '2026/12/' . $post . '.html', 'metadata' => array('post_type' => 'post'), 'content' => '<html><head><title>' . $title . '</title></head><body>' . $body . '</body></html>');
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$legacyPost = 'blog-post_10';
$lists = array($legacyPost => array('B', 'C'), 'B' => array($legacyPost, 'C'), 'C' => array($legacyPost, 'B'));
$plan = $compile($lists);
WordPressSitePlan::assertValid($plan);
$posts = array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
$assert(3 === count($posts), 'All source posts survive.');
foreach ($posts as $post) {
    $assert('single' === ($post['route_template'] ?? 'single') && !isset($post['metadata']['post_meta']['_wp_page_template']), 'All three posts use the unpinned authored single template.');
    $assert(!str_contains($post['canonical_block_markup'], 'Popular reading'), 'The sidebar is not stored in the post body.');
}
$markup = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
$assert(str_contains($markup, 'blocksEngineOmitCurrent'), 'The shared list marks its omit-current items.');
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
eval(substr($bootstrap, 5));
$items = array();
foreach ((new BlockMarkupIndex($markup))->ranges() as $range) {
    $block = substr($markup, $range['offset'], $range['length']);
    if (!str_starts_with($block, '<!-- wp:list-item ')) continue;
    preg_match('~<li\b.*?</li>~s', $block, $html);
    $items[] = array($html[0], array('attrs' => PostBlocks::sourceAttributes($block), 'blockName' => 'core/list-item'));
}
$identities = array_column($posts, 'reconciliation_identity', 'source_path');
$lists['D'] = array($legacyPost, 'B', 'C');
foreach ($lists as $post => $expected) {
    $sourcePath = '2026/12/' . $post . '.html';
    $GLOBALS['omitCurrentIdentity'] = $identities[$sourcePath] ?? '';
    // The importer can serve the original Blogger URL instead of the plan route.
    $GLOBALS['omitCurrentPermalink'] = 'https://example.test/' . ($post === $legacyPost ? $sourcePath : '2026/12/' . strtolower($post) . '/');
    $actual = '';
    foreach ($items as [$html, $block]) {
        foreach ($GLOBALS['omitCurrentFilters']['render_block'] ?? array() as $filter) $html = $filter($html, $block);
        $actual .= $html;
    }
    $expectedHtml = implode('', array_map(static fn(string $item): string => '<li><a href="/2026/12/' . strtolower($item) . '">Item ' . $item . '</a></li>', $expected));
    $assert($expectedHtml === $actual, 'Visible item HTML matches the source order and content for ' . $post . '.');
}
foreach (array('conflicting order' => array('B' => array('C', $legacyPost)), 'unrelated omission' => array($legacyPost => array('B'), 'B' => array('C'), 'C' => array($legacyPost))) as $label => $override) {
    $negative = $compile(array_replace(array_slice($lists, 0, 3), $override));
    $assert(!str_contains(implode('', array_column($negative['templates'], 'canonical_block_markup')), 'blocksEngineOmitCurrent'), 'Cannot infer the union with ' . $label . '.');
}
$device = $compile(array_slice($lists, 0, 3), feed: true, device: true);
WordPressSitePlan::assertValid($device);
$posts = array_filter($device['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
$assert(array('single') === array_values(array_unique(array_column($posts, 'route_template'))), 'Device document posts with the same chrome also share single.');
$markup = array_column($device['templates'], 'canonical_block_markup', 'slug')['single'];
$assert(6 === substr_count($markup, 'blocksEngineOmitCurrent'), 'Both device feeds carry the ordered union.');
// A list capped at three: a listed post drops itself and shows the next post.
// The cards are plain containers, and one links to a post that was not captured.
$cards = static fn(array $items): string => '<div class="cards">' . implode('', array_map(static fn(string $item): string => '<div class="card"><p>Read</p><div class="label"><a href="/' . $item . '/">Item ' . $item . '</a></div></div>', $items)) . '</div>';
$capped = static function (array $lists) use ($cards): array {
    $files = array(array('path' => 'index.html', 'content' => '<html><title>Home</title><body><p>Welcome</p></body></html>'));
    foreach ($lists as $post => $items) $files[] = array('path' => $post . '/index.html', 'metadata' => array('post_type' => 'post'), 'content' => '<html><head><title>Article ' . $post . '</title></head><body><div class="layout"><main><article><h1>Article ' . $post . '</h1><div class="entry-content"><p>Unique body for ' . $post . '.</p><p>More about ' . $post . '.</p></div></article></main><aside><h2>Latest</h2>' . $cards($items) . '</aside></div></body></html>');
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$lists = array('one' => array('two', 'gone', 'three'), 'two' => array('one', 'gone', 'three'), 'three' => array('one', 'two', 'gone'), 'four' => array('one', 'two', 'gone'), 'five' => array('one', 'two', 'gone'));
$plan = $capped($lists);
WordPressSitePlan::assertValid($plan);
$posts = array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']);
foreach ($posts as $post) {
    $assert('single' === ($post['route_template'] ?? 'single'), 'Posts beside a capped list share one template.');
    $assert(!str_contains($post['canonical_block_markup'], 'Latest'), 'The capped list is not stored in the post body.');
}
$markup = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
$index = new BlockMarkupIndex($markup);
$identities = array_column($posts, 'reconciliation_identity', 'source_path');
foreach ($lists + array('six' => array('one', 'two', 'gone')) as $post => $expected) {
    $GLOBALS['omitCurrentIdentity'] = $identities[$post . '/index.html'] ?? '';
    $GLOBALS['omitCurrentPermalink'] = 'https://example.test/' . $post . '/';
    $shown = array();
    foreach ($index->ranges() as $range) {
        $block = substr($markup, $range['offset'], $range['length']);
        $attrs = PostBlocks::sourceAttributes($block);
        if (!isset($attrs['metadata']['blocksEngineOmitCurrent'])) continue;
        foreach ($GLOBALS['omitCurrentFilters']['render_block'] as $filter) $block = $filter($block, array('attrs' => $attrs));
        if (preg_match('/Item (\w+)/', $block, $match)) $shown[] = $match[1];
    }
    $assert($expected === $shown, "{$post} shows its captured list: " . implode(',', $shown));
}
foreach (array('a different replacement' => array('two' => array('one', 'gone', 'four')), 'another order' => array('two' => array('gone', 'one', 'three'))) as $label => $override) {
    $negative = $capped(array_replace($lists, $override));
    $assert(!str_contains(implode('', array_column($negative['templates'], 'canonical_block_markup')), '"replaces":'), "No capped list is inferred from {$label}.");
}
// Posts whose surrounding chrome differs keep their own templates and share the
// list through a template part, which needs the same runtime filter.
$files = array(array('path' => 'index.html', 'content' => '<html><title>Home</title><body><p>Welcome</p></body></html>'));
$names = array('one', 'two', 'three', 'four');
foreach ($names as $i => $post) {
    $items = array_values(array_diff($names, array($post)));
    $notice = $i < 2 ? '<div class="offer"><p>Fresh rye every morning</p><p>Order before noon</p></div>' : '<div class="hours"><p>Closed on Mondays</p></div>';
    $files[] = array('path' => $post . '/index.html', 'metadata' => array('post_type' => 'post'), 'content' => '<html><head><title>Article ' . $post . '</title></head><body><div class="layout">' . $notice . '<main><article><h1>Article ' . $post . '</h1><div class="entry-content"><p>Unique body for ' . $post . '.</p><p>More about ' . $post . '.</p></div></article></main><aside><h2>Latest</h2>' . $cards($items) . '</aside></div></body></html>');
}
$split = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($split);
$assert(!str_contains(implode('', array_column(array_merge($split['templates'], $split['pages']), 'canonical_block_markup')), 'blocksEngineOmitCurrent'), 'Templates with different chrome reference the shared list instead of holding it.');
$markup = implode('', array_column($split['template_parts'], 'canonical_block_markup'));
$assert(str_contains($markup, 'blocksEngineOmitCurrent'), 'The shared list part marks its omit-current items.');
$GLOBALS['omitCurrentFilters'] = array();
eval(substr(array_column($split['writes'], null, 'target_path')['functions.php']['payload']['data'], 5));
$identities = array_column($split['pages'], 'reconciliation_identity', 'source_path');
$index = new BlockMarkupIndex($markup);
foreach ($names as $post) {
    $GLOBALS['omitCurrentIdentity'] = $identities[$post . '/index.html'];
    $GLOBALS['omitCurrentPermalink'] = 'https://example.test/' . $post . '/';
    $shown = array();
    foreach ($index->ranges() as $range) {
        $block = substr($markup, $range['offset'], $range['length']);
        $attrs = PostBlocks::sourceAttributes($block);
        if (!isset($attrs['metadata']['blocksEngineOmitCurrent'])) continue;
        foreach ($GLOBALS['omitCurrentFilters']['render_block'] ?? array() as $filter) $block = $filter($block, array('attrs' => $attrs));
        if (preg_match('/Item (\w+)/', $block, $match)) $shown[] = $match[1];
    }
    $assert(array_values(array_diff($names, array($post))) === $shown, "{$post} omits itself from the shared part: " . implode(',', $shown));
}
echo "omit-current chrome contract passed\n";
