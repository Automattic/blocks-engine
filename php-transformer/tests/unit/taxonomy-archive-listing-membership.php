<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TaxonomyProjection;

// #8840: WordPress single posts often print only their primary category, so a
// post listed on a body-identity-proven archive of a secondary category has no
// reciprocal link. The archive's own listing proves it; shared chrome does not.
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$nav = '<header><nav><ul><li><a href="/about">About</a></li><li><a href="/pinned">Pinned</a></li></ul></nav></header>';
$sidebar = '<aside id="secondary"><section id="recent-posts-2"><ul><li><a href="/recent">Recent</a></li></ul></section></aside>';
$page = static fn(string $class, string $main, string $aside = ''): string => '<!doctype html><html><head><title>T</title></head><body class="' . $class . '">' . $nav . '<main id="main">' . $main . '</main>' . $aside . '</body></html>';
$card = static fn(string $route, string $title): string => '<div class="cards"><div class="card post-' . strlen($route) . '"><h3><a href="' . $route . '">' . $title . '</a></h3><a href="' . $route . '">Read more</a></div></div>';
$post = static fn(string $id, string $primaryRoute, string $primaryName) => $page('single single-post postid-' . $id, '<article id="post-' . $id . '"><h1>Post ' . $id . '</h1><p>Body.</p><a href="' . $primaryRoute . '">' . $primaryName . '</a></article>', $sidebar);

$documents = $routes = array();
$add = static function (string $source, string $route, string $html, bool $isPost = false) use (&$documents, &$routes): void {
    $documents[] = array('source_path' => $source, 'html' => $html) + ($isPost ? array('metadata' => array('post_type' => 'post')) : array());
    $routes[] = array('source_path' => $source, 'target_path' => $route);
};
// Each post links back only to its primary category.
$add('alpha.html', '/alpha', $post('1', '/category/guides', 'Guides'), true);
$add('beta.html', '/beta', $post('2', '/category/news', 'News'), true);
$add('gamma.html', '/gamma', $post('3', '/category/guides', 'Guides'), true);
$add('recent.html', '/recent', $post('4', '/category/guides', 'Guides'), true);
$add('pinned.html', '/pinned', $post('5', '/category/guides', 'Guides'), true);
$add('featured.html', '/featured', $post('6', '/category/guides', 'Guides'), true);
$add('delta.html', '/delta', $post('7', '/category/guides', 'Guides'), true);
$add('about.html', '/about', $page('page', '<h1>About</h1>'));
// An archive-only widget repeats one post on every view; it is not on single posts.
$featured = '<aside id="archive-widgets"><ul><li><a href="/featured">Featured</a></li></ul></aside>';
$add('category/guides.html', '/category/guides', $page('archive category category-guides', '<h1>Guides</h1>' . $card('/alpha', 'Alpha') . $card('/gamma', 'Gamma') . $card('/recent', 'Recent') . $card('/pinned', 'Pinned') . $card('/featured', 'Featured') . $card('/delta', 'Delta'), $sidebar));
$add('category/news.html', '/category/news', $page('archive category category-news', '<h1>News</h1>' . $card('/alpha', 'Alpha') . $card('/beta', 'Beta'), $sidebar . $featured));
$add('category/news/page/2.html', '/category/news/page/2', $page('archive paged category category-news paged-2 category-paged-2', '<h1>News</h1>' . $card('/gamma', 'Gamma'), $sidebar . $featured));
$add('category/news/page/3.html', '/category/news/page/3', $page('archive paged category category-news paged-3 category-paged-3', '<h1>News</h1>' . $card('/delta', 'Delta'), $sidebar . $featured));
// A single-view archive cannot compare views: chrome is known from single posts.
$add('tag/howto.html', '/tag/howto', $page('archive tag tag-howto', '<h1>How-to</h1>' . $card('/alpha', 'Alpha'), $sidebar));

