<?php
declare(strict_types=1);

// Related sections after a post body are projected from each post's sections
// indexed once per post group, not once per post and shared heading (#7641).

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

// N posts, each followed by K sidebar widgets led by a shared heading and
// listing three peer posts that vary by post.
$site = static function (int $posts, int $widgets): array {
    $slugs = array();
    for ($i = 1; $i <= $posts; ++$i) $slugs[] = sprintf('entry-%02d', $i);
    $label = static fn(string $slug): string => ucwords(str_replace('-', ' ', $slug));
    $header = '<header><a href="/">Home</a> <a href="/blog/">Blog</a></header>';
    $files = array(
        'index.html' => '<html><body>' . $header . '<main><h1>Home</h1><p>Welcome.</p></main></body></html>',
        'blog/index.html' => '<html><body>' . $header . '<main><h1>Blog</h1><ul>' . implode('', array_map(static fn(string $slug): string => '<li><a href="/blog/' . $slug . '/">' . $label($slug) . '</a></li>', $slugs)) . '</ul></main></body></html>',
    );
    foreach ($slugs as $i => $slug) {
        $sidebar = '';
        for ($w = 1; $w <= $widgets; ++$w) {
            $items = '';
            for ($j = 1; $j <= 3; ++$j) {
                $peer = $slugs[($i + $j + $w) % $posts];
                $items .= '<li><a href="/blog/' . $peer . '/">' . $label($peer) . '</a></li>';
            }
            $sidebar .= '<section class="widget widget-' . $w . '"><h2>Widget ' . $w . '</h2><ul>' . $items . '</ul></section>';
        }
        $body = '';
        for ($p = 0; $p <= 3 * $widgets + 2; ++$p) $body .= '<p>Paragraph ' . $p . ' of entry ' . $i . ' about writing practice.</p>';
        $day = sprintf('2024-03-%02d', $i + 1);
        $files["blog/{$slug}/index.html"] = '<html><body>' . $header . '<main><article><h1>' . $label($slug) . '</h1><time datetime="' . $day . '">' . $day . '</time><div class="post-body">' . $body . '</div></article><aside>' . $sidebar . '</aside></main><footer><p>Footer</p></footer></body></html>';
    }
    return $files;
};
$compile = static fn(array $files): array => (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
// Plan-only wall clock, best of two runs, so compilation cost stays out.
$timed = static function (array $result): array {
    $best = INF;
    for ($run = 0; $run < 2; ++$run) {
        $start = hrtime(true);
        $plan = (new WordPressSitePlan())->fromCompilerResult($result);
        $best = min($best, (hrtime(true) - $start) / 1e9);
    }
    return array($plan, $best);
};

$posts = 24;
$few = 2;
$many = 16;
[$fewPlan, $fewSeconds] = $timed($compile($site($posts, $few)));
[$manyPlan, $manySeconds] = $timed($compile($site($posts, $many)));

// Output: every widget section becomes a related query in the single
// template, and each post keeps only its body.
foreach (array($few => $fewPlan, $many => $manyPlan) as $widgets => $plan) {
    $pages = array_column($plan['pages'], null, 'source_path');
    $templates = array_column($plan['templates'], null, 'slug');
    $single = $templates['single']['canonical_block_markup'] ?? '';
    $assert(1 === substr_count($single, '<!-- wp:post-content /-->'), "{$widgets} widgets: single template renders post content once", $single);
    $assert($widgets === preg_match_all('~<h2 class="wp-block-heading">Widget (\d+)</h2><!-- /wp:heading --><!-- wp:list --><ul class="wp-block-list"><!-- wp:query \{"queryId":1,"query":\{"perPage":3,[^}]*\},"className":"blocks-engine-listing-query"\} -->~', $single, $matches), "{$widgets} widgets: each widget is a related query", $single);
    $assert(range(1, $widgets) === array_map('intval', $matches[1]), "{$widgets} widgets: widget queries keep source order", $matches[1]);
    for ($i = 1; $i <= $posts; ++$i) {
        $path = sprintf('blog/entry-%02d/index.html', $i);
        $page = $pages[$path] ?? array();
        $markup = $page['canonical_block_markup'] ?? '';
        $assert('post' === ($page['post_type'] ?? null), "{$widgets} widgets: {$path} is a post", $page['content_decision'] ?? null);
        $assert(!str_contains($markup, 'Widget') && 3 * $widgets + 3 === substr_count($markup, '<!-- wp:paragraph -->') && str_contains($markup, 'of entry ' . ($i - 1) . ' about'), "{$widgets} widgets: {$path} content is its body only", $markup);
    }
}

// Cost: K grows 8x. Trunk re-indexed every post per heading and re-read each
// candidate's class per peer section, so plan time grew ~23x; now it grows
// with the extra markup (~7x). Bound at 12x leaves a wide margin either way.
$ratio = $manySeconds / max($fewSeconds, 1e-6);
$assert($ratio < 12.0, sprintf('plan time grows with posts + sections, not posts x headings (%d -> %d widgets: %.2fs -> %.2fs, %.1fx)', $few, $many, $fewSeconds, $manySeconds, $ratio));

printf("related-section-projection-cost: ok (%.2fs -> %.2fs, %.1fx)\n", $fewSeconds, $manySeconds, $ratio);
