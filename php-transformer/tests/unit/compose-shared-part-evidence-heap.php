<?php
declare(strict_types=1);

/**
 * Pages whose headers differ each contribute a template part every route may
 * render. Compose must hold that markup once, not once per route: the heap may
 * grow with the parts, never with routes times parts.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$pages = 24;
$partBytes = 150000;
$files = array(array('path' => 'site.css', 'content' => '.site-header{color:#123456}.site-header p{margin:0}main p{color:#654321}'));
$names = array();
for ($i = 0; $i < $pages; ++$i) $names[] = 0 === $i ? 'index.html' : "page-$i/index.html";
foreach ($names as $i => $path) {
    // Unlinked text keeps the parse small while each header stays distinct.
    $text = substr(str_repeat(hash('sha256', "header $i") . ' ', intdiv($partBytes, 65) + 1), 0, $partBytes);
    $files[] = array(
        'path' => $path,
        'content' => '<!doctype html><html><head><title>Page ' . $i . '</title><link rel="stylesheet" href="/site.css"></head><body>'
            . '<header class="site-header"><p>' . $text . '</p></header><main><h1>Page ' . $i . '</h1><p>Body ' . $i . '</p></main></body></html>',
    );
}
$artifact = array('files' => $files, 'entrypoint' => 'index.html');

$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared($artifact);
$receipts = array();
foreach ($compiler->preparePages($artifact, $shared) as $plan) $receipts[] = $compiler->compilePreparedPage($shared, $plan);
$parts = array();
foreach ($receipts as $receipt) {
    foreach ($receipt['compiled_documents'] as $document) {
        foreach ($document['shell_artifacts'] ?? array() as $part) $parts[(string) ($part['block_markup'] ?? '')] = true;
    }
}
$union = array_sum(array_map(static fn(int|string $markup): int => strlen((string) $markup), array_keys($parts)));
if (count($parts) < $pages) {
    fwrite(STDERR, 'The fixture must give every page its own header part; got ' . count($parts) . "\n");
    exit(1);
}
unset($parts);

gc_collect_cycles();
$before = memory_get_usage();
$held = array();
$compiler = new ArtifactCompiler();
$compiler->compose($shared, $receipts, null, static function (string $step) use (&$held): void {
    if (str_ends_with($step, 'author_stylesheet_projections.route_documents')) $held[] = memory_get_usage();
});
if (array() === $held) {
    fwrite(STDERR, "Compose never reported the route documents step\n");
    exit(1);
}
$grown = (max($held) - $before) / $union;
printf("%d routes, %.1f MB of parts: compose holds %.1fx the parts before matching\n", $pages, $union / 1e6, $grown);
// One text per route holds $pages times the parts here.
if ($grown > $pages / 3) {
    fwrite(STDERR, "Shared part markup is copied into every route\n");
    exit(1);
}
