<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A site builder stacks each page section in a one-column grid
// (`minmax(0, 1fr)`) and places its text box in that column with a
// percentage width and left margin. Pages that share page.html set their
// title and body there. A page authored after the import renders its title
// and body in that column, not across the whole viewport.
$style = '<style>html{font-size:16px}body{margin:0}*{box-sizing:border-box}p{margin:0}'
    . '.section{display:grid;grid-template-columns:minmax(0, 1fr);grid-template-rows:min-content 1fr}'
    . '.text{width:53.4375%;margin-left:3.90625%;margin-right:0;justify-self:start;align-self:start}</style>';
$page = static fn(string $title): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/menu/">Menu</a></nav></header>'
    . '<main><section class="section"><div class="text"><h1>' . $title . '</h1></div><div class="text"><p>Body copy for ' . $title . ' in the text box column.</p></div></section></main><footer>Footer</footer></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Welcome'),
    'about/index.html' => $page('About'),
    'menu/index.html' => $page('Menu'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
if (str_contains($templates['page'] ?? '', 'wp:post-title')) $fail('captured pages keep their content-owned page.html');
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// Every item of the one-column grid sits in its only track: at 1440px the
// text box starts 56.25px from the left and is 769.5px wide (614.25px right).
foreach (array('margin-left:clamp(', ',56.25px)', 'margin-right:clamp(', ',614.25px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
echo "authored-page-single-column-grid: passed\n";
