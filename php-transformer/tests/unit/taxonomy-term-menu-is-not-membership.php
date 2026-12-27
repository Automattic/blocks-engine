<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TaxonomyProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Every page, even the post filed under nothing, prints the same menu of
// categories and its one-link overflow, and every archive promotes one post in
// a banner above its own list. Together they look like a reciprocal link, but
// only the terms a post prints for itself file it.
$names = array('trails' => 'Trails', 'lakes' => 'Lakes', 'caves' => 'Caves');
$link = static fn(string $slug): string => '<li><a href="/category/' . $slug . '">' . $names[$slug] . '</a></li>';
$menu = '<nav><ul>' . implode('', array_map($link, array_keys($names))) . '</ul></nav><div><ul>' . $link('caves') . '</ul></div>';
$banner = '<section><p>Featured</p><h2><a href="/post/first">First story</a></h2><p><a href="/post/first">Read the full post</a></p></section>';
$pages = array('index.html' => array('/', '<main><h1>Home</h1></main>', array()));
foreach (array('first' => array('trails'), 'second' => array('trails', 'lakes'), 'third' => array()) as $slug => $terms) {
    $title = ucfirst($slug) . ' story';
    $pages['post/' . $slug . '.html'] = array('/post/' . $slug, $menu . '<main><article><h1>' . $title . '</h1><p>The whole ' . $slug . ' story.</p><footer><ul>' . implode('', array_map($link, $terms)) . '</ul></footer></article></main>', array('post_type' => 'post'));
}
$listed = array('trails' => array('first', 'second'), 'lakes' => array('second'), 'caves' => array());
foreach ($listed as $slug => $posts) {
    $cards = implode('', array_map(static fn(string $post): string => '<article><h3><a href="/post/' . $post . '">' . ucfirst($post) . ' story</a></h3></article>', $posts));
    $pages['category/' . $slug . '.html'] = array('/category/' . $slug, $menu . '<main><h1>' . $names[$slug] . '</h1>' . $banner . '<div class="list">' . ('' === $cards ? '<p>Posts coming soon</p>' : $cards) . '</div></main>', array());
}
$project = static function (array $pages): array {
    $documents = array();
    $routes = array();
    foreach ($pages as $source => [$route, $html, $metadata]) {
        $documents[] = array('source_path' => $source, 'html' => $html, 'metadata' => $metadata);
        $routes[] = array('source_path' => $source, 'target_path' => $route);
    }
    return array_column(TaxonomyProjection::project($documents, $routes)['entities'], 'membership_source_paths', 'slug');
};

$members = $project($pages);
$assert(array('post/first.html', 'post/second.html') === ($members['trails'] ?? null), 'Posts keep the terms they print for themselves.');
$assert(array('post/second.html') === ($members['lakes'] ?? null), 'A promoted post does not join another term: ' . json_encode($members['lakes'] ?? null));
$assert(array() === ($members['caves'] ?? null), 'A category that lists no posts stays an empty term: ' . json_encode($members['caves'] ?? null));

// Posts that print no other terms may be printing their own, so the repeated
// links still prove membership.
$plain = $pages;
foreach (array('first', 'second') as $slug) $plain['post/' . $slug . '.html'][1] = preg_replace('~<footer>.*?</footer>~', '', $plain['post/' . $slug . '.html'][1]);
$assert(array('post/first.html') === ($project($plain)['caves'] ?? null), 'Without terms of their own, repeated links remain the only proof.');

// The banner is not the empty category's listing, so it stays where it was.
$files = array();
foreach ($pages as $source => [$route, $html, $metadata]) $files[] = array('path' => $source, 'content' => '<html><head><title>Page</title></head><body>' . $html . '</body></html>', 'metadata' => $metadata + array('route_path' => $route));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(isset($templates['category-caves']) && !str_contains($templates['category-caves'], '<!-- wp:query '), 'The banner of an empty category does not become its query loop.');
$assert(str_contains($templates['category-caves'], 'Posts coming soon'), 'The empty category keeps its captured message.');
echo "taxonomy-term-menu-is-not-membership: passed\n";
