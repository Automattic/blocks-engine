<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) throw new RuntimeException($message);
};
$start = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">';
$shape = '<rect width="10" height="10"/></svg>';
$passive = $start . $shape;
$files = array(
    array('path' => 'good.svg', 'content_base64' => base64_encode($passive)),
    array('path' => 'prefixed.svg', 'mime_type' => 'image/png', 'content_base64' => base64_encode($start . '<s:script xmlns:s="http://www.w3.org/2000/svg"/>' . $shape)),
    array('path' => 'pi.svg', 'content' => '<?artwork decorative?>' . $passive),
    array('path' => 'doctype.svg', 'content' => '<!DOCTYPE svg>' . $passive),
    array('path' => 'external.svg', 'content' => $start . '<use href="https://example.test/art.svg#shape"/>' . $shape),
    array('path' => 'reference.svg', 'payload_reference' => array('schema' => 'blocks-engine/payload-reference/v1', 'id' => 'opaque-svg', 'bytes' => strlen($passive), 'sha256' => hash('sha256', $passive))),
);
$paths = array_column(array_slice($files, 1), 'path');
$body = '<main><h1>Artwork</h1><img src="good.svg" alt="Good">';
foreach ( $paths as $path ) $body .= '<img data-label="a > b" src=' . $path . ' alt="Withheld">';
$files[] = array('path' => 'index.html', 'content' => $body . '</main>');
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
$reports = $result['source_reports'];
$plan = $reports['wordpress_site_plan'];
$assert(!isset($reports['materialization_plan']), 'The superseded materialization plan is not emitted.');
foreach ( array($result['assets'], $reports['compiled_site']['assets'], $plan['assets']) as $rows ) {
    foreach ( $rows as $row ) {
        $path = basename((string) ($row['target_path'] ?? $row['path'] ?? ''));
        if ( in_array($path, $paths, true) ) {
            $assert(!array_intersect(array('content', 'content_base64', 'payload_reference'), array_keys($row)), $path . ' has no exposed payload.');
        }
    }
}
$writes = array_column($plan['writes'], 'target_path');
$assert(in_array('good.svg', array_map('basename', $writes), true), 'The passive base64 SVG is written.');
$assert(!array_intersect($paths, array_map('basename', $writes)), 'No rejected SVG is written.');
$assert(count(array_filter($result['diagnostics'], static fn (array $row): bool => 'unsafe_svg_asset' === $row['code'])) === count($paths), 'Each rejected SVG is diagnosed.');
$markup = $result['serialized_blocks'];
$assert(str_contains($markup, 'good.svg'), 'The accepted image remains in the page.');
foreach ( $paths as $path ) {
    $assert(!str_contains($markup, $path), 'Rejected SVG does not survive as an image: ' . $path);
}

echo "SVG asset payload policy passed.\n";
