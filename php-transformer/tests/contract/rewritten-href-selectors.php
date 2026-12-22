<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// The site plan rewrites links to their WordPress routes. An author `[href]`
// condition must keep selecting the links it selected in the source: no link
// joins because its route now matches, and none leaves because it changed.
$css = '.home-link,a[href="/"]{display:none!important}'
    . 'main a[href="/about.html"]{color:rgb(1,0,0)}'
    . 'main a[href^="/about."]{text-indent:2px}'
    . 'main a[href$=".html"]{word-spacing:3px}'
    . 'main a[href*="out.h"]{letter-spacing:4px}'
    . 'main a[href~="/about.html"]{line-height:50px}'
    . 'main a[href|="/about.html"]{orphans:6}'
    . 'main a:not([href="/about.html"]){widows:7}'
    . 'main a:is(b,[href="/about.html"]){tab-size:9}'
    . 'main a.plain{color:rgb(2,0,0)}'
    . 'a[href="https://other.example/"]{color:rgb(3,0,0)}';
$page = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body>'
    . '<header><a href="/index.html" style="display:block"><img src="/logo.png" width="828" height="207" alt="Logo"></a></header>'
    . '<main><h1>' . $title . '</h1><p>Read <a class="plain" href="/about.html">about</a> or <a href="https://other.example/">other</a>.</p></main></body></html>';
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'about.html' => $page('About'),
    'site.css' => $css,
    'logo.png' => array('content_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'mime_type' => 'image/png'),
));
$compiler = new ArtifactCompiler();
$result = $compiler->compile($artifact)->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
// Separate page workers must agree on the classes the shared stylesheet uses.
$shared = $compiler->prepareShared($artifact);
$staged = $compiler->compose($shared, array($compiler->preparePage($artifact, $shared, 'index.html'), $compiler->preparePage($artifact, $shared, 'about.html')))->toArray();
$markup = static fn(array $result): array => array_map(static fn(string $rows): array => array_column($result['source_reports']['wordpress_site_plan'][$rows], 'canonical_block_markup'), array('pages', 'template_parts'));
if ($markup($result) !== $markup($staged) || array_column($result['assets'], 'content') !== array_column($staged['assets'], 'content')) throw new RuntimeException('Staged compilation must select the same links as whole compilation.');
$header = implode('', array_column(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)), 'canonical_block_markup'));
$styles = implode("\n", array_column(array_filter($result['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)), 'content'));
if (!str_contains($styles, 'a[href="https://other.example/"]')) throw new RuntimeException('A condition no rewritten link can match must stay as authored: ' . $styles);

$properties = array('color', 'textIndent', 'wordSpacing', 'letterSpacing', 'lineHeight', 'orphans', 'widows', 'tabSize');
$probe = '<script>const read=a=>{const s=getComputedStyle(a);return ' . json_encode($properties) . '.map(p=>s[p]).join("|")};const [link,other]=document.querySelectorAll("main a");'
    . 'document.body.dataset.probe=[getComputedStyle(document.querySelector("header a")).display,read(link),read(other)].join(" / ")</script>';
$expected = 'block / rgb(2, 0, 0)|2px|3px|4px|50px|6|2|9 / rgb(3, 0, 0)|0px|0px|normal|normal|2|7|8';
$file = sys_get_temp_dir() . '/rewritten-href-' . bin2hex(random_bytes(6)) . '.html';
$failures = array();
try {
    foreach ($plan['pages'] as $row) {
        file_put_contents($file, '<!doctype html><meta charset="utf-8"><style>' . $styles . '</style><body>' . $header . $row['canonical_block_markup'] . $probe);
        $output = (string) shell_exec(HeadlessChrome::command(HeadlessChrome::find(true)) . ' --dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        $actual = preg_match('/data-probe="([^"]*)"/', $output, $match) ? $match[1] : 'no browser probe';
        if ($expected !== $actual) $failures[] = $row['source_path'] . "\n  expected $expected\n  actual   $actual";
    }
} finally {
    unlink($file);
}
if (array() !== $failures) throw new RuntimeException("Rewritten links must keep their source [href] matches:\n" . implode("\n", $failures));
echo "Rewritten href selector contract passed.\n";
