<?php
/**
 * Shared-stage preparation must not hold every page's markup more than once.
 *
 * Many pages with one header and footer and large bodies: the shared stage
 * reads every page to find shared shells and selector evidence. The bound is
 * peak heap growth in multiples of the source bytes. Holding a second joined
 * copy of the site evidence, or a re-serialized copy of every page during
 * shared shell compilation, pushes it past the bound.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$pageCount = 32;
$bodyBytes = 160 * 1024;
$header = '<header class="site-header"><nav><a href="index.html">Home</a><a href="page-1.html">One</a><a href="page-2.html">Two</a></nav></header>';
$footer = '<footer class="site-footer"><p>Footer text</p><a href="index.html">Home</a></footer>';
$files = array(array('path' => 'website/styles.css', 'content' => '.site-header{display:flex;gap:1rem;padding:1rem}.site-footer{padding:2rem;color:#333}.card{margin:1rem}'));
for ($page = 0; $page < $pageCount; ++$page) {
    $body = '';
    for ($section = 0; strlen($body) < $bodyBytes; ++$section) {
        $body .= '<section class="card c' . ($section % 50) . '"><h2>Section ' . $section . '</h2><p>Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua ' . $page . '.</p></section>';
    }
    $files[] = array(
        'path' => 'website/' . (0 === $page ? 'index' : 'page-' . $page) . '.html',
        'content' => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Page ' . $page . '</title><link rel="stylesheet" href="styles.css"></head><body>' . $header . '<main>' . $body . '</main>' . $footer . '</body></html>',
    );
}
$sourceBytes = array_sum(array_map(static fn(array $file): int => strlen($file['content']), $files));
$artifact = array('entrypoints' => array('website/index.html'), 'compiler_limits' => array('max_files' => 100, 'max_total_bytes' => 64 * 1024 * 1024), 'files' => $files);
unset($files);

$compiler = new ArtifactCompiler();
// Load the engine's classes first: compiled code is a fixed cost, not the site's.
$compiler->prepareShared(array('entrypoints' => array('website/index.html'), 'files' => array_slice($artifact['files'], 0, 3)));
gc_collect_cycles();
$start = memory_get_usage();
memory_reset_peak_usage();
$plan = $compiler->prepareShared($artifact);
$ratio = (memory_get_peak_usage() - $start) / $sourceBytes;

if (2 !== count($plan['shared_reduction']['inline_shell_compilation']['artifacts'] ?? array())) {
    throw new RuntimeException('The shared header and footer must still compile once each.');
}
if ($ratio > 2.2) {
    throw new RuntimeException(sprintf('Shared-stage preparation grew the heap by %.2f x the source bytes, above the 2.2 x bound.', $ratio));
}
printf("prepareShared peak heap growth: %.2f x %d source bytes\n", $ratio, $sourceBytes);
