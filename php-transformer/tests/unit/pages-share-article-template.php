<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Pages that share the article layout of their posts (Blogger static pages)
// own their title, byline and body like posts do, and their design owns the
// page hierarchy template, so a page authored in WordPress renders the same
// layout. Each page also carries its own author CSS,
// which gives the same chrome a different richtext marker per document.
$article = static function (string $slug, string $title, string $body, string $css, string $date = ''): string {
    $time = '' === $date ? '' : '<span class="post_date"><time datetime="' . $date . '">' . $date . '</time></span>';
    return '<!doctype html><html><head><title>' . $title . '</title><style>.post_author{margin-right:20px}.post_author .label{margin-right:5px;font-weight:700}' . $css . '</style></head><body>'
        . '<header class="site-header"><p>Shared header</p></header><main><div class="layout"><div class="post_content"><h1 class="post_title">' . $title . '</h1>'
        . '<div class="post_header"><span class="post_author"><span class="label">Posted By</span><span class="fn"><a class="g-profile" href="https://www.blogger.com/profile/1" rel="author" title="author profile"><span>Ada Lovelace</span></a></span></span>' . $time . '</div>'
        . '<div class="post_body" id="post_body_' . md5($slug) . '">' . $body . '</div>'
        . '<div class="post_footer"><span class="post_share"><span class="label">Share</span></span></div></div><aside class="sidebar"><p>Sidebar</p></aside></div></main>'
        . '<footer><p>Footer</p></footer></body></html>';
};
$files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Journal</title></head><body><header class="site-header"><p>Shared header</p></header><main><h1>Journal</h1></main><footer><p>Footer</p></footer></body></html>'));
foreach (array('a' => '2024-01-10', 'b' => '2024-01-12') as $slug => $date) {
    $files[] = array('path' => '2024/01/' . $slug . '.html', 'metadata' => array('post_type' => 'post', 'declared_content' => array('title' => 'Post ' . $slug, 'slug' => $slug, 'published' => $date . 'T00:00:00Z')), 'content' => $article($slug, 'Post ' . $slug, '<p>' . $slug . ' post body.</p>', '', $date));
}
$pages = array('about' => array('About Me', '<p>About body one.</p><p>About body two.</p>', '.about-only{color:red}'), 'books' => array('Books', '<p>Books body.</p>', '.books-only{color:blue}'));
foreach ($pages as $slug => [$title, $body, $css]) {
    $files[] = array('path' => 'p/' . $slug . '.html', 'metadata' => array('post_type' => 'page', 'declared_content' => array('title' => $title, 'slug' => $slug)), 'content' => $article($slug, $title, $body, $css));
}
// A page without a byline is not an article; it keeps its own layout.
$files[] = array('path' => 'contact.html', 'metadata' => array('post_type' => 'page', 'declared_content' => array('title' => 'Contact', 'slug' => 'contact')), 'content' => '<!doctype html><html><head><title>Contact</title></head><body><header class="site-header"><p>Shared header</p></header><main><h1>Contact</h1><p>Write to us.</p></main><footer><p>Footer</p></footer></body></html>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$failures = array();
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$used = array();
foreach ($plan['pages'] as $page) {
    if ('contact.html' === $page['source_path']) {
        $contact = $templates[$page['route_template'] ?? 'page'] ?? '';
        if (str_contains($contact, '<!-- wp:post-title') || !str_contains($page['canonical_block_markup'], 'Contact')) $failures[] = 'the unbylined page keeps its own template and title: ' . ($page['route_template'] ?? 'page');
    }
    if ('page' !== $page['post_type'] || !str_starts_with($page['source_path'], 'p/')) continue;
    [$title, $body] = $pages[basename($page['source_path'], '.html')];
    $used[] = $page['route_template'] ?? 'page';
    $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/<!--.*?-->/s', '', $page['canonical_block_markup']))));
    if ($text !== strip_tags($body)) $failures[] = $page['source_path'] . ' post_content holds only its body: ' . $text;
}
$used = array_unique($used);
$template = $templates[$used[0] ?? ''] ?? '';
if (array('page') !== $used) $failures[] = 'both pages render through the page hierarchy template, as a new page does: ' . json_encode($used);
foreach (array('post-title', 'post-author-name', 'post-content') as $block) {
    if (!str_contains($template, '<!-- wp:' . $block)) $failures[] = 'the page template renders core/' . $block;
}
// Shared article chrome may be stored in an unwrapped part instead of inline.
$rendered = ThemeTemplates::rendered($plan)['page'] ?? '';
if (!str_contains($rendered, 'Sidebar') || !str_contains($rendered, 'Share') || str_contains($rendered, 'About Me') || str_contains($rendered, 'Ada Lovelace')) $failures[] = 'the page template renders the layout chrome and no page values';
if (!in_array('p/about.html', array_column($plan['author_entities'], 'membership_source_paths')[0] ?? array(), true)) $failures[] = 'the byline author owns the pages';

// Pages with no byline are articles too when an article element holds the
// title and body. The capture measured their text column, yet a new page gets
// the whole layout they share, not a bare title and body in that column.
$layout = static fn(string $title, string $main): string => '<!doctype html><html><head><title>' . $title . '</title><style>.card{max-width:700px;padding:30px}</style></head><body><header class="site-header"><p>Shared header</p></header><main>' . $main . '</main><footer><p>Footer</p></footer></body></html>';
$files = array(array('path' => 'index.html', 'content' => $layout('Journal', '<h1>Journal</h1>')));
foreach (array('soup' => 'Soup', 'bread' => 'Bread', 'stew' => 'Stew') as $slug => $title) {
    $path = 'p/' . $slug . '.html';
    $html = $layout($title, '<div class="layout"><div class="column"><article class="card"><h3 class="post-title">' . $title . '</h3><div class="post-body entry-content" id="post-body-' . $slug . '" data-blocks-engine-node-id="body"><p data-blocks-engine-node-id="text">' . $title . ' body text, long enough to be read as prose on this page.</p></div>'
        . '<div class="card-footer"><button class="share" type="button" aria-label="Share">Share</button></div></article></div><aside class="sidebar"><p>Sidebar</p></aside></div>');
    $files[] = array('path' => $path, 'kind' => 'html', 'metadata' => array('post_type' => 'page', 'declared_content' => array('title' => $title, 'slug' => $slug)), 'content' => $html);
    $files[] = box_tree_fixture_sidecar($path, $html, array('body' => array('box' => array(100, 160, 640, 200)), 'text' => array('box' => array(100, 160, 640, 60))), 'box-tree/' . $slug . '.json', array('desktop' => BOX_TREE_FIXTURE_VIEWPORTS['desktop']));
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$used = array();
foreach ($plan['pages'] as $page) if (str_starts_with($page['source_path'], 'p/')) $used[$page['route_template'] ?? 'page'] = true;
if (array('page') !== array_keys($used)) $failures[] = 'titled article pages render through page.html: ' . json_encode(array_keys($used));
$rendered = ThemeTemplates::rendered($plan);
if (isset($rendered['authored-page'])) $failures[] = 'a new page takes page.html, not a bare text column';
foreach (array('<!-- wp:post-title {"level":3', '<!-- wp:post-content', 'class="wp-block-group card"', 'Share', 'Sidebar') as $part) {
    if (!str_contains($rendered['page'] ?? '', $part)) $failures[] = 'a new page keeps the article layout: ' . $part;
}

if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "ok\n";
