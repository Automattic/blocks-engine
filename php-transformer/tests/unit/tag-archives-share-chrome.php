<?php
declare(strict_types=1);

// @blocks-engine-test own-process
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tools/shared-chrome-corpus/content-index.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Tag archives of different designs keep their own templates. The chrome they
// repeat around their listings is one template part each references, and the
// listing that sets an archive's page size stays in its template, while the
// card it repeats for each post is shared like any other chrome.
$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$origin = 'https://example-bakery.test';
$header = '<header><nav><a href="/">Home</a><a href="/rye.html">Rye</a></nav></header>';
$footer = '<footer><p>Baked daily</p></footer>';
$panel = '<div class="panel"><h2>Visit the bakery</h2><p>Open every morning from seven, with fresh loaves on the shelf until noon.</p><p>Classes for beginners run on the first Saturday of every month.</p><ul><li>Bring an apron</li><li>Flour is provided</li></ul></div>';
$files = array(array('path' => 'website/index.html', 'content' => $header . '<main><h1>Example bakery</h1></main>' . $footer));
$asides = array('Rustic' => '<aside><p>Baked at dawn</p></aside>', 'Festive' => '<section><h3>Order early</h3><ul><li>Stollen</li></ul></section>');
$promise = '<div class="promise"><div class="stamp"><p>Slow fermented</p><p>Every loaf rests overnight before it is shaped by hand.</p></div><ul><li>Stone ground flour</li><li>No added sugar</li></ul></div>';
$posts = $terms = $cards = array();
foreach (array(2 => 'Rye', 1 => 'Oat') as $day => $title) {
    $path = '/' . strtolower($title) . '.html';
    $time = '<time datetime="2026-05-0' . $day . 'T12:00:00Z">2026-05-0' . $day . '</time>';
    $posts[] = array('path' => $path, 'kind' => 'post', 'permalink' => $origin . $path, 'published' => '2026-05-0' . $day . 'T12:00:00Z', 'title' => $title, 'terms' => array_keys($asides));
    $files[] = array('path' => 'website' . $path, 'content' => $header . '<main><article><h1>' . $title . '</h1>' . $time . '<p>Notes on a loaf.</p></article></main>' . $footer);
    $cards[] = '<article><h2><a href="' . $path . '">' . $title . '</a></h2>' . $time . $promise . '</article>';
}
foreach ($asides as $name => $aside) {
    $route = '/labels/' . strtolower($name);
    $files[] = array('path' => 'website' . $route . '/index.html', 'content' => '<html><head><title>' . $name . '</title><style>.panel{padding:24px;background:#eee}</style></head><body>' . $header . '<main><p>Fresh from the oven.</p><section>' . implode('', $cards) . '</section>' . $panel . $aside . '</main>' . $footer . '</body></html>');
    $terms[] = array('path' => $route . '/index.html', 'kind' => 'term-archive', 'sourceUrl' => $origin . $route, 'name' => $name);
}
$index = json_encode(array('schema' => 'capture/content-index/v1', 'posts' => $posts, 'terms' => $terms), JSON_THROW_ON_ERROR);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => withContentIndex($files, $index)))->toWordPressSitePlanView()['wordpress_site_plan'];

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$holders = array_keys(array_filter($parts, static fn(string $markup): bool => str_contains($markup, 'Visit the bakery')));
if (1 !== count($holders)) $fail('the repeated panel should be stored in one part, found ' . count($holders));
foreach (array('tag-rustic' => 'Baked at dawn', 'tag-festive' => 'Order early') as $slug => $own) {
    if (!isset($templates[$slug])) $fail("{$slug} should keep its own design");
    if (str_contains($templates[$slug], 'Visit the bakery')) $fail("{$slug} must not inline the repeated panel");
    if (1 !== substr_count($templates[$slug], '"slug":"' . $holders[0] . '"')) $fail("{$slug} must reference the panel's part once");
    if (!str_contains($templates[$slug], $own)) $fail("{$slug} keeps the chrome only it has");
    if (1 !== preg_match('~<!-- wp:query \{[^\n]*"inherit":true~', $templates[$slug])) $fail("{$slug} keeps its listing");
}
$holders = array_keys(array_filter($parts, static fn(string $markup): bool => str_contains($markup, 'Slow fermented')));
if (1 !== count($holders)) $fail('the box both listings show on every card should be stored in one part, found ' . count($holders));
if (preg_match('~<!-- wp:(?:query|post-template)[\s-]~', $parts[$holders[0]])) $fail('a shared card box must not take the listing along');
foreach (array('tag-rustic', 'tag-festive') as $slug) {
    if (str_contains($templates[$slug], 'Slow fermented')) $fail("{$slug} must not inline the repeated card box");
    if (1 !== preg_match('~<!-- wp:post-template\b.*?-->(.*)<!-- /wp:post-template -->~s', $templates[$slug], $card) || 1 !== substr_count($card[1], '"slug":"' . $holders[0] . '"')) $fail("{$slug} must reference the card box's part once, inside its card");
}
WordPressSitePlan::assertValid($plan);
echo "tag-archives-share-chrome: passed\n";
