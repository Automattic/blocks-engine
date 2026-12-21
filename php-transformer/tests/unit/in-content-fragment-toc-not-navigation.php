<?php
declare(strict_types=1);

// A table of contents inside a post's content links only to fragments of the
// same document. It is part of the post, not site navigation: lowering it to
// core/navigation made the site plan save one wp_navigation entity per post
// (221 "Navigation" menus on one site, #8841). It must stay editable content
// (a list of anchor links) while the header menu stays a navigation entity.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

$toc = static fn(string $title = ''): string => '<div id="toc-container" class="toc-box"><p class="toc-title">Contents</p><nav><ul class="toc-list toc-list-level-1">'
    . '<li class="toc-page-1 toc-heading-level-2"><a class="toc-link toc-heading-1" href="#First_Section">' . $title . 'First section</a>'
    . '<ul class="toc-list-level-3"><li class="toc-heading-level-3"><a class="toc-link toc-heading-2" href="#Nested_Detail">Nested detail</a></li></ul></li>'
    . '<li class="toc-page-1 toc-heading-level-2"><a class="toc-link toc-heading-3" href="#Second_Section">Second section</a></li>'
    . '</ul></nav></div>';
$sections = static fn(string $title = ''): string => '<h2><span id="First_Section">' . $title . 'First section</span></h2><p>' . str_repeat($title . ' first section text. ', 20) . '</p>'
    . '<h3 id="Nested_Detail">Nested detail</h3><p>' . str_repeat($title . ' nested detail text. ', 20) . '</p>'
    . '<h2 id="Second_Section">Second section</h2><p>' . str_repeat($title . ' second section text. ', 20) . '</p>';
$header = '<header class="site-header"><a href="/">Example Blog</a><nav class="main-menu"><ul><li><a href="/">Home</a></li><li><a href="/blog/">Blog</a></li></ul></nav></header>';
$footer = '<footer class="site-footer"><p>Copyright Example</p></footer>';

// Direct conversion: the TOC is a list of anchor links, not a menu.
$markup = (new HtmlTransformer())->transform('<article class="post"><div class="entry-content"><p>Intro.</p>' . $toc() . $sections() . '</div></article>')->toArray()['serialized_blocks'];
$assert(!str_contains($markup, '<!-- wp:navigation'), 'an in-content fragment TOC is not lowered to core/navigation: ' . $markup);
$assert(str_contains($markup, '<!-- wp:list'), 'the TOC becomes a core/list');
foreach (array('#First_Section' => 'First section', '#Nested_Detail' => 'Nested detail', '#Second_Section' => 'Second section') as $href => $label) {
    $assert(str_contains($markup, 'href="' . $href . '"') && str_contains($markup, '>' . $label . '</a>'), 'the TOC keeps the ' . $href . ' anchor link');
}

// WordPress TOC plugins write non-Latin heading ids percent-encoded, so the
// id and the href carry the same encoded string; a browser matches the
// fragment as written before decoding it.
$encodedId = '%D9%84%D9%8A%D8%B4_%D8%AA%D8%B1%D8%AC%D9%85%D8%A9';
$encodedOther = '%D8%A7%D9%84%D8%A3%D8%B3%D8%A6%D9%84%D8%A9';
$encoded = (new HtmlTransformer())->transform('<main><article><div class="entry-content"><p>Intro.</p><div class="toc-box"><p class="toc-title">جدول المحتويات</p><nav><ul>'
    . '<li><a class="toc-link" href="#' . $encodedId . '">ليش ترجمة</a></li><li><a class="toc-link" href="#' . $encodedOther . '">الأسئلة</a></li></ul></nav></div>'
    . '<h2><span class="toc-section" id="' . $encodedId . '"></span>ليش ترجمة</h2><p>' . str_repeat('نص القسم الأول. ', 20) . '</p>'
    . '<h2><span class="toc-section" id="' . $encodedOther . '"></span>الأسئلة</h2><p>' . str_repeat('نص القسم الثاني. ', 20) . '</p></div></article></main>')->toArray()['serialized_blocks'];
