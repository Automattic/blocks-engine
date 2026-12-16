<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A card summary that is the start of the post's body, cut off mid-word and
// possibly across paragraphs, or the start of a description the post declares
// beside its first one (an og:description), is the post's excerpt even when
// the post's meta description differs. Card text that is not such a cut
// stays unbound, and the listing stays as captured. Summaries are longer than
// a short card label, which binds as a literal field instead.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$first = static fn(int $n): string => 'Morning greens grow fast in cool weather, batch ' . $n . ', and need little water. Sow them in shallow rows, keep the soil loose, and thin the seedlings once the first true leaves open.';
$second = 'Harvest them before the sun is high so the leaves stay crisp and sweet.';
$social = static fn(int $n): string => 'A short guide to growing salad greens at home, batch ' . $n . ': 1. Sow in shallow rows. 2. Keep the soil loose. 3. Thin the seedlings early so each plant has room. 4. Water at the roots in the morning. 5. Pick the outer leaves first and let the heart keep growing.';
foreach (array(
    'cut across paragraphs' => array(static fn(int $n): string => $first($n) . substr($second, 0, 32), true),
    'cut with an ellipsis' => array(static fn(int $n): string => $first($n) . ' ' . substr($second, 0, 32) . '…', true),
    'cut from the og:description' => array(static fn(int $n): string => substr($social($n), 0, 190), true),
    'not the post body' => array(static fn(int $n): string => 'Cool weather keeps the leaves of batch ' . $n . ' tender and sweet for weeks, and a light cover of straw protects the young plants from a late frost without shading them, so the harvest lasts well into spring.', false),
) as $name => [$summary, $bound]) {
    $card = static fn(int $n): string => '<article><h2><a href="/recipes/dish-' . $n . '/">Fresh Greens ' . $n . '</a></h2><p class="summary">' . $summary($n) . '</p></article>';
    $files = array(
        'index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>',
        'recipes/index.html' => '<main><h1>Recipes</h1><section>' . $card(3) . $card(2) . $card(1) . '</section></main>',
    );
    for ($n = 1; $n <= 3; ++$n) {
        $files['recipes/dish-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta name="description" content="Seasonal salad number ' . $n . '."><meta property="og:description" content="' . $social($n) . '"><meta property="article:published_time" content="2026-01-0' . $n . 'T00:00:00Z"></head><body><main><h1>Fresh Greens ' . $n . '</h1><p>' . $first($n) . '</p><p>' . $second . '</p><p>Serve with lemon.</p></main></body></html>';
    }
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $pages = array_column($plan['pages'], null, 'source_path');
    $markup = $pages['recipes/index.html']['canonical_block_markup'];
    $declined = in_array('unsafe_card_template:paragraph_text', array_column($plan['diagnostics'], 'reason_code'), true);
    if ($bound) {
        $assert(!$declined, $name . ': card template accepted');
        $assert(str_contains($markup, 'wp:query ') && 1 === substr_count($markup, 'wp:post-title') && 1 === substr_count($markup, 'wp:post-excerpt'), $name . ': loop with the summary as the excerpt slot');
        $assert(!str_contains($markup, 'wp:post-content') && !str_contains($markup, 'need little water'), $name . ': the template renders no post body text');
        for ($n = 1; $n <= 3; ++$n) $assert($summary($n) === ($pages['recipes/dish-' . $n . '/index.html']['metadata']['excerpt'] ?? null), $name . ': each post keeps its own captured summary as its excerpt');
        preg_match('/<!-- wp:post-excerpt (\{.*?\}) \/-->/', $markup, $excerpt);
        $words = max(array_map(static fn(int $n): int => count(preg_split('/\s+/u', $summary($n), -1, PREG_SPLIT_NO_EMPTY) ?: array()), array(1, 2, 3)));
        $assert($words === (json_decode($excerpt[1], true)['excerptLength'] ?? null), $name . ': the excerpt length shows every summary whole');
    } else {
        $assert($declined && !str_contains($markup, 'wp:query '), $name . ': unbound card text keeps the listing as captured');
        $assert(!isset($pages['recipes/dish-1/index.html']['metadata']['excerpt']), $name . ': no excerpt is invented');
    }
}
fwrite(STDOUT, "listing-card-body-prefix-summary: passed\n");
