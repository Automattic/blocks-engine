<?php
declare(strict_types=1);

// A share menu above a short post varies in more places than the post does.
// The post's own entry-content is still its body, also when its author pasted
// another post, wrapper included, into it, or wrote it as one run of lines,
// which converts to a single paragraph. single.html then holds the title,
// date and sidebar for new posts, and posts of one design share a template.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failed = 0;
$assert = static function (bool $condition, string $message, mixed $context = null) use (&$failed): void { if (!$condition) { ++$failed; fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); } };

$post = static function (string $slug, string $number, string $title, string $body): array {
    $share = '';
    foreach (array('Mail', 'Chat', 'Board', 'Feed') as $network) $share .= '<li><a href="https://share.example/' . strtolower($network) . '?post=' . $number . '">' . $network . '</a></li>';
    return array('path' => $slug . '.html', 'content' => '<!doctype html><html><head><title>' . $title . '</title></head><body><header><p>Field Journal</p></header><main><article class="post-outer"><h3 class="post-title entry-title">' . $title . '</h3>'
        . '<p class="published"><a href="/' . $slug . '"><time datetime="2026-04-10T08:00:00Z">April 10, 2026</time></a></p>'
        . '<div class="sharing"><button id="sharing-button-' . $number . '">Share</button><ul id="sharing-popup-' . $number . '">' . $share . '</ul></div>'
        . '<div class="post-body entry-content" id="post-body-' . $number . '">' . $body . '</div></article></main><aside class="sidebar"><h2>Guides</h2><p>Walks and tools.</p></aside><footer><p>Written outdoors.</p></footer></body></html>',
        'metadata' => array('route_path' => '/' . $slug, 'post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => $slug, 'published' => '2026-04-10T08:00:00Z')));
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Field Journal</title></head><body><header><p>Field Journal</p></header><main><h1>Field Journal</h1></main><footer><p>Written outdoors.</p></footer></body></html>'),
    $post('north-field', '4101', 'North field', '<p>Light moves.</p>'),
    $post('old-mill', '4102', 'Old mill', '<p>The wheel turns.</p>'),
    $post('red-barn', '4103', 'Red barn', '<h3>Older note</h3><div class="post-body entry-content" id="post-body-3999"><p>Hay is dry.</p></div>'),
    $post('stone-gate', '4104', 'Stone gate', 'The gate creaks.<br>It is open.'),
)))->toArray()['source_reports']['wordpress_site_plan'];

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$render = static function (string $markup) use (&$render, $parts): string {
    return preg_replace_callback('/<!-- wp:template-part (\{.*?\}) \/-->/', static fn(array $match): string => $render($parts[json_decode($match[1], true)['slug']] ?? ''), $markup);
};
$single = $render($templates['single']);
foreach (array('<!-- wp:post-title', '<!-- wp:post-date', '<!-- wp:post-content', 'Guides') as $piece) $assert(1 === substr_count($single, $piece), 'a new post renders once: ' . $piece, $single);
$used = array();
foreach ($plan['pages'] as $page) {
    if ('post' !== $page['post_type']) continue;
    $markup = $page['canonical_block_markup'];
    $used[] = $page['route_template'] ?? 'single';
    $assert(!str_contains($markup, 'sharing') && !str_contains($markup, 'Guides'), 'a post stores only its body: ' . $page['source_path'], $markup);
    if ('red-barn.html' === $page['source_path']) $assert(str_contains($markup, 'Older note') && str_contains($markup, 'Hay is dry.'), 'a pasted post stays in the body', $markup);
    if ('stone-gate.html' === $page['source_path']) $assert(str_starts_with($markup, '<!-- wp:paragraph ') && str_contains($markup, 'It is open.') && 1 === substr_count($markup, '<!-- /wp:'), 'a body of one paragraph is stored as that paragraph', $markup);
    $assert(!preg_match('/(?:button|popup|body)-410\d/', $render($templates[end($used)])), 'a template is not named after one post', end($used));
}
if ($failed) exit(1);
fwrite(STDOUT, "post share menu stays outside the body: passed\n");
