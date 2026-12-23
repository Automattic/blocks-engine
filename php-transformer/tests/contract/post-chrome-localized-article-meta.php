<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\BreadcrumbLabelRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PublicationDate;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// A classic WordPress article prints its title in an unlinked breadcrumb, its
// date in a classed span beside the author, its image as `wp-post-image`, and
// its own URL in the comment form's cancel link (#9250).
$posts = array(
    'alpha' => array('ترجمة عقود الشركات', 'مايو 17, 2026', '2026-05-17'),
    'beta' => array('ترجمة شهادة التطعيمات', 'أغسطس 13, 2026', '2026-08-13'),
    'gamma' => array('مترجم قانوني محترف', 'ديسمبر 7, 2026', '2026-12-07'),
);
$compile = static function (?string $printedDate = null, string $withoutImage = '', string $time = '00:00:00') use ($posts): array {
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    $page = static fn (string $title, string $head, string $body): string => "<!doctype html><html lang=\"ar\" dir=\"rtl\"><head><title>{$title}</title>{$head}</head><body><header><a href=\"/\">Site</a><nav><a href=\"/\">Home</a><a href=\"/blog/\">Blog</a></nav></header>{$body}<footer><p>Site footer</p></footer></body></html>";
    $files = array('index.html' => $page('Site', '', '<main><h1>Site</h1><p>Welcome to the office.</p></main>'));
    $cards = '';
    foreach ($posts as $slug => [$title, $date, $day]) {
        $date = $printedDate ?? $date;
        $files["media/{$slug}.png"] = $png . $slug;
        $image = $slug === $withoutImage ? '' : "<div class=\"thumbnail\"><img class=\"wp-post-image\" src=\"/media/{$slug}.png\" alt=\"{$title}\" width=\"894\" height=\"500\"></div>";
        $cards .= "<article><h2><a href=\"/{$slug}/\">{$title}</a></h2><p>Excerpt {$slug}</p></article>";
        $files["{$slug}/index.html"] = $page($title, "<meta property=\"og:type\" content=\"article\"><meta property=\"article:published_time\" content=\"{$day}T{$time}+00:00\">", "<main><article class=\"post\"><div class=\"breadcrumbs\"><ol><li><a href=\"/blog/\">Blog</a></li><li><span class=\"current\">{$title}</span></li></ol></div><h1>{$title}</h1><div class=\"meta\"><p><span class=\"post-author\"> بقلم: Office </span> | <span class=\"post-date\"> {$date} </span></p></div>{$image}<div class=\"entry-content\"><p>Body copy for {$slug}.</p><h2>Details {$slug}</h2><p>Second paragraph for {$slug}.</p></div></article><div id=\"respond\" class=\"comment-respond\"><h3>Leave a review <small><a rel=\"nofollow\" id=\"cancel-comment-reply-link\" href=\"/{$slug}/#respond\">Cancel</a></small></h3></div></main>");
    }
    $files['blog/index.html'] = $page('Blog', '', "<main><h1>Blog</h1>{$cards}</main>");
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    $pages = array();
    foreach ($plan['pages'] as $row) if ('post' === $row['post_type']) $pages[trim($row['route']['path'], '/')] = $row;
    return array($pages, array_column($plan['templates'], 'canonical_block_markup', 'slug'), $plan);
};

// A publication time of day does not stop the printed day from being proven.
foreach (array('00:00:00', '09:30:00') as $time) {
    [$pages, $templates, $plan] = $compile(time: $time);
    $assert(3 === count($pages) && array('single') === array_values(array_unique(array_map(static fn (array $page): string => $page['route_template'] ?? 'single', $pages))), 'Every post renders the single template.');
    $single = $templates['single'];
    foreach ($posts as $slug => [$title, $date]) {
        foreach (array($title, $date, "/{$slug}", $pages[$slug]['metadata']['featured_image']['asset_token'] ?? 'missing') as $value) $assert(! str_contains($single, $value) && 'missing' !== $value, "The single template holds no value of {$slug}: {$value}");
        $assert($title === $pages[$slug]['metadata']['featured_image']['alt'], "{$slug} imports its own image.");
    }
}
$assert(str_contains($single, '<!-- wp:breadcrumbs ') && str_contains($single, '"className":"breadcrumbs'), 'The trail renders from the viewed post and keeps its class.');
$assert(1 === preg_match('/<p><mark class="post-author"[^>]*> بقلم: Office <\/mark> \| <\/p><!-- \/wp:paragraph --><!-- wp:post-date \{"format":"F j, Y","className":"post-date"\} \/-->/u', $single), 'The date renders beside its author label.');
$assert(1 === preg_match('/<!-- wp:post-featured-image (\{.*?\}) \/-->/', $single, $match), 'The article image is the featured image.');
$image = json_decode($match[1], true);
$assert(false === $image['isLink'] && '894px' === $image['width'] && '500px' === $image['height'] && str_contains($image['className'], 'thumbnail'), 'The featured image keeps its size and classes, and gains no link.');
$assert(str_contains($single, 'id="cancel-comment-reply-link" href="#respond"'), 'The cancel link names the viewed post.');

// The source crumbs survive; Core supplies the current item.
$trails = BreadcrumbLabelRuntime::postTrails($plan['pages']);
$assert(array(array('label' => 'Blog', 'route' => '/blog/'), array('label' => null, 'route' => null)) === $trails[$pages['alpha']['reconciliation_identity']], 'The trail keeps its source ancestors and leaves the title to Core.');

