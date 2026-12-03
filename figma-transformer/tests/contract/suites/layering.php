<?php

declare(strict_types=1);

require_once __DIR__ . '/../StackingContextPolicyContract.php';
require_once __DIR__ . '/../ChildEmissionOrderContract.php';

blocks_engine_figma_transformer_run_stacking_context_policy_contract($assert);

blocks_engine_figma_transformer_run_child_emission_order_contract($assert);

$decorativeUnderlayResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Decorative Underlay Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'         => 'underlay:parent',
            'type'       => 'FRAME',
            'name'       => 'Flex Hero',
            'width'      => 1000,
            'height'     => 600,
            'layoutMode' => 'HORIZONTAL',
            'children'   => array(
                array(
                    'id'       => 'underlay:art',
                    'type'     => 'FRAME',
                    'name'     => 'Decorative Art',
                    'x'        => 40,
                    'y'        => -50,
                    'width'    => 900,
                    'height'   => 700,
                    'children' => array(
                        array(
                            'id'           => 'underlay:vector',
                            'type'         => 'VECTOR',
                            'name'         => 'Arc',
                            'width'        => 900,
                            'height'       => 700,
                            'fillGeometry' => array(array('commandsBlob' => 0)),
                        ),
                    ),
                ),
                array(
                    'id'       => 'underlay:copy',
                    'type'     => 'FRAME',
                    'name'     => 'Copy Stack',
                    'width'    => 320,
                    'height'   => 120,
                    'children' => array(
                        array(
                            'id'       => 'underlay:title',
                            'type'     => 'TEXT',
                            'name'     => 'Hero title',
                            'text'     => 'Content stays above art',
                            'fontSize' => 32,
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$decorativeUnderlayCss = $fileContent($decorativeUnderlayResult, 'style.css');
$decorativeUnderlayDiagnostics = $decorativeUnderlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$decorativeUnderlayLayout = $decorativeUnderlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout'] ?? array();
$decorativeUnderlayArt = $findVisualNode($decorativeUnderlayResult, 'underlay:art');
$decorativeUnderlayVector = $findVisualNode($decorativeUnderlayResult, 'underlay:vector');
$assert(str_contains($decorativeUnderlayCss, '.figma-node-underlay-parent-flex-hero{width:1000px;height:600px;position:relative;isolation:isolate;display:flex;flex-direction:row}'), 'decorative-underlay-parent-relative');
$assert(str_contains($decorativeUnderlayCss, '.figma-node-underlay-art-decorative-art{width:900px;height:700px;position:absolute;left:40px;top:-50px;z-index:0;pointer-events:none}'), 'decorative-underlay-absolute');
$assert(str_contains($decorativeUnderlayCss, '.figma-node-underlay-copy-copy-stack{width:320px;height:120px;position:relative;z-index:1;flex-shrink:0}'), 'decorative-underlay-content-stacks-above');
$assert(array('x' => 40.0, 'y' => -50.0, 'width' => 900.0, 'height' => 700.0) === ($decorativeUnderlayArt['rect'] ?? null), 'decorative-underlay-visual-map-includes-css-offset');
$assert(array('x' => 40.0, 'y' => -50.0, 'width' => 900.0, 'height' => 700.0) === ($decorativeUnderlayVector['rect'] ?? null), 'decorative-underlay-child-visual-map-inherits-css-offset');
$assert(0 === ($decorativeUnderlayLayout['large_absolute_offset_count'] ?? null), 'decorative-underlay-not-large-absolute-offset');
$assert(1 === ($decorativeUnderlayDiagnostics['count'] ?? null), 'decorative-underlay-diagnostics-count');
$assert(array(
    'node_id'       => 'underlay:art',
    'name'          => 'Decorative Art',
    'parent_id'     => 'underlay:parent',
    'parent_name'   => 'Flex Hero',
    'width'         => 900,
    'height'        => 700,
    'parent_width'  => 1000,
    'parent_height' => 600,
) === ($decorativeUnderlayDiagnostics['nodes'][0] ?? null), 'decorative-underlay-diagnostics-node-entry');

$absoluteDecorativeUnderlayResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Absolute Decorative Underlay Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'                  => 'abs-underlay:parent',
            'type'                => 'FRAME',
            'name'                => 'Footer row',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 600, 'height' => 120),
            'layoutMode'          => 'HORIZONTAL',
            'children'            => array(
                array(
                    'id'                  => 'abs-underlay:bg',
                    'type'                => 'RECTANGLE',
                    'name'                => 'Background plate',
                    'absoluteBoundingBox' => array('x' => -20, 'y' => -30, 'width' => 660, 'height' => 180),
                    'layoutPositioning'   => 'ABSOLUTE',
                    'fill'                => array('r' => 0.02, 'g' => 0.04, 'b' => 0.08),
                    'fillGeometry'        => array(array('commandsBlob' => 0)),
                ),
                array(
                    'id'       => 'abs-underlay:copy',
                    'type'     => 'TEXT',
                    'name'     => 'Footer copy',
                    'text'     => 'Footer text stays clickable',
                    'fontSize' => 16,
                ),
            ),
        ),
    ),
));
$absoluteDecorativeUnderlayCss = $fileContent($absoluteDecorativeUnderlayResult, 'style.css');
$absoluteDecorativeUnderlays = $absoluteDecorativeUnderlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$assert(str_contains($absoluteDecorativeUnderlayCss, '.figma-node-abs-underlay-parent-footer-row{width:600px;height:120px;position:relative;isolation:isolate;display:flex;flex-direction:row}'), 'absolute-decorative-underlay-parent-relative');
$assert(str_contains($absoluteDecorativeUnderlayCss, '.figma-node-abs-underlay-bg-background-plate{width:660px;height:180px;position:absolute;left:0px;top:0px;z-index:0;pointer-events:none;background:#050a14}'), 'absolute-decorative-underlay-gets-underlay-z-index');
$assert(str_contains($absoluteDecorativeUnderlayCss, '.figma-node-abs-underlay-copy-footer-copy{position:relative;z-index:1;font-size:16px;flex-shrink:0}'), 'absolute-decorative-underlay-flow-text-stacks-above');
$assert(1 === ($absoluteDecorativeUnderlays['count'] ?? null), 'absolute-decorative-underlay-diagnostic-count');

$freeformDecorativeOverlayResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Freeform Decorative Overlay Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'freeform-overlay:section',
            'type'     => 'FRAME',
            'name'     => 'Services hero',
            'width'    => 1200,
            'height'   => 520,
            'children' => array(
                array(
                    'id'           => 'freeform-overlay:band',
                    'type'         => 'RECTANGLE',
                    'name'         => 'Diagonal decorative band',
                    'x'            => -120,
                    'y'            => 20,
                    'width'        => 1440,
                    'height'       => 360,
                    'rotation'     => -8,
                    'fill'         => array('r' => 0.90, 'g' => 0.94, 'b' => 0.98),
                    'fillGeometry' => array(array('commandsBlob' => 0)),
                ),
                array(
                    'id'       => 'freeform-overlay:copy',
                    'type'     => 'TEXT',
                    'name'     => 'Hero headline',
                    'x'        => 80,
                    'y'        => 120,
                    'width'    => 620,
                    'height'   => 120,
                    'text'     => 'Services content stays above decorative bands',
                    'fontSize' => 48,
                ),
                array(
                    'id'       => 'freeform-overlay:button',
                    'type'     => 'TEXT',
                    'name'     => 'Hero CTA',
                    'x'        => 80,
                    'y'        => 280,
                    'width'    => 180,
                    'height'   => 42,
                    'text'     => 'Book a visit',
                    'fontSize' => 18,
                ),
            ),
        ),
    ),
));
$freeformDecorativeOverlayCss = $fileContent($freeformDecorativeOverlayResult, 'style.css');
$freeformDecorativeOverlayUnderlays = $freeformDecorativeOverlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $freeformDecorativeOverlayCss, '.figma-node-freeform-overlay-section-services-hero', array('position:relative', 'isolation:isolate'), 'freeform-decorative-overlay-parent-isolated');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $freeformDecorativeOverlayCss, '.figma-node-freeform-overlay-band-diagonal-decorative-band', array('position:absolute', 'left:-120px', 'top:20px', 'z-index:1', 'pointer-events:none'), 'freeform-decorative-overlay-band-underlay');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $freeformDecorativeOverlayCss, '.figma-node-freeform-overlay-copy-hero-headline', array('position:absolute', 'left:80px', 'top:120px', 'z-index:2'), 'freeform-decorative-overlay-text-above');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $freeformDecorativeOverlayCss, '.figma-node-freeform-overlay-button-hero-cta', array('position:absolute', 'left:80px', 'top:280px', 'z-index:3'), 'freeform-decorative-overlay-cta-above');
$assert(1 === ($freeformDecorativeOverlayUnderlays['count'] ?? null), 'freeform-decorative-overlay-underlay-diagnostic-count');

$timelineScaffoldUnderlayResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Timeline Scaffold Underlay Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'       => 'timeline-scaffold:section',
            'type'     => 'FRAME',
            'name'     => 'Treatment timeline',
            'width'    => 900,
            'height'   => 680,
            'children' => array(
                array(
                    'id'       => 'timeline-scaffold:rail',
                    'type'     => 'GROUP',
                    'name'     => 'Vertical line and dots',
                    'x'        => 88,
                    'y'        => 40,
                    'width'    => 32,
                    'height'   => 560,
                    'children' => array(
                        array(
                            'id'           => 'timeline-scaffold:line',
                            'type'         => 'RECTANGLE',
                            'name'         => 'Timeline vertical line',
                            'x'            => 15,
                            'y'            => 0,
                            'width'        => 2,
                            'height'       => 560,
                            'fill'         => array('r' => 0.78, 'g' => 0.82, 'b' => 0.88),
                            'fillGeometry' => array(array('commandsBlob' => 0)),
                        ),
                        array(
                            'id'           => 'timeline-scaffold:dot-1',
                            'type'         => 'ELLIPSE',
                            'name'         => 'Timeline dot 1',
                            'x'            => 0,
                            'y'            => 70,
                            'width'        => 32,
                            'height'       => 32,
                            'fill'         => array('r' => 0.20, 'g' => 0.40, 'b' => 0.68),
                            'fillGeometry' => array(array('commandsBlob' => 0)),
                        ),
                        array(
                            'id'           => 'timeline-scaffold:dot-2',
                            'type'         => 'ELLIPSE',
                            'name'         => 'Timeline dot 2',
                            'x'            => 0,
                            'y'            => 300,
                            'width'        => 32,
                            'height'       => 32,
                            'fill'         => array('r' => 0.20, 'g' => 0.40, 'b' => 0.68),
                            'fillGeometry' => array(array('commandsBlob' => 0)),
                        ),
                    ),
                ),
                array(
                    'id'       => 'timeline-scaffold:step-1',
                    'type'     => 'TEXT',
                    'name'     => 'Consultation step',
                    'x'        => 80,
                    'y'        => 84,
                    'width'    => 640,
                    'height'   => 80,
                    'text'     => 'Consultation and treatment plan',
                    'fontSize' => 24,
                ),
                array(
                    'id'       => 'timeline-scaffold:step-2',
                    'type'     => 'TEXT',
                    'name'     => 'Follow up step',
                    'x'        => 80,
                    'y'        => 314,
                    'width'    => 640,
                    'height'   => 80,
                    'text'     => 'Follow up and maintenance',
                    'fontSize' => 24,
                ),
            ),
        ),
    ),
));
$timelineScaffoldUnderlayCss = $fileContent($timelineScaffoldUnderlayResult, 'style.css');
$timelineScaffoldUnderlays = $timelineScaffoldUnderlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $timelineScaffoldUnderlayCss, '.figma-node-timeline-scaffold-section-treatment-timeline', array('position:relative', 'isolation:isolate'), 'timeline-scaffold-parent-isolated');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $timelineScaffoldUnderlayCss, '.figma-node-timeline-scaffold-rail-vertical-line-and-dots', array('position:absolute', 'left:88px', 'top:40px', 'z-index:1', 'pointer-events:none'), 'timeline-scaffold-rail-underlay');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $timelineScaffoldUnderlayCss, '.figma-node-timeline-scaffold-step-1-consultation-step', array('position:absolute', 'left:80px', 'top:84px', 'z-index:2'), 'timeline-scaffold-step-1-above');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $timelineScaffoldUnderlayCss, '.figma-node-timeline-scaffold-step-2-follow-up-step', array('position:absolute', 'left:80px', 'top:314px', 'z-index:3'), 'timeline-scaffold-step-2-above');
$assert(1 === ($timelineScaffoldUnderlays['count'] ?? null), 'timeline-scaffold-underlay-diagnostic-count');

$fseFooterUnderlayResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'FSE Footer Underlay Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'                  => 'fse-footer:row',
            'type'                => 'FRAME',
            'name'                => 'Frame 19',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 352, 'width' => 1440, 'height' => 131),
            'layoutMode'          => 'HORIZONTAL',
            'primaryAxisAlignItems' => 'SPACE_BETWEEN',
            'counterAxisAlignItems' => 'CENTER',
            'paddingTop'          => 48,
            'paddingRight'        => 112,
            'paddingBottom'       => 48,
            'paddingLeft'         => 112,
            'children'            => array(
                array(
                    'id'                  => 'fse-footer:bg',
                    'type'                => 'RECTANGLE',
                    'name'                => 'Rectangle 3',
                    'absoluteBoundingBox' => array('x' => 0, 'y' => 288, 'width' => 1440, 'height' => 195),
                    'layoutPositioning'   => 'ABSOLUTE',
                    'constraints'         => array('horizontal' => 'LEFT', 'vertical' => 'TOP_BOTTOM'),
                    'fill'                => array('r' => 0.85, 'g' => 0.85, 'b' => 0.85),
                ),
                array(
                    'id'       => 'fse-footer:logo',
                    'type'     => 'FRAME',
                    'name'     => 'Logo',
                    'width'    => 228,
                    'height'   => 35,
                    'children' => array(
                        array(
                            'id'           => 'fse-footer:logo-mark',
                            'type'         => 'VECTOR',
                            'name'         => 'Union',
                            'width'        => 228,
                            'height'       => 35,
                            'fillGeometry' => array(array('commandsBlob' => 0)),
                        ),
                    ),
                ),
                array(
                    'id'         => 'fse-footer:links',
                    'type'       => 'FRAME',
                    'name'       => 'Frame 29',
                    'width'      => 265,
                    'height'     => 26,
                    'layoutMode' => 'HORIZONTAL',
                    'children'   => array(
                        array('id' => 'fse-footer:about', 'type' => 'TEXT', 'name' => 'Footer text', 'text' => 'About', 'fontSize' => 16),
                        array('id' => 'fse-footer:contact', 'type' => 'TEXT', 'name' => 'Footer text', 'text' => 'Contact', 'fontSize' => 16),
                    ),
                ),
                array('id' => 'fse-footer:powered', 'type' => 'TEXT', 'name' => 'Footer text', 'text' => 'Proudly powered by WordPress.com', 'fontSize' => 16),
            ),
        ),
    ),
));
$fseFooterUnderlayCss = $fileContent($fseFooterUnderlayResult, 'style.css');
$fseFooterUnderlays = $fseFooterUnderlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$fseFooterRowRule = blocks_engine_figma_transformer_contract_css_rule($fseFooterUnderlayCss, '.figma-node-fse-footer-row-frame-19');
$assert(str_contains($fseFooterRowRule, 'width:100%') && ! str_contains($fseFooterRowRule, 'max-width:1440px') && str_contains($fseFooterRowRule, 'height:131px') && str_contains($fseFooterRowRule, 'position:relative') && str_contains($fseFooterRowRule, 'padding-right:clamp(24px,calc((100% - 1216px) / 2),112px)') && str_contains($fseFooterRowRule, 'padding-left:clamp(24px,calc((100% - 1216px) / 2),112px)'), 'fse-footer-row-relative');
$assert(str_contains($fseFooterUnderlayCss, '.figma-node-fse-footer-bg-rectangle-3{width:1440px;height:195px;position:absolute;left:0px;top:-64px;bottom:0px;z-index:0;pointer-events:none;background:#d9d9d9}'), 'fse-footer-background-underlay-protected');
$assert(str_contains($fseFooterUnderlayCss, '.figma-node-fse-footer-logo-logo{width:228px;height:35px;position:relative;z-index:1;flex-shrink:0}'), 'fse-footer-logo-stacks-above-underlay');
$assert(str_contains($fseFooterUnderlayCss, '.figma-node-fse-footer-links-frame-29{width:265px;height:26px;position:relative;z-index:1;display:flex;flex-direction:row;flex-shrink:0}'), 'fse-footer-link-row-stacks-above-underlay');
$assert(1 === ($fseFooterUnderlays['count'] ?? null), 'fse-footer-underlay-diagnostic-count');

$newsletterFooterStackResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Newsletter Footer Stack Fixture',
    'nodes' => array(
        array(
            'id'       => 'newsletter-stack:footer',
            'type'     => 'FRAME',
            'name'     => 'Footer',
            'width'    => 1440,
            'height'   => 483,
            'children' => array(
                array(
                    'id'       => 'newsletter-stack:card',
                    'type'     => 'FRAME',
                    'name'     => 'Newsletter Signup',
                    'x'        => 112,
                    'y'        => 0,
                    'width'    => 1216,
                    'height'   => 352,
                    'children' => array(
                        array('id' => 'newsletter-stack:headline', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Join the dispatch', 'fontSize' => 40),
                    ),
                ),
                array(
                    'id'         => 'newsletter-stack:row',
                    'type'       => 'FRAME',
                    'name'       => 'Footer Links',
                    'x'          => 0,
                    'y'          => 352,
                    'width'      => 1440,
                    'height'     => 131,
                    'layoutMode' => 'HORIZONTAL',
                    'children'   => array(
                        array('id' => 'newsletter-stack:bg', 'type' => 'RECTANGLE', 'name' => 'Rectangle 3', 'x' => 0, 'y' => -64, 'width' => 1440, 'height' => 195, 'layoutPositioning' => 'ABSOLUTE', 'fill' => array('r' => 1, 'g' => 0.811764717, 'b' => 0)),
                        array('id' => 'newsletter-stack:legal', 'type' => 'TEXT', 'name' => 'Footer text', 'characters' => 'Footer links', 'fontSize' => 16),
                    ),
                ),
            ),
        ),
    ),
));
$newsletterFooterStackCss = $fileContent($newsletterFooterStackResult, 'style.css');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $newsletterFooterStackCss, '.figma-node-newsletter-stack-card-newsletter-signup', array('position:absolute', 'z-index:2'), 'newsletter-footer-card-stacks-above-protruding-underlay');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $newsletterFooterStackCss, '.figma-node-newsletter-stack-row-footer-links', array('position:absolute', 'z-index:1'), 'newsletter-footer-row-underlay-stack-contained');
blocks_engine_figma_transformer_contract_assert_css_rule_contains($assert, $newsletterFooterStackCss, '.figma-node-newsletter-stack-bg-rectangle-3', array('top:-64px', 'z-index:0', 'pointer-events:none'), 'newsletter-footer-protruding-underlay-protected');

$yellowForegroundOverlapResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Yellow Foreground Overlap Fixture',
    'nodes' => array(
        array(
            'id'         => 'paint-style:kiwi-yellow',
            'type'       => 'RECTANGLE',
            'name'       => 'Kiwi Yellow paint style',
            'styleType'  => 'FILL',
            'fillPaints' => array(array('type' => 'SOLID', 'color' => array('r' => 1, 'g' => 0.811764717, 'b' => 0, 'a' => 1))),
        ),
        array(
            'id'         => 'yellow-overlap:parent',
            'type'       => 'FRAME',
            'name'       => 'Featured overlap row',
            'width'      => 1000,
            'height'     => 600,
            'layoutMode' => 'HORIZONTAL',
            'children'   => array(
                array(
                    'id'       => 'yellow-overlap:title',
                    'type'     => 'TEXT',
                    'name'     => 'Featured title',
                    'text'     => 'Featured copy stays behind accent',
                    'fontSize' => 32,
                ),
                array(
                    'id'             => 'yellow-overlap:accent',
                    'type'           => 'FRAME',
                    'name'           => 'Yellow overlap accent',
                    'width'          => 900,
                    'height'         => 520,
                    'styleIdForFill' => 'paint-style:kiwi-yellow',
                    'fillPaints'     => array(array('type' => 'SOLID', 'color' => array('r' => 1, 'g' => 1, 'b' => 1, 'a' => 1))),
                    'fillGeometry'   => array(array('path' => 'M 0 0 L 900 0 L 900 520 L 0 520 Z', 'windingRule' => 'NONZERO')),
                ),
            ),
        ),
    ),
));
$yellowForegroundOverlapCss = $fileContent($yellowForegroundOverlapResult, 'style.css');
$yellowForegroundOverlapUnderlays = $yellowForegroundOverlapResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$yellowForegroundOverlapDiagnostics = array_values(array_filter(
    $yellowForegroundOverlapResult['diagnostics'] ?? array(),
    static fn (array $diagnostic): bool => 'figma_local_style_paint_conflict' === ($diagnostic['code'] ?? null)
));
$assert(str_contains($yellowForegroundOverlapCss, '.figma-node-yellow-overlap-accent-yellow-overlap-accent{width:900px;height:520px;background:#ffcf00;flex-shrink:0}'), 'yellow-overlap-style-paint-resolves-without-underlay');
$assert(! str_contains($yellowForegroundOverlapCss, '.figma-node-yellow-overlap-accent-yellow-overlap-accent{width:900px;height:520px;position:absolute'), 'yellow-overlap-foreground-not-decorative-underlay');
$assert(0 === ($yellowForegroundOverlapUnderlays['count'] ?? null), 'yellow-overlap-foreground-underlay-diagnostic-count');
$assert('style' === ($yellowForegroundOverlapDiagnostics[0]['context']['precedence'] ?? null), 'yellow-overlap-style-fill-conflict-diagnostic-precedence');

$multiPageFseFooterUnderlayResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'   => 'Multi Page FSE Footer Underlay Fixture',
    'assets' => array(
        array(
            'id'        => 'asset:rectangle-name-collision',
            'name'      => 'Rectangle 3',
            'content'   => 'asset-content',
            'mime_type' => 'image/png',
        ),
    ),
    'nodes'  => array(
        array(
            'id'       => 'multi-fse:canvas',
            'type'     => 'CANVAS',
            'name'     => 'Site',
            'children' => array(
                array(
                    'id'       => 'multi-fse:home',
                    'type'     => 'FRAME',
                    'name'     => 'Home Desktop',
                    'width'    => 1440,
                    'height'   => 600,
                    'children' => array(
                        array(
                            'id'                    => 'multi-fse:row',
                            'type'                  => 'FRAME',
                            'name'                  => 'Frame 19',
                            'absoluteBoundingBox'   => array('x' => 0, 'y' => 352, 'width' => 1440, 'height' => 131),
                            'layoutMode'            => 'HORIZONTAL',
                            'primaryAxisAlignItems' => 'SPACE_BETWEEN',
                            'counterAxisAlignItems' => 'CENTER',
                            'paddingTop'            => 48,
                            'paddingRight'          => 112,
                            'paddingBottom'         => 48,
                            'paddingLeft'           => 112,
                            'children'              => array(
                                array(
                                    'id'                  => 'multi-fse:bg',
                                    'type'                => 'RECTANGLE',
                                    'name'                => 'Rectangle 3',
                                    'absoluteBoundingBox' => array('x' => 0, 'y' => 288, 'width' => 1440, 'height' => 195),
                                    'layoutPositioning'   => 'ABSOLUTE',
                                    'constraints'         => array('horizontal' => 'LEFT', 'vertical' => 'TOP_BOTTOM'),
                                    'fill'                => array('r' => 0.85, 'g' => 0.85, 'b' => 0.85),
                                ),
                                array('id' => 'multi-fse:logo', 'type' => 'VECTOR', 'name' => 'Logo', 'width' => 228, 'height' => 35, 'fillGeometry' => array(array('commandsBlob' => 0))),
                                array('id' => 'multi-fse:about', 'type' => 'TEXT', 'name' => 'Footer text', 'text' => 'About', 'fontSize' => 16),
                                array('id' => 'multi-fse:powered', 'type' => 'TEXT', 'name' => 'Footer text', 'text' => 'Proudly powered by WordPress.com', 'fontSize' => 16),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
), array('multi_page' => true, 'frame_ids' => array('multi-fse:home'), 'entry_frame_id' => 'multi-fse:home'));
$multiPageFseFooterUnderlayCss = $fileContent($multiPageFseFooterUnderlayResult, 'style.css');
$multiPageFseFooterUnderlays = $multiPageFseFooterUnderlayResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$assert(str_contains($multiPageFseFooterUnderlayCss, '.figma-node-multi-fse-bg-rectangle-3{') && str_contains($multiPageFseFooterUnderlayCss, 'z-index:0;pointer-events:none'), 'multi-page-fse-footer-background-underlay-protected-with-asset-name-collision');
$assert(1 === ($multiPageFseFooterUnderlays['count'] ?? null), 'multi-page-fse-footer-underlay-diagnostic-count');

$absoluteTextContentGuardResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Absolute Text Content Guard Fixture',
    'nodes' => array(
        array(
            'id'                  => 'abs-textguard:parent',
            'type'                => 'FRAME',
            'name'                => 'Footer row',
            'absoluteBoundingBox' => array('x' => 0, 'y' => 0, 'width' => 600, 'height' => 120),
            'layoutMode'          => 'HORIZONTAL',
            'children'            => array(
                array(
                    'id'                  => 'abs-textguard:callout',
                    'type'                => 'TEXT',
                    'name'                => 'Absolute callout',
                    'absoluteBoundingBox' => array('x' => -20, 'y' => -30, 'width' => 660, 'height' => 180),
                    'layoutPositioning'   => 'ABSOLUTE',
                    'text'                => 'Real absolute content',
                ),
                array('id' => 'abs-textguard:sibling', 'type' => 'TEXT', 'name' => 'Sibling copy', 'text' => 'Sibling'),
            ),
        ),
    ),
));
$absoluteTextContentGuardCss = $fileContent($absoluteTextContentGuardResult, 'style.css');
$absoluteTextContentGuardUnderlays = $absoluteTextContentGuardResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$assert(str_contains($absoluteTextContentGuardCss, '.figma-node-abs-textguard-callout-absolute-callout{width:660px;height:180px;position:absolute;left:0px;top:0px;flex-shrink:0}'), 'absolute-text-content-remains-absolute-content');
$assert(! str_contains($absoluteTextContentGuardCss, '.figma-node-abs-textguard-callout-absolute-callout{width:660px;height:180px;position:absolute;left:0px;top:0px;z-index:0;pointer-events:none}'), 'absolute-text-content-not-hidden-as-underlay');
$assert(0 === ($absoluteTextContentGuardUnderlays['count'] ?? null), 'absolute-text-content-not-decorative-underlay-diagnostic');

$contentCardResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Content Card Fixture',
    'nodes' => array(
        array(
            'id'         => 'card:parent',
            'type'       => 'FRAME',
            'name'       => 'Card Parent',
            'width'      => 1000,
            'height'     => 600,
            'layoutMode' => 'HORIZONTAL',
            'children'   => array(
                array(
                    'id'       => 'card:large',
                    'type'     => 'FRAME',
                    'name'     => 'Large Content Card',
                    'width'    => 850,
                    'height'   => 520,
                    'children' => array(
                        array('id' => 'card:title', 'type' => 'TEXT', 'name' => 'Card title', 'text' => 'Real content'),
                    ),
                ),
                array('id' => 'card:sibling', 'type' => 'TEXT', 'name' => 'Sibling copy', 'text' => 'Sibling'),
            ),
        ),
    ),
));
$contentCardCss = $fileContent($contentCardResult, 'style.css');
$contentCardUnderlays = $contentCardResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$assert(str_contains($contentCardCss, '.figma-node-card-large-large-content-card{width:850px;height:520px;flex-shrink:0}'), 'large-content-card-remains-flex-child');
$assert(0 === ($contentCardUnderlays['count'] ?? null), 'large-content-card-not-decorative-underlay-diagnostic');

$imageUnderlayGuardResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'   => 'Image Underlay Guard Fixture',
    'assets' => array(
        'guard-image' => array(
            'name'      => 'Guard Image',
            'mime_type' => 'image/svg+xml',
            'content'   => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"></svg>',
        ),
    ),
    'nodes'  => array(
        array(
            'id'         => 'imageguard:parent',
            'type'       => 'FRAME',
            'name'       => 'Image Parent',
            'width'      => 1000,
            'height'     => 600,
            'layoutMode' => 'HORIZONTAL',
            'children'   => array(
                array(
                    'id'       => 'imageguard:photo',
                    'type'     => 'RECTANGLE',
                    'name'     => 'Large Photo',
                    'width'    => 900,
                    'height'   => 520,
                    'asset_id' => 'guard-image',
                ),
                array('id' => 'imageguard:title', 'type' => 'TEXT', 'name' => 'Hero title', 'text' => 'Photo should stay in flow'),
            ),
        ),
    ),
));
$imageUnderlayGuardCss = $fileContent($imageUnderlayGuardResult, 'style.css');
$imageUnderlayGuardUnderlays = $imageUnderlayGuardResult['source_reports']['figma']['html']['transform_diagnostics']['layout']['decorative_underlays'] ?? array();
$assert(str_contains($imageUnderlayGuardCss, '.figma-node-imageguard-photo-large-photo{width:900px;height:520px;background-image:url("assets/guard-image.svg");background-size:cover;background-position:center;flex-shrink:0}'), 'image-backed-child-remains-flex-child');
$assert(0 === ($imageUnderlayGuardUnderlays['count'] ?? null), 'image-backed-child-not-decorative-underlay-diagnostic');

$clippedDecorativeResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Clipped Decorative Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'           => 'clip:parent',
            'type'         => 'FRAME',
            'name'         => 'Clipped Parent',
            'width'        => 200,
            'height'       => 100,
            'clipsContent' => true,
            'children'     => array(
                array(
                    'id'       => 'clip:hidden-group',
                    'type'     => 'GROUP',
                    'name'     => 'Off canvas decorative group',
                    'x'        => -260,
                    'y'        => 10,
                    'width'    => 120,
                    'height'   => 60,
                    'children' => array(
                        array(
                            'id'           => 'clip:hidden-vector',
                            'type'         => 'VECTOR',
                            'name'         => 'Hidden vector flourish',
                            'x'            => 0,
                            'y'            => 0,
                            'width'        => 120,
                            'height'       => 60,
                            'fillGeometry' => array(array('commandsBlob' => 0)),
                        ),
                    ),
                ),
                array(
                    'id'           => 'clip:partial-vector',
                    'type'         => 'VECTOR',
                    'name'         => 'Partly clipped vector flourish',
                    'x'            => -20,
                    'y'            => 20,
                    'width'        => 60,
                    'height'       => 30,
                    'fillGeometry' => array(array('commandsBlob' => 0)),
                ),
                array(
                    'id'     => 'clip:copy',
                    'type'   => 'TEXT',
                    'name'   => 'Visible copy',
                    'text'   => 'Real content remains mapped',
                    'x'      => -10,
                    'y'      => 70,
                    'width'  => 140,
                    'height' => 20,
                ),
            ),
        ),
    ),
));
$clippedDecorativeCss = $fileContent($clippedDecorativeResult, 'style.css');
$clippedDecorativeHtml = $fileContent($clippedDecorativeResult, 'index.html');
$clippedDecorativeDiagnostics = $clippedDecorativeResult['source_reports']['figma']['html']['transform_diagnostics']['layout'] ?? array();
$clippedHiddenGroup = $findVisualNode($clippedDecorativeResult, 'clip:hidden-group');
$clippedHiddenVector = $findVisualNode($clippedDecorativeResult, 'clip:hidden-vector');
$clippedPartialVector = $findVisualNode($clippedDecorativeResult, 'clip:partial-vector');
$clippedVisibleCopy = $findVisualNode($clippedDecorativeResult, 'clip:copy');
$assert(str_contains($clippedDecorativeCss, '.figma-node-clip-parent-clipped-parent{width:200px;height:100px;overflow:hidden;position:relative}'), 'clipped-decorative-parent-overflow-hidden');
$assert(! str_contains($clippedDecorativeHtml, 'Off canvas decorative group') && ! str_contains($clippedDecorativeCss, 'figma-node-clip-hidden-group'), 'fully-clipped-decorative-node-not-emitted');
$assert(null === $clippedHiddenGroup && null === $clippedHiddenVector, 'fully-clipped-decorative-nodes-omitted-from-visual-map');
$assert(array('x' => -20.0, 'y' => 20.0, 'width' => 60.0, 'height' => 30.0) === ($clippedPartialVector['rect'] ?? null), 'partly-clipped-decorative-node-keeps-source-rect');
$assert(array('x' => 0.0, 'y' => 20.0, 'width' => 40.0, 'height' => 30.0) === ($clippedPartialVector['visible_rect'] ?? null), 'partly-clipped-decorative-node-visible-rect-intersection');
$assert(array('x' => -10.0, 'y' => 70.0, 'width' => 140.0, 'height' => 20.0) === ($clippedVisibleCopy['rect'] ?? null), 'clipped-content-node-keeps-source-rect');
$assert(0 === ($clippedDecorativeDiagnostics['large_absolute_offset_count'] ?? null), 'fully-clipped-decorative-node-not-counted-as-large-offset');

$rootOffCanvasResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Root Off Canvas Alternate Fixture',
    'nodes' => array(
        array(
            'id'       => 'root-offcanvas:root',
            'type'     => 'FRAME',
            'name'     => 'Page root',
            'width'    => 640,
            'height'   => 480,
            'children' => array(
                array('id' => 'root-offcanvas:image', 'type' => 'RECTANGLE', 'name' => 'Alternate image', 'x' => 0, 'y' => -720, 'width' => 640, 'height' => 240),
                array('id' => 'root-offcanvas:title', 'type' => 'TEXT', 'name' => 'Alternate title', 'characters' => 'Alternate hero', 'x' => 64, 'y' => -360, 'width' => 320, 'height' => 48, 'fontSize' => 24),
                array('id' => 'root-offcanvas:visible', 'type' => 'TEXT', 'name' => 'Visible title', 'characters' => 'Visible hero', 'x' => 64, 'y' => 120, 'width' => 320, 'height' => 48, 'fontSize' => 24),
            ),
        ),
    ),
));
$rootOffCanvasHtml = $fileContent($rootOffCanvasResult, 'index.html');
$rootOffCanvasCss = $fileContent($rootOffCanvasResult, 'style.css');
$rootOffCanvasDiagnostics = $rootOffCanvasResult['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
$assert(! str_contains($rootOffCanvasHtml, 'Alternate hero') && ! str_contains($rootOffCanvasCss, 'figma-node-root-offcanvas-image'), 'root-off-canvas-unpositioned-children-not-emitted');
$assert(str_contains($rootOffCanvasHtml, 'Visible hero'), 'root-off-canvas-visible-child-emitted');
$assert(2 === ($rootOffCanvasDiagnostics['decision_traces']['reason_counts']['root_off_canvas_child_suppressed'] ?? null), 'root-off-canvas-decision-trace-count');
$assert(0 === ($rootOffCanvasDiagnostics['layout']['off_canvas_visual_node_count'] ?? null), 'root-off-canvas-suppressed-not-visual-warning');
$assert(0 === ($rootOffCanvasDiagnostics['layout']['large_absolute_offset_count'] ?? null), 'root-off-canvas-suppressed-not-large-offset-warning');
$assert(2 === ($rootOffCanvasDiagnostics['layout']['suppressed_large_absolute_offset_count'] ?? null), 'root-off-canvas-suppressed-large-offset-count');
$assert(2 === ($rootOffCanvasDiagnostics['layout']['suppressed_large_absolute_offset_reason_counts']['root_off_canvas_child_suppressed'] ?? null), 'root-off-canvas-suppressed-large-offset-reason-count');
$assert('root_off_canvas_child_suppressed' === ($rootOffCanvasDiagnostics['layout']['suppressed_large_absolute_offset_nodes'][0]['suppression_reason'] ?? null), 'root-off-canvas-suppressed-large-offset-sample-reason');
$assert(! in_array('large_absolute_offsets', $artifactQualitySignalCodes($rootOffCanvasResult), true), 'root-off-canvas-suppressed-no-large-offset-quality-signal');

$gamesControlLayoutResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Games Control Layout Guard Fixture',
    'blobs' => array(array('bytes' => $vectorCommandBlob)),
    'nodes' => array(
        array(
            'id'           => 'games:control',
            'type'         => 'FRAME',
            'name'         => 'Games control',
            'width'        => 120,
            'height'       => 40,
            'clipsContent' => true,
            'children'     => array(
                array(
                    'id'           => 'games:icon',
                    'type'         => 'VECTOR',
                    'name'         => 'Games icon',
                    'x'            => -8,
                    'y'            => 8,
                    'width'        => 24,
                    'height'       => 24,
                    'fillGeometry' => array(array('commandsBlob' => 0)),
                ),
                array(
                    'id'     => 'games:label',
                    'type'   => 'TEXT',
                    'name'   => 'Games label',
                    'text'   => 'Games',
                    'x'      => 24,
                    'y'      => 10,
                    'width'  => 60,
                    'height' => 20,
                ),
            ),
        ),
    ),
), array(
    'generated_dom_boxes' => array(
        'schema' => 'homeboy/static-artifact-dom-boxes/v1',
        'boxes'  => array(
            array('node_id' => 'games:control', 'rect' => array('x' => 0, 'y' => 0, 'width' => 120, 'height' => 40)),
            array('node_id' => 'games:icon', 'rect' => array('x' => 0, 'y' => 8, 'width' => 16, 'height' => 24)),
            array('node_id' => 'games:label', 'rect' => array('x' => 24, 'y' => 10, 'width' => 60, 'height' => 20)),
        ),
    ),
    'layout_mismatch_threshold'      => 1,
    'layout_mismatch_size_threshold' => 1,
));
$gamesControlDiagnostics = $gamesControlLayoutResult['source_reports']['figma']['html']['transform_diagnostics']['layout'] ?? array();
$gamesControlIcon = $findVisualNode($gamesControlLayoutResult, 'games:icon');
$assert(array('x' => -8.0, 'y' => 8.0, 'width' => 24.0, 'height' => 24.0) === ($gamesControlIcon['rect'] ?? null), 'games-control-clipped-icon-source-rect');
$assert(array('x' => 0.0, 'y' => 8.0, 'width' => 16.0, 'height' => 24.0) === ($gamesControlIcon['visible_rect'] ?? null), 'games-control-clipped-icon-visible-rect-intersection');
$assert(0 === ($gamesControlDiagnostics['layout_mismatch_count'] ?? null), 'games-control-layout-mismatch-count-zero');
$assert('pass' === ($gamesControlDiagnostics['layout_mismatch_status'] ?? null), 'games-control-layout-mismatch-pass');
