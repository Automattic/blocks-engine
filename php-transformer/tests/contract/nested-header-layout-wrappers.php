<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// A dominant masthead also serves a post, making the Blogger pair a
// secondary population of the same lifecycle, not a separate post type.
$files = array();
foreach (array('index' => 'page', 'about' => 'page', 'other-post' => 'post') as $slug => $type) {
    $files[] = array(
        'path' => $slug . '.html',
        'metadata' => array('post_type' => $type),
        'content' => '<h2>Page: ' . $slug . '</h2><header><h1>Publication</h1></header><main><p>Page body</p></main>',
    );
}
// #8518: Blogger's sidebar offset and centered column belong to different wrappers.
// The IDs keep the wrapper chain from being coalesced before shell extraction.
foreach (array('first', 'second') as $slug) {
    $files[] = array(
        'path' => '2026/11/' . $slug . '.html',
        'metadata' => array('post_type' => 'post'),
        'content' => '<!doctype html><html><head><title>' . ucfirst($slug) . '</title></head><body>'
            . '<div class="item-view"><div id="page" class="page"><div id="page_body" class="page_body" style="margin-left:284px">'
            . '<div class="centered" style="max-width:922px;margin:0 117px;padding-top:24px">'
            . '<header class="top"><h1>Blog</h1></header><main class="post-body"><p>Body of the ' . $slug . ' post.</p></main>'
            . '</div></div></div></div></body></html>',
    );
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = ThemeTemplates::rendered($plan);
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$posts = array_filter($plan['pages'], static fn (array $page): bool => 'post' === $page['post_type'] && 'other-post.html' !== $page['source_path']);
if (2 !== count($posts)) throw new RuntimeException('Expected both source posts in the plan.');
foreach ($posts as $post) {
    // Expand the template slot and part references (omitting their transport
    // elements) before checking the source elements' ancestry and order.
    $markup = $templates[TemplateSlugs::forPage($post)] ?? $templates[TemplateSlugs::genericForPage($post, array_keys($templates))];
    $markup = preg_replace_callback('/<!-- wp:post-content(?:\s+\{.*?\})?\s*\/-->/', static fn (): string => $post['canonical_block_markup'], $markup, -1, $slots) ?? '';
    if (1 !== $slots) throw new RuntimeException($post['source_path'] . ': expected one post-content slot.');
    $markup = preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn (array $match): string => $parts[json_decode($match[1], true)['slug']], $markup) ?? '';
    $dom = new DOMDocument();
    $dom->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $class = static fn (string $name): string => "[contains(concat(' ', normalize-space(@class), ' '), ' $name ')]";
    $column = '//div' . $class('item-view') . '/div' . $class('page') . '/div' . $class('page_body') . '/div' . $class('centered');
    if (1 !== $xpath->query($column . '/header' . $class('top') . '[following-sibling::main]')->length || 1 !== $xpath->query('//header')->length) {
        throw new RuntimeException($post['source_path'] . ': expected one header inside item-view > page > page_body > centered, before main.');
    }
}

echo "nested header layout wrappers passed\n";
