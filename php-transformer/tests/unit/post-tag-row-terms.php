<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// #9612: a row of links to exactly the post's tags renders with
// core/post-terms, whatever its classes, so posts with and without tags share
// one template.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$slug = '%d8%aa%d8%b1%d8%ac%d9%85%d8%a9';
$name = 'ترجمة معتمدة';
$label = 'كلمات مفتاحية: ';
$tag = static fn(string $slug, string $name): string => '<a href="https://site.test/tag/' . $slug . '/" rel="tag">' . $name . '</a>';
$row = static fn(string $label, string ...$links): string => '<div class="row-box pad"><i class="glyph glyph-tags"></i> <span>' . $label . '</span>' . implode('، ', $links) . '</div>';
$css = '.row-box{border:1px solid #ccc;background:#fff}.pad{padding:16px}.glyph{font-size:14px;color:#777}.row-box a{color:#0a5}.row-box span{font-weight:700}.glyph-tags:before{content:"\\2116"}';
/** @param array<string,array{0:string,1?:string}> $posts What follows the content, and the last body paragraph, by post. */
$compile = static function (array $posts) use ($css): array {
    $files = array(array('path' => 'index.html', 'content' => '<!doctype html><html><body><h1>Home</h1></body></html>'));
    foreach ($posts as $post => $parts) {
        $files[] = array('path' => $post . '/index.html', 'metadata' => array('post_type' => 'post'), 'content' => '<!doctype html><html><head><title>Post ' . $post . '</title><style>' . $css . '</style></head><body><main><article class="post"><header><h1 class="post-title">Post ' . $post . '</h1><time datetime="2026-01-02">January 2, 2026</time></header><div class="entry-content"><p>First paragraph of ' . $post . '.</p><p>' . ($parts[1] ?? 'Second ' . $post . '.') . '</p></div>' . $parts[0] . '<p>Shared end of article.</p></article></main></body></html>');
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files, 'provenance' => array('source_url' => 'https://site.test/')))->toArray()['source_reports']['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $result = array();
    foreach ($plan['pages'] as $page) {
        $post = dirname($page['source_path']);
        if (!isset($posts[$post])) continue;
        $template = $page['route_template'] ?? 'single';
        $result[$post] = array('slug' => $template, 'template' => $templates[$template], 'content' => $page['canonical_block_markup'], 'meta' => json_encode($page['metadata']['post_meta'] ?? array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    return array($result, array_column($plan['taxonomy_entities'], 'name'));
};
$terms = static fn(string $markup): array => preg_match('/<!-- wp:post-terms (\{.*?\}) \/-->/', $markup, $match) ? json_decode($match[1], true, 512, JSON_THROW_ON_ERROR) : array();
$box = static fn(string $inner): string => '<div class="row-outer">' . $inner . '</div>';

// Tagged and untagged posts of one design, untagged ones printing an empty box.
[$posts, $names] = $compile(array(
    'one' => array($box($row($label, $tag($slug, $name), $tag('plain', 'Plain')))),
    'two' => array($box('')),
    'three' => array($box($row($label, $tag('plain', 'Plain')))),
    'four' => array($box('')),
));
$assert(array('single') === array_values(array_unique(array_column($posts, 'slug'))), 'Tagged and untagged posts share single: ' . json_encode(array_column($posts, 'slug')));
$single = $posts['one']['template'];
$block = $terms($single);
$assert(1 === substr_count($single, '<!-- wp:post-terms ') && 'post_tag' === ($block['term'] ?? null), 'The template renders the tags once: ' . $single);
$assert('، ' === $block['separator'], 'The source separator is kept.');
$assert(str_contains($block['prefix'], $label) && str_contains($block['prefix'], 'glyph glyph-tags'), 'The label and its icon are the prefix: ' . $block['prefix']);
$assert(str_contains($block['className'], 'row-box pad'), 'The row keeps its classes: ' . json_encode($block));
$assert(1 === preg_match('/<div class="wp-block-group row-outer">\s*<!-- wp:post-terms /', $single), 'The box untagged posts print empty stays outside the block.');
$assert(in_array($name, $names, true), 'A non-Latin tag name survives.');
foreach ($posts as $post => $page) {
    $assert(!str_contains($page['content'] . $page['meta'], 'rel="tag"') && !str_contains($page['content'] . $page['meta'], trim($label)), $post . ' stores no copy of the row: ' . $page['content'] . $page['meta']);
}

// Posts without tags whose source prints no box must not get one.
[$posts] = $compile(array(
    'one' => array($box($row($label, $tag('plain', 'Plain')))),
    'two' => array(''),
    'three' => array($box($row($label, $tag($slug, $name), $tag('plain', 'Plain')))),
));
foreach (array('one', 'three') as $post) $assert(1 === substr_count($posts[$post]['template'] . $posts[$post]['content'], '<!-- wp:post-terms '), 'The row of ' . $post . ' renders the tags once.');
$assert(array('single') === array_values(array_unique(array_column($posts, 'slug'))), 'A post without the row shares single: ' . json_encode(array_column($posts, 'slug')));
$unboxed = preg_replace('/<!-- wp:post-terms .*?\/-->/s', '', $posts['two']['template']) ?? '';
$assert(!str_contains($unboxed . $posts['two']['content'], 'row-outer'), 'An untagged post shows no box its source does not print: ' . $unboxed);

// Links that are not exactly the post's tags stay literal.
$literal = static fn(array $page): string => $page['template'] . $page['content'] . $page['meta'];
[$posts] = $compile(array(
    'one' => array($box($row('Tags: ', $tag('plain', 'Plain'))), 'More on ' . $tag('other', 'Other') . ' elsewhere.'),
    'two' => array($box('')),
));
$assert(array() === $terms($posts['one']['template'] . $posts['one']['content']), 'A row missing one of the tags is not the post\'s tag row.');
$assert(str_contains(stripslashes($literal($posts['one'])), '/tag/plain/'), 'A mismatched row keeps its links: ' . $literal($posts['one']));

// So does a sentence that links a tag, even when it is the post's only one.
[$posts] = $compile(array(
    'one' => array($box('<p>We wrote this after reading about ' . $tag('plain', 'Plain') . '</p>')),
    'two' => array($box('<p>Filed next to ' . $tag('other', 'Other') . ' last week.</p>')),
));
foreach ($posts as $post => $page) $assert(array() === $terms($page['template'] . $page['content']) && str_contains(stripslashes($literal($page)), 'rel="tag"'), 'Prose in ' . $post . ' stays literal: ' . $literal($page));

echo "post tag row terms: ok\n";
