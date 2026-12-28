<?php
declare(strict_types=1);

// What a listing's cards show differently by post or by place in the list
// survives in its query loop: the year of an older post, a picture's own
// shape, and the class the first and the last card lack.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$photo = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$posts = array(
    'one' => array('2026-10-03', 'Oct 3', 200),
    'two' => array('2026-02-11', 'Feb 11', 300),
    'three' => array('2025-12-14', 'Dec 14, 2025', 200),
    'four' => array('2025-12-12', 'Dec 12, 2025', 200),
);
$files = array(
    'index.html' => '<main><h1>Home</h1><p>Welcome.</p><a href="/journal/">Journal</a></main>',
    'site.css' => '.card.spaced{padding-top:30px}.box.spaced{padding-bottom:12px}',
);
$cards = '';
foreach (array_keys($posts) as $position => $slug) {
    [$published, $date, $height] = $posts[$slug];
    // The card shows a crop of the picture the article shows whole.
    $file = '0123456789abcdef0123456789abcd' . $position . '0-mv2';
    foreach (array('', '-2') as $size) $files[$file . $size . '.png'] = array('content_base64' => $photo, 'mime_type' => 'image/png');
    $title = 'Entry ' . $slug;
    $picture = static fn(string $size): string => '<img src="/' . $file . $size . '.png" alt="" width="320" height="' . $height . '" style="width:320px;height:' . $height . 'px">';
    $cards .= '<article class="card' . (0 === $position ? '' : ' spaced') . '" aria-label="' . $title . '"><a href="/notes/' . $slug . '/">' . $picture('-2') . '</a><div class="box' . (3 === $position ? '' : ' spaced') . '"><h2><a href="/notes/' . $slug . '/">' . $title . '</a></h2><p><span class="date">' . $date . '</span></p></div></article>';
    $files['notes/' . $slug . '/index.html'] = '<html><head><title>' . $title . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="' . $published . 'T09:00:00Z"></head><body><main><article><h1>' . $title . '</h1><p><span class="date">' . $date . '</span></p>' . $picture('') . '<p>The body of ' . $title . ' has enough words to be an article of its own.</p></article></main></body></html>';
}
$files['journal/index.html'] = '<html><head><title>Journal</title><link rel="stylesheet" href="/site.css"></head><body><main><h1>Journal</h1><section class="list">' . $cards . '</section></main></body></html>';
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$pages = array_column($plan['pages'], null, 'source_path');
$listing = (string) ($pages['journal/index.html']['canonical_block_markup'] ?? '');
$bootstrap = json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';

$assert(1 === substr_count($listing, '<!-- wp:query '), 'the list is a query loop');
$assert(1 === preg_match('/<!-- wp:post-date (\{.*?\}) \/-->/', $listing, $date), 'cards show the date');
$date = json_decode($date[1], true);
$assert('M j' === $date['format'] && ', Y' === $date['metadata']['blocksEngineEarlierYear'], 'a date names the year only of an older post: ' . json_encode($date));
$assert(str_contains($listing, '"blocksEngineEdgeCardClasses":{"spaced":"first"}') && str_contains($listing, '"blocksEngineEdgeCardClasses":{"spaced":"last"}'), 'the first and the last card drop the class of the others');
$assert(1 === preg_match('/<article class="[^"]*\bcard\b[^"]*\bspaced\b/', $listing), 'the loop holds the class most cards have');
$assert(!str_contains($listing, 'Entry '), 'no block is named after one post');
$assert(1 === preg_match('/"blocksEngineListingImageRatio":"([^"]+)"/', $listing, $ratio) && !str_contains($listing, '"height":"200'), 'the picture has no fixed height');
foreach ($posts as $slug => [, , $height]) $assert('320/' . $height === ($pages['notes/' . $slug . '/index.html']['metadata']['post_meta'][$ratio[1]] ?? null), 'post ' . $slug . ' keeps the shape of its picture');
foreach (array('blocksEngineEarlierYear', 'blocksEngineEdgeCardClasses', 'blocksEngineListingImageRatio') as $field) $assert(str_contains($bootstrap, "['metadata']['" . $field . "']"), 'the theme reads ' . $field);
foreach (array_keys($posts) as $slug) $assert(str_ends_with((string) ($pages['notes/' . $slug . '/index.html']['metadata']['featured_image']['target_path'] ?? ''), '-mv2.png'), 'post ' . $slug . ' is represented by its whole picture');
echo "listing cards by place and post: ok\n";
