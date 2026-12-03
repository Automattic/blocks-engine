<?php

declare(strict_types=1);

require_once __DIR__ . '/../ComponentCloneEmissionContract.php';

blocks_engine_figma_transformer_run_component_clone_emission_contract($assert);

$resolvedInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Component Instance Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:button',
            'type'     => 'COMPONENT',
            'name'     => 'Button component',
            'key'      => 'button-key',
            'children' => array(
                array(
                    'id'         => 'component:button-label',
                    'type'       => 'TEXT',
                    'name'       => 'Button label',
                    'characters' => 'Default label',
                ),
            ),
        ),
        array(
            'id'          => 'instance:button',
            'type'        => 'INSTANCE',
            'name'        => 'Primary CTA',
            'componentId' => 'button-key',
            'overrides'   => array(
                array(
                    'nodeId'     => 'component:button-label',
                    'characters' => 'Buy now',
                ),
            ),
        ),
    ),
));

$resolvedInstanceHtml = $fileContent($resolvedInstanceResult, 'index.html');
$resolvedInstanceReport = $resolvedInstanceResult['source_reports']['figma']['scenegraph'] ?? array();

$assert(1 === ($resolvedInstanceReport['component_definition_count'] ?? null), 'component-definition-count');
$assert(1 === ($resolvedInstanceReport['instance_node_count'] ?? null), 'resolved-instance-counts-instance');
$assert(1 === ($resolvedInstanceReport['resolved_instance_count'] ?? null), 'resolved-instance-counts-resolved');
$assert(array() === ($resolvedInstanceReport['unresolved_component_references'] ?? null), 'resolved-instance-no-unresolved');
$assert(str_contains($resolvedInstanceHtml, 'data-figma-node-id="instance:button"'), 'resolved-instance-preserves-instance-id');
$assert(str_contains($resolvedInstanceHtml, 'Buy now'), 'resolved-instance-applies-text-override');

$guidOverrideInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'GUID Override Instance Fixture',
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 47, 'localID' => 25),
            'type'     => 'COMPONENT',
            'name'     => 'Menu item component',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 180, 'localID' => 6416),
                    'type'       => 'TEXT',
                    'name'       => 'Menu label',
                    'characters' => 'Default menu label',
                ),
            ),
        ),
        array(
            'id'         => 'instance:menu-item',
            'type'       => 'INSTANCE',
            'name'       => 'NewMenuItem',
            'symbolData' => array(
                'symbolID' => array('sessionID' => 47, 'localID' => 25),
                'symbolOverrides' => array(
                    array(
                        'guidPath' => array('guids' => array(array('sessionID' => 180, 'localID' => 6416))),
                        'textData' => array('characters' => 'Learn'),
                    ),
                ),
            ),
        ),
    ),
));
$guidOverrideInstanceHtml = $fileContent($guidOverrideInstanceResult, 'index.html');
$assert(str_contains($guidOverrideInstanceHtml, 'Learn'), 'guid-override-instance-applies-text');
$assert(str_contains($guidOverrideInstanceHtml, 'data-figma-node-id="instance:menu-item/180:6416"') && str_contains($guidOverrideInstanceHtml, '>Learn<'), 'guid-override-instance-replaces-default-text');

$nestedImageOverrideResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nested Image Override Fixture',
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 700, 'localID' => 1),
            'type'     => 'COMPONENT',
            'name'     => 'Image component',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 700, 'localID' => 2),
                    'type'       => 'RECTANGLE',
                    'name'       => 'Image',
                    'width'      => 100,
                    'height'     => 50,
                    'fillPaints' => array(array('type' => 'IMAGE', 'imageRef' => 'default-image')),
                ),
            ),
        ),
        array(
            'guid'     => array('sessionID' => 700, 'localID' => 3),
            'type'     => 'COMPONENT',
            'name'     => 'Preview component',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 700, 'localID' => 4),
                    'type'       => 'INSTANCE',
                    'name'       => 'Image slot',
                    'symbolData' => array('symbolID' => array('sessionID' => 700, 'localID' => 1)),
                ),
            ),
        ),
        array(
            'id'         => 'instance:preview',
            'type'       => 'INSTANCE',
            'name'       => 'Preview instance',
            'symbolData' => array(
                'symbolID' => array('sessionID' => 700, 'localID' => 3),
                'symbolOverrides' => array(
                    array(
                        'guidPath'   => array('guids' => array(array('sessionID' => 700, 'localID' => 4), array('sessionID' => 700, 'localID' => 2))),
                        'fillPaints' => array(
                            array('type' => 'IMAGE', 'imageRef' => 'default-image'),
                            array('type' => 'IMAGE', 'imageRef' => 'override-image'),
                        ),
                    ),
                ),
            ),
        ),
    ),
    'assets' => array(
        array('id' => 'default-image', 'content' => 'default'),
        array('id' => 'override-image', 'content' => 'override'),
    ),
));
$nestedImageOverrideCss = $fileContent($nestedImageOverrideResult, 'style.css');
$assert(str_contains($nestedImageOverrideCss, '.figma-node-instance-preview-700-4-700-2-image'), 'nested-image-override-emits-nested-image-node');
$assert(str_contains($nestedImageOverrideCss, 'background-image:url("assets/override-image.bin")'), 'nested-image-override-replaces-source-image-paint');
$assert(! str_contains($nestedImageOverrideCss, 'background-image:url("assets/override-image.bin"),url("assets/default-image.bin")'), 'nested-image-override-drops-stale-source-image-paint');

$styleBackedImageOverrideResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Style Backed Image Override Fixture',
    'nodes' => array(
        array(
            'guid'       => array('sessionID' => 701, 'localID' => 1),
            'type'       => 'RECTANGLE',
            'name'       => 'Image style source',
            'fillPaints' => array(array('type' => 'IMAGE', 'imageRef' => 'styled-default-image')),
        ),
        array(
            'guid'     => array('sessionID' => 701, 'localID' => 2),
            'type'     => 'COMPONENT',
            'name'     => 'Styled image component',
            'children' => array(
                array(
                    'guid'           => array('sessionID' => 701, 'localID' => 3),
                    'type'           => 'RECTANGLE',
                    'name'           => 'Styled image',
                    'width'          => 100,
                    'height'         => 50,
                    'styleIdForFill' => array('guid' => array('sessionID' => 701, 'localID' => 1)),
                ),
            ),
        ),
        array(
            'id'         => 'instance:styled-preview',
            'type'       => 'INSTANCE',
            'name'       => 'Styled preview instance',
            'symbolData' => array(
                'symbolID' => array('sessionID' => 701, 'localID' => 2),
                'symbolOverrides' => array(
                    array(
                        'guidPath'   => array('guids' => array(array('sessionID' => 701, 'localID' => 3))),
                        'fillPaints' => array(array('type' => 'IMAGE', 'imageRef' => 'styled-override-image')),
                    ),
                ),
            ),
        ),
    ),
    'assets' => array(
        array('id' => 'styled-default-image', 'content' => 'styled default'),
        array('id' => 'styled-override-image', 'content' => 'styled override'),
    ),
));
$styleBackedImageOverrideCss = $fileContent($styleBackedImageOverrideResult, 'style.css');
$assert(str_contains($styleBackedImageOverrideCss, 'background-image:url("assets/styled-override-image.bin")'), 'style-backed-image-override-replaces-style-image-paint');
$assert(! str_contains($styleBackedImageOverrideCss, 'styled-default-image.bin'), 'style-backed-image-override-drops-stale-style-image-paint');

$lateNestedInstanceSourceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'        => 'Late Nested Instance Source Fixture',
    'nodeChanges' => array(
        array('guid' => array('sessionID' => 1, 'localID' => 1), 'type' => 'FRAME', 'name' => 'Page'),
        array('guid' => array('sessionID' => 10, 'localID' => 1), 'type' => 'COMPONENT', 'name' => 'Inner component'),
        array(
            'guid'        => array('sessionID' => 10, 'localID' => 2),
            'parentIndex' => array('guid' => array('sessionID' => 10, 'localID' => 1)),
            'type'        => 'TEXT',
            'name'        => 'Inner text',
            'characters'  => 'Nested source content',
        ),
        array('guid' => array('sessionID' => 20, 'localID' => 1), 'type' => 'COMPONENT', 'name' => 'Outer component'),
        array(
            'guid'        => array('sessionID' => 100, 'localID' => 1),
            'parentIndex' => array('guid' => array('sessionID' => 1, 'localID' => 1)),
            'type'        => 'INSTANCE',
            'name'        => 'Outer instance',
            'symbolData'  => array('symbolID' => array('sessionID' => 20, 'localID' => 1)),
        ),
        array(
            'guid'        => array('sessionID' => 200, 'localID' => 1),
            'parentIndex' => array('guid' => array('sessionID' => 20, 'localID' => 1)),
            'type'        => 'INSTANCE',
            'name'        => 'Inner slot',
            'symbolData'  => array('symbolID' => array('sessionID' => 10, 'localID' => 1)),
        ),
    ),
));
$lateNestedInstanceSourceHtml = $fileContent($lateNestedInstanceSourceResult, 'index.html');
$assert(str_contains($lateNestedInstanceSourceHtml, 'Nested source content'), 'late-nested-instance-source-renders-descendants');
$assert(str_contains($lateNestedInstanceSourceHtml, 'data-figma-node-id="100:1/200:1/10:2"'), 'late-nested-instance-source-preserves-namespaced-descendant-id');

// Component-property (componentPropAssignments) text overrides (#329 / FSE Pilot).
//
// Figma binds per-instance text content through component properties rather than
// descendant node changes: each master text node carries componentPropRefs
// (componentPropNodeField: TEXT_DATA -> a property definition guid) and each instance
// carries componentPropAssignments (defID -> value.textValue.characters). Resolution
// must render each instance's assigned characters instead of the component master's
// placeholder default. This is the FSE Pilot "Post Title" repeated-placeholder bug:
// a Query Loop of Preview instances whose real post titles were dropped.
$componentPropTextResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Component Property Text Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:post-card',
            'type'     => 'COMPONENT',
            'name'     => 'Post card component',
            'key'      => 'post-card-key',
            'children' => array(
                array(
                    'id'         => 'component:post-heading',
                    'type'       => 'TEXT',
                    'name'       => 'Heading',
                    'characters' => 'Post Title',
                    // Heading characters are bound to component property 4166:1.
                    'componentPropRefs' => array(
                        array(
                            'defID'                  => array('sessionID' => 4166, 'localID' => 1),
                            'componentPropNodeField' => 'TEXT_DATA',
                        ),
                    ),
                ),
                array(
                    'id'         => 'component:post-excerpt',
                    'type'       => 'TEXT',
                    'name'       => 'Excerpt',
                    'characters' => 'Placeholder excerpt copy.',
                    'componentPropRefs' => array(
                        array(
                            'defID'                  => array('sessionID' => 4166, 'localID' => 2),
                            'componentPropNodeField' => 'TEXT_DATA',
                        ),
                    ),
                ),
            ),
        ),
        // Instance A assigns its own real heading + excerpt.
        array(
            'id'          => 'instance:card-a',
            'type'        => 'INSTANCE',
            'name'        => 'Preview A',
            'componentId' => 'post-card-key',
            'componentPropAssignments' => array(
                array(
                    'defID' => array('sessionID' => 4166, 'localID' => 1),
                    'value' => array('textValue' => array('characters' => 'Welcome to LEGO City')),
                ),
                array(
                    'defID' => array('sessionID' => 4166, 'localID' => 2),
                    'value' => array('textValue' => array('characters' => 'Bricks for everyone.')),
                ),
            ),
        ),
        // Instance B assigns a different real heading (varValue/textDataValue shape).
        array(
            'id'          => 'instance:card-b',
            'type'        => 'INSTANCE',
            'name'        => 'Preview B',
            'componentId' => 'post-card-key',
            'componentPropAssignments' => array(
                array(
                    'defID'    => array('sessionID' => 4166, 'localID' => 1),
                    'varValue' => array('value' => array('textDataValue' => array('characters' => 'Spaceship Set Review'))),
                ),
            ),
        ),
        // Instance C has no assignment: it must keep the component master default.
        array(
            'id'          => 'instance:card-c',
            'type'        => 'INSTANCE',
            'name'        => 'Preview C',
            'componentId' => 'post-card-key',
        ),
    ),
));
$componentPropTextHtml = $fileContent($componentPropTextResult, 'index.html');
$assert(str_contains($componentPropTextHtml, '>Welcome to LEGO City<'), 'component-prop-text-instance-a-heading');
$assert(str_contains($componentPropTextHtml, '>Bricks for everyone.<'), 'component-prop-text-instance-a-excerpt');
$assert(str_contains($componentPropTextHtml, '>Spaceship Set Review<'), 'component-prop-text-instance-b-heading');
// Each instance renders ITS OWN heading, not a shared master clone.
$assert(substr_count($componentPropTextHtml, 'Welcome to LEGO City') === 1 && substr_count($componentPropTextHtml, 'Spaceship Set Review') === 1, 'component-prop-text-distinct-per-instance');
// The placeholder default survives only on the component master definition (rendered
// top-level in this flat fixture) and on instance C which carries no assignment.
// Instances A and B, which DO assign the heading, no longer clone the placeholder.
$assert(substr_count($componentPropTextHtml, '>Post Title<') === 2, 'component-prop-text-default-only-without-assignment');
$assert(str_contains($componentPropTextHtml, 'data-figma-node-id="instance:card-c/component:post-heading"'), 'component-prop-text-no-override-preserves-default-node');

$componentPropVisibilityNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$componentPropVisibilityNormalized = $componentPropVisibilityNormalizer->normalize(array(
    'name'  => 'Component Property Visibility Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:search-input',
            'type'     => 'COMPONENT',
            'name'     => 'Search input component',
            'key'      => 'search-input-key',
            'children' => array(
                array(
                    'id'      => 'component:search-input/icon-wrapper',
                    'type'    => 'FRAME',
                    'name'    => 'Search icon wrapper',
                    'visible' => false,
                    'componentPropRefs' => array(
                        array(
                            'defID'                  => array('sessionID' => 4169, 'localID' => 36),
                            'componentPropNodeField' => 'VISIBLE',
                        ),
                    ),
                    'children' => array(
                        array(
                            'id'      => 'component:search-input/icon',
                            'type'    => 'VECTOR',
                            'name'    => 'Search icon',
                            'visible' => false,
                            'width'   => 12,
                            'height'  => 12,
                            'componentPropRefs' => array(
                                array(
                                    'defID'                  => array('sessionID' => 4169, 'localID' => 36),
                                    'componentPropNodeField' => 'VISIBLE',
                                ),
                            ),
                        ),
                    ),
                ),
            ),
        ),
        array(
            'id'          => 'instance:search-input',
            'type'        => 'INSTANCE',
            'name'        => 'Search input instance',
            'componentId' => 'search-input-key',
            'componentPropAssignments' => array(
                array(
                    'defID' => array('sessionID' => 4169, 'localID' => 36),
                    'value' => array('boolValue' => true),
                ),
            ),
        ),
    ),
));
$componentPropVisibilityInstance = $componentPropVisibilityNormalized['node_map']['instance:search-input'] ?? array();
$componentPropVisibilityWrapper = $componentPropVisibilityInstance['children'][0] ?? array();
$componentPropVisibilityIcon = is_array($componentPropVisibilityWrapper['children'][0] ?? null) ? $componentPropVisibilityWrapper['children'][0] : array();
$assert(true === ($componentPropVisibilityWrapper['visible'] ?? null), 'component-prop-visibility-shows-hidden-wrapper');
$assert(true === ($componentPropVisibilityIcon['visible'] ?? null), 'component-prop-visibility-shows-hidden-nested-icon');

$componentPropInstanceSwapNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$componentPropInstanceSwapNormalized = $componentPropInstanceSwapNormalizer->normalize(array(
    'name'  => 'Component Property Instance Swap Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:icon-default',
            'type'     => 'COMPONENT',
            'name'     => 'Default icon component',
            'key'      => 'default-icon-key',
            'children' => array(
                array('id' => 'component:icon-default/vector', 'type' => 'VECTOR', 'name' => 'Default icon vector', 'width' => 10, 'height' => 10, 'pathData' => 'M0 0H10V10Z'),
            ),
        ),
        array(
            'guid'     => array('sessionID' => 7001, 'localID' => 1),
            'type'     => 'COMPONENT',
            'name'     => 'Swapped icon component',
            'children' => array(
                array('guid' => array('sessionID' => 7001, 'localID' => 2), 'type' => 'TEXT', 'name' => 'Swapped icon label', 'characters' => 'Swapped icon'),
            ),
        ),
        array(
            'id'       => 'component:button-with-swap',
            'type'     => 'COMPONENT',
            'name'     => 'Button with swappable icon',
            'key'      => 'button-swap-key',
            'children' => array(
                array(
                    'id'          => 'component:button-with-swap/icon-slot',
                    'type'        => 'INSTANCE',
                    'name'        => 'Icon slot',
                    'componentId' => 'default-icon-key',
                    'width'       => 10,
                    'height'      => 10,
                    'componentPropRefs' => array(
                        array(
                            'defID'                  => array('sessionID' => 7001, 'localID' => 9),
                            'componentPropNodeField' => 'OVERRIDDEN_SYMBOL_ID',
                        ),
                    ),
                ),
            ),
        ),
        array(
            'id'          => 'instance:button-with-swap',
            'type'        => 'INSTANCE',
            'name'        => 'Button with swapped icon',
            'componentId' => 'button-swap-key',
            'componentPropAssignments' => array(
                array(
                    'defID' => array('sessionID' => 7001, 'localID' => 9),
                    'value' => array('guidValue' => array('sessionID' => 7001, 'localID' => 1)),
                ),
            ),
        ),
    ),
));
$componentPropInstanceSwap = $componentPropInstanceSwapNormalized['node_map']['instance:button-with-swap'] ?? array();
$componentPropInstanceSwapSlot = is_array($componentPropInstanceSwap['children'][0] ?? null) ? $componentPropInstanceSwap['children'][0] : array();
$componentPropInstanceSwapLabel = is_array($componentPropInstanceSwapSlot['children'][0] ?? null) ? $componentPropInstanceSwapSlot['children'][0] : array();
$assert('Swapped icon' === ($componentPropInstanceSwapLabel['characters'] ?? null), 'component-prop-instance-swap-replaces-default-component');
$assert('instance:button-with-swap/component:button-with-swap/icon-slot' === ($componentPropInstanceSwapSlot['id'] ?? null), 'component-prop-instance-swap-preserves-slot-id');

$nestedSymbolComponentPropNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$nestedSymbolComponentPropNormalized = $nestedSymbolComponentPropNormalizer->normalize(array(
    'name'  => 'Nested Symbol Component Property Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:nested-label',
            'type'     => 'COMPONENT',
            'name'     => 'Nested label source',
            'key'      => 'nested-label-key',
            'children' => array(
                array(
                    'id'         => 'component:nested-label/text',
                    'type'       => 'TEXT',
                    'name'       => 'Nested label text',
                    'characters' => 'Default nested label',
                    'componentPropRefs' => array(
                        array(
                            'defID'                  => array('sessionID' => 9002, 'localID' => 10),
                            'componentPropNodeField' => 'TEXT_DATA',
                        ),
                    ),
                ),
            ),
        ),
        array(
            'id'       => 'component:nested-shell',
            'type'     => 'COMPONENT',
            'name'     => 'Nested shell source',
            'key'      => 'nested-shell-key',
            'children' => array(
                array(
                    'guid'        => array('sessionID' => 9002, 'localID' => 20),
                    'type'        => 'INSTANCE',
                    'name'        => 'Nested label slot',
                    'componentId' => 'nested-label-key',
                ),
            ),
        ),
        array(
            'id'         => 'instance:nested-shell',
            'type'       => 'INSTANCE',
            'name'       => 'Nested shell instance',
            'componentId' => 'nested-shell-key',
            'symbolData' => array(
                'symbolOverrides' => array(
                    array(
                        'guidPath' => array('guids' => array(array('sessionID' => 9002, 'localID' => 20))),
                        'componentPropAssignments' => array(
                            array(
                                'defID' => array('sessionID' => 9002, 'localID' => 10),
                                'value' => array('textValue' => array('characters' => 'Assigned nested label')),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$nestedSymbolComponentPropInstance = $nestedSymbolComponentPropNormalized['node_map']['instance:nested-shell'] ?? array();
$nestedSymbolComponentPropSlot = is_array($nestedSymbolComponentPropInstance['children'][0] ?? null) ? $nestedSymbolComponentPropInstance['children'][0] : array();
$nestedSymbolComponentPropText = is_array($nestedSymbolComponentPropSlot['children'][0] ?? null) ? $nestedSymbolComponentPropSlot['children'][0] : array();
$assert('Assigned nested label' === ($nestedSymbolComponentPropText['figma_text']['characters'] ?? null), 'nested-symbol-component-prop-assignment-applies-text');
$assert('instance:nested-shell/9002:20/component:nested-label/text' === ($nestedSymbolComponentPropText['id'] ?? null), 'nested-symbol-component-prop-assignment-preserves-namespaced-target');

$instanceCloneNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$instanceCloneNormalized = $instanceCloneNormalizer->normalize(array(
    'name'  => 'Instance Clone Pattern Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:icon',
            'type'     => 'COMPONENT',
            'name'     => 'Icon source',
            'key'      => 'icon-key',
            'children' => array(
                array(
                    'id'     => 'component:icon/vector',
                    'type'   => 'VECTOR',
                    'name'   => 'Icon vector',
                    'width'  => 10,
                    'height' => 10,
                    'pathData' => 'M0 0H10V10Z',
                ),
            ),
        ),
        array(
            'id'       => 'component:button-with-icon',
            'type'     => 'COMPONENT',
            'name'     => 'Button source',
            'key'      => 'button-with-icon-key',
            'children' => array(
                array(
                    'id'          => 'component:button-with-icon/icon-slot',
                    'type'        => 'INSTANCE',
                    'name'        => 'Icon slot',
                    'componentId' => 'icon-key',
                    'width'       => 10,
                    'height'      => 10,
                ),
                array(
                    'id'         => 'component:button-with-icon/label',
                    'type'       => 'TEXT',
                    'name'       => 'Button label',
                    'characters' => 'Default CTA',
                    'componentPropRefs' => array(
                        array(
                            'defID'                  => array('sessionID' => 500, 'localID' => 1),
                            'componentPropNodeField' => 'TEXT_DATA',
                        ),
                    ),
                ),
                array(
                    'id'       => 'component:button-with-icon/badge',
                    'type'     => 'RECTANGLE',
                    'name'     => 'Badge',
                    'width'    => 20,
                    'height'   => 20,
                ),
            ),
        ),
        array(
            'id'          => 'instance:button-with-icon',
            'type'        => 'INSTANCE',
            'name'        => 'Button instance',
            'componentId' => 'button-with-icon-key',
            'x'           => 40,
            'y'           => 50,
            'width'       => 160,
            'height'      => 48,
            'componentPropAssignments' => array(
                array(
                    'defID' => array('sessionID' => 500, 'localID' => 1),
                    'value' => array('textValue' => array('characters' => 'Assigned CTA')),
                ),
            ),
            'overrides'   => array(
                array(
                    'nodeId'    => 'component:button-with-icon/label',
                    'characters' => 'Explicit CTA',
                ),
                array(
                    'nodeId'    => 'component:button-with-icon/badge',
                    'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 72, 'm10' => 0, 'm11' => 1, 'm12' => 14),
                ),
            ),
        ),
    ),
));
$instanceClone = $instanceCloneNormalized['node_map']['instance:button-with-icon'] ?? array();
$instanceCloneIcon = array();
$instanceCloneLabel = array();
$instanceCloneBadge = array();
foreach ( is_array($instanceClone['children'] ?? null) ? $instanceClone['children'] : array() as $child ) {
    if ( ! is_array($child) ) {
        continue;
    }
    if ( 'component:button-with-icon/icon-slot' === ($child['figma_component_source_id'] ?? null) ) {
        $instanceCloneIcon = $child;
    } elseif ( 'component:button-with-icon/label' === ($child['figma_component_source_id'] ?? null) ) {
        $instanceCloneLabel = $child;
    } elseif ( 'component:button-with-icon/badge' === ($child['figma_component_source_id'] ?? null) ) {
        $instanceCloneBadge = $child;
    }
}
$instanceCloneIconVector = $instanceCloneIcon['children'][0] ?? array();
$assert('instance:button-with-icon/component:button-with-icon/icon-slot' === ($instanceCloneIcon['id'] ?? null), 'instance-clone-retargets-refreshed-nested-instance-root');
$assert('component:button-with-icon/icon-slot' === ($instanceCloneIcon['figma_component_source_id'] ?? null), 'instance-clone-preserves-nested-instance-source-id');
$assert('instance:button-with-icon/component:button-with-icon/icon-slot/component:icon/vector' === ($instanceCloneIconVector['id'] ?? null), 'instance-clone-refreshes-nested-source-child');
$assert('Explicit CTA' === ($instanceCloneLabel['figma_text']['characters'] ?? null), 'instance-clone-explicit-text-override-beats-component-property');
$assert(true === ($instanceClone['layout']['freeform'] ?? null), 'instance-clone-transform-override-marks-root-freeform');
$assert(72.0 === ($instanceCloneBadge['box']['x'] ?? null) && 14.0 === ($instanceCloneBadge['box']['y'] ?? null), 'instance-clone-transform-override-preserves-geometry');

$fontAwesomeIconNameResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Font Awesome Icon Name Fixture',
    'nodes' => array(
        array(
            'id'       => 'text:sparkles',
            'type'     => 'TEXT',
            'name'     => 'sparkles',
            'textData' => array('characters' => 'sparkles'),
            'fontName' => array('family' => 'Font Awesome 7 Pro', 'style' => 'Solid', 'postscript' => 'FontAwesome7Pro-Solid'),
        ),
        array(
            'id'       => 'text:circle-check',
            'type'     => 'TEXT',
            'name'     => 'circle-check',
            'textData' => array('characters' => 'circle-check'),
            'fontName' => array('family' => 'Font Awesome 7 Pro', 'style' => 'Regular', 'postscript' => 'FontAwesome7Pro-Regular'),
        ),
    ),
));
$fontAwesomeIconNameHtml = $fileContent($fontAwesomeIconNameResult, 'index.html');
$assert(str_contains($fontAwesomeIconNameHtml, '✦') && ! str_contains($fontAwesomeIconNameHtml, '>sparkles<'), 'font-awesome-sparkles-name-fallback');
$assert(str_contains($fontAwesomeIconNameHtml, '✓') && ! str_contains($fontAwesomeIconNameHtml, '>circle-check<'), 'font-awesome-circle-check-name-fallback');

$componentPlaceholderTextResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Component Placeholder Text Fixture',
    'nodes' => array(
        array(
            'id'       => 'component:placeholder-button',
            'type'     => 'COMPONENT',
            'name'     => 'Placeholder button component',
            'key'      => 'placeholder-button-key',
            'children' => array(
                array(
                    'id'         => 'component:placeholder-button-label',
                    'type'       => 'TEXT',
                    'name'       => 'Button label',
                    'characters' => 'Button label',
                ),
            ),
        ),
        array(
            'id'          => 'instance:placeholder-button',
            'type'        => 'INSTANCE',
            'name'        => 'Button-color',
            'componentId' => 'placeholder-button-key',
        ),
    ),
), array('frame_id' => 'instance:placeholder-button'));
$componentPlaceholderTextHtml = $fileContent($componentPlaceholderTextResult, 'index.html');
$assert(1 === preg_match('/data-figma-node-id="instance:placeholder-button\/component:placeholder-button-label" data-figma-node-name="Button label"[^>]*><\/span>/', $componentPlaceholderTextHtml), 'component-placeholder-button-label-hidden');

$unresolvedInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Unresolved Component Instance Fixture',
    'nodes' => array(
        array(
            'id'            => 'instance:missing',
            'type'          => 'INSTANCE',
            'name'          => 'Missing component instance',
            'mainComponent' => array('id' => 'missing-component'),
        ),
    ),
));

$unresolvedInstanceHtml = $fileContent($unresolvedInstanceResult, 'index.html');
$unresolvedInstanceReport = $unresolvedInstanceResult['source_reports']['figma']['scenegraph'] ?? array();
$unresolvedInstanceDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $unresolvedInstanceResult['diagnostics'] ?? array()
);

$assert(0 === ($unresolvedInstanceReport['component_definition_count'] ?? null), 'unresolved-instance-component-definition-count');
$assert(1 === ($unresolvedInstanceReport['instance_node_count'] ?? null), 'unresolved-instance-counts-instance');
$assert(0 === ($unresolvedInstanceReport['resolved_instance_count'] ?? null), 'unresolved-instance-counts-resolved');
$assert('instance:missing' === ($unresolvedInstanceReport['unresolved_component_references'][0]['instance_id'] ?? null), 'unresolved-instance-report-instance-id');
$assert('missing-component' === ($unresolvedInstanceReport['unresolved_component_references'][0]['component_id'] ?? null), 'unresolved-instance-report-component-id');
$assert(str_contains($unresolvedInstanceHtml, 'data-figma-node-id="instance:missing"'), 'unresolved-instance-preserves-instance-id');
$assert(in_array('figma_instance_component_unresolved', $unresolvedInstanceDiagnosticCodes, true), 'unresolved-instance-diagnostic');

$symbolInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Symbol Instance Fixture',
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 18, 'localID' => 96),
            'type'     => 'SYMBOL',
            'name'     => 'Legacy Symbol Button',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 18, 'localID' => 97),
                    'type'       => 'TEXT',
                    'name'       => 'Symbol label',
                    'characters' => 'Symbol label',
                ),
            ),
        ),
        array(
            'id'         => 'instance:symbol-button',
            'type'       => 'INSTANCE',
            'name'       => 'Legacy Symbol Instance',
            'symbolData' => array('symbolID' => array('sessionID' => 18, 'localID' => 96)),
        ),
    ),
));
$symbolInstanceHtml = $fileContent($symbolInstanceResult, 'index.html');
$symbolInstanceReport = $symbolInstanceResult['source_reports']['figma']['scenegraph'] ?? array();
$symbolInstanceDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $symbolInstanceResult['diagnostics'] ?? array()
);
$assert(1 === ($symbolInstanceReport['component_definition_count'] ?? null), 'symbol-instance-definition-count');
$assert(1 === ($symbolInstanceReport['instance_node_count'] ?? null), 'symbol-instance-instance-count');
$assert(1 === ($symbolInstanceReport['resolved_instance_count'] ?? null), 'symbol-instance-resolved-count');
$assert(str_contains($symbolInstanceHtml, 'data-figma-node-id="instance:symbol-button"'), 'symbol-instance-preserves-instance-id');
$assert(str_contains($symbolInstanceHtml, 'Symbol label'), 'symbol-instance-renders-symbol-children');
$assert(! in_array('figma_instance_component_unresolved', $symbolInstanceDiagnosticCodes, true), 'symbol-instance-no-unresolved-diagnostic');

$limitedSymbolInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Limited Symbol Instance Fixture',
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 28, 'localID' => 96),
            'type'     => 'SYMBOL',
            'name'     => 'Limited Symbol Button',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 28, 'localID' => 97),
                    'type'       => 'TEXT',
                    'name'       => 'Limited Symbol label',
                    'characters' => 'Limited symbol label',
                ),
            ),
        ),
        array(
            'id'       => 'limited:frame',
            'type'     => 'FRAME',
            'name'     => 'Limited Frame',
            'children' => array(
                array(
                    'id'         => 'limited:instance',
                    'type'       => 'INSTANCE',
                    'name'       => 'Limited Symbol Instance',
                    'symbolData' => array('symbolID' => array('sessionID' => 28, 'localID' => 96)),
                ),
            ),
        ),
    ),
), array('frame_id' => 'limited:frame', 'max_nodes' => 2));
$limitedSymbolInstanceHtml = $fileContent($limitedSymbolInstanceResult, 'index.html');
$limitedSymbolInstanceReport = $limitedSymbolInstanceResult['source_reports']['figma']['scenegraph'] ?? array();
$limitedSymbolInstanceDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    $limitedSymbolInstanceResult['diagnostics'] ?? array()
);
$assert(1 === ($limitedSymbolInstanceReport['component_definition_count'] ?? null), 'limited-symbol-instance-definition-count');
$assert(1 === ($limitedSymbolInstanceReport['resolved_instance_count'] ?? null), 'limited-symbol-instance-resolved-count');
$assert(str_contains($limitedSymbolInstanceHtml, 'Limited symbol label'), 'limited-symbol-instance-renders-symbol-children');
$assert(! in_array('figma_instance_component_unresolved', $limitedSymbolInstanceDiagnosticCodes, true), 'limited-symbol-instance-no-unresolved-diagnostic');

$nestedSymbolInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Nested Symbol Instance Fixture',
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 30, 'localID' => 1),
            'type'     => 'SYMBOL',
            'name'     => 'Nested Button Symbol',
            'fillPaints' => array(array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 1, 'b' => 0))),
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 30, 'localID' => 2),
                    'type'       => 'TEXT',
                    'name'       => 'Nested Button Label',
                    'characters' => 'Default nested label',
                ),
            ),
        ),
        array(
            'id'       => 'nested:root',
            'type'     => 'FRAME',
            'name'     => 'Nested root',
            'children' => array(
                array(
                    'id'         => 'nested:instance',
                    'type'       => 'INSTANCE',
                    'name'       => 'Nested Button Instance',
                    'fillPaints' => array(array('type' => 'SOLID', 'color' => array('r' => 1, 'g' => 0, 'b' => 0))),
                    'symbolData' => array(
                        'symbolID' => array('sessionID' => 30, 'localID' => 1),
                        'symbolOverrides' => array(
                            array(
                                'guidPath' => array('guids' => array(array('sessionID' => 30, 'localID' => 2))),
                                'textData' => array('characters' => 'Nested override label'),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$nestedSymbolInstanceHtml = $fileContent($nestedSymbolInstanceResult, 'index.html');
$nestedSymbolInstanceCss = $fileContent($nestedSymbolInstanceResult, 'style.css');
$nestedSymbolInstanceReport = $nestedSymbolInstanceResult['source_reports']['figma']['scenegraph'] ?? array();
$assert(1 === ($nestedSymbolInstanceReport['resolved_instance_count'] ?? null), 'nested-symbol-instance-resolved-count');
$assert(str_contains($nestedSymbolInstanceHtml, 'data-figma-node-id="nested:instance"'), 'nested-symbol-instance-preserves-instance-id');
$assert(str_contains($nestedSymbolInstanceHtml, 'Nested override label'), 'nested-symbol-instance-applies-symbol-text-override');
$assert(str_contains($nestedSymbolInstanceCss, '.figma-node-nested-instance-nested-button-instance{') && str_contains($nestedSymbolInstanceCss, 'background:#ff0000'), 'nested-symbol-instance-keeps-instance-fill');

$derivedSymbolInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Derived Symbol Overrides Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 40, 'localID' => 1),
            'type'     => 'SYMBOL',
            'name'     => 'Derived Symbol',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 40, 'localID' => 2),
                    'type'       => 'TEXT',
                    'name'       => 'Derived Label',
                    'characters' => 'Default',
                    'width'      => 40,
                    'height'     => 12,
                ),
                array(
                    'guid'         => array('sessionID' => 40, 'localID' => 3),
                    'type'         => 'VECTOR',
                    'name'         => 'Derived Icon',
                    'width'        => 5,
                    'height'       => 5,
                    'fillGeometry' => array(array('commandsBlob' => 0)),
                ),
            ),
        ),
        array(
            'id'                => 'derived:instance',
            'type'              => 'INSTANCE',
            'name'              => 'Derived Instance',
            'symbolData'        => array(
                'symbolID' => array('sessionID' => 40, 'localID' => 1),
                'symbolOverrides' => array(
                    array(
                        'guidPath' => array('guids' => array(array('sessionID' => 40, 'localID' => 2))),
                        'textData' => array('characters' => 'Override'),
                    ),
                ),
            ),
            'derivedSymbolData' => array(
                array(
                    'guidPath'        => array('guids' => array(array('sessionID' => 40, 'localID' => 2))),
                    'size'            => array('x' => 90, 'y' => 24),
                    'transform'       => array('m00' => 1, 'm01' => 0, 'm02' => 12, 'm10' => 0, 'm11' => 1, 'm12' => 6),
                    'derivedTextData' => array('layoutSize' => array('x' => 90, 'y' => 24)),
                ),
                array(
                    'guidPath'      => array('guids' => array(array('sessionID' => 40, 'localID' => 3))),
                    'transform'     => array('m00' => 1, 'm01' => 0, 'm02' => 110, 'm10' => 0, 'm11' => 1, 'm12' => 10),
                    'fillGeometry'  => array(array('commandsBlob' => 0)),
                ),
            ),
        ),
    ),
));
$derivedSymbolInstanceHtml = $fileContent($derivedSymbolInstanceResult, 'index.html');
$derivedSymbolInstanceCss = $fileContent($derivedSymbolInstanceResult, 'style.css');
$assert(str_contains($derivedSymbolInstanceHtml, 'data-figma-node-id="derived:instance/40:2"'), 'derived-symbol-instance-label-namespaced');
$assert(str_contains($derivedSymbolInstanceHtml, 'Override'), 'derived-symbol-instance-text-override');
$assert(str_contains($derivedSymbolInstanceHtml, 'data-figma-node-id="derived:instance/40:3"'), 'derived-symbol-instance-icon-namespaced');
$assert(str_contains($derivedSymbolInstanceHtml, 'd="M0 0L10 0 10 10Z"'), 'derived-symbol-instance-icon-geometry');
$assert(! str_contains($derivedSymbolInstanceHtml, '<g transform="scale'), 'derived-symbol-instance-icon-avoids-stale-scale');
$assert(str_contains($derivedSymbolInstanceCss, '.figma-node-derived-instance-40-2-derived-label{width:90px;height:24px;position:absolute;left:12px;top:6px'), 'derived-symbol-instance-label-size-position');
$assert(str_contains($derivedSymbolInstanceCss, '.figma-node-derived-instance-40-3-derived-icon{width:10px;height:10px;position:absolute;left:110px;top:10px'), 'derived-symbol-instance-icon-size-position');

$derivedSymbolStructInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Derived Symbol Struct Overrides Fixture',
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 43, 'localID' => 1),
            'type'     => 'SYMBOL',
            'name'     => 'Derived Symbol Struct',
            'children' => array(
                array(
                    'guid'       => array('sessionID' => 43, 'localID' => 2),
                    'type'       => 'TEXT',
                    'name'       => 'Struct Label',
                    'characters' => 'Default Struct',
                    'width'      => 80,
                    'height'     => 20,
                ),
            ),
        ),
        array(
            'id'                => 'derived-struct:instance',
            'type'              => 'INSTANCE',
            'name'              => 'Derived Struct Instance',
            'symbolData'        => array(
                'symbolID' => array('sessionID' => 43, 'localID' => 1),
            ),
            'derivedSymbolData' => array(
                'symbolID' => array('guid' => array('sessionID' => 43, 'localID' => 1)),
                'symbolOverrides' => array(
                    array(
                        'guidPath' => array('guids' => array(array('sessionID' => 43, 'localID' => 2))),
                        'textData' => array('characters' => 'Struct override'),
                    ),
                ),
                'uniformScaleFactor' => 1.0,
            ),
        ),
    ),
));
$derivedSymbolStructInstanceHtml = $fileContent($derivedSymbolStructInstanceResult, 'index.html');
$assert(str_contains($derivedSymbolStructInstanceHtml, 'Struct override'), 'derived-symbol-struct-instance-text-override');
$assert(str_contains($derivedSymbolStructInstanceHtml, 'data-figma-node-id="derived-struct:instance/43:2"'), 'derived-symbol-struct-instance-label-namespaced');

$derivedSymbolPathOverrideResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Derived Symbol Path Override Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'guid'     => array('sessionID' => 42, 'localID' => 1),
            'type'     => 'SYMBOL',
            'name'     => 'Path Matched Symbol',
            'children' => array(
                array(
                    'id'       => 'left',
                    'type'     => 'FRAME',
                    'name'     => 'Left Branch',
                    'children' => array(
                        array(
                            'id'     => 'left/shared',
                            'type'   => 'VECTOR',
                            'name'   => 'Shared Leaf',
                            'width'  => 5,
                            'height' => 5,
                        ),
                    ),
                ),
                array(
                    'id'       => 'right',
                    'type'     => 'FRAME',
                    'name'     => 'Right Branch',
                    'children' => array(
                        array(
                            'id'     => 'right/shared',
                            'type'   => 'VECTOR',
                            'name'   => 'Shared Leaf',
                            'width'  => 5,
                            'height' => 5,
                        ),
                    ),
                ),
            ),
        ),
        array(
            'id'         => 'path-match:instance',
            'type'       => 'INSTANCE',
            'name'       => 'Path Matched Instance',
            'symbolData' => array(
                'symbolID' => array('sessionID' => 42, 'localID' => 1),
            ),
            'derivedSymbolData' => array(
                array(
                    'guidPath'       => array('guids' => array('left', 'shared')),
                    'size'           => array('x' => 10, 'y' => 10),
                    'transform'      => array('m00' => 1, 'm01' => 0, 'm02' => 7, 'm10' => 0, 'm11' => 1, 'm12' => 8),
                    'fillGeometry'   => array(array('commandsBlob' => 0)),
                    'strokeGeometry' => array(array('commandsBlob' => 0)),
                ),
            ),
        ),
    ),
));
$derivedSymbolPathOverrideHtml = $fileContent($derivedSymbolPathOverrideResult, 'index.html');
$derivedSymbolPathOverrideCss = $fileContent($derivedSymbolPathOverrideResult, 'style.css');
$assert(str_contains($derivedSymbolPathOverrideHtml, 'data-figma-node-id="path-match:instance/left/shared"'), 'derived-symbol-path-override-left-leaf-namespaced');
$assert(str_contains($derivedSymbolPathOverrideHtml, 'data-figma-node-id="path-match:instance/right/shared"'), 'derived-symbol-path-override-right-leaf-namespaced');
$assert(str_contains($derivedSymbolPathOverrideHtml, 'd="M0 0L10 0 10 10Z"'), 'derived-symbol-path-override-left-geometry');
$assert(str_contains($derivedSymbolPathOverrideCss, '.figma-node-path-match-instance-left-shared-shared-leaf{width:10px;height:10px;position:absolute;left:7px;top:8px'), 'derived-symbol-path-override-left-size-position');
$assert(str_contains($derivedSymbolPathOverrideCss, '.shared-leaf{width:5px;height:5px}') && ! str_contains($derivedSymbolPathOverrideCss, '.figma-node-path-match-instance-right-shared-shared-leaf{width:10px;height:10px'), 'derived-symbol-path-override-does-not-bleed-to-sibling-leaf');

$kiwiStackOverrideInstanceResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Kiwi Stack Override Fixture',
    'nodes' => array(
        array(
            'guid'      => array('sessionID' => 41, 'localID' => 1),
            'type'      => 'SYMBOL',
            'name'      => 'Kiwi Layout Symbol',
            'stackMode' => 'HORIZONTAL',
            'width'     => 400,
            'height'    => 120,
            'children'  => array(
                array(
                    'guid'   => array('sessionID' => 41, 'localID' => 2),
                    'type'   => 'FRAME',
                    'name'   => 'Override Card',
                    'stackMode' => 'HORIZONTAL',
                    'width'  => 80,
                    'height' => 40,
                ),
                array(
                    'guid'   => array('sessionID' => 41, 'localID' => 3),
                    'type'   => 'FRAME',
                    'name'   => 'Override Badge',
                    'width'  => 50,
                    'height' => 20,
                ),
            ),
        ),
        array(
            'id'         => 'kiwi-stack-override:instance',
            'type'       => 'INSTANCE',
            'name'       => 'Kiwi Stack Override Instance',
            'symbolData' => array(
                'symbolID' => array('sessionID' => 41, 'localID' => 1),
                'symbolOverrides' => array(
                    array(
                        'guidPath'              => array('guids' => array(array('sessionID' => 41, 'localID' => 2))),
                        'stackChildPrimaryGrow' => 1,
                        'stackChildAlignSelf'   => 'STRETCH',
                    ),
                    array(
                        'guidPath'         => array('guids' => array(array('sessionID' => 41, 'localID' => 3))),
                        'stackPositioning' => 'ABSOLUTE',
                        'transform'        => array('m00' => 1, 'm01' => 0, 'm02' => 24, 'm10' => 0, 'm11' => 1, 'm12' => 16),
                    ),
                ),
            ),
            'derivedSymbolData' => array(
                array(
                    'guidPath'            => array('guids' => array(array('sessionID' => 41, 'localID' => 2))),
                    'stackPrimarySizing'  => 'RESIZE_TO_FIT',
                    'stackCounterSizing'  => 'FIXED',
                    'stackChildAlignSelf' => 'STRETCH',
                ),
            ),
        ),
    ),
));
$kiwiStackOverrideInstanceCss = $fileContent($kiwiStackOverrideInstanceResult, 'style.css');
$kiwiStackOverrideResolverDiagnostics = array();
$kiwiStackOverrideResolverFields = ( new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\InstanceResolver() )->normalizeInstanceOverrides(array(
    'symbolData' => array(
        'symbolOverrides' => array(
            array(
                'guidPath'              => array('guids' => array(array('sessionID' => 41, 'localID' => 2))),
                'stackPrimarySizing'    => 'RESIZE_TO_FIT',
                'stackCounterSizing'    => 'FIXED',
                'stackChildPrimaryGrow' => 1,
            ),
        ),
    ),
    'derivedSymbolData' => array(
        array(
            'guidPath'            => array('guids' => array(array('sessionID' => 41, 'localID' => 2))),
            'stackPositioning'    => 'ABSOLUTE',
            'stackChildAlignSelf' => 'STRETCH',
        ),
    ),
), 'kiwi-stack-override:instance', $kiwiStackOverrideResolverDiagnostics);
$assert('RESIZE_TO_FIT' === ($kiwiStackOverrideResolverFields['41:2']['stackPrimarySizing'] ?? null), 'kiwi-stack-symbol-override-normalizes-primary-sizing');
$assert('FIXED' === ($kiwiStackOverrideResolverFields['41:2']['stackCounterSizing'] ?? null), 'kiwi-stack-symbol-override-normalizes-counter-sizing');
$assert(1 === ($kiwiStackOverrideResolverFields['41:2']['stackChildPrimaryGrow'] ?? null), 'kiwi-stack-symbol-override-normalizes-child-grow');
$assert('ABSOLUTE' === ($kiwiStackOverrideResolverFields['41:2']['stackPositioning'] ?? null), 'kiwi-stack-symbol-override-normalizes-positioning');
$assert('STRETCH' === ($kiwiStackOverrideResolverFields['41:2']['stackChildAlignSelf'] ?? null), 'kiwi-stack-symbol-override-normalizes-align-self');
$assert(str_contains($kiwiStackOverrideInstanceCss, '.figma-node-kiwi-stack-override-instance-41-2-override-card{width:80px;height:40px;position:absolute;display:flex;flex-direction:row;flex-grow:1;align-self:stretch}'), 'kiwi-stack-symbol-override-preserves-grow-align');
$assert(str_contains($kiwiStackOverrideInstanceCss, '.figma-node-kiwi-stack-override-instance-41-3-override-badge{width:50px;height:20px;position:absolute;left:24px;top:16px}'), 'kiwi-stack-symbol-override-preserves-positioning');

// OVERRIDDEN INSTANCE CHILD CANVAS-GLOBAL COORDINATE BUG (#xxx).
//
// When an instance resolves a component and an override carries a positional
// `transform`, the m02/m12 values are canvas-global (absolute) coordinates —
// NOT parent-local offsets. A page frame at canvas x=12000 y=0 containing a
// Footer instance should resolve the Logo child's override transform m02=12120
// as CSS left:120px (= 12120 - 12000), NOT left:12120px (the raw canvas value).
//
// Before the fix, normalizeOverriddenInstanceChild stamped bare x/y from m02/m12
// onto the child, which normalizeLayoutBox then mislabeled coordinate_space='local',
// causing positionOffset() to emit the raw canvas value verbatim instead of
// subtracting the containing-block origin.
//
// The instance must have NO pre-populated children so that resolveInstances clones
// them from the component and runs applyInstanceOverridesToChildren, which is the
// code path that calls normalizeOverriddenInstanceChild.
$canvasGlobalOverrideResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Canvas-Global Override Coordinate Fixture',
    'nodes' => array(
        // Component master: Logo child has NO absoluteBoundingBox — only width/height.
        // The instance override will supply a canvas-global transform (m02=12120).
        // Without the fix, normalizeLayoutBox picks up the stamped bare x/y and labels
        // them coordinate_space='local', causing positionOffset() to emit 12120px verbatim.
        array(
            'id'       => 'cgoc:component',
            'type'     => 'COMPONENT',
            'name'     => 'Footer component',
            'key'      => 'footer-key',
            'absoluteBoundingBox' => array('x' => 12000, 'y' => 700, 'width' => 1440, 'height' => 200),
            'children' => array(
                array(
                    'id'    => 'cgoc:logo',
                    'type'  => 'RECTANGLE',
                    'name'  => 'Logo',
                    // No absoluteBoundingBox — the override transform is the only position source.
                    'width' => 160,
                    'height' => 60,
                ),
            ),
        ),
        // Page frame at canvas offset x=12000, containing the footer instance.
        // The instance has NO children — resolution will clone them from the component.
        array(
            'id'                  => 'cgoc:page',
            'type'                => 'FRAME',
            'name'                => 'Page',
            'absoluteBoundingBox' => array('x' => 12000, 'y' => 0, 'width' => 1440, 'height' => 900),
            'children'            => array(
                array(
                    'id'          => 'cgoc:instance',
                    'type'        => 'INSTANCE',
                    'name'        => 'Footer',
                    'componentId' => 'footer-key',
                    'absoluteBoundingBox' => array('x' => 12000, 'y' => 700, 'width' => 1440, 'height' => 200),
                    // Override: the Logo child's transform carries a canvas-global position
                    // (m02=12120 is an absolute canvas X). This mimics the FSE Pilot .fig
                    // pattern where m02=13842 leaked through as CSS left:13842px.
                    'overrides'   => array(
                        array(
                            'nodeId'    => 'cgoc:logo',
                            'transform' => array('m00' => 1, 'm01' => 0, 'm02' => 12120, 'm10' => 0, 'm11' => 1, 'm12' => 860),
                        ),
                    ),
                    // No 'children' key — instance resolution clones from the component.
                ),
            ),
        ),
    ),
), array('frame_id' => 'cgoc:page'));
$canvasGlobalOverrideCss = $fileContent($canvasGlobalOverrideResult, 'style.css');
// The Logo node's CSS left must be page-relative (120px), NOT the raw canvas value (12120px).
// A value >= 1440 (canvas width) proves the bug: the raw canvas coordinate leaked through.
// The namespaced class is "cgoc-instance-cgoc-logo-logo" (instanceId/childId).
preg_match('/figma-node-cgoc-instance-cgoc-logo[^{]*\{[^}]*left:([\d.]+)px/', $canvasGlobalOverrideCss, $canvasGlobalLogoLeft);
$canvasGlobalLogoLeftPx = isset($canvasGlobalLogoLeft[1]) ? (float) $canvasGlobalLogoLeft[1] : -1.0;
$assert($canvasGlobalLogoLeftPx >= 0.0 && $canvasGlobalLogoLeftPx < 1440.0, 'overridden-instance-child-canvas-global-transform-localizes-x');

