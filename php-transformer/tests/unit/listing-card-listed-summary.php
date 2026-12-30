<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingExcerptProjection;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A card summary written for the listings, found neither in the post nor in
// its declared description, is the post's excerpt when the post shows the
// same summary on more than one listing page, even when another post shares
// it. The summary binds whatever its element (a paragraph, a code block) and
// length, and also when it repeats a whole paragraph of the post. A summary seen on
// one listing only, or a different one on each, stays unbound.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$body = static fn(int $n): string => 'Opening paragraph of post ' . $n . ', with words of its own that a reader sees first on the page.';
$summary = static fn(int $n, string $listing): string => match ($n) {
    1, 4 => 'A long teaser for post one' . $listing . ' that keeps going past a short label, with more words about the topic, and more again about why it matters to anyone reading the list today.',
    2 => 'A teaser for post two' . $listing . ', pasted as a code block, still a sentence about the post.',
    3 => $body(3),
};
$card = static fn(int $n, string $listing): string => '<article class="entry"><h2><a href="/posts/post-' . $n . '/">Post ' . $n . '</a></h2><div class="excerpt"><div class="excerpt-wrapper">'
    . (2 === $n ? '<pre><code>' . $summary($n, $listing) . '</code></pre>' : '<p>' . $summary($n, $listing) . '</p>')
    . '</div></div><a class="more" href="/posts/post-' . $n . '/">Read More</a></article>';
foreach (array(
    'summary on two listings' => array(array('posts/index.html' => '', 'posts/category/notes/index.html' => ''), true),
    'summary on one listing' => array(array('posts/index.html' => ''), false),
    'different summary per listing' => array(array('posts/index.html' => '', 'posts/category/notes/index.html' => ' (notes)'), false),
) as $name => [$listings, $bound]) {
    $files = array('index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>');
    foreach ($listings as $listing => $variant) {
        $files[$listing] = '<main><h1>' . (str_contains($listing, 'notes') ? 'Notes' : 'Posts') . '</h1><section>' . $card(4, $variant) . $card(3, $variant) . $card(2, $variant) . $card(1, $variant) . '</section></main>';
    }
    for ($n = 1; $n <= 4; ++$n) {
        $files['posts/post-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta name="description" content="Declared description ' . $n . '."><meta property="article:published_time" content="2026-01-0' . $n . 'T00:00:00Z"></head><body><main><h1>Post ' . $n . '</h1><p><a href="/posts/category/notes/">Notes</a></p><p>' . $body($n) . '</p><p>Closing paragraph ' . $n . '.</p></main></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $pages = array_column($plan['pages'], null, 'source_path');
    // A term archive's listing is its own template.
    $listingMarkup = array_column(array_merge($plan['pages'], $plan['templates']), 'canonical_block_markup', 'source_path');
    $declined = array_column(array_filter($plan['diagnostics'], static fn(array $d): bool => str_starts_with($d['reason_code'] ?? '', 'unsafe_card_template:')), 'source_path');
    foreach (array_keys($listings) as $listing) {
        $markup = $listingMarkup[$listing];
        if ($bound) {
            $assert(!in_array($listing, $declined, true), $name . ': ' . $listing . ' card template accepted');
            $assert(str_contains($markup, 'wp:query ') && 1 === substr_count($markup, 'wp:post-title') && 1 === substr_count($markup, 'wp:post-excerpt'), $name . ': ' . $listing . ' loop with the summary as the excerpt slot');
            $assert(!str_contains($markup, 'wp:post-content') && !str_contains($markup, 'A long teaser') && !str_contains($markup, 'Opening paragraph'), $name . ': ' . $listing . ' template renders no post text');
            $assert(str_contains($markup, '"blocksEngineListingExcerpt":true'), $name . ': ' . $listing . ' reads the stored listing excerpt');
        } else {
            $assert(in_array($listing, $declined, true) && !str_contains($markup, 'wp:query '), $name . ': ' . $listing . ' stays as captured');
        }
    }
    for ($n = 1; $n <= 4; ++$n) {
        $excerpt = $pages['posts/post-' . $n . '/index.html']['metadata']['excerpt'] ?? null;
        $assert($bound ? $summary($n, '') === $excerpt : null === $excerpt, $name . ': post ' . $n . ($bound ? ' keeps its own summary as its excerpt' : ' gets no invented excerpt'));
        $override = $pages['posts/post-' . $n . '/index.html']['metadata']['post_meta'][ListingExcerptProjection::META_KEY] ?? null;
        $assert($excerpt === $override, $name . ': post ' . $n . ' stores an excerpt override only when its summary binds');
    }
}
fwrite(STDOUT, "listing-card-listed-summary: passed\n");
