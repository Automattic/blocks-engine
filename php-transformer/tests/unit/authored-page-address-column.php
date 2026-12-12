<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Every page sets its title, a listing and an address line in one centered
// content column, with no header or footer. The address is the only body text
// and converts to a paragraph, so its column is the one a page authored after
// the import joins, under its own title, not the full-width body.
$style = '<style>body{background:#eee}.content{max-width:1000px;margin:35px auto;padding:0 1em}</style>';
$page = static fn(string $title, string $row): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body><div class="content"><h1>' . $title . '</h1><table><tr><td><a href="/">Home</a></td><td><a href="/a/">A</a></td><td><a href="/b/">B</a></td></tr><tr><td>' . $row . '</td></tr></table><address>Served by a web server.</address></div></body></html>';
$compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Index of /', 'one'),
    'a/index.html' => $page('Index of /a', 'two'),
    'b/index.html' => $page('Index of /b', 'three'),
)))->toArray();
$templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
$fail = static function (string $message) use ($templates): never { fwrite(STDERR, "FAIL: {$message}\n" . json_encode($templates, JSON_PRETTY_PRINT) . "\n"); exit(1); };
$authored = $templates['authored-page'] ?? $fail('new pages need their own template');
foreach (array('"contentSize":"1000px"', 'padding-right:16px;padding-left:16px', '<!-- wp:post-title {"level":1} /-->') as $needle) {
    if (!str_contains($authored, $needle)) $fail("new-page template lacks {$needle}");
}
// Captured pages keep their own column in content; page.html adds none.
if ('<!-- wp:post-content /-->' !== trim($templates['page'] ?? '')) $fail('captured pages must keep a bare page.html');
echo "authored-page-address-column: passed\n";
