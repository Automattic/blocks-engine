<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Inner pages sit in a centered site wrapper whose width a custom property
// token sets, then render their body text in a narrower, left-anchored prose
// column inside a single-track grid. A page authored after the import renders
// its title and body in that column (left 100px, 780px wide at 1440px), not
// centered at the lead paragraph's narrower width.
$style = '<style>:root{--max:1240px}body{margin:0}p,h1{margin:0}.wrap{width:min(var(--max),calc(100% - 96px));margin-inline:auto}.page-grid{display:grid;grid-template-columns:1.15fr .85fr}.page-grid.no-photo{display:block}.lead{max-width:39rem}.page-columns{display:grid;grid-template-columns:minmax(0,790px) minmax(210px,1fr)}.page-columns.full{grid-template-columns:minmax(0,1fr)}.prose{max-width:780px}@media (max-width:600px){.wrap{width:calc(100% - 30px)}}</style>';
$nav = '<header><nav><a href="/">Home</a><a href="/questions/">Questions</a><a href="/about/">About</a></nav></header>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body>' . $nav . '<main><div class="page-top"><div class="wrap"><div class="page-grid no-photo"><div><h1>' . $title . '</h1><p class="lead">A short introduction to this page.</p></div></div></div></div><div class="wrap page-columns full"><div class="prose"><p>' . $body . '</p></div></div></main><footer><p>Footer</p></footer></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><head><title>Home</title>' . $style . '</head><body>' . $nav . '<main><section class="wrap"><h1>Welcome</h1><p>Home body.</p></section></main><footer><p>Footer</p></footer></body></html>',
    'questions/index.html' => $page('Questions', 'Answers to the questions visitors ask most often before they book a stay.'),
    'about/index.html' => $page('About', 'The story of how this service started and who runs it from day to day.'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
if (str_contains($authored, '"contentSize":"624px"')) $fail('the new-page column is the lead paragraph, centered');
// 100px from the left and 780px wide at 1440px (560px right); 15px insets at 390px.
foreach (array('margin-left:clamp(15px,', ',100px)', 'margin-right:clamp(15px,', ',560px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
if (!preg_match('/<div[^>]*margin-left:clamp\([^>]+><!-- wp:post-title \{"level":1\} \/--><!-- wp:post-content /', $authored)) $fail('the native title and body belong inside the prose column');
echo "authored-page-custom-property-column: passed\n";
