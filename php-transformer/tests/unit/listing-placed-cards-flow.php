<?php
declare(strict_types=1);

// A script-driven gallery places each card by offsets in a box of a fixed
// height. A post template repeats one card, so those offsets become the
// template's own rows and columns; otherwise every post lands on one spot.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$slugs = array('one', 'two', 'three', 'four');
$plan = static function (array $places, string $box) use ($slugs): array {
    $cards = '';
    $files = array();
    foreach ($slugs as $n => $slug) {
        $cards .= '<div class="item-link"><div class="item" style="position:absolute;overflow:hidden;' . $places[$n] . '"><h2><a href="/blog/' . $slug . '/">Entry ' . $slug . '</a></h2><p>Summary of ' . $slug . '.</p></div></div>';
        $files['blog/' . $slug . '/index.html'] = '<html><head><meta property="og:type" content="article"><meta property="article:published_time" content="2026-01-0' . (9 - $n) . 'T00:00:00Z"></head><body><main><h1>Entry ' . $slug . '</h1><p>Independent article content about ' . $slug . '.</p></main></body></html>';
    }
    $files += array(
        'index.html' => '<main><h1>Home</h1><p>Welcome.</p></main>',
        'blog/index.html' => '<main><h1>Blog</h1><div class="gallery" style="' . $box . '">' . $cards . '</div></main>',
    );
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
    $css = implode("\n", array_map(static fn(array $asset): string => 'css' === ($asset['kind'] ?? null) ? (string) $asset['content'] : '', $plan['assets']));
    return array(array_column($plan['pages'], null, 'source_path')['blog/index.html']['canonical_block_markup'], $css);
};
$column = array();
foreach ($slugs as $n => $slug) $column[] = 'inset:' . (372.5 * $n) . 'px auto auto 0px;width:940px;height:340.5px';
[$markup, $css] = $plan($column, 'position:relative;width:940px;height:1458px');
$assert(str_contains($markup, '<!-- wp:post-template {"style":{"spacing":{"blockGap":"32px"}},"layout":{"type":"grid","columnCount":1}} -->'), 'offsets down a column become a one-column grid with the source gap');
$assert(1 === preg_match('/be-inline-geometry-[0-9a-f-]+:is\(\.wp-block-post-template\.is-layout-grid \*\)\{position:relative ?!important;inset:auto ?!important\}/', $css), 'the repeated card leaves its captured spot');
$assert(1 === preg_match('/be-inline-geometry-[0-9a-f-]+:has\(\.wp-block-post-template\.is-layout-grid\)\{height:auto ?!important;min-height:1458px ?!important\}/', $css), 'the box can grow past its captured height');

$tiles = array('top:0px;left:0px', 'top:0px;left:320px', 'top:240px;left:0px', 'top:240px;left:320px');
[$markup] = $plan(array_map(static fn(string $place): string => $place . ';width:300px;height:200px', $tiles), 'position:relative;height:440px');
$assert(str_contains($markup, '{"style":{"spacing":{"blockGap":"40px 20px"}},"layout":{"type":"grid","columnCount":2}}'), 'rows and columns become a grid with both gaps');

[$markup, $css] = $plan(array_fill(0, 4, 'position:static;width:300px'), 'position:relative');
$assert(str_contains($markup, '<!-- wp:post-template -->') && !str_contains($css, ':is(.wp-block-post-template'), 'cards that flow keep the source layout');
echo "listing placed cards flow: ok\n";
