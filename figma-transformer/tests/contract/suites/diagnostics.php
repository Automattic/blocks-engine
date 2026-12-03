<?php

declare(strict_types=1);

require_once __DIR__ . '/../LayoutMismatchContract.php';
require_once __DIR__ . '/../RenderStyleMismatchContract.php';
require_once __DIR__ . '/../GeometryBoxContract.php';
require_once __DIR__ . '/../VisualNodeMapContract.php';
require_once __DIR__ . '/../DiagnosticsEvidenceContract.php';

$missingEmissionResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Missing Emission Diagnostics Fixture',
    'nodes' => array(
        array(
            'id'       => 'missing:root',
            'type'     => 'FRAME',
            'name'     => 'Missing emission root',
            'width'    => 320,
            'height'   => 180,
            'children' => array(
                array('id' => 'missing:text', 'type' => 'TEXT', 'name' => 'Visible text', 'characters' => 'Synthetic visible copy', 'width' => 180, 'height' => 24),
                array('id' => 'missing:asset', 'type' => 'RECTANGLE', 'name' => 'Missing asset', 'width' => 80, 'height' => 60, 'asset_id' => 'missing-image'),
                array('id' => 'missing:vector', 'type' => 'VECTOR', 'name' => 'Missing vector geometry', 'width' => 20, 'height' => 20),
            ),
        ),
    ),
));
$missingEmissionHtml = $fileContent($missingEmissionResult, 'index.html');
$missingEmissionQualitySignalCodes = $artifactQualitySignalCodes($missingEmissionResult);
$missingAssetsSignal = $artifactQualitySignal($missingEmissionResult, 'missing_render_assets');
$vectorPlaceholderSignal = $artifactQualitySignal($missingEmissionResult, 'vector_placeholders');
$assert(str_contains($missingEmissionHtml, 'Synthetic visible copy'), 'missing-emission-text-still-emits');
$assert(in_array('missing_render_assets', $missingEmissionQualitySignalCodes, true), 'missing-emission-missing-asset-signal');
$assert(1 === ($missingAssetsSignal['count'] ?? null), 'missing-emission-missing-asset-count');
$assert(in_array('vector_placeholders', $missingEmissionQualitySignalCodes, true), 'missing-emission-vector-placeholder-signal');
$assert(1 === ($vectorPlaceholderSignal['count'] ?? null), 'missing-emission-vector-placeholder-count');

$transparentVisualMapResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Transparent Visual Map Fixture',
    'nodes' => array(
        array(
            'id'       => 'transparent:parent',
            'type'     => 'FRAME',
            'name'     => 'Invisible transformed shell',
            'width'    => 200,
            'height'   => 0,
            'opacity'  => 0,
            'rotation' => -30,
            'children' => array(
                array(
                    'id'     => 'transparent:child',
                    'type'   => 'RECTANGLE',
                    'name'   => 'Inherited invisible child',
                    'width'  => 200,
                    'height' => 80,
                    'fill'   => array('r' => 1, 'g' => 1, 'b' => 1),
                ),
            ),
        ),
        array(
            'id'     => 'transparent:sibling',
            'type'   => 'RECTANGLE',
            'name'   => 'Visible sibling',
            'y'      => 100,
            'width'  => 40,
            'height' => 20,
        ),
    ),
));
$assert(null === $findVisualNode($transparentVisualMapResult, 'transparent:parent'), 'transparent-parent-omitted-from-visual-map');
$assert(null === $findVisualNode($transparentVisualMapResult, 'transparent:child'), 'transparent-child-omitted-from-visual-map');
$assert(null !== $findVisualNode($transparentVisualMapResult, 'transparent:sibling'), 'transparent-sibling-remains-in-visual-map');

