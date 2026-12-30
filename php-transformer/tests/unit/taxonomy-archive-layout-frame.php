<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Every route holds its shared header and footer inside the same app wrappers.
// Pages move that frame to a page template; a native tag archive renders its
// captured markup as its own template, so the frame has to stay in it.
$document = static fn(string $main, string $head = ''): string => '<!doctype html><html><head>' . $head . '<link rel="stylesheet" href="/site.css"></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><div id="container"><div id="canvas" class="mesh">'
    . '<header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a></nav></header><main id="content">' . $main . '</main><footer><p>Field Journal footer</p></footer>'
    . '</div><div id="pinned"><p>Chat with us</p></div></div></div></body></html>';
$cards = '';
$files = array('site.css' => '.mesh{display:grid;gap:10px}:where([data-blocks-engine-capture-device-document="desktop"]) .mesh{padding:12px}');
foreach (array('one', 'two') as $slug) {
    $title = 'Field report ' . $slug;
    $cards .= '<article class="card"><h2><a href="/posts/' . $slug . '/">' . $title . '</a></h2><p>Summary ' . $slug . '.</p></article>';
    $files['posts/' . $slug . '/index.html'] = $document('<article itemscope itemtype="https://schema.org/BlogPosting"><h1 itemprop="headline">' . $title . '</h1><p>Full report ' . $slug . '.</p><a href="/tag/field-notes/" rel="tag">Field Notes</a></article>', '<meta name="description" content="Summary ' . $slug . '."><meta property="og:type" content="article"><meta property="article:published_time" content="2026-05-29T11:11:39+00:00">');
}
$files['index.html'] = $document('<h1>Home</h1><p>Welcome.</p>');
$files['about/index.html'] = $document('<h1>About</h1><p>About us.</p>');
$files['contact/index.html'] = $document('<h1>Contact</h1><p>Contact us.</p>');
$files['tag/field-notes/index.html'] = $document('<h1>Field Notes</h1><p>Dispatches.</p><section>' . $cards . '</section>');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$archive = $templates['tag-field-notes'] ?? '';
foreach (array('"data-be-d":"desktop"', 'id="container"', 'id="canvas"', 'id="pinned"') as $frame) {
    if (1 !== substr_count($archive, $frame)) throw new RuntimeException('The tag template renders the captured layout frame once: ' . $frame);
}
foreach (array('header', 'footer') as $slug) {
    if (1 !== substr_count($archive, '"slug":"' . $slug . '"')) throw new RuntimeException('The tag template references the shared ' . $slug . ' once.');
}
if (strpos($archive, 'id="canvas"') > strpos($archive, '"slug":"header"')) throw new RuntimeException('The shared header stays inside the layout frame.');
if (!str_contains($templates['page'] ?? '', 'id="canvas"') || !str_contains($templates['page'] ?? '', 'wp:post-content')) throw new RuntimeException('Pages still move the frame to their template.');

echo "taxonomy-archive-layout-frame: passed\n";
