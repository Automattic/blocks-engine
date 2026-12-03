<?php

declare(strict_types=1);

require_once __DIR__ . '/../OriginInferenceContract.php';

$absoluteTransformResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name' => 'Absolute Transform Fixture',
    'nodes' => array(
        array(
            'id' => 'absolute:root',
            'type' => 'FRAME',
            'name' => 'Root',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 300, 'height' => 200),
            'children' => array(
                array(
                    'id' => 'absolute:child',
                    'type' => 'RECTANGLE',
                    'name' => 'Rotated child',
                    'absoluteBoundingBox' => array('x' => 40, 'y' => 50, 'width' => 80, 'height' => 60),
                    'layoutPositioning' => 'ABSOLUTE',
                    'relativeTransform' => array(
                        array(0, -1, 40),
                        array(1, 0, 50),
                    ),
                    'fill' => array('r' => 1, 'g' => 0, 'b' => 0),
                ),
            ),
        ),
    ),
));
$absoluteTransformCss = $fileContent($absoluteTransformResult, 'style.css');
$assert(str_contains($absoluteTransformCss, '.figma-node-absolute-child-rotated-child{width:80px;height:60px;position:absolute;left:40px;top:50px;background:#ff0000}'), 'absolute-visual-bounds-skip-css-transform');

$matrixTransformResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Matrix Transform Fixture',
    'nodes' => array(
        array(
            'id'        => 'matrix:flip',
            'type'      => 'FRAME',
            'name'      => 'Matrix Flip',
            'width'     => 20,
            'height'    => 20,
            'transform' => array('m00' => -1, 'm01' => 0, 'm02' => 0, 'm10' => 0, 'm11' => 1, 'm12' => 0),
        ),
    ),
));
$matrixTransformCss = $fileContent($matrixTransformResult, 'style.css');
$assert(str_contains($matrixTransformCss, 'transform:matrix(-1,0,0,1,0,0);transform-origin:0 0'), 'matrix-transform-uses-figma-origin');

$objectTransformResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Object Transform Fixture',
    'nodes' => array(
        array(
            'id'        => 'transform:object',
            'type'      => 'RECTANGLE',
            'name'      => 'Object transform',
            'width'     => 10,
            'height'    => 10,
            'transform' => array('m00' => -1, 'm01' => 0, 'm02' => 11, 'm10' => 0, 'm11' => 1, 'm12' => 2),
        ),
    ),
));
$objectTransformCss = $fileContent($objectTransformResult, 'style.css');
$assert(str_contains($objectTransformCss, 'transform:matrix(-1,0,0,1,0,0)'), 'decoded-object-transform-suppresses-position-translation');

$localTransformPositionResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Local Transform Position Fixture',
    'nodes' => array(
        array(
            'id'       => 'local:parent',
            'type'     => 'FRAME',
            'name'     => 'Local parent',
            'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 855, 'm10' => 0, 'm11' => 1, 'm12' => 40),
            'width'    => 500,
            'height'   => 300,
            'children' => array(
                array(
                    'id'        => 'local:child',
                    'type'      => 'RECTANGLE',
                    'name'      => 'Local child',
                    'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 115, 'm10' => 0, 'm11' => 1, 'm12' => 10),
                    'width'     => 100,
                    'height'    => 80,
                ),
                array(
                    'id'        => 'local:sibling',
                    'type'      => 'RECTANGLE',
                    'name'      => 'Local sibling',
                    'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 240, 'm10' => 0, 'm11' => 1, 'm12' => 30),
                    'width'     => 20,
                    'height'    => 20,
                ),
            ),
        ),
    ),
));
$localTransformPositionCss = $fileContent($localTransformPositionResult, 'style.css');
$assert(str_contains($localTransformPositionCss, '.figma-node-local-child-local-child{width:100px;height:80px;position:absolute;left:115px;top:10px}'), 'decoded-local-transform-position-is-not-parent-subtracted');

$fixedFlexResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Fixed Flex Fixture',
    'nodes' => array(
        array(
            'id'         => 'flex:row',
            'type'       => 'FRAME',
            'name'       => 'Flex row',
            'width'      => 100,
            'height'     => 40,
            'layoutMode' => 'HORIZONTAL',
            'children'   => array(
                array('id' => 'flex:child-a', 'type' => 'RECTANGLE', 'name' => 'Fixed child A', 'width' => 70, 'height' => 40),
                array('id' => 'flex:child-b', 'type' => 'RECTANGLE', 'name' => 'Fixed child B', 'width' => 70, 'height' => 40),
            ),
        ),
    ),
));
$fixedFlexCss = $fileContent($fixedFlexResult, 'style.css');
$fixedFlexHtml = $fileContent($fixedFlexResult, 'index.html');
// Authored CSS: the two siblings have identical styles, so the fixed (non-shrinking)
// declarations collapse into a single shared, readably-named class referenced by both.
$assert(str_contains($fixedFlexCss, '.fixed-child-a{width:70px;height:40px;flex-shrink:0}'), 'fixed-flex-child-does-not-shrink');
$assert(1 === substr_count($fixedFlexCss, 'width:70px;height:40px;flex-shrink:0'), 'fixed-flex-shared-style-not-duplicated');
$assert(str_contains($fixedFlexHtml, 'class="figma-node-flex-child-a-fixed-child-a fixed-child-a"') && str_contains($fixedFlexHtml, 'class="figma-node-flex-child-b-fixed-child-b fixed-child-a"'), 'fixed-flex-children-share-authored-class');

$fixedRootFlexResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Fixed Root Flex Fixture',
    'nodes' => array(
        array(
            'id'                   => 'fixed-root:flex',
            'type'                 => 'FRAME',
            'name'                 => 'Fixed root flex',
            'width'                => 1280,
            'height'               => 100,
            'layoutMode'           => 'VERTICAL',
            'layoutSizingVertical' => 'FIXED',
            'children'             => array(
                array('id' => 'fixed-root:copy', 'type' => 'TEXT', 'name' => 'Fixed root copy', 'text' => 'Root height stays fixed', 'width' => 200, 'height' => 20),
            ),
        ),
    ),
));
$fixedRootFlexCss = $fileContent($fixedRootFlexResult, 'style.css');
$fixedRootFlexRule = blocks_engine_figma_transformer_contract_css_rule($fixedRootFlexCss, '.figma-node-fixed-root-flex-fixed-root-flex');
$assert(str_contains($fixedRootFlexRule, 'width:100%') && ! str_contains($fixedRootFlexRule, 'max-width:1280px') && str_contains($fixedRootFlexRule, 'height:100px') && str_contains($fixedRootFlexRule, 'display:flex') && str_contains($fixedRootFlexRule, 'flex-direction:column'), 'fixed-root-flex-emits-fixed-height');
$assert(! str_contains($fixedRootFlexCss, '.figma-node-fixed-root-flex-fixed-root-flex{width:1280px;min-height:100px'), 'fixed-root-flex-does-not-emit-min-height');

$fixedPaddingClampResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Fixed Padding Clamp Fixture',
    'nodes' => array(
        array(
            'id'                   => 'padding:frame',
            'type'                 => 'FRAME',
            'name'                 => 'Impossible fixed padding',
            'width'                => 1280,
            'height'               => 100,
            'layoutMode'           => 'VERTICAL',
            'layoutSizingVertical' => 'FIXED',
            'paddingTop'           => 80,
            'paddingBottom'        => 80,
            'children'             => array(
                array('id' => 'padding:copy', 'type' => 'TEXT', 'name' => 'Padded copy', 'text' => 'Padding is clamped', 'width' => 200, 'height' => 20),
            ),
        ),
    ),
));
$fixedPaddingClampCss = $fileContent($fixedPaddingClampResult, 'style.css');
$fixedPaddingClampCopy = $findVisualNode($fixedPaddingClampResult, 'padding:copy');
$fixedPaddingRule = blocks_engine_figma_transformer_contract_css_rule($fixedPaddingClampCss, '.figma-node-padding-frame-impossible-fixed-padding');
$assert(str_contains($fixedPaddingRule, 'width:100%') && ! str_contains($fixedPaddingRule, 'max-width:1280px') && str_contains($fixedPaddingRule, 'height:100px') && str_contains($fixedPaddingRule, 'display:flex') && str_contains($fixedPaddingRule, 'padding-top:50px') && str_contains($fixedPaddingRule, 'padding-bottom:50px'), 'fixed-padding-clamped-css');
$assert(50.0 === ($fixedPaddingClampCopy['rect']['y'] ?? null), 'fixed-padding-clamped-visual-map');

$layoutFidelityResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Layout Fidelity Fixture',
    'nodes' => array(
        array(
            'id'                    => '5:1',
            'type'                  => 'FRAME',
            'name'                  => 'Layout frame',
            'absoluteBoundingBox'   => array('x' => 100, 'y' => 50, 'width' => 500, 'height' => 300),
            'layoutMode'            => 'HORIZONTAL',
            'primaryAxisAlignItems' => 'MIN',
            'counterAxisAlignItems' => 'STRETCH',
            'clipsContent'          => true,
            'children'              => array(
                array(
                    'id'                     => '5:2',
                    'type'                   => 'RECTANGLE',
                    'name'                   => 'Fixed card',
                    'width'                  => 100,
                    'height'                 => 80,
                    'layoutSizingHorizontal' => 'FIXED',
                    'layoutSizingVertical'   => 'FIXED',
                    'opacity'                => 0.6,
                    'rotation'               => 15,
                ),
                array(
                    'id'                     => '5:3',
                    'type'                   => 'TEXT',
                    'name'                   => 'Hug label',
                    'characters'             => 'Source text',
                    'fontSize'               => 12,
                    'layoutSizingHorizontal' => 'HUG',
                    'layoutSizingVertical'   => 'HUG',
                ),
                array(
                    'id'                     => '5:4',
                    'type'                   => 'RECTANGLE',
                    'name'                   => 'Fill panel',
                    'width'                  => 200,
                    'height'                 => 100,
                    'layoutSizingHorizontal' => 'FILL',
                    'layoutSizingVertical'   => 'FILL',
                    'layoutGrow'             => 1,
                    'layoutAlign'            => 'STRETCH',
                ),
                array(
                    'id'                     => '5:7',
                    'type'                   => 'FRAME',
                    'name'                   => 'Hug flex button',
                    'width'                  => 160,
                    'height'                 => 40,
                    'layoutMode'             => 'HORIZONTAL',
                    'primaryAxisAlignItems'  => 'MAX',
                    'counterAxisAlignItems'  => 'CENTER',
                    'layoutSizingHorizontal' => 'HUG',
                    'layoutSizingVertical'   => 'HUG',
                    'itemSpacing'            => 8,
                    'children'               => array(
                        array('id' => '5:8', 'type' => 'RECTANGLE', 'name' => 'Button icon', 'width' => 16, 'height' => 16),
                        array('id' => '5:9', 'type' => 'TEXT', 'name' => 'Button label', 'characters' => 'Buy now', 'fontSize' => 14),
                    ),
                ),
                array(
                    'id'                  => '5:5',
                    'type'                => 'RECTANGLE',
                    'name'                => 'Absolute badge',
                    'absoluteBoundingBox' => array('x' => 120, 'y' => 70, 'width' => 50, 'height' => 20),
                    'layoutPositioning'   => 'ABSOLUTE',
                    'constraints'         => array('horizontal' => 'LEFT_RIGHT', 'vertical' => 'TOP_BOTTOM'),
                    'fill'                => array('r' => 0, 'g' => 0, 'b' => 0),
                ),
                array(
                    'id'                => '5:6',
                    'type'              => 'RECTANGLE',
                    'name'              => 'Matrix transform',
                    'width'             => 30,
                    'height'            => 30,
                    'relativeTransform' => array(
                        array(0, -1, 40),
                        array(1, 0, 60),
                    ),
                ),
            ),
        ),
    ),
));

$layoutFidelityCss = $fileContent($layoutFidelityResult, 'style.css');
$layoutFidelityFrameVisual = $findVisualNode($layoutFidelityResult, '5:1');
$layoutFidelityFillVisual = $findVisualNode($layoutFidelityResult, '5:4');
$layoutFidelityAbsoluteVisual = $findVisualNode($layoutFidelityResult, '5:5');

$assert(str_contains($layoutFidelityCss, '.figma-node-5-1-layout-frame{width:500px;height:300px;overflow:hidden;position:relative;isolation:isolate;display:flex;flex-direction:row;justify-content:flex-start;align-items:stretch}'), 'layout-frame-clips-and-positions-absolute-children');
$assert(str_contains($layoutFidelityCss, '.figma-node-5-2-fixed-card{width:100px;height:80px;opacity:0.6;transform:rotate(15deg);flex-shrink:0}'), 'layout-fixed-sizing-and-rotation');
$assert(str_contains($layoutFidelityCss, '.figma-node-5-3-hug-label{width:fit-content;height:fit-content;font-size:12px;flex-shrink:0}'), 'layout-hug-sizing');
$assert(str_contains($layoutFidelityCss, '.figma-node-5-4-fill-panel{width:100%;height:100%;flex-grow:1;flex-shrink:1;align-self:stretch}'), 'layout-fill-sizing-without-source-order');
$assert(str_contains($layoutFidelityCss, '.figma-node-5-7-hug-flex-button{width:160px;height:40px;display:flex;flex-direction:row;justify-content:flex-end;align-items:center;gap:8px;flex-shrink:0}'), 'layout-hug-flex-container-preserves-measured-box');
$assert(str_contains($layoutFidelityCss, '.figma-node-5-5-absolute-badge{width:50px;height:20px;position:absolute;left:20px;right:430px;top:20px;bottom:260px;background:#000000;flex-shrink:0}'), 'layout-absolute-constraints-without-source-z-index');
$assert(str_contains($layoutFidelityCss, '.figma-node-5-6-matrix-transform{width:30px;height:30px;transform:matrix(0,1,-1,0,40,60);transform-origin:0 0;flex-shrink:0}'), 'layout-relative-transform-matrix');
$assert(! str_contains($layoutFidelityCss, 'font-family:Inter') && ! str_contains($layoutFidelityCss, 'body{margin:0;background') && ! str_contains($layoutFidelityCss, 'body{margin:0;color'), 'layout-css-avoids-theme-defaults');
$assert('flex' === ($layoutFidelityFrameVisual['layout']['display'] ?? null) && 'row' === ($layoutFidelityFrameVisual['layout']['flex_direction'] ?? null), 'layout-classifier-visual-map-preserves-flow-container-intent');
$assert('absolute' === ($layoutFidelityAbsoluteVisual['layout']['positioning'] ?? null) && array('x' => 20.0, 'y' => 20.0, 'width' => 50.0, 'height' => 20.0) === ($layoutFidelityAbsoluteVisual['rect'] ?? null), 'layout-classifier-visual-map-aligns-absolute-child-with-css');
$assert(null === ($layoutFidelityFillVisual['layout']['positioning'] ?? null) && 200.0 === ($layoutFidelityFillVisual['rect']['width'] ?? null) && 100.0 === ($layoutFidelityFillVisual['rect']['height'] ?? null), 'layout-classifier-visual-map-keeps-fill-child-in-flex-flow');

$hugOverflowResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Hug Flex Overflow Fixture',
    'nodes' => array(
        array(
            'id'                     => 'hug-overflow:button',
            'type'                   => 'FRAME',
            'name'                   => 'Hug overflow button',
            'width'                  => 73,
            'height'                 => 40,
            'layoutMode'             => 'HORIZONTAL',
            'primaryAxisAlignItems'  => 'MAX',
            'counterAxisAlignItems'  => 'CENTER',
            'layoutSizingHorizontal' => 'HUG',
            'layoutSizingVertical'   => 'HUG',
            'itemSpacing'            => 8,
            'paddingLeft'            => 6,
            'paddingRight'           => 6,
            'children'               => array(
                array('id' => 'hug-overflow:left', 'type' => 'RECTANGLE', 'name' => 'Left intrinsic item', 'width' => 50, 'height' => 20),
                array('id' => 'hug-overflow:right', 'type' => 'RECTANGLE', 'name' => 'Right intrinsic item', 'width' => 50, 'height' => 20),
            ),
        ),
    ),
));
$hugOverflowCss = $fileContent($hugOverflowResult, 'style.css');
$assert(str_contains($hugOverflowCss, '.figma-node-hug-overflow-button-hug-overflow-button{width:max-content;height:40px;display:flex;flex-direction:row;justify-content:flex-end;align-items:center;padding-right:6px;padding-left:6px;gap:8px}'), 'layout-hug-flex-main-axis-expands-to-intrinsic-span');

$kiwiStackLayoutResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Kiwi Stack Layout Fixture',
    'nodes' => array(
        array(
            'id'                     => 'stack:frame',
            'type'                   => 'FRAME',
            'name'                   => 'Kiwi stack frame',
            'width'                  => 300,
            'height'                 => 200,
            'stackMode'              => 'VERTICAL',
            'stackSpacing'           => 24,
            'stackPadding'           => 8,
            'stackPaddingRight'      => 20,
            'stackPaddingBottom'     => 30,
            'stackPrimaryAlignItems' => 'CENTER',
            'stackCounterAlignItems' => 'MIN',
            'stackWrap'              => 'WRAP',
            'isClip'                 => true,
            'children'               => array(
                array(
                    'id'     => 'stack:child-a',
                    'type'   => 'RECTANGLE',
                    'name'   => 'Child A',
                    'width'  => 50,
                    'height' => 40,
                ),
                array(
                    'id'     => 'stack:child-b',
                    'type'   => 'RECTANGLE',
                    'name'   => 'Child B',
                    'width'  => 60,
                    'height' => 50,
                ),
            ),
        ),
    ),
));
$kiwiStackLayoutCss = $fileContent($kiwiStackLayoutResult, 'style.css');
$assert(str_contains($kiwiStackLayoutCss, '.figma-node-stack-frame-kiwi-stack-frame{width:300px;height:200px;overflow:hidden;display:flex;flex-direction:column;justify-content:center;align-items:flex-start;flex-wrap:wrap;align-content:flex-start;padding-top:8px;padding-right:20px;padding-bottom:30px;padding-left:8px;gap:24px}'), 'kiwi-stack-layout-emits-flex-padding-gap');
$assert(str_contains($kiwiStackLayoutCss, '.figma-node-stack-child-a-child-a{width:50px;height:40px;flex-shrink:0}'), 'kiwi-stack-child-not-absolute');

// .fig (Kiwi) input carries layout intent under flat Kiwi field names the
// normalizer historically ignored in favor of the REST vocabulary, so the
// constraints, stack sizing, child grow, min/max, and absolute-positioning
// signals were pure data loss. This fixture feeds the Kiwi field names with
// their real decoded enum values (ConstraintType MIN/MAX/STRETCH/CENTER,
// StackSize RESIZE_TO_FIT/FIXED, OptionalVector min/maxSize) and proves they
// reach CSS: constraints become pins, stack sizing becomes flex sizing, grow
// becomes flex-grow, and min/maxSize become min/max width/height.
$kiwiLayoutFieldsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Kiwi Layout Fields Fixture',
    'nodes' => array(
        array(
            'id'                  => 'kiwi-layout:frame',
            'type'                => 'FRAME',
            'name'                => 'Kiwi layout frame',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 400, 'height' => 300),
            'children'            => array(
                array(
                    'id'                   => 'kiwi-layout:stretch-badge',
                    'type'                 => 'RECTANGLE',
                    'name'                 => 'Stretch badge',
                    'absoluteBoundingBox'  => array('x' => 20, 'y' => 30, 'width' => 50, 'height' => 20),
                    'stackPositioning'     => 'ABSOLUTE',
                    'horizontalConstraint' => 'STRETCH',
                    'verticalConstraint'   => 'STRETCH',
                    'fill'                 => array('r' => 0, 'g' => 0, 'b' => 0),
                ),
                array(
                    'id'                   => 'kiwi-layout:far-badge',
                    'type'                 => 'RECTANGLE',
                    'name'                 => 'Far badge',
                    'absoluteBoundingBox'  => array('x' => 300, 'y' => 10, 'width' => 60, 'height' => 40),
                    'stackPositioning'     => 'ABSOLUTE',
                    'horizontalConstraint' => 'MAX',
                    'verticalConstraint'   => 'MIN',
                ),
                array(
                    'id'                   => 'kiwi-layout:center-badge',
                    'type'                 => 'RECTANGLE',
                    'name'                 => 'Center badge',
                    'absoluteBoundingBox'  => array('x' => 175, 'y' => 140, 'width' => 50, 'height' => 20),
                    'stackPositioning'     => 'ABSOLUTE',
                    'horizontalConstraint' => 'CENTER',
                    'verticalConstraint'   => 'CENTER',
                ),
            ),
        ),
        array(
            'id'        => 'kiwi-layout:flexframe',
            'type'      => 'FRAME',
            'name'      => 'Kiwi flex frame',
            'width'     => 300,
            'height'    => 100,
            'stackMode' => 'HORIZONTAL',
            'stackHorizontalGap' => 14,
            'children'  => array(
                array(
                    'id'                    => 'kiwi-layout:fill-item',
                    'type'                  => 'RECTANGLE',
                    'name'                  => 'Fill item',
                    'width'                 => 80,
                    'height'                => 40,
                    'stackChildPrimaryGrow' => 1,
                    'layoutOrder'           => 2,
                    'minSize'               => array('x' => 100, 'y' => 20),
                    'maxSize'               => array('x' => 200, 'y' => 60),
                ),
                array(
                    'id'                 => 'kiwi-layout:hug-frame',
                    'type'               => 'FRAME',
                    'name'               => 'Hug frame',
                    'width'              => 50,
                    'height'             => 40,
                    'stackMode'          => 'HORIZONTAL',
                    'stackPrimarySizing' => 'RESIZE_TO_FIT',
                    'stackCounterSizing' => 'FIXED',
                    'stackChildOrder'     => 1,
                    'children'           => array(
                        array('id' => 'kiwi-layout:hug-a', 'type' => 'RECTANGLE', 'name' => 'Hug A', 'width' => 30, 'height' => 20),
                        array('id' => 'kiwi-layout:hug-b', 'type' => 'RECTANGLE', 'name' => 'Hug B', 'width' => 40, 'height' => 20),
                    ),
                ),
            ),
        ),
    ),
));
$kiwiLayoutFieldsCss = $fileContent($kiwiLayoutFieldsResult, 'style.css');
// Kiwi STRETCH constraint == REST LEFT_RIGHT/TOP_BOTTOM both-side pin.
$assert(str_contains($kiwiLayoutFieldsCss, '.figma-node-kiwi-layout-stretch-badge-stretch-badge{width:50px;height:20px;position:absolute;left:20px;right:330px;top:30px;bottom:250px;background:#000000}'), 'kiwi-constraint-stretch-pins-both-edges');
// Kiwi MAX (horizontal) == far-edge pin only; Kiwi MIN (vertical) == near pin.
$assert(str_contains($kiwiLayoutFieldsCss, '.figma-node-kiwi-layout-far-badge-far-badge{width:60px;height:40px;position:absolute;right:40px;top:10px}'), 'kiwi-constraint-max-pins-far-edge-only');
// Kiwi CENTER == fixed child-center offset from parent center via calc(), no transform.
$assert(str_contains($kiwiLayoutFieldsCss, '.figma-node-kiwi-layout-center-badge-center-badge{width:50px;height:20px;position:absolute;left:calc(50% - 25px);top:calc(50% - 10px)}'), 'kiwi-constraint-center-uses-child-center-calc-offset');
// stackHorizontalGap aliases to the normal item gap even when stackSpacing is absent.
$assert(str_contains($kiwiLayoutFieldsCss, '.figma-node-kiwi-layout-flexframe-kiwi-flex-frame{width:300px;height:100px;display:flex;flex-direction:row;gap:14px}'), 'kiwi-stack-horizontal-gap-alias-emits-gap');
// stackChildPrimaryGrow -> flex-grow; minSize/maxSize -> min/max width/height.
$assert(str_contains($kiwiLayoutFieldsCss, '.figma-node-kiwi-layout-fill-item-fill-item{width:80px;height:40px;min-width:100px;max-width:200px;min-height:20px;max-height:60px;flex-grow:1;order:2}'), 'kiwi-grow-min-max-size-and-order');
// stackPrimarySizing RESIZE_TO_FIT -> HUG main axis; stackCounterSizing FIXED -> fixed cross axis.
$assert(str_contains($kiwiLayoutFieldsCss, '.figma-node-kiwi-layout-hug-frame-hug-frame{width:max-content;height:40px;display:flex;flex-direction:row;flex-shrink:0;order:1}'), 'kiwi-stack-sizing-bridges-to-flex-sizing-and-order');

$centerOversizedClippedResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Center Oversized Clipped Fixture',
    'nodes' => array(
        array(
            'id'                  => 'center-clip:parent',
            'type'                => 'FRAME',
            'name'                => 'Clipped logo parent',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 200, 'height' => 80),
            'isClip'              => true,
            'children'            => array(
                array(
                    'id'                   => 'center-clip:logo-piece',
                    'type'                 => 'RECTANGLE',
                    'name'                 => 'Oversized logo piece',
                    'absoluteBoundingBox'  => array('x' => -50, 'y' => -20, 'width' => 300, 'height' => 120),
                    'stackPositioning'     => 'ABSOLUTE',
                    'horizontalConstraint' => 'CENTER',
                    'verticalConstraint'   => 'CENTER',
                ),
            ),
        ),
    ),
));
$centerOversizedClippedCss = $fileContent($centerOversizedClippedResult, 'style.css');
$assert(str_contains($centerOversizedClippedCss, '.figma-node-center-clip-parent-clipped-logo-parent{width:200px;height:80px;overflow:hidden;position:relative}'), 'center-oversized-clipped-parent-overflow-hidden');
$assert(str_contains($centerOversizedClippedCss, '.figma-node-center-clip-logo-piece-oversized-logo-piece{width:300px;height:120px;position:absolute;left:calc(50% - 100px);top:calc(50% - 40px)}'), 'center-oversized-clipped-child-uses-child-center-calc');

$plainFrameLayoutResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Plain Frame Layout Fixture',
    'nodes' => array(
        array(
            'id'                  => 'plain:frame',
            'type'                => 'FRAME',
            'name'                => 'Plain layout frame',
            'absoluteBoundingBox' => array('x' => 100, 'y' => 50, 'width' => 400, 'height' => 300),
            'children'            => array(
                array(
                    'id'                  => 'plain:first',
                    'type'                => 'RECTANGLE',
                    'name'                => 'First positioned layer',
                    'absoluteBoundingBox' => array('x' => 120, 'y' => 70, 'width' => 90, 'height' => 40),
                ),
                array(
                    'id'                  => 'plain:second',
                    'type'                => 'TEXT',
                    'name'                => 'Second positioned text',
                    'characters'          => 'Positioned',
                    'absoluteBoundingBox' => array('x' => 300, 'y' => 200, 'width' => 120, 'height' => 32),
                ),
            ),
        ),
    ),
));
$plainFrameLayoutCss = $fileContent($plainFrameLayoutResult, 'style.css');
$assert(str_contains($plainFrameLayoutCss, '.figma-node-plain-frame-plain-layout-frame{width:400px;height:300px;position:relative}'), 'plain-frame-becomes-freeform-positioned-canvas');
$assert(str_contains($plainFrameLayoutCss, '.figma-node-plain-first-first-positioned-layer{width:90px;height:40px;position:absolute;left:20px;top:20px'), 'plain-frame-first-child-positioned-relative-to-parent');
$assert(str_contains($plainFrameLayoutCss, '.figma-node-plain-second-second-positioned-text{width:120px;height:32px;position:absolute;left:200px;top:150px'), 'plain-frame-text-child-positioned-relative-to-parent');

$singleChildOffsetResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Single Child Offset Fixture',
    'nodes' => array(
        array(
            'id'                  => 'single-offset:frame',
            'type'                => 'FRAME',
            'name'                => 'Single offset frame',
            'absoluteBoundingBox' => array('x' => 100, 'y' => 50, 'width' => 400, 'height' => 300),
            'children'            => array(
                array(
                    'id'                  => 'single-offset:child',
                    'type'                => 'RECTANGLE',
                    'name'                => 'Offset child',
                    'absoluteBoundingBox' => array('x' => 160, 'y' => 125, 'width' => 90, 'height' => 40),
                ),
            ),
        ),
    ),
));
$singleChildOffsetCss = $fileContent($singleChildOffsetResult, 'style.css');
$singleChildOffsetVisualNode = $findVisualNode($singleChildOffsetResult, 'single-offset:child');
$assert(str_contains($singleChildOffsetCss, '.figma-node-single-offset-frame-single-offset-frame{width:400px;height:300px;position:relative}'), 'single-child-offset-frame-becomes-freeform');
$assert(str_contains($singleChildOffsetCss, '.figma-node-single-offset-child-offset-child{width:90px;height:40px;position:absolute;left:60px;top:75px'), 'single-child-offset-child-positioned-relative-to-parent');
$assert(array('x' => 60.0, 'y' => 75.0, 'width' => 90.0, 'height' => 40.0) === ($singleChildOffsetVisualNode['rect'] ?? null), 'single-child-offset-visual-node-keeps-source-offset');

$nestedMissingOriginResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nested Missing Origin Fixture',
    'nodes' => array(
        array(
            'id'       => 'missing-origin:button-shell',
            'type'     => 'GROUP',
            'name'     => 'Button shell',
            'width'    => 220,
            'height'   => 64,
            'children' => array(
                array(
                    'id'     => 'missing-origin:label',
                    'type'   => 'TEXT',
                    'name'   => 'Button label',
                    'text'   => 'Read more',
                    'x'      => 34,
                    'y'      => 21,
                    'width'  => 96,
                    'height' => 22,
                ),
                array(
                    'id'                 => 'missing-origin:icon',
                    'type'               => 'VECTOR',
                    'name'               => 'Button icon',
                    'x'                  => 34,
                    'y'                  => 8,
                    'width'              => 16,
                    'height'             => 16,
                    'figma_vector_paths' => array(array('data' => 'M0 0L16 8L0 16Z')),
                ),
                array(
                    'id'           => 'missing-origin:rounded',
                    'type'         => 'RECTANGLE',
                    'name'         => 'Decorative rounded plate',
                    'x'            => 0,
                    'y'            => -80,
                    'width'        => 220,
                    'height'       => 64,
                    'cornerRadius' => 18,
                ),
            ),
        ),
    ),
));
$nestedMissingOriginCss = $fileContent($nestedMissingOriginResult, 'style.css');
$nestedMissingOriginLabel = $findVisualNode($nestedMissingOriginResult, 'missing-origin:label');
$nestedMissingOriginIcon = $findVisualNode($nestedMissingOriginResult, 'missing-origin:icon');
$nestedMissingOriginRounded = $findVisualNode($nestedMissingOriginResult, 'missing-origin:rounded');
$assert(str_contains($nestedMissingOriginCss, '.figma-node-missing-origin-button-shell-button-shell{width:220px;height:64px;position:relative;isolation:isolate}'), 'nested-missing-origin-parent-becomes-freeform');
$assert(str_contains($nestedMissingOriginCss, '.figma-node-missing-origin-label-button-label{width:96px;height:22px;position:absolute;left:34px;top:21px'), 'nested-missing-origin-text-keeps-authored-x');
$assert(str_contains($nestedMissingOriginCss, '.figma-node-missing-origin-icon-button-icon{width:16px;height:16px;position:absolute;left:34px;top:8px'), 'nested-missing-origin-icon-keeps-authored-x');
$assert(str_contains($nestedMissingOriginCss, '.figma-node-missing-origin-rounded-decorative-rounded-plate{width:220px;height:64px;position:absolute;left:0px;top:-80px'), 'nested-missing-origin-rounded-keeps-negative-y');
$assert(array('x' => 34.0, 'y' => 21.0, 'width' => 96.0, 'height' => 22.0) === ($nestedMissingOriginLabel['rect'] ?? null), 'nested-missing-origin-text-visual-map-keeps-authored-x');
$assert(array('x' => 34.0, 'y' => 8.0, 'width' => 16.0, 'height' => 16.0) === ($nestedMissingOriginIcon['rect'] ?? null), 'nested-missing-origin-icon-visual-map-keeps-authored-x');
$assert(array('x' => 0.0, 'y' => -80.0, 'width' => 220.0, 'height' => 64.0) === ($nestedMissingOriginRounded['rect'] ?? null), 'nested-missing-origin-rounded-visual-map-keeps-negative-y');

$selectedFrameOriginResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Selected Frame Origin Fixture',
    'nodes' => array(
        array(
            'id'       => 'origin:frame',
            'type'     => 'FRAME',
            'name'     => 'Selected frame',
            'width'    => 1200,
            'height'   => 800,
            'children' => array(
                array(
                    'id'                  => 'origin:hero',
                    'type'                => 'FRAME',
                    'name'                => 'Hero',
                    'absoluteBoundingBox' => array('x' => -1333, 'y' => -184, 'width' => 1200, 'height' => 600),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
                array(
                    'id'                  => 'origin:cta',
                    'type'                => 'TEXT',
                    'name'                => 'CTA',
                    'characters'          => 'Visible copy',
                    'absoluteBoundingBox' => array('x' => -1133, 'y' => 216, 'width' => 240, 'height' => 40),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
));
$selectedFrameOriginCss = $fileContent($selectedFrameOriginResult, 'style.css');
$assert(str_contains($selectedFrameOriginCss, '.figma-node-origin-hero-hero{width:1200px;height:600px;position:absolute;left:0px;top:0px'), 'selected-frame-origin-normalizes-first-child');
$assert(str_contains($selectedFrameOriginCss, '.figma-node-origin-cta-cta{width:240px;height:40px;position:absolute;left:200px;top:400px'), 'selected-frame-origin-normalizes-text-child');

$zeroOriginSelectedFrameResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Zero Origin Selected Frame Fixture',
    'nodes' => array(
        array(
            'id'                  => 'zero:frame',
            'type'                => 'FRAME',
            'name'                => 'Zero origin selected frame',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 1200, 'height' => 800),
            'children'            => array(
                array(
                    'id'                  => 'zero:hero',
                    'type'                => 'FRAME',
                    'name'                => 'Hero',
                    'absoluteBoundingBox' => array('x' => -1333, 'y' => -184, 'width' => 1200, 'height' => 600),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
                array(
                    'id'                  => 'zero:cta',
                    'type'                => 'TEXT',
                    'name'                => 'CTA',
                    'characters'          => 'Visible copy',
                    'absoluteBoundingBox' => array('x' => -1133, 'y' => 216, 'width' => 240, 'height' => 40),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
));
$zeroOriginSelectedFrameCss = $fileContent($zeroOriginSelectedFrameResult, 'style.css');
$assert(str_contains($zeroOriginSelectedFrameCss, '.figma-node-zero-hero-hero{width:1200px;height:600px;position:absolute;left:0px;top:0px'), 'zero-origin-selected-frame-normalizes-first-child');
$assert(str_contains($zeroOriginSelectedFrameCss, '.figma-node-zero-cta-cta{width:240px;height:40px;position:absolute;left:200px;top:400px'), 'zero-origin-selected-frame-normalizes-text-child');

$nonzeroRootCanvasOriginResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nonzero Root Canvas Origin Fixture',
    'nodes' => array(
        array(
            'id'                  => 'canvas-origin:frame',
            'type'                => 'FRAME',
            'name'                => 'Canvas origin selected frame',
            'absoluteBoundingBox' => array('x' => 4000, 'y' => 0, 'width' => 1200, 'height' => 800),
            'children'            => array(
                array(
                    'id'                  => 'canvas-origin:hero',
                    'type'                => 'FRAME',
                    'name'                => 'Hero',
                    'absoluteBoundingBox' => array('x' => -1333, 'y' => 0, 'width' => 1200, 'height' => 600),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
                array(
                    'id'                  => 'canvas-origin:cta',
                    'type'                => 'TEXT',
                    'name'                => 'CTA',
                    'characters'          => 'Visible copy',
                    'absoluteBoundingBox' => array('x' => -1133, 'y' => 400, 'width' => 240, 'height' => 40),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
));
$nonzeroRootCanvasOriginCss = $fileContent($nonzeroRootCanvasOriginResult, 'style.css');
$assert(str_contains($nonzeroRootCanvasOriginCss, '.figma-node-canvas-origin-hero-hero{width:1200px;height:600px;position:absolute;left:0px;top:0px'), 'nonzero-root-canvas-origin-normalizes-first-child');
$assert(str_contains($nonzeroRootCanvasOriginCss, '.figma-node-canvas-origin-cta-cta{width:240px;height:40px;position:absolute;left:200px;top:400px'), 'nonzero-root-canvas-origin-normalizes-text-child');
$nonzeroRootCanvasOriginDiagnostics = $nonzeroRootCanvasOriginResult['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
$assert(0 === ($nonzeroRootCanvasOriginDiagnostics['layout']['large_negative_left_count'] ?? null), 'nonzero-root-canvas-origin-diagnostics-no-large-negative-left');

$positiveRootCanvasOriginResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Positive Root Canvas Origin Fixture',
    'nodes' => array(
        array(
            'id'                  => 'positive-origin:frame',
            'type'                => 'FRAME',
            'name'                => 'Positive canvas origin selected frame',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 1200, 'height' => 800),
            'children'            => array(
                array(
                    'id'                  => 'positive-origin:hero',
                    'type'                => 'FRAME',
                    'name'                => 'Hero',
                    'absoluteBoundingBox' => array('x' => 3497, 'y' => 212, 'width' => 1200, 'height' => 600),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
                array(
                    'id'                  => 'positive-origin:cta',
                    'type'                => 'TEXT',
                    'name'                => 'CTA',
                    'characters'          => 'Visible copy',
                    'absoluteBoundingBox' => array('x' => 3697, 'y' => 612, 'width' => 240, 'height' => 40),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
));
$positiveRootCanvasOriginCss = $fileContent($positiveRootCanvasOriginResult, 'style.css');
$assert(str_contains($positiveRootCanvasOriginCss, '.figma-node-positive-origin-hero-hero{width:1200px;height:600px;position:absolute;left:0px;top:0px'), 'positive-root-canvas-origin-normalizes-first-child');
$assert(str_contains($positiveRootCanvasOriginCss, '.figma-node-positive-origin-cta-cta{width:240px;height:40px;position:absolute;left:200px;top:400px'), 'positive-root-canvas-origin-normalizes-text-child');
$positiveRootCanvasOriginDiagnostics = $positiveRootCanvasOriginResult['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
$assert(0 === ($positiveRootCanvasOriginDiagnostics['layout']['large_absolute_offset_count'] ?? null), 'positive-root-canvas-origin-diagnostics-no-large-offset');

$selectedFrameRebaseNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$selectedFrameRebaseNormalized = $selectedFrameRebaseNormalizer->normalize(array(
    'name'  => 'Selected Frame Explicit Rebase Fixture',
    'nodes' => array(
        array(
            'id'                  => 'selected-rebase:frame',
            'type'                => 'FRAME',
            'name'                => 'Selected Rebase Frame',
            'absoluteBoundingBox' => array('x' => 12000, 'y' => 500, 'width' => 1440, 'height' => 900),
            'children'            => array(
                array(
                    'id'                  => 'selected-rebase:child',
                    'type'                => 'RECTANGLE',
                    'name'                => 'Child',
                    'absoluteBoundingBox' => array('x' => 12120, 'y' => 680, 'width' => 160, 'height' => 60),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
), array('frame_id' => 'selected-rebase:frame'));
$selectedFrameRebaseRoot = $selectedFrameRebaseNormalized['nodes'][0] ?? array();
$selectedFrameRebaseChild = $selectedFrameRebaseRoot['children'][0] ?? array();
$assert(0.0 === ($selectedFrameRebaseRoot['box']['x'] ?? null) && 0.0 === ($selectedFrameRebaseRoot['box']['y'] ?? null), 'selected-frame-rebase-root-origin-zero');
$assert('local' === ($selectedFrameRebaseRoot['box']['coordinate_space'] ?? null) && 'page' === ($selectedFrameRebaseRoot['box']['local_origin'] ?? null), 'selected-frame-rebase-root-marked-page-local');
$assert(120.0 === ($selectedFrameRebaseChild['box']['x'] ?? null) && 180.0 === ($selectedFrameRebaseChild['box']['y'] ?? null), 'selected-frame-rebase-child-subtracts-page-origin');
$assert('local' === ($selectedFrameRebaseChild['box']['coordinate_space'] ?? null) && 'page' === ($selectedFrameRebaseChild['box']['local_origin'] ?? null), 'selected-frame-rebase-child-marked-page-local');
$selectedFrameComponentCloneResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Selected Frame Component Clone Fixture',
    'nodes' => array(
        array(
            'id'                  => 'clone-rebase:component',
            'type'                => 'COMPONENT',
            'name'                => 'Featured card component',
            'key'                 => 'featured-card-key',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 400, 'height' => 200),
            'children'            => array(
                array(
                    'id'                  => 'clone-rebase:component/content',
                    'type'                => 'FRAME',
                    'name'                => 'Content frame',
                    'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 400, 'height' => 200),
                    'layoutMode'          => 'VERTICAL',
                    'children'            => array(
                        array(
                            'id'                  => 'clone-rebase:component/title',
                            'type'                => 'TEXT',
                            'name'                => 'Title',
                            'characters'          => 'Component title',
                            'absoluteBoundingBox' => array('x' => 24, 'y' => 24, 'width' => 180, 'height' => 32),
                        ),
                    ),
                ),
            ),
        ),
        array(
            'id'                  => 'clone-rebase:page',
            'type'                => 'FRAME',
            'name'                => 'Selected page',
            'absoluteBoundingBox' => array('x' => 3000, 'y' => 400, 'width' => 800, 'height' => 600),
            'children'            => array(
                array(
                    'id'                  => 'clone-rebase:instance',
                    'type'                => 'INSTANCE',
                    'name'                => 'Featured card instance',
                    'componentId'         => 'featured-card-key',
                    'absoluteBoundingBox' => array('x' => 3120, 'y' => 480, 'width' => 400, 'height' => 200),
                    'layoutPositioning'   => 'ABSOLUTE',
                ),
            ),
        ),
    ),
), array('frame_id' => 'clone-rebase:page'));
$selectedFrameComponentCloneCss = $fileContent($selectedFrameComponentCloneResult, 'style.css');
$selectedFrameComponentCloneContent = $findVisualNode($selectedFrameComponentCloneResult, 'clone-rebase:instance/clone-rebase:component/content');
$assert(str_contains($selectedFrameComponentCloneCss, '.figma-node-clone-rebase-instance-clone-rebase-component-content-content-frame{width:400px;height:200px;position:absolute;left:0px;top:0px'), 'selected-frame-rebase-keeps-component-clone-child-local-css');
blocks_engine_figma_transformer_contract_assert_node_rect($assert, $selectedFrameComponentCloneContent, array('x' => 120.0, 'y' => 80.0, 'width' => 400.0, 'height' => 200.0), 'selected-frame-rebase-keeps-component-clone-child-local-visual-map');
blocks_engine_figma_transformer_run_origin_inference_contract($assert);

$centeredCanvasResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Centered Canvas Fixture',
    'nodes' => array(
        array(
            'id'       => 'centered:root',
            'type'     => 'FRAME',
            'name'     => 'Landing Page 1440',
            'width'    => 1440,
            'height'   => 900,
            'layoutMode' => 'VERTICAL',
            'counterAxisAlignItems' => 'CENTER',
            'children' => array(
                array(
                    'id'       => 'centered:band',
                    'type'     => 'FRAME',
                    'name'     => 'Hero Band',
                    'width'    => 1440,
                    'height'   => 480,
                    'children' => array(
                        array('id' => 'centered:heading', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Centered canvas', 'fontSize' => 56),
                    ),
                ),
            ),
        ),
    ),
));
$centeredCanvasHtml = $fileContent($centeredCanvasResult, 'index.html');
$centeredCanvasCss = $fileContent($centeredCanvasResult, 'style.css');
$centeredCanvasRule = blocks_engine_figma_transformer_contract_css_rule($centeredCanvasCss, '.figma-node-centered-root-landing-page-1440');
$assert(str_contains($centeredCanvasRule, 'width:100%') && ! str_contains($centeredCanvasRule, 'max-width:1440px') && ! str_contains($centeredCanvasRule, 'margin-left:auto') && ! str_contains($centeredCanvasRule, 'margin-right:auto'), 'centered-canvas-root-fills-viewport-without-implicit-canvas-cap');
$assert(! str_contains($centeredCanvasHtml, '<nav class="figma-node-centered-root-landing-page-1440"') && ! str_contains($centeredCanvasHtml, '<header class="figma-node-centered-root-landing-page-1440"') && ! str_contains($centeredCanvasHtml, '<footer class="figma-node-centered-root-landing-page-1440"'), 'centered-canvas-root-not-landmark');

$freeformFlowResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Content Freeform Flow Fixture',
    'nodes' => array(
        array(
            'id'       => 'freeform-flow:root',
            'type'     => 'FRAME',
            'name'     => 'Featured Posts',
            'width'    => 800,
            'height'   => 360,
            'layout'   => array('freeform' => true),
            'children' => array(
                array('id' => 'freeform-flow:heading', 'type' => 'FRAME', 'name' => 'Heading With Separator', 'x' => 0, 'y' => 0, 'width' => 800, 'height' => 48, 'children' => array(
                    array('id' => 'freeform-flow:title', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Trending', 'fontSize' => 36),
                )),
                array('id' => 'freeform-flow:content', 'type' => 'FRAME', 'name' => 'Post Cards', 'x' => 0, 'y' => 0, 'width' => 800, 'height' => 312, 'children' => array(
                    array('id' => 'freeform-flow:card-title', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Post title', 'fontSize' => 24),
                )),
            ),
        ),
    ),
));
$freeformFlowCss = $fileContent($freeformFlowResult, 'style.css');
$assert(! preg_match('/\.figma-node-freeform-flow-heading-heading-with-separator\{[^}]*position:absolute/', $freeformFlowCss), 'content-freeform-heading-flows');
$assert(! preg_match('/\.figma-node-freeform-flow-content-post-cards\{[^}]*position:absolute/', $freeformFlowCss), 'content-freeform-content-flows');

$intrinsicCardResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Intrinsic Card Flow Fixture',
    'assets' => array(
        'intrinsic-card-image' => array('mime_type' => 'image/png', 'content' => 'intrinsic card image'),
        'featured-shell-image' => array('mime_type' => 'image/png', 'content' => 'featured shell image'),
    ),
    'nodes' => array(
        array(
            'id'         => 'intrinsic-card:section',
            'type'       => 'FRAME',
            'name'       => 'All updates',
            'width'      => 1216,
            'height'     => 663,
            'layoutMode' => 'VERTICAL',
            'children' => array(
                array(
                    'id'                   => 'intrinsic-card:query',
                    'type'                 => 'FRAME',
                    'name'                 => 'Query loop',
                    'width'                => 1216,
                    'height'               => 567,
                    'layoutMode'           => 'HORIZONTAL',
                    'layoutWrap'           => 'WRAP',
                    'primaryAxisSizingMode' => 'FIXED',
                    'children'             => array(
                        array(
                            'id'       => 'intrinsic-card:preview',
                            'type'     => 'INSTANCE',
                            'name'     => 'Preview',
                            'width'    => 376,
                            'height'   => 567,
                            'layout'   => array('freeform' => true),
                            'children' => array(
                                array(
                                    'id'         => 'intrinsic-card:image',
                                    'type'       => 'RECTANGLE',
                                    'name'       => 'Image',
                                    'x'          => 0,
                                    'y'          => 0,
                                    'width'      => 376,
                                    'height'     => 282,
                                    'fillPaints' => array(array('type' => 'IMAGE', 'imageRef' => 'intrinsic-card-image')),
                                ),
                                array(
                                    'id'                   => 'intrinsic-card:content',
                                    'type'                 => 'FRAME',
                                    'name'                 => 'Content',
                                    'x'                    => 0,
                                    'y'                    => 314,
                                    'width'                => 376,
                                    'height'               => 253,
                                    'layoutMode'           => 'VERTICAL',
                                    'primaryAxisSizingMode' => 'FIXED',
                                    'itemSpacing'          => 12,
                                    'children'             => array(
                                        array('id' => 'intrinsic-card:author', 'type' => 'TEXT', 'name' => 'Author', 'characters' => 'JANE', 'width' => 376, 'height' => 18, 'fontSize' => 14, 'lineHeightPx' => 18),
                                        array('id' => 'intrinsic-card:heading', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'A long card heading that wraps when the browser substitutes a wider font family', 'width' => 376, 'height' => 108, 'fontSize' => 36, 'lineHeightPx' => 36),
                                        array('id' => 'intrinsic-card:excerpt', 'type' => 'TEXT', 'name' => 'Excerpt', 'characters' => 'Supporting copy must move below the complete heading instead of overlapping it.', 'width' => 376, 'height' => 78, 'fontSize' => 18, 'lineHeightPx' => 26),
                                    ),
                                ),
                            ),
                        ),
                    ),
                ),
            ),
        ),
        array(
            'id'       => 'featured-shell:root',
            'type'     => 'INSTANCE',
            'name'     => 'Featured Posts',
            'width'    => 1216,
            'height'   => 558.5,
            'layout'   => array('freeform' => true),
            'children' => array(
                array(
                    'id'         => 'featured-shell:heading-band',
                    'type'       => 'FRAME',
                    'name'       => 'Heading with Separator',
                    'x'          => 0,
                    'y'          => 0,
                    'width'      => 1216,
                    'height'     => 48,
                    'layoutMode' => 'HORIZONTAL',
                    'children'   => array(
                        array('id' => 'featured-shell:label', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Trending', 'width' => 169, 'height' => 48, 'fontSize' => 48, 'lineHeightPx' => 57.6),
                    ),
                ),
                array(
                    'id'         => 'featured-shell:post-row',
                    'type'       => 'FRAME',
                    'name'       => 'Frame 16',
                    'x'          => 0,
                    'y'          => 80,
                    'width'      => 1216,
                    'height'     => 558.5,
                    'layoutMode' => 'HORIZONTAL',
                    'children'   => array(
                        array(
                            'id'         => 'featured-shell:post',
                            'type'       => 'FRAME',
                            'name'       => 'Featured Preview',
                            'width'      => 691,
                            'height'     => 558.5,
                            'layoutMode' => 'VERTICAL',
                            'children'   => array(
                                array('id' => 'featured-shell:image', 'type' => 'RECTANGLE', 'name' => 'Image', 'width' => 691, 'height' => 345.5, 'fillPaints' => array(array('type' => 'IMAGE', 'imageRef' => 'featured-shell-image'))),
                                array('id' => 'featured-shell:title', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'A Days of thunder lego set is coming', 'width' => 691, 'height' => 48, 'fontSize' => 48, 'lineHeightPx' => 57.6),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$intrinsicCardCss = $fileContent($intrinsicCardResult, 'style.css');
$assert(preg_match('/\.figma-node-intrinsic-card-preview-preview\{[^}]*min-height:567px[^}]*display:flex[^}]*flex-direction:column[^}]*gap:32px/', $intrinsicCardCss) === 1, 'intrinsic-card-freeform-bands-become-column-flow');
$assert(! preg_match('/\.figma-node-intrinsic-card-(?:image-image|content-content)\{[^}]*position:absolute/', $intrinsicCardCss), 'intrinsic-card-bands-avoid-absolute-positioning');
$assert(preg_match('/\.figma-node-intrinsic-card-content-content\{[^}]*min-height:253px/', $intrinsicCardCss) === 1, 'intrinsic-card-content-keeps-source-height-floor');
$assert(! preg_match('/\.figma-node-intrinsic-card-content-content\{[^}]*(?<!-)height:253px/', $intrinsicCardCss), 'intrinsic-card-content-drops-fixed-height');
$assert(preg_match('/\.figma-node-intrinsic-card-heading-heading\{[^}]*min-height:108px/', $intrinsicCardCss) === 1, 'intrinsic-card-heading-keeps-source-height-floor');
$assert(! preg_match('/\.figma-node-intrinsic-card-heading-heading\{[^}]*(?<!-)height:108px/', $intrinsicCardCss), 'intrinsic-card-heading-drops-fixed-height');
$assert(preg_match('/\.figma-node-intrinsic-card-excerpt-excerpt\{[^}]*min-height:78px/', $intrinsicCardCss) === 1, 'intrinsic-card-excerpt-keeps-source-height-floor');
$assert(preg_match('/\.figma-node-intrinsic-card-query-query-loop\{[^}]*min-height:567px/', $intrinsicCardCss) === 1, 'intrinsic-card-wrapping-query-keeps-intrinsic-height');
$assert(preg_match('/\.figma-node-intrinsic-card-section-all-updates\{[^}]*min-height:663px/', $intrinsicCardCss) === 1, 'intrinsic-card-section-propagates-intrinsic-height');
$assert(preg_match('/\.figma-node-featured-shell-root-featured-posts\{[^}]*min-height:558\.5px[^}]*display:flex[^}]*flex-direction:column[^}]*gap:32px/', $intrinsicCardCss) === 1, 'featured-shell-nested-media-bands-become-column-flow');
$assert(! preg_match('/\.figma-node-featured-shell-(?:heading-band-heading-with-separator|post-row-frame-16)\{[^}]*position:absolute/', $intrinsicCardCss), 'featured-shell-bands-avoid-absolute-positioning');
$assert(preg_match('/\.figma-node-featured-shell-post-row-frame-16\{[^}]*min-height:558\.5px/', $intrinsicCardCss) === 1, 'featured-shell-row-propagates-intrinsic-height');
$assert(preg_match('/\.figma-node-featured-shell-title-heading\{[^}]*min-height:48px[^}]*overflow-wrap:break-word[^}]*text-wrap:balance/', $intrinsicCardCss) === 1 && ! preg_match('/\.figma-node-featured-shell-title-heading\{[^}]*white-space:nowrap/', $intrinsicCardCss), 'featured-shell-long-heading-allows-fallback-wrap');

$fluidClonedBandResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Fluid Cloned Band Fixture',
    'nodes' => array(
        array(
            'id'       => 'fluid-band:page',
            'type'     => 'FRAME',
            'name'     => 'Page',
            'width'    => 1440,
            'height'   => 160,
            'children' => array(
                array(
                    'id'        => 'fluid-band:header',
                    'type'      => 'INSTANCE',
                    'name'      => 'Header',
                    'source_id' => 'component:header',
                    'width'     => 1440,
                    'height'    => 92,
                    'layout'    => array('freeform' => true),
                    'children'  => array(
                        array(
                            'id'       => 'fluid-band:nav-row',
                            'type'     => 'FRAME',
                            'name'     => 'Nav Row',
                            'x'        => 404,
                            'y'        => 24,
                            'width'    => 924,
                            'height'   => 44,
                            'layout'   => array('display' => 'flex', 'flex_direction' => 'row', 'grow' => 1),
                            'children' => array(
                                array('id' => 'fluid-band:nav', 'type' => 'FRAME', 'name' => 'Navigation', 'width' => 559, 'height' => 26, 'layout' => array('display' => 'flex', 'flex_direction' => 'row')),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$fluidClonedBandCss = $fileContent($fluidClonedBandResult, 'style.css');
$assert(str_contains($fluidClonedBandCss, '.figma-node-fluid-band-header-header{width:100%;height:92px;position:relative'), 'fluid-cloned-freeform-band-renders-full-width');
$assert(str_contains($fluidClonedBandCss, '.figma-node-fluid-band-nav-row-nav-row{width:auto;height:44px;position:absolute;left:404px;right:112px'), 'fluid-absolute-grow-child-uses-left-right-gutters');

// --- Decoded-but-dropped trio (coverage issue #328) ----------------------
// paragraphIndent, textAutoResize, and stackCounterSpacing are decoded by the
// Kiwi parser but were never read by the normalizer. These contracts assert the
// exact CSS the wiring now emits.

// paragraphIndent → CSS text-indent on the text style declarations.
$paragraphIndentResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Paragraph Indent',
    'nodes' => array(
        array(
            'id'         => 'pi:root',
            'type'       => 'FRAME',
            'name'       => 'Indent Root',
            'width'      => 400,
            'height'     => 200,
            'layoutMode' => 'VERTICAL',
            'children'   => array(
                array(
                    'id'              => 'pi:text',
                    'type'            => 'TEXT',
                    'name'            => 'Indented Copy',
                    'text'            => 'Indented paragraph',
                    'paragraphIndent' => 16,
                ),
            ),
        ),
    ),
));
$paragraphIndentCss = $fileContent($paragraphIndentResult, 'style.css');
$assert('success' === ($paragraphIndentResult['status'] ?? null), 'paragraph-indent-transform-success');
$assert(str_contains($paragraphIndentCss, 'text-indent:16px'), 'paragraph-indent-emits-text-indent');

// textAutoResize → content sizing. WIDTH_AND_HEIGHT hugs both axes; HEIGHT keeps
// the fixed width and lets the height hug content.
$textAutoResizeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Text Auto Resize',
    'nodes' => array(
        array(
            'id'         => 'tar:root',
            'type'       => 'FRAME',
            'name'       => 'Auto Resize Root',
            'width'      => 600,
            'height'     => 400,
            'layoutMode' => 'VERTICAL',
            'children'   => array(
                array(
                    'id'             => 'tar:hug',
                    'type'           => 'TEXT',
                    'name'           => 'Hug Copy',
                    'text'           => 'Hug both axes',
                    'width'          => 200,
                    'height'         => 50,
                    'textAutoResize' => 'WIDTH_AND_HEIGHT',
                ),
                array(
                    'id'             => 'tar:autoheight',
                    'type'           => 'TEXT',
                    'name'           => 'Auto Height Copy',
                    'text'           => 'Fixed width auto height',
                    'width'          => 180,
                    'height'         => 50,
                    'textAutoResize' => 'HEIGHT',
                ),
            ),
        ),
    ),
));
$textAutoResizeCss = $fileContent($textAutoResizeResult, 'style.css');
$assert('success' === ($textAutoResizeResult['status'] ?? null), 'text-auto-resize-transform-success');
$assert(str_contains($textAutoResizeCss, 'width:fit-content;height:fit-content'), 'text-auto-resize-width-and-height-hugs-both-axes');
$assert(! str_contains($textAutoResizeCss, 'width:200px'), 'text-auto-resize-width-and-height-omits-fixed-width');
$assert(str_contains($textAutoResizeCss, 'width:180px;height:fit-content'), 'text-auto-resize-height-keeps-fixed-width-auto-height');

// stackCounterSpacing → two-value CSS gap on a wrapping Auto Layout. The cross-
// axis (counter) spacing is the row gap and the main-axis spacing the column gap
// for a wrapping flex row.
$counterSpacingResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Counter Axis Spacing',
    'nodes' => array(
        array(
            'id'                  => 'cas:root',
            'type'                => 'FRAME',
            'name'                => 'Wrap Root',
            'width'               => 400,
            'height'              => 300,
            'stackMode'           => 'HORIZONTAL',
            'stackWrap'           => 'WRAP',
            'stackSpacing'        => 24,
            'stackCounterSpacing' => 12,
            'children'            => array(
                array('id' => 'cas:a', 'type' => 'RECTANGLE', 'name' => 'Tile A', 'width' => 100, 'height' => 80, 'fill' => array('r' => 1, 'g' => 0, 'b' => 0)),
                array('id' => 'cas:b', 'type' => 'RECTANGLE', 'name' => 'Tile B', 'width' => 100, 'height' => 80, 'fill' => array('r' => 0, 'g' => 1, 'b' => 0)),
            ),
        ),
    ),
));
$counterSpacingCss = $fileContent($counterSpacingResult, 'style.css');
$assert('success' === ($counterSpacingResult['status'] ?? null), 'counter-spacing-transform-success');
$assert(str_contains($counterSpacingCss, 'flex-wrap:wrap'), 'counter-spacing-wraps');
$assert(str_contains($counterSpacingCss, 'gap:12px 24px'), 'counter-spacing-emits-two-value-gap');
$assert(! str_contains($counterSpacingCss, 'gap:24px'), 'counter-spacing-not-single-value-gap');
