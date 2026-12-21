<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryLoops;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChrome;

// A post header lists the post's category links in their own wrapper, then a
// byline, and the article body follows in a sibling container. The category
// links vary per post, so they are the first varying leaves after the title.
// The links alone are not the article body: the body, byline and later
// sections must never render inside the categories wrapper, where they would
// inherit its styles.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$group = static fn(string $class, string $inner): string => '<!-- wp:group {"className":"' . $class . '"} --><div class="wp-block-group ' . $class . '">' . $inner . '</div><!-- /wp:group -->';
$paragraph = static fn(string $html): string => '<!-- wp:paragraph --><p>' . $html . '</p><!-- /wp:paragraph -->';
$posts = array();
$next = array('first' => 'second', 'second' => 'third', 'third' => 'first');
foreach (array('Alpha' => 'First', 'Beta' => 'Second', 'Gamma' => 'Third') as $term => $title) {
    $slug = strtolower($title);
    $categories = $group('categories', $paragraph('<a href="/blog/category/' . strtolower($term) . '/">' . $term . '</a>') . $paragraph('<a href="/blog/category/' . strtolower($term) . '-notes/">' . $term . ' notes</a>'));
    $byline = $group('byline', $paragraph('August 1, 2020') . $paragraph('Written by <a href="/blog/">Sample Author</a>'));
    $header = $group('top', $group('title', '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">' . $title . ' post</h1><!-- /wp:heading -->') . $group('meta', $categories . $byline));
    $body = $group('content', $paragraph('Body text for the ' . $slug . ' post.') . $paragraph('More body for the ' . $slug . ' post.'));
    $pager = $group('pager', '<!-- wp:heading --><h2 class="wp-block-heading"><a href="/blog/' . $next[$slug] . '/">Next post: ' . ucfirst($next[$slug]) . '</a></h2><!-- /wp:heading -->');
    $posts[] = array('post_type' => 'post', 'title' => $title . ' post', 'source_path' => 'blog/' . $slug . '/index.html', 'route' => array('path' => '/blog/' . $slug . '/'), 'publication_timestamp' => '2020-08-01T00:00:00Z', 'canonical_block_markup' => '<!-- wp:group {"tagName":"article"} --><article class="wp-block-group">' . $header . $body . $pager . '</article><!-- /wp:group -->');
}
$identity = static fn(string $markup): string => ChromeIdentity::markup($markup);
$chrome = new PostChrome(new ListingQueryLoops('', $identity), $identity, static function (array $finding): void {});
$result = $chrome->extractArticleChrome($posts, array());

// The rendered article: the single template with each post's body in its slot.
foreach ($result['pages'] as $key => $page) {
    $template = $result['post_templates'][$key] ?? $result['single'];
    $markup = null === $template ? $page['canonical_block_markup'] : str_replace('<!-- wp:post-content /-->', $page['canonical_block_markup'], $template);
    $assert(str_contains($markup, 'Body text for the'), $page['source_path'] . ' keeps its body');
    $assert(str_contains($markup, 'Next post:'), $page['source_path'] . ' keeps its pager');
    $index = new BlockMarkupIndex($markup);
    $foundCategories = false;
    foreach ($index->ranges() as $range) {
        $slice = substr($markup, $range['offset'], $range['length']);
        if (!str_starts_with($slice, '<!-- wp:group {"className":"categories"}')) continue;
        $foundCategories = true;
        $assert(!str_contains($slice, 'Body text for the') && !str_contains($slice, 'Written by'), $page['source_path'] . ' renders its body and byline outside the categories wrapper');
        $assert(!str_contains($slice, 'Next post:'), $page['source_path'] . ' renders its pager outside the categories wrapper');
    }
    $assert($foundCategories, $page['source_path'] . ' keeps its categories wrapper');
}
$assert(null === $result['single'] && array() === ($result['post_templates'] ?? array()), 'The link-only slot does not produce a factored single template');
$assert(array_column($posts, 'canonical_block_markup') === array_column($result['pages'], 'canonical_block_markup'), 'Articles stay page-owned with their original nesting');
fwrite(STDOUT, "post chrome term links slot: passed\n");