$layoutMismatchBuilder = new \Automattic\BlocksEngine\FigmaTransformer\Diagnostics\LayoutMismatchReportBuilder();
$footerLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'footer', 'name' => 'Footer', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 880, 'width' => 1200, 'height' => 120)),
            array('id' => 'footer:text', 'parent_id' => 'footer', 'name' => 'Footer legal text', 'type' => 'TEXT', 'rect' => array('x' => 40, 'y' => 920, 'width' => 220, 'height' => 24)),
        ),
    ),
    array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'boxes' => array(
            array('node_id' => 'footer', 'rect' => array('x' => 0, 'y' => 880, 'width' => 1200, 'height' => 120)),
            array('node_id' => 'footer:text', 'selector' => '[data-figma-node-id="footer:text"]', 'rect' => array('x' => 40, 'y' => 1800, 'width' => 220, 'height' => 24)),
        ),
    ),
    array('threshold' => 24)
);
$footerLayoutMismatchCodes = array_map(static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''), $footerLayoutMismatch['diagnostics'] ?? array());
$assert('blocks-engine/figma-transformer/layout-mismatch-report/v1' === ($footerLayoutMismatch['schema'] ?? null), 'layout-mismatch-schema');
$assert('homeboy/static-artifact-dom-boxes/v1' === ($footerLayoutMismatch['input_schema'] ?? null), 'layout-mismatch-input-schema');
$assert('fail' === ($footerLayoutMismatch['status'] ?? null), 'layout-mismatch-fail-status');
$assert(in_array('misplaced_element', $footerLayoutMismatchCodes, true), 'layout-mismatch-misplaced-element');
$assert(in_array('element_outside_parent_bounds', $footerLayoutMismatchCodes, true), 'layout-mismatch-outside-parent');
$assert(880.0 === ($footerLayoutMismatch['diagnostics'][0]['delta']['y'] ?? null), 'layout-mismatch-delta-y');

$homeboyDomLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'card', 'name' => 'Card', 'type' => 'FRAME', 'rect' => array('x' => 320, 'y' => 120, 'width' => 300, 'height' => 180)),
        ),
    ),
    array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'entrypoints' => array(
            array(
                'page_path' => '/index.html',
                'elements' => array(
                    array('node_id' => 'card', 'selector' => '[data-figma-node-id="card"]', 'boundingClientRect' => array('x' => 8, 'y' => 120, 'width' => 1424, 'height' => 180)),
                ),
            ),
        ),
    ),
    array('threshold' => 24)
);
$homeboyDomLayoutMismatchCodes = array_map(static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''), $homeboyDomLayoutMismatch['diagnostics'] ?? array());
$homeboyDomMisplaced = null;
foreach ( $homeboyDomLayoutMismatch['diagnostics'] ?? array() as $diagnostic ) {
    if ( is_array($diagnostic) && 'misplaced_element' === ($diagnostic['code'] ?? null) ) {
        $homeboyDomMisplaced = $diagnostic;
        break;
    }
}
$assert('fail' === ($homeboyDomLayoutMismatch['status'] ?? null), 'layout-mismatch-homeboy-dom-status');
$assert(in_array('element_size_mismatch', $homeboyDomLayoutMismatchCodes, true), 'layout-mismatch-homeboy-dom-size-code');
$assert(-312.0 === ($homeboyDomMisplaced['delta']['x'] ?? null), 'layout-mismatch-homeboy-dom-x-delta');

$sourceAuthoredOverflowLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'overflow:parent', 'name' => 'Overflow Parent', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 120)),
            array('id' => 'overflow:text', 'parent_id' => 'overflow:parent', 'name' => 'Long text', 'type' => 'TEXT', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 180)),
        ),
    ),
    array(
        'boxes' => array(
            array('node_id' => 'overflow:parent', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 120)),
            array('node_id' => 'overflow:text', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 180)),
        ),
    ),
    array('threshold' => 24)
);
$assert('pass' === ($sourceAuthoredOverflowLayoutMismatch['status'] ?? null), 'layout-mismatch-source-authored-overflow-pass');

$worsenedOverflowLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'overflow:worse:parent', 'name' => 'Overflow Parent', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 120)),
            array('id' => 'overflow:worse:text', 'parent_id' => 'overflow:worse:parent', 'name' => 'Long text', 'type' => 'TEXT', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 180)),
        ),
    ),
    array(
        'boxes' => array(
            array('node_id' => 'overflow:worse:parent', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 120)),
            array('node_id' => 'overflow:worse:text', 'rect' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 220)),
        ),
    ),
    array('threshold' => 24)
);
$worsenedOverflowCodes = array_map(static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''), $worsenedOverflowLayoutMismatch['diagnostics'] ?? array());
$worsenedOutsideParent = null;
foreach ( $worsenedOverflowLayoutMismatch['diagnostics'] ?? array() as $diagnostic ) {
    if ( is_array($diagnostic) && 'element_outside_parent_bounds' === ($diagnostic['code'] ?? null) ) {
        $worsenedOutsideParent = $diagnostic;
        break;
    }
}
$assert('fail' === ($worsenedOverflowLayoutMismatch['status'] ?? null), 'layout-mismatch-worsened-overflow-fail');
$assert(in_array('element_outside_parent_bounds', $worsenedOverflowCodes, true), 'layout-mismatch-worsened-overflow-code');
$assert(60.0 === ($worsenedOutsideParent['parent']['source_overflow']['bottom'] ?? null), 'layout-mismatch-worsened-source-overflow');
$worsenedOverflowCauses = array_map(static fn (array $cause): string => (string) ($cause['cause'] ?? ''), $worsenedOverflowLayoutMismatch['summary']['suspected_causes'] ?? array());
$assert(in_array('source-overflow', $worsenedOverflowCauses, true), 'layout-mismatch-source-overflow-suspected-cause');

$clusteredLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'cluster:root', 'name' => 'Cluster Root', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 0, 'width' => 400, 'height' => 300)),
            array('id' => 'cluster:item:1', 'parent_id' => 'cluster:root', 'name' => 'Item 1', 'type' => 'TEXT', 'rect' => array('x' => 20, 'y' => 40, 'width' => 120, 'height' => 20)),
            array('id' => 'cluster:item:2', 'parent_id' => 'cluster:root', 'name' => 'Item 2', 'type' => 'TEXT', 'rect' => array('x' => 20, 'y' => 80, 'width' => 120, 'height' => 20)),
        ),
    ),
    array(
        'boxes' => array(
            array('node_id' => 'cluster:root', 'rect' => array('x' => 0, 'y' => 0, 'width' => 400, 'height' => 300)),
            array('node_id' => 'cluster:item:1', 'rect' => array('x' => 52, 'y' => 88, 'width' => 120, 'height' => 20)),
            array('node_id' => 'cluster:item:2', 'rect' => array('x' => 52, 'y' => 128, 'width' => 120, 'height' => 20)),
        ),
    ),
    array('threshold' => 24)
);
$clusterSummary = $clusteredLayoutMismatch['summary']['clusters'] ?? array();
$assert(2 === ($clusterSummary['parent_delta'][0]['count'] ?? null), 'layout-mismatch-parent-delta-cluster-count');
$assert('cluster:root' === ($clusterSummary['parent_delta'][0]['parent_id'] ?? null), 'layout-mismatch-parent-delta-cluster-parent');
$assert(2 === ($clusterSummary['repeated_position_delta'][0]['count'] ?? null), 'layout-mismatch-repeated-delta-cluster-count');
$assert(array('x' => 32, 'y' => 48) === ($clusterSummary['repeated_position_delta'][0]['delta'] ?? null), 'layout-mismatch-repeated-delta-cluster-values');
$assert('item #' === ($clusterSummary['node_pattern'][0]['name_pattern'] ?? null), 'layout-mismatch-node-pattern-normalized-name');
$clusteredCauses = array_map(static fn (array $cause): string => (string) ($cause['cause'] ?? ''), $clusteredLayoutMismatch['summary']['suspected_causes'] ?? array());
$assert(in_array('absolute-offset', $clusteredCauses, true), 'layout-mismatch-absolute-offset-suspected-cause');

$typedLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'typed:root', 'name' => 'Full bleed root', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 0, 'width' => 640, 'height' => 400)),
            array('id' => 'typed:text', 'parent_id' => 'typed:root', 'name' => 'Title', 'type' => 'TEXT', 'rect' => array('x' => 20, 'y' => 20, 'width' => 200, 'height' => 24)),
            array('id' => 'typed:icon', 'parent_id' => 'typed:root', 'name' => 'Chevron icon', 'type' => 'VECTOR', 'rect' => array('x' => 20, 'y' => 70, 'width' => 16, 'height' => 16)),
        ),
    ),
    array(
        'boxes' => array(
            array('node_id' => 'typed:root', 'rect' => array('x' => 0, 'y' => 0, 'width' => 800, 'height' => 500)),
            array('node_id' => 'typed:text', 'rect' => array('x' => 20, 'y' => 20, 'width' => 200, 'height' => 70)),
            array('node_id' => 'typed:icon', 'rect' => array('x' => 20, 'y' => 70, 'width' => 48, 'height' => 48)),
        ),
    ),
    array('threshold' => 24)
);
$typedCauses = array_map(static fn (array $cause): string => (string) ($cause['cause'] ?? ''), $typedLayoutMismatch['summary']['suspected_causes'] ?? array());
$assert(in_array('root-fill', $typedCauses, true), 'layout-mismatch-root-fill-suspected-cause');
$assert(in_array('text-height', $typedCauses, true), 'layout-mismatch-text-height-suspected-cause');
$assert(in_array('icon/vector-bounds', $typedCauses, true), 'layout-mismatch-vector-bounds-suspected-cause');

