<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Captured pages share one centred 900px text column that no max-width
// describes: a fixed width with auto margins in normal flow, a fixed-width
// text box a single-track grid places with a margin and a relative offset, or
// the one item of a fixed-width flex row whose basis is zero.
// A page authored after the import renders in that column through native
// constrained layout, not full width against the left edge.
$fail = static function (string $message, array $templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$shapes = array(
    'normal flow' => array(
        '<style>p,h1{margin:0}.column{width:900px;margin:0 auto}</style>',
        static fn(string $body): string => '<div class="column">' . $body . '</div>',
    ),
    'single-track grid' => array(
        '<style>p,h1{margin:0}.strip{display:grid;grid-template-columns:100%}.text{position:relative;grid-area:1/1/2/2;justify-self:start;align-self:start;width:900px;margin:0 0 10px calc((100% - 980px) * 0.5);left:40px}</style>',
        static fn(string $body): string => '<section class="strip"><div class="text">' . $body . '</div></section>',
    ),
    'flex row' => array(
        '<style>p,h1{margin:0}.row{--share:1;display:flex;column-gap:24px;width:900px;margin:0 auto}.row>.backdrop{position:absolute;inset:0}.row>.cell{flex:var(--share) 1 0%;min-width:0}</style>',
        static fn(string $body): string => '<section class="row"><div class="backdrop"></div><div class="cell">' . $body . '</div></section>',
    ),
);
foreach ($shapes as $shape => [$style, $column]) {
    $page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a></nav></header><main>' . $column($body) . '</main><footer><p>Footer</p></footer></body></html>';
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page('Home', '<h1>Work clothing for every trade</h1><p>Garments made to last on every site and in every season.</p>'),
        'about/index.html' => $page('About', '<h1>About us</h1><p>We have supplied tradespeople with durable workwear for twenty years.</p>'),
        'contact/index.html' => $page('Contact', '<h1>Contact</h1><p>Write to us or visit the shop during opening hours.</p>'),
    )))->toArray();
    $templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
    $authored = $templates['authored-page'] ?? $fail("{$shape}: new pages need their own template in the captured column", $templates);
    foreach (array('"layout":{"type":"constrained","contentSize":"900px"}', '<!-- wp:post-content {"layout":{"type":"constrained"}} /-->') as $needle) {
        if (!str_contains($authored, $needle)) $fail("{$shape}: new-page template lacks {$needle}", $templates);
    }
    if (str_contains($authored, 'margin-left:')) $fail("{$shape}: a centred column needs no fixed margins", $templates);
}

// Pages that share no column: one page's column, resolved off centre only at
// the desktop width, has no margins for narrower viewports; the other page's
// centred column renders at every viewport, so a new page takes that one.
$style = '<style>p,h1{margin:0}.column{width:900px;margin:0 auto}.offset{width:900px;margin-left:200px}</style>';
$page = static fn(string $title, string $class): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/contact/">Contact</a></nav></header><main><div class="' . $class . '"><h1>' . $title . '</h1><p>Read about ' . $title . ' and the work we do for every trade.</p></div></main><footer><p>Footer</p></footer></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><head><title>Home</title>' . $style . '</head><body><header><nav><a href="/">Home</a></nav></header><main><h1>Home</h1></main><footer><p>Footer</p></footer></body></html>',
    'about/index.html' => $page('About', 'offset'),
    'contact/index.html' => $page('Contact', 'column'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$authored = $templates['authored-page'] ?? $fail('unshared columns: new pages need their own template', $templates);
if (!str_contains($authored, '"layout":{"type":"constrained","contentSize":"900px"}') || str_contains($authored, 'margin-left:')) $fail('unshared columns: a new page takes the column that renders at every viewport', $templates);
echo "authored-page-centred-fixed-width-column: passed\n";
