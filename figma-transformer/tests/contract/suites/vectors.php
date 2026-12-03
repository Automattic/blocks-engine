<?php

declare(strict_types=1);

require_once __DIR__ . '/../VectorCommandBlobContract.php';
require_once __DIR__ . '/../VectorRenderingContract.php';

$longStrokeCommandBlob = chr(1) . pack('g', 0.0) . pack('g', 0.0)
    . str_repeat(chr(2) . pack('g', 1234.123456) . pack('g', 5678.654321), 3200)
    . chr(0);
$oversizedCommandBlob = chr(1) . pack('g', 0.0) . pack('g', 0.0) . str_repeat(chr(2) . pack('g', 1.0) . pack('g', 1.0), 10001);

blocks_engine_figma_transformer_run_vector_command_blob_contract($assert, $oversizedCommandBlob, $longStrokeCommandBlob);

$flippedVectorResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Flipped Vector Layout Guard Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'flip:parent',
            'type'     => 'FRAME',
            'name'     => 'Flip parent',
            'width'    => 120,
            'height'   => 80,
            'children' => array(
                array(
                    'id'           => 'flip:vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Flipped vector',
                    'x'            => 20,
                    'y'            => 10,
                    'width'        => 60,
                    'height'       => 30,
                    'transform'    => array('m00' => -1, 'm01' => 0, 'm02' => 0, 'm10' => 0, 'm11' => 1, 'm12' => 0),
                    'fillGeometry' => array(array('commandsBlob' => 0)),
                ),
            ),
        ),
    ),
), array(
    'generated_dom_boxes' => array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'boxes'  => array(
            array('node_id' => 'flip:parent', 'rect' => array('x' => 0, 'y' => 0, 'width' => 120, 'height' => 80)),
            array('node_id' => 'flip:vector', 'rect' => array('x' => -40, 'y' => 10, 'width' => 60, 'height' => 30)),
        ),
    ),
    'layout_mismatch_threshold'      => 1,
    'layout_mismatch_size_threshold' => 1,
));
$flippedVectorDiagnostics = $flippedVectorResult['source_reports']['figma']['html']['transform_diagnostics']['layout'] ?? array();
$flippedVectorNode = $findVisualNode($flippedVectorResult, 'flip:vector');
$assert(str_contains($fileContent($flippedVectorResult, 'style.css'), 'transform:matrix(-1,0,0,1,0,0);transform-origin:0 0'), 'flipped-vector-css-transform-matrix');
$assert(array('x' => -40.0, 'y' => 10.0, 'width' => 60.0, 'height' => 30.0) === ($flippedVectorNode['rect'] ?? null), 'flipped-vector-visual-map-applies-matrix');
$assert(0 === ($flippedVectorDiagnostics['layout_mismatch_count'] ?? null), 'flipped-vector-layout-mismatch-count-zero');
$assert('pass' === ($flippedVectorDiagnostics['layout_mismatch_status'] ?? null), 'flipped-vector-layout-mismatch-pass');

$transformedParentVectorResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Transformed Parent Vector Layout Guard Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'        => 'parent-transform:group',
            'type'      => 'GROUP',
            'name'      => 'Rotated vector group',
            'width'     => 120,
            'height'    => 80,
            'transform' => array('m00' => 0, 'm01' => -1, 'm02' => 0, 'm10' => 1, 'm11' => 0, 'm12' => 0),
            'children'  => array(
                array(
                    'id'           => 'parent-transform:vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Absolute child vector',
                    'x'            => 20,
                    'y'            => 10,
                    'width'        => 60,
                    'height'       => 30,
                    'layout'       => array('positioning' => 'absolute'),
                    'fillGeometry' => array(array('commandsBlob' => 0)),
                ),
            ),
        ),
    ),
), array(
    'generated_dom_boxes' => array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'boxes'  => array(
            array('node_id' => 'parent-transform:group', 'rect' => array('x' => -80, 'y' => 0, 'width' => 80, 'height' => 120)),
            array('node_id' => 'parent-transform:vector', 'rect' => array('x' => -40, 'y' => 20, 'width' => 30, 'height' => 60)),
        ),
    ),
    'layout_mismatch_threshold'      => 1,
    'layout_mismatch_size_threshold' => 1,
));
$transformedParentVectorDiagnostics = $transformedParentVectorResult['source_reports']['figma']['html']['transform_diagnostics']['layout'] ?? array();
$transformedParentVectorGroup = $findVisualNode($transformedParentVectorResult, 'parent-transform:group');
$transformedParentVectorNode = $findVisualNode($transformedParentVectorResult, 'parent-transform:vector');
$assert(array('x' => -80.0, 'y' => 0.0, 'width' => 80.0, 'height' => 120.0) === ($transformedParentVectorGroup['rect'] ?? null), 'transformed-parent-vector-group-visual-map-applies-matrix');
$assert(array('x' => -40.0, 'y' => 20.0, 'width' => 30.0, 'height' => 60.0) === ($transformedParentVectorNode['rect'] ?? null), 'transformed-parent-vector-child-visual-map-composes-parent-matrix');
$assert(0 === ($transformedParentVectorDiagnostics['layout_mismatch_count'] ?? null), 'transformed-parent-vector-layout-mismatch-count-zero');
$assert('pass' === ($transformedParentVectorDiagnostics['layout_mismatch_status'] ?? null), 'transformed-parent-vector-layout-mismatch-pass');

blocks_engine_figma_transformer_run_vector_rendering_contract($assert, $fileContent, $findVisualNode, $vectorCommandBlob, $externalizedVectorPath, $simpleRectNetworkBlob);

$booleanVectorResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Boolean Vector Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'           => 'boolean:1',
            'type'         => 'BOOLEAN_OPERATION',
            'name'         => 'Compound icon',
            'width'        => 10,
            'height'       => 10,
            'fillPaints'   => array(array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0, 'b' => 0))),
            'fillGeometry' => array(array('commandsBlob' => 0, 'windingRule' => 'NONZERO')),
            'children'     => array(
                array(
                    'id'         => 'boolean:2',
                    'type'       => 'VECTOR',
                    'name'       => 'Operand path',
                    'width'      => 10,
                    'height'     => 10,
                    'vectorData' => array('vectorNetworkBlob' => 0),
                ),
            ),
        ),
    ),
));
$booleanVectorHtml = $fileContent($booleanVectorResult, 'index.html');
$booleanVectorDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $booleanVectorResult['diagnostics'] ?? array()
);
$assert(str_contains($booleanVectorHtml, 'data-figma-vector="true"'), 'boolean-vector-parent-svg');
$assert(! str_contains($booleanVectorHtml, 'data-figma-node-id="boolean:2"'), 'boolean-vector-suppresses-operand-child');
$assert(! in_array('unsupported_vector_node_placeholder', $booleanVectorDiagnosticCodes, true), 'boolean-vector-no-placeholder-diagnostic');

$instanceVectorChildrenResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Instance Vector Children Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'icon:component',
            'type'     => 'COMPONENT',
            'name'     => 'Icon component',
            'key'      => 'icon-key',
            'children' => array(
                array(
                    'id'           => 'icon:vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Vector',
                    'width'        => 10,
                    'height'       => 10,
                    'fillGeometry' => array(array('commandsBlob' => 0, 'windingRule' => 'NONZERO')),
                ),
            ),
        ),
        array(
            'id'          => 'icon:one',
            'type'        => 'INSTANCE',
            'name'        => 'Icon one',
            'componentId' => 'icon-key',
        ),
        array(
            'id'          => 'icon:two',
            'type'        => 'INSTANCE',
            'name'        => 'Icon two',
            'componentId' => 'icon-key',
        ),
    ),
));
$instanceVectorChildrenHtml = $fileContent($instanceVectorChildrenResult, 'index.html');
$instanceVectorChildrenCss = $fileContent($instanceVectorChildrenResult, 'style.css');
$assert(str_contains($instanceVectorChildrenHtml, 'data-figma-node-id="icon:one/icon:vector"'), 'instance-vector-child-id-namespaced-one');
$assert(str_contains($instanceVectorChildrenHtml, 'data-figma-node-id="icon:two/icon:vector"'), 'instance-vector-child-id-namespaced-two');
$assert(strpos($instanceVectorChildrenHtml, 'data-figma-node-id="icon:one/icon:vector"') !== strpos($instanceVectorChildrenHtml, 'data-figma-node-id="icon:vector"'), 'instance-vector-child-source-id-is-not-reused-by-instance-one');
$assert(strpos($instanceVectorChildrenHtml, 'data-figma-node-id="icon:two/icon:vector"') !== strpos($instanceVectorChildrenHtml, 'data-figma-node-id="icon:vector"'), 'instance-vector-child-source-id-is-not-reused-by-instance-two');
$assert(3 === substr_count($instanceVectorChildrenHtml, 'data-figma-vector="true"'), 'instance-vector-children-render-with-definition');
// Authored CSS: both instance vector children share identical sizing, so they
// reference one shared `.vector` class rather than duplicating per-node rules,
// while each keeps its namespaced `figma-node-*` hook.
$assert(str_contains($instanceVectorChildrenCss, '.vector{width:10px;height:10px'), 'instance-vector-css-shared-class');
$assert(str_contains($instanceVectorChildrenHtml, 'class="figma-node-icon-one-icon-vector-vector vector"'), 'instance-vector-css-one');
$assert(str_contains($instanceVectorChildrenHtml, 'class="figma-node-icon-two-icon-vector-vector vector"'), 'instance-vector-css-two');

$instanceSimpleNetworkVectorResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Instance Simple Network Vector Fixture',
    'blobs' => array(array('bytes' => $simpleRectNetworkBlob)),
    'nodes' => array(
        array(
            'id'       => 'simple-network-icon:component',
            'type'     => 'COMPONENT',
            'name'     => 'Simple network icon component',
            'key'      => 'simple-network-icon-key',
            'children' => array(
                array(
                    'id'         => 'simple-network-icon:vector',
                    'type'       => 'VECTOR',
                    'name'       => 'Vector 10',
                    'size'       => array('x' => 12, 'y' => 6),
                    'fillPaints' => array(array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0.5, 'b' => 1))),
                    'vectorData' => array('vectorNetworkBlob' => 0),
                ),
            ),
        ),
        array(
            'id'          => 'simple-network-icon:instance',
            'type'        => 'INSTANCE',
            'name'        => 'Simple network icon instance',
            'componentId' => 'simple-network-icon-key',
        ),
    ),
));
$instanceSimpleNetworkVectorHtml = $fileContent($instanceSimpleNetworkVectorResult, 'index.html');
$instanceSimpleNetworkVectorDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $instanceSimpleNetworkVectorResult['diagnostics'] ?? array()
);
$assert(str_contains($instanceSimpleNetworkVectorHtml, 'data-figma-node-id="simple-network-icon:instance/simple-network-icon:vector"'), 'instance-simple-network-vector-child-id-namespaced');
$assert(str_contains($instanceSimpleNetworkVectorHtml, 'd="M0 0L12 0 12 6 0 6Z"') && str_contains($instanceSimpleNetworkVectorHtml, 'fill="#0080ff"'), 'instance-simple-network-vector-renders-size-derived-path');
$assert(! in_array('unsupported_vector_node_placeholder', $instanceSimpleNetworkVectorDiagnosticCodes, true), 'instance-simple-network-vector-no-placeholder-diagnostic');
$assert(! in_array('unsupported_vector_network_blob', $instanceSimpleNetworkVectorDiagnosticCodes, true), 'instance-simple-network-vector-no-network-diagnostic');

$nestedInstanceVectorResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nested Instance Vector Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'nested-icon:component',
            'type'     => 'COMPONENT',
            'name'     => 'Icon component',
            'key'      => 'nested-icon-key',
            'children' => array(
                array(
                    'id'           => 'nested-icon:vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Vector',
                    'width'        => 10,
                    'height'       => 10,
                    'fillGeometry' => array(array('commandsBlob' => 0, 'windingRule' => 'NONZERO')),
                ),
            ),
        ),
        array(
            'id'       => 'nested-wrapper:component',
            'type'     => 'COMPONENT',
            'name'     => 'Wrapper component',
            'key'      => 'nested-wrapper-key',
            'children' => array(
                array(
                    'id'          => 'nested-wrapper:icon',
                    'type'        => 'INSTANCE',
                    'name'        => 'Nested icon',
                    'componentId' => 'nested-icon-key',
                ),
            ),
        ),
        array(
            'id'          => 'nested-wrapper:instance',
            'type'        => 'INSTANCE',
            'name'        => 'Wrapper instance',
            'componentId' => 'nested-wrapper-key',
        ),
    ),
));
$nestedInstanceVectorHtml = $fileContent($nestedInstanceVectorResult, 'index.html');
$assert(str_contains($nestedInstanceVectorHtml, 'data-figma-node-id="nested-wrapper:instance/nested-wrapper:icon/nested-icon:vector"'), 'nested-instance-vector-child-id-namespaced');
$assert(str_contains($nestedInstanceVectorHtml, 'data-figma-vector="true"'), 'nested-instance-vector-renders-svg');

$nestedInstanceSelectedOriginResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nested Instance Selected Origin Fixture',
    'nodes' => array(
        array(
            'id'       => 'selected-origin:logo-component',
            'type'     => 'COMPONENT',
            'name'     => 'Logo component',
            'key'      => 'selected-origin-logo-key',
            'width'    => 40,
            'height'   => 20,
            'children' => array(
                array(
                    'id'     => 'selected-origin:logo-mark',
                    'type'   => 'RECTANGLE',
                    'name'   => 'Logo mark',
                    'width'  => 40,
                    'height' => 20,
                ),
            ),
        ),
        array(
            'id'       => 'selected-origin:header-component',
            'type'     => 'COMPONENT',
            'name'     => 'Header component',
            'key'      => 'selected-origin-header-key',
            'width'    => 1200,
            'height'   => 120,
            'children' => array(
                array(
                    'id'                  => 'selected-origin:nested-logo',
                    'type'                => 'INSTANCE',
                    'name'                => 'Nested logo',
                    'componentId'         => 'selected-origin-logo-key',
                    'x'                   => 120,
                    'y'                   => 32,
                    'width'               => 40,
                    'height'              => 20,
                    // The stale source node may still carry canvas geometry. The
                    // clone placement above is parent-local and must win.
                    'absoluteBoundingBox' => array('x' => -2948, 'y' => -362.5, 'width' => 40, 'height' => 20),
                ),
            ),
        ),
        array(
            'id'                  => 'selected-origin:frame',
            'type'                => 'FRAME',
            'name'                => 'Selected nonzero frame',
            'absoluteBoundingBox' => array('x' => -3068, 'y' => -394.5, 'width' => 1200, 'height' => 800),
            'children'            => array(
                array(
                    'id'                  => 'selected-origin:header-instance',
                    'type'                => 'INSTANCE',
                    'name'                => 'Header instance',
                    'componentId'         => 'selected-origin-header-key',
                    'absoluteBoundingBox' => array('x' => -3068, 'y' => -394.5, 'width' => 1200, 'height' => 120),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
), array('frame_id' => 'selected-origin:frame'));
$nestedInstanceSelectedOriginCss = $fileContent($nestedInstanceSelectedOriginResult, 'style.css');
$assert(str_contains($nestedInstanceSelectedOriginCss, '.figma-node-selected-origin-header-instance-selected-origin-nested-logo-nested-logo{width:40px;height:20px;position:absolute;left:120px;top:32px'), 'selected-origin-nested-instance-keeps-local-placement');
$assert(! str_contains($nestedInstanceSelectedOriginCss, 'left:-2948px;top:-362.5px'), 'selected-origin-nested-instance-no-page-origin-subtracted-placement');

$scaledVectorInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Scaled Vector Instance Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'scaled-icon:component',
            'type'     => 'COMPONENT',
            'name'     => 'Scaled icon component',
            'key'      => 'scaled-icon-key',
            'width'    => 10,
            'height'   => 10,
            'children' => array(
                array(
                    'id'           => 'scaled-icon:vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Vector',
                    'width'        => 10,
                    'height'       => 10,
                    'fillGeometry' => array(array('commandsBlob' => 0, 'windingRule' => 'NONZERO')),
                ),
            ),
        ),
        array(
            'id'          => 'scaled-icon:instance',
            'type'        => 'INSTANCE',
            'name'        => 'Scaled icon instance',
            'componentId' => 'scaled-icon-key',
            'width'       => 20,
            'height'      => 20,
        ),
    ),
));
$scaledVectorInstanceHtml = $fileContent($scaledVectorInstanceResult, 'index.html');
$scaledVectorInstanceCss = $fileContent($scaledVectorInstanceResult, 'style.css');
$assert(str_contains($scaledVectorInstanceCss, '.figma-node-scaled-icon-instance-scaled-icon-vector-vector{width:20px;height:20px'), 'scaled-vector-instance-child-css-scaled');
$assert(str_contains($scaledVectorInstanceHtml, '<g transform="scale(2 2)">'), 'scaled-vector-instance-svg-transform');

$nestedScaledVectorInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nested Scaled Vector Instance Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'nested-scaled-icon:source',
            'type'     => 'COMPONENT',
            'name'     => 'Nested scaled icon source',
            'key'      => 'nested-scaled-icon-source-key',
            'width'    => 80,
            'height'   => 64,
            'children' => array(
                array(
                    'id'           => 'nested-scaled-icon:vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Vector',
                    'width'        => 80,
                    'height'       => 64,
                    'fillGeometry' => array(array('commandsBlob' => 0, 'windingRule' => 'NONZERO')),
                ),
            ),
        ),
        array(
            'id'       => 'nested-scaled-icon:wrapper',
            'type'     => 'COMPONENT',
            'name'     => 'Nested scaled icon wrapper',
            'key'      => 'nested-scaled-icon-wrapper-key',
            'width'    => 80,
            'height'   => 64,
            'layout'   => array('clips_content' => true),
            'children' => array(
                array(
                    'id'          => 'nested-scaled-icon:nested-instance',
                    'type'        => 'INSTANCE',
                    'name'        => 'Nested icon instance',
                    'componentId' => 'nested-scaled-icon-source-key',
                    'width'       => 80,
                    'height'      => 64,
                ),
            ),
        ),
        array(
            'id'          => 'nested-scaled-icon:instance',
            'type'        => 'INSTANCE',
            'name'        => 'Nested scaled icon instance',
            'componentId' => 'nested-scaled-icon-wrapper-key',
            'width'       => 40,
            'height'      => 32,
        ),
    ),
));
$nestedScaledVectorInstanceHtml = $fileContent($nestedScaledVectorInstanceResult, 'index.html');
$nestedScaledVectorInstanceCss = $fileContent($nestedScaledVectorInstanceResult, 'style.css');
$assert(str_contains($nestedScaledVectorInstanceHtml, 'data-figma-node-id="nested-scaled-icon:instance/nested-scaled-icon:nested-instance"') && str_contains($nestedScaledVectorInstanceCss, '.vector{width:40px;height:32px'), 'nested-scaled-vector-instance-child-css-scaled');
$assert(str_contains($nestedScaledVectorInstanceHtml, 'data-figma-node-id="nested-scaled-icon:instance/nested-scaled-icon:nested-instance/nested-scaled-icon:vector"') && str_contains($nestedScaledVectorInstanceHtml, 'viewBox="0 0 40 32"'), 'nested-scaled-vector-instance-descendant-css-scaled');
$assert(str_contains($nestedScaledVectorInstanceHtml, '<g transform="scale(0.5 0.5)">'), 'nested-scaled-vector-instance-svg-transform');