$genericCauseLayoutMismatch = $layoutMismatchBuilder->build(
    array(
        'visual_node_map' => array(
            array('id' => 'generic:parent', 'name' => 'Shifted parent', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 0, 'width' => 120, 'height' => 80)),
            array('id' => 'generic:child', 'parent_id' => 'generic:parent', 'name' => 'Shifted child', 'type' => 'RECTANGLE', 'rect' => array('x' => 10, 'y' => 10, 'width' => 30, 'height' => 20)),
            array('id' => 'generic:zero', 'name' => 'Zero width shell', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 100, 'width' => 0, 'height' => 80)),
            array('id' => 'generic:clip-parent', 'name' => 'Clip parent', 'type' => 'FRAME', 'rect' => array('x' => 0, 'y' => 220, 'width' => 100, 'height' => 80)),
            array('id' => 'generic:clip-child', 'parent_id' => 'generic:clip-parent', 'name' => 'Generated clipped child', 'type' => 'RECTANGLE', 'rect' => array('x' => 10, 'y' => 230, 'width' => 20, 'height' => 20)),
            array('id' => 'generic:vector', 'name' => 'Decorative vector', 'type' => 'VECTOR', 'rect' => array('x' => 0, 'y' => 340, 'width' => 24, 'height' => 24)),
        ),
    ),
    array(
        'boxes' => array(
            array('node_id' => 'generic:parent', 'rect' => array('x' => 40, 'y' => 60, 'width' => 120, 'height' => 80)),
            array('node_id' => 'generic:child', 'rect' => array('x' => 50, 'y' => 70, 'width' => 30, 'height' => 20)),
            array('node_id' => 'generic:zero', 'rect' => array('x' => 0, 'y' => 100, 'width' => 40, 'height' => 80)),
            array('node_id' => 'generic:clip-parent', 'rect' => array('x' => 0, 'y' => 220, 'width' => 100, 'height' => 80)),
            array('node_id' => 'generic:clip-child', 'rect' => array('x' => 150, 'y' => 230, 'width' => 20, 'height' => 20)),
            array('node_id' => 'generic:vector', 'rect' => array('x' => 48, 'y' => 340, 'width' => 24, 'height' => 24)),
        ),
    ),
    array('threshold' => 24)
);
$genericCauses = array_map(static fn (array $cause): string => (string) ($cause['cause'] ?? ''), $genericCauseLayoutMismatch['summary']['suspected_causes'] ?? array());
$assert(in_array('same-size-position-shift', $genericCauses, true), 'layout-mismatch-same-size-position-shift-suspected-cause');
$assert(in_array('parent-visual-map-mismatch', $genericCauses, true), 'layout-mismatch-parent-visual-map-suspected-cause');
$assert(in_array('zero-size-source-box', $genericCauses, true), 'layout-mismatch-zero-size-source-box-suspected-cause');
$assert(in_array('generated-vs-source-clipping', $genericCauses, true), 'layout-mismatch-generated-vs-source-clipping-suspected-cause');
$assert(in_array('vector-shell-wrapper-offset', $genericCauses, true), 'layout-mismatch-vector-shell-wrapper-offset-suspected-cause');
blocks_engine_figma_transformer_run_layout_mismatch_contract($assert);
blocks_engine_figma_transformer_run_render_style_mismatch_contract($assert);

blocks_engine_figma_transformer_run_geometry_box_contract($assert);

$layoutMismatchTransformResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name' => 'Layout Mismatch Fixture',
    'nodes' => array(
        array(
            'id' => 'frame:layout-mismatch',
            'type' => 'FRAME',
            'name' => 'Layout Mismatch Page',
            'width' => 1200,
            'height' => 1000,
            'children' => array(
                array('id' => 'footer', 'type' => 'FRAME', 'name' => 'Footer', 'width' => 1200, 'height' => 120, 'transform' => array('m02' => 0, 'm12' => 880)),
                array('id' => 'footer:text', 'type' => 'TEXT', 'name' => 'Footer legal text', 'characters' => 'Privacy and terms', 'width' => 220, 'height' => 24, 'transform' => array('m02' => 40, 'm12' => 920)),
            ),
        ),
    ),
), array(
    'generated_dom_boxes' => array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'boxes' => array(
            array('node_id' => 'footer', 'rect' => array('x' => 0, 'y' => 880, 'width' => 1200, 'height' => 120)),
            array('node_id' => 'footer:text', 'rect' => array('x' => 40, 'y' => 1800, 'width' => 220, 'height' => 24)),
        ),
    ),
    'layout_mismatch_threshold' => 24,
));
$layoutMismatchTransformDiagnostics = $layoutMismatchTransformResult['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
$layoutMismatchArtifactQualityCodes = array_map(static fn (array $signal): string => (string) ($signal['code'] ?? ''), $layoutMismatchTransformDiagnostics['artifact_quality']['signals'] ?? array());
$assert(0 < ($layoutMismatchTransformDiagnostics['layout']['layout_mismatch_count'] ?? 0), 'layout-mismatch-transform-count');
$assert('fail' === ($layoutMismatchTransformDiagnostics['layout']['layout_mismatch_status'] ?? null), 'layout-mismatch-transform-status');
$assert(in_array('layout_mismatch', $layoutMismatchArtifactQualityCodes, true), 'layout-mismatch-artifact-quality-signal');
$assert(! empty($layoutMismatchTransformDiagnostics['layout']['layout_mismatch']['summary']['clusters']['parent_delta']), 'layout-mismatch-transform-parent-clusters');

$layoutNotEvaluatedResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name' => 'Layout Not Evaluated Fixture',
    'nodes' => array(
        array('id' => 'layout:not-evaluated', 'type' => 'FRAME', 'name' => 'Simple Page', 'width' => 720, 'height' => 320),
    ),
));
$layoutNotEvaluatedQuality = $layoutNotEvaluatedResult['source_reports']['figma']['html']['transform_diagnostics']['artifact_quality']['summary'] ?? array();
$assert(0 === ($layoutNotEvaluatedQuality['layout_mismatch_count'] ?? null), 'layout-not-evaluated-count-zero');
$assert('not_evaluated' === ($layoutNotEvaluatedQuality['layout_mismatch_status'] ?? null), 'layout-not-evaluated-status');

$layoutNotComparableResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name' => 'Layout Not Comparable Fixture',
    'nodes' => array(
        array('id' => 'layout:not-comparable', 'type' => 'FRAME', 'name' => 'Simple Page', 'width' => 1200, 'height' => 320),
    ),
), array(
    'generated_dom_boxes' => array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'entrypoints' => array(
            array(
                'page_path' => 'index.html',
                'viewport' => array('width' => 960, 'height' => 900),
                'source_frame' => array('id' => 'layout:mobile', 'width' => 960),
                'comparison_role' => 'responsive_evidence',
                'elements' => array(array('node_id' => 'layout:not-comparable', 'rect' => array('x' => 0, 'y' => 0, 'width' => 960, 'height' => 320))),
            ),
        ),
    ),
    'layout_mismatch_options' => array('source_frame_id' => 'layout:not-comparable', 'source_frame_width' => 1200),
));
$layoutNotComparableDiagnostics = $layoutNotComparableResult['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
$layoutNotComparableQuality = $layoutNotComparableDiagnostics['artifact_quality'] ?? array();
$layoutNotComparableCodes = array_map(static fn (array $signal): string => (string) ($signal['code'] ?? ''), $layoutNotComparableQuality['signals'] ?? array());
$assert('not_comparable' === ($layoutNotComparableDiagnostics['layout']['layout_mismatch_status'] ?? null), 'layout-not-comparable-status');
$assert('needs_review' === ($layoutNotComparableQuality['status'] ?? null), 'layout-not-comparable-quality-needs-review');
$assert('warn' === ($layoutNotComparableQuality['quality_status'] ?? null), 'layout-not-comparable-quality-warn');
$assert(in_array('layout_mismatch_not_comparable', $layoutNotComparableCodes, true), 'layout-not-comparable-quality-signal');

blocks_engine_figma_transformer_run_visual_node_map_contract($assert);

blocks_engine_figma_transformer_run_diagnostics_evidence_contract($assert);