// A date that is not the post's publication date stays literal.
[, $templates] = $compile('يناير 1, 2020');
$assert(str_contains($templates['single'], 'يناير 1, 2020') && ! str_contains($templates['single'], '<!-- wp:post-date'), 'An unproven date stays authored copy.');

// A post without an image never renders another post's.
[$pages, $templates] = $compile(withoutImage: 'gamma');
$gamma = $templates[$pages['gamma']['route_template'] ?? 'single'];
$assert(! isset($pages['gamma']['metadata']['featured_image']) && ! str_contains($gamma, '<!-- wp:image') && ! str_contains($gamma, 'asset-'), 'A post without an image borrows none.');

// Real themes lead the trail with an icon-only home link, print each post's
// own category, rename Core's comment endpoint and vary a captcha inside the
// form. None of it gives a post its own template.
$files = array('index.html' => '<!doctype html><html lang="ar"><head><title>Site</title></head><body><main><h1>Site</h1><p>Welcome.</p></main></body></html>');
$sum = 0;
foreach ($posts as $slug => [$title, , $day]) {
    ++$sum;
    $category = 'gamma' === $slug ? 'guides' : 'news';
    $files["{$slug}/index.html"] = "<!doctype html><html lang=\"ar\"><head><title>{$title}</title><meta property=\"og:type\" content=\"article\"><meta property=\"article:published_time\" content=\"{$day}T00:00:00+00:00\"></head><body><main><article class=\"post\"><div class=\"breadcrumbs\"><ol><li><a href=\"/index.html\" title=\"Back home\"><i class=\"icon icon-home\"></i></a></li><li><a href=\"/category/{$category}/\">{$category}</a></li><li><span class=\"current\">{$title}</span></li></ol></div><h1>{$title}</h1><div class=\"entry-content\"><p>Body copy for {$slug}.</p><h2>Details {$slug}</h2><p>Second paragraph for {$slug}.</p></div></article><div class=\"reviews\"><p>Leave a review</p><form action=\"/comments/\" method=\"post\" id=\"commentform\" class=\"comment-form\"><textarea name=\"comment\"></textarea><p>{$sum} + 4 =</p><input type=\"submit\"><input type=\"hidden\" name=\"comment_post_ID\" value=\"{$sum}\"><input type=\"hidden\" name=\"comment_parent\" value=\"0\"></form></div></main></body></html>";
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$rows = array_values(array_filter($plan['pages'], static fn (array $page): bool => 'post' === $page['post_type']));
$assert(3 === count($rows) && array('single') === array_values(array_unique(array_map(static fn (array $page): string => $page['route_template'] ?? 'single', $rows))), 'Posts in different categories share the single template.');
$single = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
foreach (array('breadcrumbs', 'post-title', 'post-content', 'post-comments-form') as $block) $assert(1 === substr_count($single, "<!-- wp:{$block} "), "The single template renders {$block} once.");
$assert(! str_contains($single, '/category/') && ! str_contains($single, 'commentform'), 'The single template holds no post\'s category or captured form.');
$trails = array_column(array_map(static fn (array $trail): array => array('category' => $trail[1]['label'], 'home' => $trail[0]), array_values(BreadcrumbLabelRuntime::postTrails($plan['pages']))), 'home', 'category');
$assert(array('news', 'guides') === array_keys($trails) && array('label' => 'Back home', 'route' => '/', 'icon' => 'icon icon-home') === $trails['news'], 'Each post keeps its category crumb and the home icon.');

// The runtime prints the icon with its accessible name and links it home.
if (! function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback): void { $GLOBALS['breadcrumb_filter'] = $callback; }
    function is_singular(): bool { return true; }
    function get_queried_object_id(): int { return 1; }
    function get_post_meta(int $id, string $key, bool $single): string { return 'post'; }
    function home_url(string $path = ''): string { return 'https://example.test' . $path; }
    function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
}
eval(BreadcrumbLabelRuntime::source(array(), array('post' => array(array('label' => 'Back "home"', 'route' => '/', 'icon' => 'icon icon-home'), array('label' => null, 'route' => null)))));
$items = $GLOBALS['breadcrumb_filter'](array(array('label' => 'Home', 'url' => 'https://example.test/'), array('label' => 'Viewed post')));
$assert(array('label' => '<i class="icon icon-home" aria-hidden="true"></i><span class="screen-reader-text">Back &quot;home&quot;</span>', 'allow_html' => true, 'url' => 'https://example.test/') === $items[0] && array('label' => 'Viewed post') === $items[1], 'The home icon renders with an accessible name.');

// Every Arabic month name reads and reprints in both word orders.
foreach (array('يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر') as $index => $month) {
    $expected = sprintf('2026-%02d-07T00:00:00Z', $index + 1);
    foreach (array("{$month} 7, 2026" => 'F j, Y', "07 {$month} 2026" => 'd F Y') as $text => $format) $assert($expected === PublicationDate::fromVisibleText($text) && $format === PublicationDate::visibleFormat($text), "{$text} reads as {$expected} and reprints as written.");
}
$assert(null === PublicationDate::fromVisibleText('محرم 7, 2026'), 'A month outside the vocabulary is not a date.');
echo "post-chrome-localized-article-meta: ok\n";
