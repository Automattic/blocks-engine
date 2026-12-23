<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingFieldProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostBlocks;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A capture can defer media, so a post's lead image may still name its remote
// URL. It is that post's featured image all the same: posts with captured and
// remote lead images share one template, and only the article body is content.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$images = array(
    'first' => '/media/first.png',
    'second' => 'https://cdn.example.org/uploads/second.jpg?w=800&h=400',
    'third' => 'https://cdn.example.org/uploads/third.jpg',
    'fourth' => 'http://cdn.example.org/uploads/fourth.jpg',
    'fifth' => 'https://cdn.example.org/uploads/fifth.jpg',
);
$compile = static function (array $images) use ($png): array {
    $files = array('index.html' => '<html><head><title>Journal</title></head><body><p>Journal home</p></body></html>', 'media/first.png' => $png);
    $day = 0;
    $cards = '';
    foreach ($images as $slug => $src) {
        $date = '2024-03-0' . ++$day;
        $title = ucfirst($slug) . ' story';
        $files[$slug . '.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $date . '"></head><body><main><article>'
            . '<h1>' . $title . '</h1>'
            . '<div class="entry-meta"><time datetime="' . $date . '">March ' . $day . ', 2024</time></div>'
            . '<div class="lead-media"><img src="' . htmlspecialchars($src) . '" alt="' . $slug . ' &amp; image"></div>'
            . '<div class="entry-content"><p>Opening for ' . $slug . '.</p><h2>About ' . $slug . '</h2><p>Closing for ' . $slug . '.</p></div>'
            . '<aside class="sidebar"><h2>Contact us</h2><p>Write to the editors.</p></aside>'
            . '<div id="respond" class="comment-respond"><h3 id="reply-title" class="comment-reply-title">Leave a Reply</h3><form action="https://example.org/wp-comments-post.php" method="post" id="commentform" class="comment-form"><p class="comment-form-comment"><label for="comment">Comment</label> <textarea id="comment" name="comment" required></textarea></p><p class="form-submit"><input name="submit" type="submit" id="submit" class="submit" value="Post Comment"> <input type="hidden" name="comment_post_ID" value="' . $day . '" id="comment_post_ID"></p></form></div>'
            . '</article></main></body></html>';
    }
    foreach ($images as $slug => $src) $cards .= '<article class="card"><a href="/' . $slug . '.html"><img src="' . htmlspecialchars($src) . '" alt="' . $slug . ' &amp; image"></a><h2><a href="/' . $slug . '.html">' . ucfirst($slug) . ' story</a></h2></article>';
    $files['index.html'] = str_replace('<p>Journal home</p>', '<h1>Journal</h1><div class="cards">' . $cards . '</div>', $files['index.html']);
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
$plan = $compile($images);
$single = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'];
foreach (array('wp:post-title', 'wp:post-featured-image', 'wp:post-content', 'Write to the editors.', '<!-- wp:post-comments-form') as $needle) $assert(1 === substr_count($single, $needle), 'The shared template holds ' . $needle . ' once: ' . $single);
$assert(!str_contains($single, '<img'), 'The shared template names no post image.');
$posts = array_column(array_filter($plan['pages'], static fn(array $page): bool => 'post' === $page['post_type']), null, 'source_path');
$assert(count($images) === count($posts), 'Every post survives.');
foreach ($images as $slug => $src) {
    $post = $posts[$slug . '.html'];
    $markup = $post['canonical_block_markup'];
    $assert('single' === ($post['route_template'] ?? 'single'), $slug . ' renders through the shared single template.');
    $assert(str_contains($markup, 'Opening for ' . $slug) && str_contains($markup, 'Closing for ' . $slug) && !preg_match('/<img|<h1|March|Write to the editors|Leave a Reply/', $markup), $slug . ' holds only its article body: ' . $markup);
    $image = $post['metadata']['featured_image'] ?? null;
    if ('first' === $slug) $assert('assets/media/first.png' === ($image['target_path'] ?? null) && isset($image['asset_token']) && !isset($image['source_url']), 'A captured lead image keeps the asset handoff.');
    else $assert(array('source_url' => $src, 'alt' => $slug . ' & image') === $image, $slug . ' declares its own remote image: ' . json_encode($image));
}

// A listing of the same posts renders captured and remote card images alike.
$listing = array_column($plan['pages'], 'canonical_block_markup', 'source_path')['index.html'];
$assert(1 === substr_count($listing, '<!-- wp:post-featured-image') && !str_contains($listing, '<img'), 'The listing reads each post\'s featured image: ' . $listing);

// Only one absolute http(s) image is a remote handoff.
$img = static fn(string $src): string => '<!-- wp:image --><figure class="wp-block-image"><img src="' . $src . '" alt=""></figure><!-- /wp:image -->';
foreach (array('/media/a.png', 'media/a.png', '//cdn.example.org/a.png', 'data:image/png;base64,AAAA', 'https://') as $src) $assert(null === PostBlocks::leadImage($img($src)), $src . ' is not handed off.');
$assert(null === PostBlocks::leadImage($img($images['third']) . $img($images['fifth'])), 'A slot with two images is ambiguous.');
$accepts = static function (array $image): bool {
    try { ListingFieldProjection::assertMetadata(array('featured_image' => $image)); } catch (InvalidArgumentException) { return false; }
    return true;
};
$assert($accepts(array('source_url' => $images['third'], 'alt' => '')), 'The remote form is valid.');
foreach (array(array('source_url' => '/media/a.png', 'alt' => ''), array('source_url' => $images['third']), array('source_url' => $images['third'], 'alt' => '', 'asset_token' => 'asset-0123456789abcdef'), array('source_url' => $images['third'], 'alt' => '', 'target_path' => 'assets/a.png')) as $invalid) $assert(!$accepts($invalid), 'Rejects ' . json_encode($invalid));
fwrite(STDOUT, "post-chrome-remote-lead-image: ok\n");
