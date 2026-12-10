<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A Tailwind v4 news listing: utilities live in a cascade layer. The card's
// summary paragraph becomes a native post excerpt, whose wrapper Core styles
// with unlayered `:where(.wp-block-post-excerpt)` block-gap margins. The
// author's layered `mt-3` must still own the wrapper's top margin.
$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$css = '@layer base{*,:after,:before{box-sizing:border-box;border:0 solid;margin:0;padding:0}}@layer utilities{.mt-1{margin-top:4px}.mt-3{margin-top:12px}.mt-12{margin-top:48px}:where(.space-y-10>:not(:last-child)){margin-block-end:40px}.grid{display:grid}.gap-6{gap:24px}.text-sm{font-size:14px;line-height:20px}.text-3xl{font-size:30px;line-height:36px}.inline-block{display:inline-block}.w-full{width:100%}}';
$card = static fn(string $slug, string $title, string $date, string $excerpt): string => '<a class="group grid gap-6" href="/news/' . $slug . '/index.html"><img src="/media/' . $slug . '.jpg" alt="' . $title . '" width="1024" height="1024" class="w-full"><div><time class="text-sm">' . $date . '</time><h2 class="mt-1 text-3xl">' . $title . '</h2><p class="mt-3">' . $excerpt . '</p><span class="mt-3 inline-block">Read more →</span></div></a>';
$article = static fn(string $title, string $excerpt, string $date): string => '<html><head><title>' . $title . '</title><link rel="stylesheet" href="/s.css"><meta property="og:type" content="article"><meta name="description" content="' . $excerpt . '"><meta property="article:published_time" content="' . $date . '"></head><body><main><article><time>' . $date . '</time><h1>' . $title . '</h1><p>' . $excerpt . '</p><p>Body text of the article that is longer than the excerpt.</p></article></main></body></html>';
$first = 'Spring has arrived and so have fresh greens.';
$second = 'We are staying open late for an evening of music.';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    's.css' => $css,
    'index.html' => '<html><head><title>Home</title><link rel="stylesheet" href="/s.css"></head><body><main><h1>Home</h1><a href="/news/index.html">News</a></main></body></html>',
    'news/index.html' => '<html><head><title>News</title><link rel="stylesheet" href="/s.css"></head><body><main><div><h1>News</h1><div class="mt-12 space-y-10">' . $card('spring', 'Spring menu', '1 October 2026', $first) . $card('music', 'Music night', '24 October 2026', $second) . '</div></div></main></body></html>',
    'news/spring/index.html' => $article('Spring menu', $first, '2026-10-01T00:00:00Z'),
    'news/music/index.html' => $article('Music night', $second, '2026-10-24T00:00:00Z'),
    'media/spring.jpg' => 'x',
    'media/music.jpg' => 'x',
)))->toArray();
$plan = (new WordPressSitePlan())->fromCompilerResult($result);
$markup = (string) array_column($plan['pages'], null, 'source_path')['news/index.html']['canonical_block_markup'];
$assert(1 === preg_match('/<!-- wp:post-excerpt (\{.*?\}) \/-->/', $markup, $excerpt), 'the card summary is a native post excerpt');
$className = (string) (json_decode($excerpt[1], true)['className'] ?? '');
$assert(str_contains(" {$className} ", ' mt-3 ') && str_contains($className, 'blocks-engine-authored-excerpt'), 'the excerpt keeps its source margin class: ' . $className);

$bootstrap = '';
foreach ($plan['writes'] as $write) if ('functions.php' === ($write['target_path'] ?? '')) $bootstrap = (string) ($write['payload']['data'] ?? '');
$assert(1 === preg_match("/wp_add_inline_style\\( 'blocks-engine-listing-query', '((?:[^'\\\\]|\\\\.)*)' \\)/", $bootstrap, $listing), 'the frontend enqueues the listing transport stylesheet');
$listingCss = stripcslashes($listing[1]);
$assert(1 === preg_match('/(?:^|})div:where\(\.blocks-engine-authored-excerpt\)\{margin-top:revert-layer;margin-bottom:revert-layer\}/', $listingCss), 'the listing stylesheet rolls Core\'s excerpt wrapper margins back to the author cascade');

$chrome = getenv('CHROME_BIN') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium || command -v chromium-browser'));
if ('' !== $chrome) {
    $authorCss = implode("\n", array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content'));
    // Core's post-excerpt block style (wp-includes/blocks/post-excerpt/style.css)
    // and the dynamic markup render_block_core_post_excerpt() produces.
    $core = ':where(.wp-block-post-excerpt){box-sizing:border-box;margin-top:var(--wp--style--block-gap);margin-bottom:var(--wp--style--block-gap)}.wp-block-post-excerpt__excerpt{margin-top:0;margin-bottom:0}';
    $document = '<!doctype html><html><head><style>body{--wp--style--block-gap:24px}' . $core . '</style><style>' . $authorCss . '</style><style>' . $listingCss . '</style></head><body>'
        . '<div class="wp-block-query blocks-engine-listing-query"><div><h2 class="mt-1 text-3xl wp-block-post-title">Spring menu</h2>'
        . '<div class="' . htmlspecialchars($className, ENT_QUOTES) . ' wp-block-post-excerpt"><p class="wp-block-post-excerpt__excerpt">' . $first . '</p></div><span>after</span></div></div>'
        . '<script>const e=document.querySelector(".wp-block-post-excerpt"),s=getComputedStyle(e);const pre=document.createElement("pre");pre.id="m";pre.textContent=JSON.stringify({top:s.marginTop,bottom:s.marginBottom});document.body.append(pre);</script></body></html>';
    $file = tempnam(sys_get_temp_dir(), 'listing-excerpt-margin-');
    rename($file, $file . '.html');
    $file .= '.html';
    try {
        file_put_contents($file, $document);
        $output = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --virtual-time-budget=2000 --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        $assert(1 === preg_match('/<pre id="m">(.*?)<\/pre>/s', (string) $output, $match), 'the browser reports the excerpt wrapper margins');
        $margins = json_decode(html_entity_decode($match[1]), true, 512, JSON_THROW_ON_ERROR);
        $assert(array('top' => '12px', 'bottom' => '0px') === $margins, 'the excerpt wrapper renders the author\'s layered margins, not Core\'s block gap: ' . $match[1]);
        echo 'Browser excerpt wrapper margins: ' . $match[1] . "\n";
    } finally {
        unlink($file);
    }
}
fwrite(STDOUT, "Listing authored excerpt layered margin passed\n");
