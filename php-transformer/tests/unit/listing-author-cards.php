<?php
declare(strict_types=1);

// Cards that show each post's author, photo and reading time become a query
// loop: in a listing whose posts live in another folder, for each device copy
// of the list, and in an archive that lists a single post.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); } };
$photo = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$authors = array(
    'ada' => '<a class="face" href="/writers/ada/"><img src="/ada.png" alt=""></a>',
    // Another author's photo is drawn with more boxes.
    'ben' => '<div class="face"><div class="frame"><div class="ring"><a href="/writers/ben/"><img src="/ben.png" alt="Photo of Ben" width="32" height="32"></a></div></div></div>',
);
$posts = array(
    'one' => array('ada', '7 min read', 'Harvest'),
    'two' => array('ben', '3 min read', 'Harvest'),
    'three' => array('ada', '4 min read', 'Pruning'),
);
$opening = static fn(string $slug): string => 'The first paragraph of ' . $slug . ' explains at some length what the reader can expect to find in it, and why the subject deserves the attention of anyone who tends a garden.';
$second = 'The second paragraph continues with several more details about the subject at hand.';
$meta = static fn(string $slug, int $day): string => '<div class="row"><p><span class="date">Oct ' . $day . ', 2026</span></p><p><span class="time"><span title="' . $posts[$slug][1] . '">' . $posts[$slug][1] . '</span></span></p></div>';
$day = array('one' => 3, 'two' => 2, 'three' => 1);
$card = static fn(string $slug, string $class): string => '<article class="' . $class . '"><div class="by">' . $authors[$posts[$slug][0]] . '<p><a href="/writers/' . $posts[$slug][0] . '/">' . ucfirst($posts[$slug][0]) . '</a></p>' . $meta($slug, $day[$slug]) . '</div>'
    . '<h2><a href="/notes/' . $slug . '/">Entry ' . $slug . '</a></h2><div class="summary">' . $opening($slug) . ' The second paragraph continues with</div></article>';
$lists = static fn(array $slugs): string => '<section class="wide">' . implode('', array_map(static fn(string $slug): string => $card($slug, 'entry'), $slugs)) . '</section>'
    . '<section class="narrow">' . implode('', array_map(static fn(string $slug): string => $card($slug, 'tile'), $slugs)) . '</section>';
$files = array(
    'index.html' => '<main><h1>Home</h1><p>Welcome.</p><a href="/journal/">Journal</a></main>',
    'journal/index.html' => '<main><h1>Journal</h1>' . $lists(array_keys($posts)) . '</main>',
    'tag/pruning/index.html' => '<main><h1>Pruning</h1>' . $lists(array('three')) . '</main>',
    'ada.png' => array('content_base64' => $photo, 'mime_type' => 'image/png'),
    'ben.png' => array('content_base64' => $photo, 'mime_type' => 'image/png'),
);
foreach ($posts as $slug => [$author, $minutes, $tag]) {
    $files['notes/' . $slug . '/index.html'] = '<html><head><title>Entry ' . $slug . '</title><meta property="og:type" content="article"><meta property="article:published_time" content="2026-10-0' . $day[$slug] . 'T00:00:00Z"></head><body><main><article><h1>Entry ' . $slug . '</h1>' . $meta($slug, $day[$slug])
        // The article's empty line holds a zero-width space, which the summary drops.
        . '<div class="body"><p>' . $opening($slug) . '</p><p>&#8203;</p><p>' . $second . '</p><p>Closing words of ' . $slug . '.</p></div><p><a rel="tag" href="/tag/' . strtolower($tag) . '/">' . $tag . '</a></p></article></main></body></html>';
}
$artifact = array('entrypoint' => 'index.html', 'files' => $files);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile($artifact)->toArray());
$pages = array_column($plan['pages'], null, 'source_path');
$documents = array('listing' => $pages['journal/index.html']['canonical_block_markup'] ?? '');
foreach ($plan['templates'] as $template) if (str_starts_with((string) $template['slug'], 'tag')) $documents['template ' . $template['slug']] = $template['canonical_block_markup'];

$assert(count($documents) > 1, 'the archive has a template');
foreach ($documents as $name => $markup) {
    $assert(2 === substr_count($markup, '<!-- wp:query '), $name . ': each device copy of the list is a query loop');
    $assert(!str_contains($markup, 'wp:post-content') && 2 === substr_count($markup, '<!-- wp:post-excerpt'), $name . ': cards show summaries, never whole articles');
    foreach (array_keys($posts) as $slug) $assert(!str_contains(strip_tags($markup), 'Entry ' . $slug) && !str_contains($markup, '/notes/' . $slug), $name . ': no card is fixed to post ' . $slug);
}
$listing = $documents['listing'];
$assert(4 === preg_match_all('/"blocksEngineListingVariant":\{"key":"([^"]+)","value":"([^"]+)"\}/', $listing, $variants), 'each loop holds the photo of both authors');
$assert(2 === substr_count($listing, '<!-- wp:query-pagination '), 'a list of every post can be paged once a post is added');
$values = array();
foreach ($posts as $slug => [$author]) {
    $fields = $pages['notes/' . $slug . '/index.html']['metadata']['post_meta'];
    foreach (array_unique($variants[1]) as $key) {
        $assert(in_array($fields[$key] ?? null, $variants[2], true), 'post ' . $slug . ' chooses a photo');
        $values[$key][$author][$fields[$key]] = true;
    }
    $assert(in_array($posts[$slug][1], array_map(static fn($value): string => strip_tags((string) $value), $fields), true), 'post ' . $slug . ' keeps its own reading time');
}
foreach ($values as $byAuthor) $assert(1 === count($byAuthor['ada']) && 1 === count($byAuthor['ben']) && $byAuthor['ada'] !== $byAuthor['ben'], 'posts of one author share a photo');
$assert(str_contains(json_encode($plan, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '', "['metadata']['blocksEngineListingVariant']"), 'the theme shows only the photo a post chose');
echo "listing author cards: ok\n";
