<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\LayoutGeometryProof;

// A page ships a wide header and a narrow header. Each sits in a wrapper whose
// display a min-width media query toggles. A producer measured only the wide
// viewport, where the wide wrapper is a plain block, and proved it removable.
// Its corrective carrier (`display:block`) has no media condition, so the
// reduced header would show at every width, beside the narrow header.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$boxes = static fn(): array => array(
    array('viewport' => 1440, 'state' => 'default', 'source' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 80), 'simulated' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 80)),
);
$compile = static function (string $css) use ($boxes): array {
    $html = '<style>' . $css . '</style><main>'
        . '<div class="only-wide"><div class="wide-bar"><p>Wide header</p><p>Menu</p></div></div>'
        . '<div class="only-narrow"><div class="narrow-bar"><p>Narrow header</p></div></div>'
        . '</main>';
    $hash = hash('sha256', $html);
    $wrapper = 'main:nth-of-type(1) > div:nth-of-type(1)';
    $proof = array('schema' => LayoutGeometryProof::SCHEMA, 'nodes' => array(
        array('id' => 'wrapper', 'source_path' => 'index.html', 'source_hash' => $hash, 'selector' => $wrapper, 'boxes' => $boxes()),
        array('id' => 'target', 'source_path' => 'index.html', 'source_hash' => $hash, 'selector' => $wrapper . ' > div:nth-of-type(1)', 'boxes' => $boxes()),
    ), 'reductions' => array(array('wrapper' => 'wrapper', 'target' => 'target', 'invariants' => array('selectors' => true, 'runtime' => true, 'semantics' => true, 'viewports' => true), 'corrective_css' => array('declarations' => array(array('property' => 'display', 'value' => 'block'))))));
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html), 'layout_geometry_proof' => $proof))->toArray();
    return array((string) ($result['serialized_blocks'] ?? ''), $result['source_reports']['layout_geometry_proof'] ?? array());
};

$bar = '.wide-bar,.narrow-bar{display:flex;justify-content:space-between}';
[$responsive, $responsiveApplied] = $compile('.only-wide{display:none}@media (min-width:640px){.only-wide{display:block}.only-narrow{display:none}}' . $bar);
$assert(str_contains($responsive, 'only-wide') && array() === $responsiveApplied && !str_contains($responsive, 'be-layout-proof-'), 'A wrapper whose display a media query toggles keeps its identity instead of being reduced by a proof measured at one viewport.');

[$static, $staticApplied] = $compile('.only-wide{display:block}.only-narrow{display:none}' . $bar);
$assert(!str_contains($static, 'only-wide') && 1 === count($staticApplied), 'A wrapper that resolves the same at every viewport is still reduced by its proof.');

echo "layout-geometry-proof-responsive-display: ok\n";
