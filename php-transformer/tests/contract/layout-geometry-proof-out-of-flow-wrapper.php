<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\LayoutGeometryProof;

// A layout-geometry proof certifies the target's own box, not its siblings'.
// An absolutely positioned layer wrapper takes its subtree out of flow; once
// reduced, the full-height target enters its parent's flow and pushes every
// absolutely positioned sibling card (placed at its static position) one
// stage height down, where the stage's clipping hides it. A clipping wrapper
// likewise stops clipping the target's overflowing descendants. Neither
// wrapper is covered by a proof that only measured the target box.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$boxes = static fn(): array => array(
    array('viewport' => 1440, 'state' => 'default', 'source' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 900), 'simulated' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 900)),
);
$compile = static function (string $layerCss) use ($boxes): array {
    $css = '.stage{position:relative;overflow:hidden;height:100vh}.layer{' . $layerCss . '}.fill{height:100%;width:100%}.paint{position:absolute;top:0;right:0;bottom:0;left:0}.card{position:absolute;width:300px}';
    $html = '<style>' . $css . '</style><main><div class="stage"><div class="layer"><div class="fill"><div class="paint" style="background:rgb(61, 37, 0)"></div></div></div>'
        . '<div class="card" style="transform:translate(120px, 80px)"><h2>Card title</h2><p>Card body copy.</p></div></div></main>';
    $hash = hash('sha256', $html);
    $wrapper = 'main:nth-of-type(1) > div:nth-of-type(1) > div:nth-of-type(1)';
    $proof = array('schema' => LayoutGeometryProof::SCHEMA, 'nodes' => array(
        array('id' => 'wrapper', 'source_path' => 'index.html', 'source_hash' => $hash, 'selector' => $wrapper, 'boxes' => $boxes()),
        array('id' => 'target', 'source_path' => 'index.html', 'source_hash' => $hash, 'selector' => $wrapper . ' > div:nth-of-type(1)', 'boxes' => $boxes()),
    ), 'reductions' => array(array('wrapper' => 'wrapper', 'target' => 'target', 'invariants' => array('selectors' => true, 'runtime' => true, 'semantics' => true, 'viewports' => true), 'corrective_css' => array('declarations' => array(array('property' => 'display', 'value' => 'block'))))));
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html), 'layout_geometry_proof' => $proof))->toArray();
    return array((string) ($result['serialized_blocks'] ?? ''), $result['source_reports']['layout_geometry_proof'] ?? array());
};

[$positioned, $positionedApplied] = $compile('position:absolute;top:0;right:0;bottom:0;left:0');
$assert(str_contains($positioned, '"layer') && array() === $positionedApplied, 'An absolutely positioned layer wrapper keeps its identity instead of being reduced by a geometry proof.');

[$fixed, $fixedApplied] = $compile('position:fixed;inset:0');
$assert(str_contains($fixed, '"layer') && array() === $fixedApplied, 'A fixed layer wrapper keeps its identity instead of being reduced by a geometry proof.');

[$clipping, $clippingApplied] = $compile('overflow:hidden');
$assert(str_contains($clipping, '"layer') && array() === $clippingApplied, 'A clipping wrapper keeps its identity instead of being reduced by a geometry proof.');

[$neutral, $neutralApplied] = $compile('display:flex');
$assert(!str_contains($neutral, '"layer') && 1 === count($neutralApplied), 'An in-flow, unclipped wrapper is still reduced by its proof.');

echo "layout-geometry-proof-out-of-flow-wrapper: ok\n";
