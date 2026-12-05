<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page builder places each text box in a `minmax(0, 1fr)` grid track by
// percentage width and margin. Three text pages carry their own route
// templates (each has its own shell frame) and share one column edge, at
// widths that differ by page; the entry and about pages put their text
// elsewhere, under headings that are not their titles. A page authored after the import renders its title and body in
// the column most captured pages share, as wide as its widest page's body,
// and shows its title as those pages show theirs.
$style = '<style>*{box-sizing:border-box}body{margin:0}p{margin:0}.frame{position:relative}.section{display:grid;grid-template-columns:minmax(0, 1fr)}.text{align-self:start}'
    . '.box-home{width:47%;margin-left:51%}.box-about{width:49.5%;margin-left:49%}.box-wide{width:57.5%;margin-left:3.9%}.box-narrow{width:53.4%;margin-left:3.9%}</style>';
$page = static fn(string $frame, string $title, string $box, string $text, ?string $heading = null): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body>'
    . '<div id="' . $frame . '" class="frame ' . $frame . '"><header><nav><a href="/">Home</a><a href="/about/">About</a></nav></header>'
    . '<main><section class="section"><div class="text ' . $box . '"><h1>' . ($heading ?? $title) . '</h1><p>' . $text . '</p></div></section></main>'
    . '<footer><p>Footer</p></footer></div></body></html>';
$statement = str_repeat('Statement text that fills the column. ', 6);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('home', 'Studio', 'box-home', 'Welcome to the studio.', 'Welcome'),
    'about/index.html' => $page('home', 'About', 'box-about', 'About the studio.', 'Our story'),
    'accessibility/index.html' => $page('accessibility', 'Accessibility', 'box-wide', $statement),
    'privacy/index.html' => $page('privacy', 'Privacy', 'box-narrow', $statement),
    'terms/index.html' => $page('terms', 'Terms', 'box-narrow', $statement),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
foreach (array('page-accessibility', 'page-privacy', 'page-terms') as $slug) if (!isset($templates[$slug])) $fail("{$slug} keeps its own frame");
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
// At 1440px: 3.9% from the left edge, 57.5% wide (the widest page's body).
foreach (array('margin-left:clamp(', ',56.16px)', 'margin-right:clamp(', ',555.84px)') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
foreach ($plan['template_parts'] as $part) {
    $authored = preg_replace_callback('/<!-- wp:template-part \{"slug":"' . preg_quote($part['slug'], '/') . '"[^}]*\} \/-->/', static fn(): string => $part['canonical_block_markup'], $authored);
}
if (!preg_match('/<div[^>]*margin-left:clamp\([^>]+><!-- wp:post-title \{"level":1\} \/--><!-- wp:post-content /', $authored)) $fail('the native title and body belong inside the shared column');
echo "authored-page-route-template-prose-column: passed\n";
