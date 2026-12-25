<?php
declare(strict_types=1);

// A WordPress archive prints its card images without a link, and gives
// `fetchpriority` to the first image of a page only. The image that sits at
// the same place in every card and differs per card is the thumbnail; one
// that cards repeat is a fixed picture. The card title is the post's title,
// whatever an SEO plugin wrote in the document `<title>` (#9863).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$title = static fn(int $n): string => 'Rivers & lakes ' . $n;
$start = static fn(int $n): string => 'Post ' . $n . ' starts with a long walk along the water, past the old mill and the bridge that the village repaired last spring, until the path climbs between the vineyards and the whole valley lies open below the walkers';
$image = static fn(string $file, string $attributes = '', string $alt = ''): string => '<img ' . $attributes . ' width="300" height="200" src="/media/' . $file . '.png" alt="' . $alt . '">';

/**
 * Compile a category of posts, its cards newest first in captured pages.
 *
 * @param callable(int,bool):string $media A card's media, by post number and whether the card is the first of its page.
 * @param list<list<int>> $captures Post numbers of each captured page.
 * @param bool $headline Whether structured data repeats the escaped SEO title.
 * @return array{template:string,posts:array<int,array<string,mixed>>,declined:array<string,string>}
 */
$compile = static function (callable $media, array $captures = array(array(5, 4, 3), array(2, 1)), bool $headline = false) use ($png, $title, $start): array {
    $files = array('index.html' => '<main><h1>Home</h1><a href="/category/notes/">Notes</a></main>', 'media/placeholder.png' => $png);
    $pager = '<nav class="pager"><a href="/category/notes/">1</a><a href="/category/notes/page/2/">2</a></nav>';
    foreach ($captures as $page => $numbers) {
        $cards = '';
        foreach ($numbers as $position => $n) {
            $link = '/post-' . $n . '/';
            $files['media/thumb-' . $n . '.png'] = $files['media/avatar-' . $n . '.png'] = $png;
            $cards .= '<div class="card">' . $media($n, 0 === $position) . '<div class="content"><a class="t" href="' . $link . '">' . htmlspecialchars($title($n)) . '</a><p class="excerpt">' . $start($n) . '…</p><a class="more" href="' . $link . '">Read more</a></div></div>';
            $seo = htmlspecialchars($title($n)) . ($headline ? '' : ' for search') . ' | Site &amp; Co';
            $files['post-' . $n . '/index.html'] = '<html><head><title>' . $seo . '</title>' . ($headline ? '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","headline":"' . $seo . '"}</script>' : '') . '<meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-0' . $n . 'T12:00:00Z"></head><body><main><article><h1>' . htmlspecialchars($title($n)) . '</h1><p>' . $start($n) . ' and on to the sea.</p><p>The end of post ' . $n . '.</p><a rel="tag" href="/category/notes/">Notes</a></article></main></body></html>';
        }
        $files['category/notes/' . (0 === $page ? '' : 'page/' . ($page + 1) . '/') . 'index.html'] = '<html><head><title>Notes | Site &amp; Co</title></head><body><main><h1>Notes</h1><section>' . $cards . '</section>' . (1 < count($captures) ? $pager : '') . '</main></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $pages = array_column($plan['pages'], null, 'source_path');
    $posts = array();
    foreach (array_merge(...$captures) as $n) $posts[$n] = $pages['post-' . $n . '/index.html'];
    return array(
        'template' => (string) (array_column($plan['templates'], 'canonical_block_markup', 'source_path')['category/notes/index.html'] ?? ''),
        'posts' => $posts,
        'declined' => array_column(array_filter($plan['diagnostics'], static fn(array $row): bool => 'wordpress_site_plan_listing_query_declined' === ($row['code'] ?? null)), 'reason_code', 'source_path'),
    );
};

// CHECKS
$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    ++$assertions;
    if (!$condition) throw new RuntimeException($message);
};
$first = static fn(bool $isFirst): string => $isFirst ? 'fetchpriority="high"' : '';
$thumbnail = static fn(int $n, string $attributes = ''): string => '<div class="img">' . $image('thumb-' . $n, $attributes, 'Picture ' . $n) . '</div>';
$avatar = static fn(string $file, string $attributes = ''): string => '<div class="who">' . $image($file, $attributes) . '</div>';
/** The loop inherits the archive's query, and each post brings its own picture. */
$assertThumbnails = static function (array $result, string $case, array $without = array()) use ($assert): void {
    $assert(array() === $result['declined'], $case . ': the listing is not declined: ' . json_encode($result['declined']));
    $assert(1 === substr_count($result['template'], '<!-- wp:query ') && 1 === preg_match('/<!-- wp:query \{[^\n]*?"perPage":3,[^\n]*?"inherit":true/', $result['template']), $case . ': one query inherits the archive at its captured page size.');
    foreach (array('post-featured-image', 'post-title', 'post-excerpt') as $slot) $assert(1 === substr_count($result['template'], '<!-- wp:' . $slot . ' '), $case . ': the card has one ' . $slot . '.');
    $assert(!str_contains($result['template'], '<!-- wp:post-content') && !str_contains($result['template'], 'Rivers'), $case . ': no post is repeated in the template.');
    foreach ($result['posts'] as $n => $post) {
        $expected = in_array($n, $without, true) ? null : 'assets/media/thumb-' . $n . '.png';
        $assert($expected === ($post['metadata']['featured_image']['target_path'] ?? null), $case . ': post ' . $n . ' has its own featured image: ' . json_encode($post['metadata']['featured_image'] ?? null));
    }
};
/** The picture every card shares stays in the card as an image. */
$assertFixed = static function (array $result, string $case) use ($assert): void {
    $assert(1 === substr_count($result['template'], '<!-- wp:image '), $case . ': the shared picture stays one fixed image.');
    $assert(!str_contains($result['template'], 'blocksEngineImageSelection'), $case . ': the first card\'s loading priority is not repeated.');
};