$assert(!str_contains($encoded, '<!-- wp:navigation'), 'a TOC whose heading ids are authored percent-encoded is not lowered to core/navigation: ' . $encoded);
$assert(str_contains($encoded, 'href="#' . $encodedId . '"'), 'the percent-encoded TOC keeps its anchor link');

// A header menu still becomes core/navigation, even with fragment links.
$chrome = (new HtmlTransformer())->transform('<header class="site-header"><nav><ul><li><a href="#about">About</a></li><li><a href="#contact">Contact</a></li></ul></nav></header><main><section id="about"><p>About us.</p></section><section id="contact"><p>Contact us.</p></section></main>')->toArray()['serialized_blocks'];
$assert(str_contains($chrome, '<!-- wp:navigation'), 'a header menu of fragment links stays core/navigation');

// An in-content jump menu to page sections (a one-page site) stays a menu.
$jump = (new HtmlTransformer())->transform('<main><nav><a href="#about">About</a><a href="#contact">Contact</a></nav><section id="about"><h2>About</h2><p>About us.</p></section><section id="contact"><h2>Contact</h2><p>Contact us.</p></section></main>')->toArray()['serialized_blocks'];
$assert(str_contains($jump, '<!-- wp:navigation'), 'an in-content jump menu to page sections stays core/navigation');

// Fragment links whose targets are absent are not a table of contents.
$missing = (new HtmlTransformer())->transform('<main><nav><ul><li><a href="#nowhere">One</a></li><li><a href="#elsewhere">Two</a></li></ul></nav></main>')->toArray()['serialized_blocks'];
$assert(str_contains($missing, '<!-- wp:navigation'), 'a nav of unresolved fragment links keeps the existing menu lowering');

// Site plan: posts, each with its own TOC, declare no navigation entity for it.
$document = static fn(string $title, string $body, string $head = ''): string => '<html><head><title>' . $title . '</title>' . $head . '</head><body>' . $header . $body . $footer . '</body></html>';
$post = static fn(string $title, string $timestamp): string => $document(
    $title,
    '<main><article><h1>' . $title . '</h1><p><time datetime="' . $timestamp . '">' . gmdate('F j, Y', (int) strtotime($timestamp)) . '</time></p>'
        . '<div class="entry-content"><p>' . str_repeat($title . ' introduction text. ', 10) . '</p>' . $toc($title . ' ') . $sections($title . ' ') . '</div></article></main>',
    '<meta property="og:type" content="article"><meta property="article:published_time" content="' . $timestamp . '">'
);
$files = array(
    'index.html' => $document('Home', '<main><h1>Home</h1><p>Welcome to the example blog.</p></main>'),
    'blog/index.html' => $document('Blog', '<main><h1>Blog</h1><ul><li><a href="/blog/first/">First</a></li><li><a href="/blog/second/">Second</a></li></ul></main>'),
    'blog/first/index.html' => $post('First', '2024-03-01T00:00:00Z'),
    'blog/second/index.html' => $post('Second', '2024-02-01T00:00:00Z'),
);
$plan = null;
try {
    $plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
} catch (Throwable $error) {
    $assert(false, 'site plan threw ' . get_class($error) . ': ' . $error->getMessage());
}
if (is_array($plan)) {
    $headerMenu = false;
    foreach ($plan['menus'] as $menu) {
        $items = (string) ($menu['block_markup'] ?? '');
        $assert(!str_contains($items, '#First_Section') && !str_contains($items, '#Second_Section'), 'no navigation entity holds the TOC links');
        $headerMenu = $headerMenu || (str_contains($items, '"label":"Home"') && str_contains($items, '"label":"Blog"'));
    }
    $assert($headerMenu, 'the header menu is still a navigation entity');
    $pages = array_column($plan['pages'], null, 'source_path');
    foreach (array('blog/first/index.html', 'blog/second/index.html') as $path) {
        $body = (string) ($pages[$path]['canonical_block_markup'] ?? '');
        $assert(str_contains($body, 'href="#First_Section"') && str_contains($body, 'href="#Second_Section"'), $path . ' keeps its TOC links in its content');
    }
}

if ($failures > 0) {
    exit(1);
}

fwrite(STDOUT, "in-content-fragment-toc-not-navigation: passed\n");
