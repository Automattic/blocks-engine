<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Each inner page leads with a page title whose intro paragraph is capped at
// 52ch, then sets its body text in the wider second track of a 5fr/7fr grid.
// The 52ch cap cannot be resolved without font metrics, so that intro is not
// a full-width column: the body text's grid track is, and a page authored
// after the import renders in it, not across the whole wrap.
$style = '<style>*{box-sizing:border-box}body{margin:0}.wrap{max-width:1280px;margin:0 auto;padding-inline:max(4vw,18px)}.intro p{max-width:52ch}.about{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);gap:clamp(28px,5vw,80px);align-items:start}@media(max-width:900px){.about{grid-template-columns:minmax(0,1fr)}}</style>';
$page = static fn(string $title, string $intro, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/work/">Work</a></nav></header><main><section class="intro"><div class="wrap"><h1>' . $title . '</h1><p>' . $intro . '</p></div></section><section><div class="wrap about"><div><img src="a.png" alt="" width="10" height="10"></div><div><p>' . $body . '</p></div></div></section></main><footer><p>Footer</p></footer></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<html><head><title>Home</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/work/">Work</a></nav></header><main><div class="wrap"><h1>Studio</h1><p>Design and illustration.</p></div></main><footer><p>Footer</p></footer></body></html>',
    'about/index.html' => $page('About', 'Graphics and multimedia student.', 'I like every design to carry a clear feeling, from the logo to the last application.'),
    'work/index.html' => $page('Work', 'Selected projects.', 'Identities, paintings and spaces built from scratch, one project at a time.'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// At 1440px the wrap's content box is 137.6px..1302.4px; the 7fr track
// starts after the 5fr track and a 72px gap, at 664.933px.
foreach (array('margin-left:clamp(18px,', ',664.93', 'margin-right:clamp(18px,', ',137.6px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
if (str_contains($authored, '"contentSize":"1280px"')) $fail('new pages must not span the whole wrap');
echo "authored-page-unresolved-max-width-column: passed\n";
