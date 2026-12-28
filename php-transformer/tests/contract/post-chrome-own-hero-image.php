<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\FeaturedBackground;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Each article opens with its own photo, painted as the background of a box.
// The photo belongs to the post, so the template reads the post's featured
// image instead of naming one post's file. An anchored box every article
// repeats is site chrome: it stays in `single`, even when a capture with rule
// matches gives it different compiled classes. A post has one featured image,
// so a second photo of its own stays in that post's template only.
$pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$selector = '.marker';
$heroes = array('2026/alpha' => 'one.png', '2025/beta' => 'two.png', '2024/gamma' => 'three.png');
$second = array('2026/alpha' => 'four.png', '2025/beta' => 'five.png', '2024/gamma' => 'six.png');
foreach (array(array(), $second) as $insets) {
    $files = array(
        array('path' => 'index.html', 'content' => '<h1>Journal</h1>' . implode('', array_map(static fn(string $path): string => '<a href="/' . $path . '.html">' . ucfirst(basename($path)) . ' story</a>', array_keys($heroes)))),
        array('path' => 'site.css', 'content' => '.hero{padding-bottom:40vh;background-attachment:fixed}'),
    );
    foreach (array(...array_values($heroes), ...array_values($insets), 'site.png') as $i => $image) $files[] = array('path' => 'media/' . $image, 'content_base64' => base64_encode($pixel . $i), 'encoding' => 'base64');
    $month = 0;
    foreach ($heroes as $path => $image) {
        $slug = basename($path);
        $title = ucfirst($slug) . ' story';
        $date = '2026-0' . (++$month) . '-01';
        $html = '<!doctype html><html data-blocks-engine-node-id="html"><head data-blocks-engine-node-id="head"><title>' . $title . '</title><link rel="stylesheet" href="/site.css"><style data-blocks-engine-node-id="sheet">' . $selector . '{height:4px;background:#345}</style><script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script></head><body data-blocks-engine-node-id="body"><main data-blocks-engine-node-id="main"><article data-blocks-engine-node-id="article">'
            . '<div class="marker" id="section-top" data-blocks-engine-node-id="marker"></div>'
            . '<div class="hero" style="background-image:url(\'/media/' . $image . '\');background-size:cover"></div>'
            . ($insets ? '<div class="hero inset" style="background-image:url(\'/media/' . $insets[$path] . '\');background-size:cover"></div>' : '')
            . '<div class="texture" style="background-image:url(\'/media/site.png\')"></div>'
            . '<h1>' . $title . '</h1><time datetime="' . $date . '">' . $date . '</time>'
            . '<div class="entry-content" id="body-' . $slug . '"><p>Article for ' . $slug . '</p><p>End for ' . $slug . '</p></div>'
            // Optional chrome keeps the later articles from sharing one layout.
            . '<aside><form name="contact"><label>Email <input name="email" type="email"></label><button type="submit">Send</button></form></aside>'
            . str_repeat('<ul class="labels"><li>Label ' . $slug . '</li></ul>', $month - 1) . '</article></main></body></html>';
        $files[] = array('path' => $path . '.html', 'content' => $html);
        if ('gamma' !== $slug) continue;
        $sidecar = box_tree_fixture_sidecar($path . '.html', $html, array_fill_keys(array('html', 'head', 'sheet', 'body', 'main', 'article', 'marker'), array()));
        $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
        $tree['rule_matches'] = array(
            'schema' => BoxTree::RULE_MATCHES_SCHEMA,
            'sheets' => array(array('owner' => 'sheet', 'inline' => 0)),
            'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => $selector, 'selectors' => array(array('text' => $selector)))),
            'viewports' => array('desktop' => array(array(array('marker'))), 'mobile' => array(array(array('marker')))),
        );
        $sidecar['content'] = json_encode($tree, JSON_THROW_ON_ERROR);
        $files[] = $sidecar;
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $posts = array_column($plan['pages'], null, 'source_path');
    $tokens = array();
    foreach ($plan['assets'] as $asset) $tokens[basename((string) $asset['source_path'])] = $asset['token'];
    $assert = static function (bool $condition, string $message): void {
        if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
    };
    foreach ($heroes as $path => $image) {
        $post = $posts[$path . '.html'];
        $template = $templates[$post['route_template'] ?? 'single'];
        $assert(1 === substr_count($template, '<!-- wp:post-content') && str_contains($template, '<!-- wp:post-title'), "{$path} renders through a factored template");
        $assert($tokens[$image] === ($post['metadata']['featured_image']['asset_token'] ?? null), "{$path} keeps its own photo as its featured image");
        $assert(1 === preg_match('/<!-- wp:group (\{[^>]*"blocksEngineFeaturedBackground":true[^>]*\}) -->/', $template, $match), "{$path} reads the photo from the viewed post");
        $attrs = json_decode($match[1], true);
        $assert(str_contains($attrs['className'], 'hero') && !isset($attrs['style']['background']['backgroundImage']), 'the hero box stays a group and names no file');
    }
    foreach ($templates as $slug => $markup) {
        foreach ($heroes as $image) $assert(!str_contains($markup, $tokens[$image]), "{$slug} must not carry one post's photo");
    }
    $single = ThemeTemplates::rendered($plan)['single'];
    $assert(str_contains($single, $tokens['site.png']), 'a background every article repeats still renders in single, even if shared');
    $assert(str_contains($single, '"anchor":"section-top"'), 'anchored site chrome still renders in single, even if shared');
    foreach ($insets as $path => $image) {
        $assert(!str_contains($templates['single'], $tokens[$image]), 'a new post shows no other post\'s second photo');
        $assert(str_contains($templates[$posts[$path . '.html']['route_template']], $tokens[$image]), "{$path} keeps its second photo");
    }
    if (array() === $insets) {
        $assert(str_contains($single, 'be-m-'), 'the fixture gives the anchored box a compiled class on one route');
        $assert('single' === ($posts['2024/gamma.html']['route_template'] ?? 'single'), 'the article the hierarchy template came from renders through it');
        $assert(3 === count(array_filter(array_keys($templates), static fn(string $slug): bool => str_starts_with($slug, 'single'))), 'no article template duplicates single');
    }
    $functions = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
    $assert(str_contains($functions, FeaturedBackground::bootstrap()), 'the theme renders the featured image into the box');
}
// The emitted filter: the viewed post's photo, or none for a post without one.
$filter = null;
$thumbnail = 0;
function add_filter(string $hook, callable $callback): void { $GLOBALS['filter'] = $callback; }
function get_post_thumbnail_id(): int { return $GLOBALS['thumbnail']; }
function wp_get_attachment_image_url(int $id, string $size): string { return "https://example.test/{$id}-{$size}.png"; }
eval(FeaturedBackground::bootstrap());
$block = static fn(array $metadata): array => array('blockName' => 'core/group', 'attrs' => array('style' => array('background' => array('backgroundSize' => 'cover')), 'metadata' => $metadata));
$bound = $block(array(FeaturedBackground::MARKER => true));
if ($bound !== $filter($bound)) throw new RuntimeException('a post without a featured image shows none');
$thumbnail = 7;
$background = $filter($bound)['attrs']['style']['background'];
if ('https://example.test/7-full.png' !== ($background['backgroundImage']['url'] ?? null) || 'cover' !== $background['backgroundSize']) throw new RuntimeException('the box shows the viewed post\'s featured image');
if ($block(array()) !== $filter($block(array()))) throw new RuntimeException('other groups are untouched');
echo "post chrome own hero image: passed\n";