$assertThumbnails($compile(static fn(int $n, bool $isFirst): string => $thumbnail($n, $first($isFirst))), 'priority on the first image');
$assertThumbnails($compile(static fn(int $n): string => $thumbnail($n)), 'no priority');
$assertThumbnails($compile(static fn(int $n, bool $isFirst): string => $thumbnail($n, $first($isFirst)), headline: true), 'escaped SEO title with the site name');

// A post without an image, on either position of the page.
foreach (array(5, 4) as $without) {
    $result = $compile(static fn(int $n, bool $isFirst): string => $without === $n ? '' : $thumbnail($n, $first($isFirst)));
    $assertThumbnails($result, 'no image on post ' . $without, array($without));
    $assert(str_contains($result['template'], 'blocksEngineOptionalListingField'), 'The image is optional when a card has none.');
}

// The same placeholder on every card is no thumbnail.
foreach (array('fetchpriority="high"', '') as $attributes) {
    $result = $compile(static fn(int $n, bool $isFirst): string => '<div class="img">' . $image('placeholder', $isFirst ? $attributes : '') . '</div>');
    $assertFixed($result, 'placeholder');
    $assert(!str_contains($result['template'], 'wp:post-featured-image'), 'A placeholder is no featured image slot.');
    foreach ($result['posts'] as $post) $assert(!isset($post['metadata']['featured_image']), 'A placeholder is no post\'s featured image.');
}

// An avatar beside the thumbnail, also when it is the page's first image.
$result = $compile(static fn(int $n, bool $isFirst): string => $thumbnail($n, $first($isFirst)) . $avatar('avatar-1'));
$assertThumbnails($result, 'shared avatar');
$assertFixed($result, 'shared avatar');
$result = $compile(static fn(int $n, bool $isFirst): string => $avatar('avatar-1', $first($isFirst)) . $thumbnail($n));
$assertThumbnails($result, 'shared avatar first');
$assertFixed($result, 'shared avatar first');
// Avatars of several authors have no slot: one author's must not repeat on every card.
$result = $compile(static fn(int $n, bool $isFirst): string => $thumbnail($n, $first($isFirst)) . $avatar('avatar-' . (1 + $n % 2)));
$assert(array('category/notes/index.html' => 'unsafe_card_template:image_markup') === $result['declined'], 'Avatars that vary stay as captured, and say so: ' . json_encode($result['declined']));

// Posts may reuse a picture.
$result = $compile(static fn(int $n): string => $thumbnail(2 === $n ? 1 : $n));
$assert(array() === $result['declined'] && str_contains($result['template'], 'wp:post-featured-image') && 'assets/media/thumb-1.png' === $result['posts'][2]['metadata']['featured_image']['target_path'], 'Two posts with one picture do not make it decoration.');

// One card is no evidence about an image without a priority.
$result = $compile(static fn(int $n): string => $thumbnail($n), array(array(3)));
$assert(!str_contains($result['template'], 'wp:post-featured-image') && 1 === substr_count($result['template'], '<!-- wp:image '), 'A single card keeps its image.');
$result = $compile(static fn(int $n): string => $thumbnail($n, 'fetchpriority="high"'), array(array(3)));
$assert(str_contains($result['template'], 'wp:post-featured-image'), 'A single card with a prioritized image keeps its slot.');

echo 'listing card unlinked thumbnail: ok (' . $assertions . " assertions)\n";
