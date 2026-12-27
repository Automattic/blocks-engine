<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A font sheet empties when its missing source is resolved. Its reference
// check must not copy every other asset into one string, including binary writes.
$sheet = 'external/1234567890abcdef/css2-fixture.css';
$html = '<!doctype html><html><head><title>Gallery</title><link rel="stylesheet" href="' . $sheet . '"><link rel="stylesheet" href="site.css"></head><body><main id="gallery"><h1>Gallery</h1>';
$files = array(
    array('path' => $sheet, 'content' => '@font-face{font-family:Test;font-style:normal;font-weight:400;font-stretch:100%;font-display:swap;src:url(/assets/fonts/test.woff2) format("woff2")}'),
    array('path' => 'site.css', 'content' => 'body{font-family:Test,sans-serif}#gallery{background:#111}'),
    array('path' => 'fonts/test.woff2', 'content_base64' => base64_encode("wOF2\x00\x01\x00\x00")),
);
$pixel = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+W6S8AAAAASUVORK5CYII=', true);
for ($i = 0; $i < 4; ++$i) {
    $path = "picture-{$i}.png";
    $html .= '<img src="' . $path . '" alt="A dot">';
    $files[] = array('path' => $path, 'content_base64' => base64_encode($pixel . str_repeat("a\0b", 500000) . $i));
}
$files[] = array('path' => 'index.html', 'content' => $html . '</main></body></html>');
$artifact = array('entrypoint' => 'index.html', 'files' => $files);
$worker = new ArtifactCompiler();
$shared = $worker->prepareShared($artifact);
$pages = $worker->compilePreparedPages($shared, $worker->preparePages($artifact, $shared));
unset($worker, $artifact, $files);
gc_collect_cycles();

$start = $peak = null;
$plan = (new ArtifactCompiler())->compose($shared, $pages, onProgress: static function (string $step) use (&$start, &$peak): void {
    if ('finalize_artifact.compose.site_plan.asset_writes' === $step) {
        $start = memory_get_usage();
        memory_reset_peak_usage();
    }
    if (null !== $start && 'finalize_artifact.compose.site_plan.plan_assembly' === $step) $peak = memory_get_peak_usage() - $start;
})->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$writes = array_column($plan['writes'], 'payload', 'target_path');
if (isset($writes['assets/' . $sheet]) || !isset($writes['assets/site.css'])) {
    throw new RuntimeException('Elision must remove the empty font sheet and keep the live author sheet.');
}
for ($i = 0; $i < 4; ++$i) {
    $payload = $writes["assets/picture-{$i}.png"] ?? array();
    if ('base64' !== ($payload['encoding'] ?? null) || base64_encode($pixel . str_repeat("a\0b", 500000) . $i) !== $payload['data']) {
        throw new RuntimeException('Elision must preserve the binary writes byte for byte.');
    }
}
if (null === $peak || $peak > 8 * 1024 * 1024) {
    throw new RuntimeException(sprintf('Asset writes used %s additional bytes (8 MiB budget).', $peak ?? 'an unmeasured number of'));
}
echo "Empty stylesheet elision scans assets without a site-wide copy.\n";
