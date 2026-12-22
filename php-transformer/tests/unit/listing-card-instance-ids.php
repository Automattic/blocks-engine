<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// An icon-only control repeated on every card ("More actions") carries its own
// id on each card. The id names one instance, not the card's shape: the control
// is shared card chrome, and the card template does not keep any card's id.
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$id = static fn(int $n): string => 'more-' . substr(hash('sha256', (string) $n), 0, 8) . '-4a1b-9c2d';
$card = static fn(int $n): string => '<article><h2><a href="/recipes/dish-' . $n . '/">Fresh Greens ' . $n . '</a></h2><p>Crisp greens.</p>'
    . '<button type="button" class="more" aria-label="More actions" aria-haspopup="menu" id="' . $id($n) . '" data-blocks-engine-capture-responsive-fragment="' . $id($n) . '"><svg width="19" viewBox="0 0 19 19" aria-hidden="true"><circle cx="9" cy="9" r="2"></circle></svg></button></article>';
$files = array(
    'index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>',
    'recipes/index.html' => '<main><h1>Recipes</h1><section>' . $card(3) . $card(2) . $card(1) . '</section></main>',
);
for ($n = 1; $n <= 3; ++$n) {
    $files['recipes/dish-' . $n . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta name="description" content="Seasonal salad number ' . $n . '."><meta property="article:published_time" content="2026-01-0' . $n . 'T00:00:00Z"></head><body><main><h1>Fresh Greens ' . $n . '</h1><p>Independent article content ' . $n . '.</p></main></body></html>';
}
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$pages = array_column($plan['pages'], null, 'source_path');
$markup = $pages['recipes/index.html']['canonical_block_markup'];
$assert(!in_array('wordpress_site_plan_listing_query_declined', array_column($plan['diagnostics'], 'code'), true), 'card template accepted');
$assert(str_contains($markup, 'wp:query ') && 1 === substr_count($markup, 'wp:post-title'), 'listing loop with one card template');
$assert(1 === substr_count($markup, '"aria-label":"More actions"') && 1 === substr_count($markup, '"blocksEngineControlTagName":"button"'), 'the control stays in the card template');
for ($n = 1; $n <= 3; ++$n) $assert(!str_contains($markup, $id($n)), 'the template keeps no card instance id');
fwrite(STDOUT, "listing-card-instance-ids: passed\n");
