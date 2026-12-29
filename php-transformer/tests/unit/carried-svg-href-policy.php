<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Support\CarriedAsset;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CompiledAssets;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\MissingMediaRecovery;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A carried SVG asset follows the same href policy as inline SVG sanitization:
// local fragment references, and raster base64 data on <image>/<feImage>.
// Anything that could load or run other content stays rejected (#7907).
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$svg = static fn(string $body): string => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="34" height="34" viewBox="0 0 34 34">' . $body . '</svg>';
$embedded = $svg('<rect width="34" height="34" fill="url(#p)"/><defs><pattern id="p" width="1" height="1"><use xlink:href="#i"/></pattern><image id="i" width="1" height="1" xlink:href="data:image/png;base64,' . $png . '"/></defs>');

$cases = array(
    'fragment use' => array($svg('<use href="#a"/><circle id="a" r="1"/>'), true),
    'embedded png image (xlink:href)' => array($embedded, true),
    'embedded png image (href)' => array($svg('<image href="data:image/png;base64,' . $png . '"/>'), true),
    'embedded jpeg image, wrapped base64' => array($svg('<image href="data:image/jpeg;base64,/9j/4AAQ' . "\n" . 'SkZJRg=="/>'), true),
    'embedded raster feImage' => array($svg('<filter id="f"><feImage href="data:image/webp;base64,UklGRg=="/></filter>'), true),
    'svg data uri image' => array($svg('<image href="data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>') . '"/>'), false),
    'utf8 svg data uri image' => array($svg('<image href="data:image/svg+xml,%3Csvg%3E%3C/svg%3E"/>'), false),
    'javascript href' => array($svg('<a href="javascript:alert(1)"><rect width="1" height="1"/></a>'), false),
    'javascript image' => array($svg('<image href="javascript:alert(1)"/>'), false),
    'external image' => array($svg('<image href="https://example.com/a.png"/>'), false),
    'relative image' => array($svg('<image href="a.png"/>'), false),
    'raster data uri on use' => array($svg('<use href="data:image/png;base64,' . $png . '"/>'), false),
    'raster data uri on a' => array($svg('<a href="data:image/png;base64,' . $png . '"><rect width="1" height="1"/></a>'), false),
    'non-base64 raster data' => array($svg('<image href="data:image/png,abc"/>'), false),
    'base64 with trailing payload' => array($svg('<image href="data:image/png;base64,' . $png . '&quot;onload=&quot;x"/>'), false),
    'transform animation' => array($svg('<rect width="1" height="1"><animateTransform attributeName="transform" type="rotate" to="360" dur="1s"/></rect>'), true),
    'transform animation of another element' => array($svg('<rect id="r" width="1" height="1"/><animateTransform href="#r" attributeName="transform" type="rotate" to="360" dur="1s"/>'), false),
    'animated href' => array($svg('<a href="#x"><animateTransform attributeName="href" to="1"/><animate attributeName="href" to="javascript:alert(1)"/></a>'), false),
    'html data uri image' => array($svg('<image href="data:text/html;base64,PHNjcmlwdD4="/>'), false),
);
foreach ($cases as $label => [$content, $expected]) {
    $assert($expected === CarriedAsset::passiveSvg($content), sprintf('passiveSvg(%s) is %s', $label, var_export($expected, true)));
    $asset = array('path' => 'media/icon.svg', 'mime_type' => 'image/svg+xml', 'content' => $content, 'bytes' => strlen($content));
    $assert($expected === CompiledAssets::allows('assets/media/icon.svg', $asset), sprintf('CompiledAssets::allows(%s) is %s', $label, var_export($expected, true)));
    $findings = array();
    $rows = CompiledAssets::rows(array($asset), static function (array $finding) use (&$findings): void { $findings[] = $finding; });
    $disallowed = in_array('wordpress_site_plan_disallowed_asset', array_column($findings, 'code'), true);
    $assert($expected === (1 === count($rows) && !$disallowed), sprintf('CompiledAssets::rows(%s) %s the asset', $label, $expected ? 'carries' : 'rejects'));
}

// End to end: a page image naming the embedded-raster SVG imports that SVG,
// not the missing-media placeholder.
$file = static fn(string $path, string $content): array => array('path' => $path, 'content_base64' => base64_encode($content));
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    $file('index.html', '<!doctype html><html><head><meta charset="utf-8"><title>Share</title></head><body><main><h1>Share</h1><p><img src="media/gmail.svg" alt="Gmail" width="34" height="34"></p></main></body></html>'),
    $file('media/gmail.svg', $embedded),
)))->toArray();
$messages = implode(' | ', array_map(static fn(array $diagnostic): string => (string) ($diagnostic['message'] ?? ''), $result['diagnostics'] ?? array()));
$assert(in_array($result['status'] ?? '', array('success', 'success_with_warnings'), true), 'A site with an embedded-raster SVG image compiles: ' . $messages);
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$encodedPlan = (string) json_encode($plan);
$targets = array_column($plan['assets'] ?? array(), 'target_path');
$assert(in_array('assets/media/gmail.svg', $targets, true), 'The embedded-raster SVG is a carried plan asset: ' . implode(', ', $targets));
$assert(!in_array(MissingMediaRecovery::TARGET_PATH, $targets, true), 'The embedded-raster SVG is not replaced with the missing-media placeholder');
$assert(!str_contains($encodedPlan, 'wordpress_site_plan_disallowed_asset') && !str_contains($encodedPlan, MissingMediaRecovery::DIAGNOSTIC_CODE), 'The embedded-raster SVG is neither disallowed nor reported missing');
echo "carried SVG href policy: ok\n";