// Header-like logo wrappers often contain a single vector/boolean mark whose
// visual box is smaller than the wrapper. Keep that nested visual primitive
// positioned against the wrapper instead of letting normal flow pin it to 0,0.
$insetLogoVectorResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Inset Logo Vector Fixture',
    'nodes' => array(
        array(
            'id'       => 'ilv:page',
            'type'     => 'FRAME',
            'name'     => 'Page',
            'width'    => 500,
            'height'   => 120,
            'children' => array(
                array(
                    'id'       => 'ilv:logo',
                    'type'     => 'INSTANCE',
                    'name'     => 'Logo',
                    'x'        => 20,
                    'y'        => 20,
                    'width'    => 228,
                    'height'   => 35,
                    'children' => array(
                        array(
                            'id'           => 'ilv:mark',
                            'type'         => 'BOOLEAN_OPERATION',
                            'name'         => 'Union',
                            'x'            => 0,
                            'y'            => 0,
                            'width'        => 227.682,
                            'height'       => 30,
                            'fillGeometry' => array(array('path' => 'M0 0L227.682 0L227.682 30L0 30Z', 'windingRule' => 'NONZERO')),
                            'fills'        => array(array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1))),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$insetLogoVectorCss = $fileContent($insetLogoVectorResult, 'style.css');
$assert(str_contains($insetLogoVectorCss, '.figma-node-ilv-logo-logo{width:228px;height:35px;position:absolute;left:20px;top:20px'), 'inset-logo-wrapper-remains-positioned');
$assert(str_contains($insetLogoVectorCss, '.figma-node-ilv-mark-union{width:227.682px;height:30px;position:absolute;left:calc(50% - 113.841px);top:calc(50% - 15px)'), 'inset-logo-vector-centers-within-wrapper');

// Kiwi relativeTransformBounds carries parent-local layer geometry used by mixed
// logo/title components. If normalization drops those local x/y bounds, cloned
// instances emit every child at the implicit 0,0 position and the mark overlaps
// the leading title text in every header/footer/newsletter placement.
$kiwiLogoTitleCompositionResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Kiwi Logo Title Composition Fixture',
    'nodes' => array(
        array(
            'id'       => 'klt:logo-source',
            'type'     => 'COMPONENT',
            'name'     => 'Logo title source',
            'key'      => 'klt-logo-key',
            'width'    => 180,
            'height'   => 32,
            'children' => array(
                array(
                    'id'                      => 'klt:mark',
                    'type'                    => 'BOOLEAN_OPERATION',
                    'name'                    => 'Lego head mark',
                    'relativeTransformBounds' => array('x' => 0, 'y' => 4, 'width' => 24, 'height' => 24),
                    'fillGeometry'            => array(array('path' => 'M0 0L24 0L24 24L0 24Z', 'windingRule' => 'NONZERO')),
                    'fills'                   => array(array('type' => 'SOLID', 'color' => array('r' => 1, 'g' => 0.84, 'b' => 0, 'a' => 1))),
                ),
                array(
                    'id'                      => 'klt:title',
                    'type'                    => 'TEXT',
                    'name'                    => 'The Baseplate title',
                    'characters'              => 'The Baseplate',
                    'relativeTransformBounds' => array('x' => 32, 'y' => 0, 'width' => 148, 'height' => 32),
                    'fontSize'                => 24,
                ),
            ),
        ),
        array('id' => 'klt:header-logo', 'type' => 'INSTANCE', 'name' => 'Header logo', 'componentId' => 'klt:logo-source', 'x' => 32, 'y' => 24, 'width' => 180, 'height' => 32),
        array('id' => 'klt:footer-logo', 'type' => 'INSTANCE', 'name' => 'Footer logo', 'componentId' => 'klt:logo-source', 'x' => 32, 'y' => 160, 'width' => 180, 'height' => 32),
        array('id' => 'klt:newsletter-logo', 'type' => 'INSTANCE', 'name' => 'Newsletter logo', 'componentId' => 'klt:logo-source', 'x' => 360, 'y' => 160, 'width' => 180, 'height' => 32),
    ),
));
$kiwiLogoTitleCompositionHtml = $fileContent($kiwiLogoTitleCompositionResult, 'index.html');
$kiwiLogoTitleCompositionCss = $fileContent($kiwiLogoTitleCompositionResult, 'style.css');
$assert(str_contains($kiwiLogoTitleCompositionCss, '.lego-head-mark{width:24px;height:24px;position:absolute;left:0px;top:4px'), 'kiwi-logo-title-mark-keeps-relative-bounds');
$assert(str_contains($kiwiLogoTitleCompositionCss, '.the-baseplate-title{width:148px;height:32px;position:absolute;left:32px;top:0px'), 'kiwi-logo-title-text-keeps-relative-bounds');
$assert(str_contains($kiwiLogoTitleCompositionHtml, 'data-figma-node-id="klt:header-logo/klt:title"'), 'kiwi-logo-title-header-instance-renders-title');
$assert(str_contains($kiwiLogoTitleCompositionHtml, 'data-figma-node-id="klt:footer-logo/klt:title"'), 'kiwi-logo-title-footer-instance-renders-title');
$assert(str_contains($kiwiLogoTitleCompositionHtml, 'data-figma-node-id="klt:newsletter-logo/klt:title"'), 'kiwi-logo-title-newsletter-instance-renders-title');

$componentPlaceholderLabelResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Component Placeholder Label Fixture',
    'nodes' => array(
        array(
            'id'       => 'placeholder:instance',
            'type'     => 'FRAME',
            'name'     => 'Heading instance',
            'width'    => 320,
            'height'   => 120,
            'children' => array(
                array(
                    'id'         => 'placeholder:instance/label',
                    'type'       => 'TEXT',
                    'name'       => 'Label',
                    'characters' => 'Label',
                ),
                array(
                    'id'         => 'placeholder:instance/title',
                    'type'       => 'TEXT',
                    'name'       => 'Title',
                    'characters' => 'Actual section title',
                ),
            ),
        ),
    ),
));
$componentPlaceholderLabelHtml = $fileContent($componentPlaceholderLabelResult, 'index.html');
$assert(! str_contains($componentPlaceholderLabelHtml, '>Label<'), 'component-placeholder-label-text-suppressed');
$assert(str_contains($componentPlaceholderLabelHtml, 'Actual section title'), 'component-placeholder-label-keeps-real-text');