$result = TaxonomyProjection::project($documents, $routes);
$terms = array_column($result['entities'], null, 'slug');
$news = $terms['news']['membership_source_paths'] ?? array();
$assert(in_array('alpha.html', $news, true), 'A post listed on a proven archive belongs to it even when it links back only to its primary category.');
$assert(in_array('gamma.html', $news, true) && in_array('delta.html', $news, true), 'Entries listed on proven numbered captures belong to the archive.');
$assert(in_array('beta.html', $news, true), 'Reciprocal members are kept.');
$assert(in_array('alpha.html', $terms['guides']['membership_source_paths'] ?? array(), true), 'The primary category keeps its reciprocal member.');
$assert(!in_array('recent.html', $news, true) && !in_array('pinned.html', $news, true), 'Sidebar and navigation links that also list posts on single posts never grant membership.');
$assert(!in_array('featured.html', $news, true), 'A post repeated in the same slot on every view of the archive is a widget, not a listing entry.');
$assert(array('alpha.html') === ($terms['howto']['membership_source_paths'] ?? null), 'On a single-view archive, sidebar and navigation slots that list posts on single posts grant no membership.');
$assert(array('category/news/page/2.html', 'category/news/page/3.html') === $result['pagination_source_paths_by_archive']['category/news.html'], 'Identity still owns every numbered capture.');

// Membership 4 with a first page of 2 fills pages 1 and 2; page 3 is reported.
$shortfall = array_values(array_filter($result['diagnostics'], static fn(array $d): bool => 'wordpress_site_plan_taxonomy_archive_pagination_shortfall' === $d['code']));
$assert(1 === count($shortfall) && 'category/news.html' === $shortfall[0]['source_path'] && 'warning' === $shortfall[0]['severity'], 'A captured numbered page the proven members cannot fill is reported.');
$assert(str_contains($shortfall[0]['message'], '/category/news/page/3') && !str_contains($shortfall[0]['message'], '/category/news/page/2'), 'Only the unfillable numbered capture is named.');

// Without WordPress body identity a listing proves nothing: reciprocal proof only.
$unproven = array_map(static function (array $document): array {
    $document['html'] = preg_replace('~<body class="archive[^"]*"~', '<body class=""', (string) $document['html']) ?? $document['html'];
    return $document;
}, $documents);
$plain = array_column(TaxonomyProjection::project($unproven, $routes)['entities'], null, 'slug');
$assert(array('beta.html') === ($plain['news']['membership_source_paths'] ?? null), 'A listing on an archive without body identity grants no membership.');

// WordPress spells a slug it cannot write as a class with the term id.
$slug = '%d8%a7%d9%84%d9%85%d8%af%d9%88%d9%86%d8%a9';
$arabic = $documents;
$arabicRoutes = $routes;
foreach ($arabic as &$document) $document['html'] = str_replace('/category/news', '/category/' . $slug, str_replace('category-news', 'category-3', (string) $document['html']));
unset($document);
foreach ($arabicRoutes as &$route) $route['target_path'] = str_replace('/category/news', '/category/' . $slug, $route['target_path']);
unset($route);
$arabicTerms = array_column(TaxonomyProjection::project($arabic, $arabicRoutes)['entities'], null, 'slug');
$assert(in_array('alpha.html', $arabicTerms[$slug]['membership_source_paths'] ?? array(), true) && in_array('delta.html', $arabicTerms[$slug]['membership_source_paths'], true), 'A non-Latin slug archive is proven by its term-id body class and its listing grants membership.');
$foreign = array_map(static fn(array $document): array => array('html' => str_replace('category-3', 'category-other', (string) $document['html'])) + $document, $arabic);
$assert(array('beta.html') === (array_column(TaxonomyProjection::project($foreign, $arabicRoutes)['entities'], null, 'slug')[$slug]['membership_source_paths'] ?? null), 'A non-numeric class that does not spell the slug proves no identity.');

echo "taxonomy archive listing membership: ok\n";
