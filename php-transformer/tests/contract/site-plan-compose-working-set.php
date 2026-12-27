<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Give each route enough distinct markup to expose retained, site-wide
// scratch strings. The content itself must still appear in the composed plan.
$files = array();
foreach (array('index.html', 'about/index.html', 'team/index.html') as $index => $path) {
    $copy = str_repeat("Route {$index} fixture text. ", 26000);
    $files[$path] = "<!doctype html><html><head><title>Fixture {$index}</title></head><body><main><h1>Fixture {$index}</h1><p>{$copy}End of route {$index}.</p></main></body></html>";
}
$artifact = array('entrypoint' => 'index.html', 'files' => $files);
$worker = new ArtifactCompiler();
$shared = $worker->prepareShared($artifact);
$receipts = $worker->compilePreparedPages($shared, $worker->preparePages($artifact, $shared));
unset($worker, $artifact, $files, $copy);
gc_collect_cycles();
$before = memory_get_usage();
$assembly = null;
$plan = (new ArtifactCompiler())->compose($shared, $receipts, onProgress: static function (string $step) use (&$assembly, $before): void {
    if ('finalize_artifact.compose.site_plan.plan_assembly' === $step) $assembly = memory_get_usage() - $before;
})->toArray()['source_reports']['wordpress_site_plan'];
if (3 !== count($plan['pages'])) throw new RuntimeException('Composition did not keep all fixture routes.');
foreach ($plan['pages'] as $page) {
    $index = array_search($page['source_path'], array('index.html', 'about/index.html', 'team/index.html'), true);
    if (false === $index || !str_contains($page['canonical_block_markup'], str_repeat("Route {$index} fixture text. ", 26000) . "End of route {$index}.")) {
        throw new RuntimeException('Composition changed the fixture page content.');
    }
}
if (null === $assembly || $assembly > 21 * 1024 * 1024) {
    throw new RuntimeException(sprintf('Site-plan assembly retained %s additional bytes (21 MiB budget).', $assembly ?? 'an unmeasured number of'));
}
printf("Site-plan assembly working set: %d bytes.\n", $assembly);
