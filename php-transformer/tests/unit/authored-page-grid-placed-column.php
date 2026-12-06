<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A site builder stacks each page in single-track minmax(0, 1fr) grids and
// places its text box at a percentage width and inset. The entry page leads
// with a slogan, while the pages a new page joins show their own titles as
// headings in that placed column. A page authored after the import renders
// its native title and body in that column, not full width without a title.
// The intro and callout outside the grid have font-dependent width caps.
// Neither the intro nor the paragraph inside the capped callout establishes
// a measurable column just because its containing block spans the page. The
// rule on bare paragraphs is shared with authored content, so it does not
// prevent inferring the grid column.
$style = '<style>p,h1{margin:0}p{max-width:68ch}.intro,.callout{max-width:52ch}.wrap{display:grid;grid-template-columns:minmax(0, 1fr);max-width:none}.cell{grid-area:1/1/2/2;position:relative}.text{width:55%;margin-left:3.125%;align-self:start;justify-self:start}@media (max-width:1023px){.text{width:90%;margin-left:5%}}</style>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/privacy/">Privacy</a><a href="/terms/">Terms</a></nav></header><main><p class="intro">From the studio</p><div class="callout"><p>Made with care.</p></div><div class="wrap"><section class="cell"><div class="wrap"><div class="cell text">' . $body . '</div></div></section></div></main><footer><p>Footer</p></footer></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', '<h1>Light for every room</h1><p>Lamps designed and made in our studio.</p>'),
    'privacy/index.html' => $page('Privacy', '<h1>Privacy</h1><p>How we collect and use the information you share with us.</p>'),
    'terms/index.html' => $page('Terms', '<h1>Terms</h1><p>The terms that apply when you use this site and our services.</p>'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
if (str_contains($templates['page'] ?? '', 'wp:post-title')) $fail('captured pages keep their content-owned page.html');
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// 45px from the left and 792px wide at 1440px (648px right); 19.5px and
// 351px at 390px.
foreach (array('margin-left:clamp(19.5px,', ',45px)', 'margin-right:clamp(19.5px,', ',603px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
if (!preg_match('/<div[^>]*margin-left:clamp\([^>]+><!-- wp:post-title \{"level":1\} \/--><!-- wp:post-content /', $authored)) $fail('the native title and body belong inside the placed column');
echo "authored-page-grid-placed-column: passed\n";
