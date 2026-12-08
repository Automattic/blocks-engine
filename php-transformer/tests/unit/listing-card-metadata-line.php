<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A card's metadata line ("2 days ago · 3 min read") whose parts each repeat a
// line of the post binds per post; it does not block the card template. So
// does a line made of the post's own term link (the post links the same
// archive with the same words), its author and its date. A card paragraph
// that repeats the post's body, or links an archive the post does not, stays
// unbound.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
foreach (array(
    'metadata line' => array(
        static fn(int $n): string => '<p class="meta"><span class="ago">' . $n . ' days ago</span><span class="dot"></span><span class="read">' . ($n + 2) . ' min read</span></p>',
        static fn(int $n): string => '<div class="meta"><div><span class="ago">' . $n . ' days ago</span></div><div><span class="read">' . ($n + 2) . ' min read</span></div></div>',
        array(1 => array('class="ago"', '>1 days ago<', '>3 min read<'), 3 => array('>5 min read<')),
    ),
    'term link, author and date' => array(
        static fn(int $n): string => '<p class="meta"><span class="terms"><a href="/recipes/category/greens-' . $n . '/">Greens ' . $n . '</a><span>, </span><a href="/recipes/category/salads/">Salads</a></span> <span class="author">Pat Writer</span> <time class="date">1/' . $n . '/26</time></p>',
        static fn(int $n): string => '<p><a href="/recipes/category/greens-' . $n . '/">Greens ' . $n . '</a> <a href="/recipes/category/salads/">Salads</a></p><p>Written by <a href="/about/">Pat Writer</a></p>',
        array(1 => array('href="/recipes/category/greens-1/"', '>Greens 1<', '>Salads<', '>Pat Writer<', '>1/1/26<'), 3 => array('>Greens 3<', '>1/3/26<')),
    ),
    'body paragraph' => array(
        static fn(int $n): string => '<p class="meta">Crisp <em>greens</em> picked at dawn, batch ' . $n . '.</p>',
        static fn(int $n): string => '<p>Crisp <em>greens</em> picked at dawn, batch ' . $n . '.</p>',
        'picked at dawn',
    ),
    'link the post does not show' => array(
        static fn(int $n): string => '<p class="meta"><span class="terms"><a href="/recipes/category/other-' . $n . '/">Greens ' . $n . '</a></span> <span class="author">Pat Writer</span> <time class="date">1/' . $n . '/26</time></p>',
        static fn(int $n): string => '<p><a href="/recipes/category/greens-' . $n . '/">Greens ' . $n . '</a></p><p>Written by <a href="/about/">Pat Writer</a></p>',
        'category/other-',
    ),
) as $name => [$cardLine, $postLine, $expected]) {
    $bound = is_array($expected);
    $card = static fn(int $n): string => '<article><h2><a href="/recipes/dish-' . $n . '/">Fresh Greens ' . $n . '</a></h2>' . $cardLine($n) . '</article>';
    $files = array(
        'index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>',
        'recipes/index.html' => '<main><h1>Recipes</h1><section>' . $card(3) . $card(2) . $card(1) . '</section></main>',
    );
    for ($n = 1; $n <= 3; ++$n) {
        $files['recipes/dish-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta name="description" content="Seasonal salad number ' . $n . '."><meta property="article:published_time" content="2026-01-0' . $n . 'T00:00:00Z"></head><body><main><h1>Fresh Greens ' . $n . '</h1>' . $postLine($n) . '<p>Independent article content ' . $n . '.</p></main></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $pages = array_column($plan['pages'], null, 'source_path');
    $markup = $pages['recipes/index.html']['canonical_block_markup'];
    $meta = static fn(int $n): string => implode('', $pages['recipes/dish-' . $n . '/index.html']['metadata']['post_meta'] ?? array());
    $declined = in_array('unsafe_card_template', array_column($plan['diagnostics'], 'reason_code'), true);
    if ($bound) {
        $assert(!$declined, $name . ': card template accepted');
        $assert(str_contains($markup, 'wp:query ') && 1 === substr_count($markup, 'wp:post-title'), $name . ': listing loop with one card template');
        $assert(str_contains($markup, 'blocks-engine-listing-bound-meta') && str_contains($markup, 'core/post-meta'), $name . ': metadata line bound per post');
        foreach ($expected as $n => $parts) foreach ($parts as $part) $assert(str_contains($meta($n), $part), $name . ': post ' . $n . ' keeps its own line with its inline markup (' . $part . ')');
    } else {
        $assert(!str_contains($meta(1) . $meta(3), $expected), $name . ': ' . $expected . ' is not listing metadata');
    }
}
fwrite(STDOUT, "listing-card-metadata-line: passed\n");
