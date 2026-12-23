<?php
declare(strict_types=1);

// A blog hides its entry titles and pulls each body up over their place. The
// box that does so is the same around every body, so the shared template holds
// it and a post written after the import starts where the imported ones do.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message, mixed $context = null): void { if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n" . (null === $context ? '' : json_encode($context, JSON_UNESCAPED_SLASHES) . "\n")); exit(1); } };

$document = static fn(string $title, string $column, string $aside = 'Guides', string $css = '', string $footer = ''): string => '<!doctype html><html><head><title>' . $title . '</title><style>.entry-title{display:none}.post-body{margin-top:-60px;line-height:1.4}' . $css . '</style></head><body><div class="content"><header><h1><a href="/index.html">Field Journal</a></h1></header>'
    . '<div class="columns"><div class="main section">' . $column . '</div><aside class="sidebar"><h2>' . $aside . '</h2><ul><li><a href="/index.html">All walks</a></li></ul></aside>' . ('Field Journal' === $title ? '' : '<ul><li>About the journal</li>' . str_repeat('<li>Walks, tools and weather, noted by hand on the day.</li>', 6) . '</ul>') . '</div><footer><p>Written outdoors.</p>' . $footer . '</footer></div></body></html>';
$entry = static fn(string $id, string $title, string $body): string => '<div class="post hentry"><a name="' . $id . '"></a><h3 class="post-title entry-title">' . $title . '</h3><div class="post-body entry-content" id="post-body-' . $id . '"><p>' . $body . '</p><p>The path ends at the gate.</p></div></div>';
$pager = static fn(?string $newer, ?string $older): string => '<div class="blog-pager">' . (null === $newer ? '' : '<span id="blog-pager-newer-link"><a href="' . $newer . '">Newer</a></span>') . (null === $older ? '' : '<span id="blog-pager-older-link"><a href="' . $older . '">Older</a></span>') . '<a class="home-link" href="/index.html">Home</a></div>';
$post = static fn(string $path, string $title, string $html): array => array('path' => $path, 'content' => $html, 'metadata' => array('route_path' => '/' . basename($path, '.html'), 'post_type' => 'post', 'declared_content' => array('title' => $title, 'slug' => basename($path, '.html'), 'published' => '2026-04-10T08:00:00Z')));


$compile = static fn(string $css, string $footer = '', string $aside = 'Guides'): array => (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $document('Field Journal', $entry('101', '<a href="/north-field">North field</a>', 'Light moves over the hills.') . $entry('102', '<a href="/old-mill">Old mill</a>', 'The wheel still turns.'), aside: $aside, css: $css, footer: $footer)),
    $post('north-field.html', 'North field', $document('North field', $entry('101', 'North field', 'Light moves over the hills.') . $pager(null, '/old-mill'), aside: $aside, css: $css, footer: $footer)),
    $post('old-mill.html', 'Old mill', $document('Old mill', $entry('102', 'Old mill', 'The wheel still turns.') . $pager('/north-field', null), aside: $aside, css: $css, footer: $footer)),
)))->toArray());

$plan = $compile('');
$single = array_column($plan['templates'], 'canonical_block_markup', 'slug')['single'] ?? '';
$pages = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
$assert(1 === preg_match('~<!-- wp:group (\{[^>]*?\}) --><div class="[^"]*\bpost-body\b[^"]*"[^>]*><!-- wp:post-content \{"className":"blocks-engine-frame-content"\} /--></div><!-- /wp:group -->~', $single), 'single.html wraps the content slot in the body box', $single);
$assert(!str_contains($single, 'post-body-10'), 'the box in single.html names no post', $single);
foreach (array('north-field.html' => 'Light moves over the hills.', 'old-mill.html' => 'The wheel still turns.') as $path => $text) {
    $assert(str_contains($pages[$path], $text), $path . ' keeps its text', $pages[$path]);
    $assert(!str_contains($pages[$path], 'post-body'), $path . ' does not repeat the box', $pages[$path]);
}

// A box a stylesheet names for one post belongs to that post.
$plan = $compile('#post-body-101{color:#a00}');
$pages = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
$assert(str_contains($pages['north-field.html'], 'post-body'), 'a box its own rule names stays with the post', $pages['north-field.html']);

// So does a box the site's own frame links to: the link would lead nowhere.
foreach (array(
    'template part' => $compile('', footer: '<p><a href="/north-field.html#post-body-101">Start reading</a></p>'),
    'template' => $compile('', aside: '<a href="/north-field.html#post-body-101">Start reading</a>'),
) as $owner => $plan) {
    $pages = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
    $frame = 'template' === $owner ? $plan['templates'] : $plan['template_parts'];
    $assert(str_contains(implode('', array_column($frame, 'canonical_block_markup')), '#post-body-101'), "the {$owner} holds the link");
    $assert(str_contains($pages['north-field.html'], 'id="post-body-101"'), "a box a {$owner} links to stays with the post", $pages['north-field.html']);
}

fwrite(STDOUT, "shared design holds the body box: passed\n");
