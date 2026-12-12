<?php
declare(strict_types=1);

// A card date painted in a muted colour keeps that colour as core/post-date's
// native text colour, as the card's excerpt already does, so the owner has a
// colour control for it and a parent's text colour does not reach past it.
// A literal is written as hex: WordPress's safecss_filter_attr() drops an
// oklch() or rgb() colour and would render `has-text-color` with no colour.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$css = '<style>:root{--muted-foreground:oklch(50% .025 140);--foreground:#1e2d1f}body{color:var(--foreground)}.text-muted-foreground{color:var(--muted-foreground)}.text-sm{font-size:.875rem}.text-3xl{font-size:1.875rem}.mt-3{margin-top:.75rem}.card{display:grid}</style>';
$card = static fn(string $slug, string $title, string $summary, string $date): string => '<a class="card" href="/news/' . $slug . '/"><div><time class="text-sm text-muted-foreground">' . $date . '</time><h2 class="text-3xl">' . $title . '</h2><p class="mt-3 text-muted-foreground">' . $summary . '</p></div></a>';
$article = static fn(string $title, string $summary, string $date): string => '<html><head><title>' . $title . '</title><meta name="description" content="' . $summary . '"></head><body>' . $css . '<main><article><time class="text-sm text-muted-foreground">' . $date . '</time><h1>' . $title . '</h1><p class="text-muted-foreground">' . $summary . '</p><p>Body paragraph for ' . $title . '.</p></article></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $css . '<main><h1>Home</h1><p class="text-muted-foreground">Welcome</p><a href="/news/">News</a></main>',
    'news/index.html' => $css . '<main><h1>News</h1><div class="list">'
        . $card('one', 'Post one', 'Summary of post one is here.', '1 October 2026')
        . $card('two', 'Post two', 'Summary of post two is here.', '24 October 2026')
        . '</div></main>',
    'news/one/index.html' => $article('Post one', 'Summary of post one is here.', '1 October 2026'),
    'news/two/index.html' => $article('Post two', 'Summary of post two is here.', '24 October 2026'),
)))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($result);
$pages = array_column($plan['pages'], null, 'source_path');
$markup = $pages['news/index.html']['canonical_block_markup'];

$assert(str_contains($markup, '<!-- wp:query '), 'the listing becomes a native query loop');
$assert(1 === preg_match('/<!-- wp:post-excerpt (\{.*?\}) \/-->/', $markup, $excerpt), 'the card summary is the native post-excerpt slot');
$assert(is_string(json_decode($excerpt[1], true)['textColor'] ?? null), 'the post-excerpt slot carries its muted colour natively');
$assert(1 === preg_match('/<!-- wp:post-date (\{.*?\}) \/-->/', $markup, $date), 'the card date is the native post-date slot');
$attrs = json_decode($date[1], true);
$color = is_array($attrs) ? ($attrs['textColor'] ?? $attrs['style']['color']['text'] ?? null) : null;
$assert(is_string($color) && '' !== $color, 'the post-date slot carries its muted colour as a native text colour, got ' . $date[1]);
$assert(!isset($attrs['textColor']) || $attrs['textColor'] === json_decode($excerpt[1], true)['textColor'], 'the date and excerpt share the one muted preset');
$assert(isset($attrs['textColor']) || '#5c6759' === $color, 'a literal date colour is the source oklch(50% .025 140) as hex, got ' . $color);
echo "listing card date native color: ok\n";
