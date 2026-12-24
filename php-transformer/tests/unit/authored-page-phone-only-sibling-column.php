<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Two project pages set body text in the second column of a grid, which stacks
// on phones. The listing page's text sits in cards, whose grid resolves only
// where it stacks. Every page carries that phone column, but it says nothing
// about wide viewports, so it does not outvote the projects' column.
$style = '<style>p,h1{margin:0}.shell{width:min(1152px,100% - 2 * 17.6px);margin-inline:auto}.lead{display:grid;grid-template-columns:1fr 1fr;gap:64px}.cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(20rem,1fr))}@media (max-width:760px){.lead,.cards{grid-template-columns:1fr}}</style>';
$page = static fn(string $title, string $body): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><header><nav><a href="/">Home</a><a href="/work/">Work</a><a href="/lamp/">Lamp</a><a href="/chair/">Chair</a></nav></header><main><article class="shell">' . $body . '</article></main><footer><p>Footer</p></footer></body></html>';
$project = static fn(string $title, string $text): string => $page($title, '<div class="lead"><figure><img src="/a.png" alt="" width="544" height="400"></figure><div><h1>' . $title . '</h1><p>' . $text . '</p></div></div>');
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home', '<h1>Studio</h1>'),
    'work/index.html' => $page('Work', '<h1>Work</h1><div class="cards"><div><p>A lamp.</p></div><div><p>A chair.</p></div></div>'),
    'lamp/index.html' => $project('Lamp', 'A lamp designed and made in our studio.'),
    'chair/index.html' => $project('Chair', 'A chair designed and made in our studio.'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// The projects' text column at 1440px: 752px from the left, 144px from the right.
foreach (array(',752px)', ',144px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
echo "authored-page-phone-only-sibling-column: passed\n";
