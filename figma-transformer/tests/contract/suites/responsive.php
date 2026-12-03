<?php

declare(strict_types=1);

require_once __DIR__ . '/../ResponsiveOverlayAnchoringContract.php';

blocks_engine_figma_transformer_run_responsive_overlay_anchoring_contract($assert);

// ──────────────────────────────────────────────────────────────────────────────
// PARITY FIX 3 — Responsive breakpoint keyed at midpoint, not variant width.
// Two-variant case: desktop=1440, mobile=390 → midpoint = 915 (not 390).
// ──────────────────────────────────────────────────────────────────────────────
$breakpointDimensionPolicy = new Automattic\BlocksEngine\FigmaTransformer\Html\BreakpointDimensionPolicy(new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlValueFormatter());
$responsiveNodeMatcher = new Automattic\BlocksEngine\FigmaTransformer\Html\ResponsiveNodeMatcher(new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlValueFormatter());
$assert('header' === $responsiveNodeMatcher->responsiveIdentity('Header Desktop 1440'), 'responsive-node-matcher-strips-desktop-width-qualifiers');
$assert('hero-card' === $responsiveNodeMatcher->responsiveIdentity('Hero Card / Mobile 390 x 844'), 'responsive-node-matcher-strips-mobile-viewport-size');
$responsiveNodeMatcherDesktopCounts = $responsiveNodeMatcher->siblingSignatureCounts(array(array('type' => 'FRAME', 'name' => 'Header Desktop')));
$responsiveNodeMatcherMobileCounts = $responsiveNodeMatcher->siblingSignatureCounts(array(array('type' => 'FRAME', 'name' => 'Header Mobile')));
$assert(
    $responsiveNodeMatcher->childKeys(array('type' => 'FRAME', 'name' => 'Header Desktop'), 0, $responsiveNodeMatcherDesktopCounts)
        === $responsiveNodeMatcher->childKeys(array('type' => 'FRAME', 'name' => 'Header Mobile'), 0, $responsiveNodeMatcherMobileCounts),
    'responsive-node-matcher-structural-keys-ignore-breakpoint-qualifiers'
);
$assert(
    array('reason_code' => 'root_fill', 'declarations' => array('width:100%')) === $breakpointDimensionPolicy->breakpointWidthDecision(
        '390px',
        array(),
        array('box' => array('width' => 1440)),
        array('type' => 'FRAME', 'box' => array('width' => 390)),
        null,
        null
    ),
    'breakpoint-dimension-policy-root-fill-decision-evidence'
);
$assert(
    array('width:100%', 'max-width:100%', 'height:auto', 'display:flex', 'flex-direction:column', 'align-items:stretch', 'justify-content:flex-start', 'min-height:96px') === $breakpointDimensionPolicy->headerChromeDeclarations(96.0),
    'breakpoint-dimension-policy-header-fluid-min-height-pairing'
);
$responsiveBreakpointSafetyPolicy = new Automattic\BlocksEngine\FigmaTransformer\Html\ResponsiveBreakpointSafetyPolicy(
    new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlNodeInspector(),
    new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlValueFormatter(),
    $breakpointDimensionPolicy,
    new Automattic\BlocksEngine\FigmaTransformer\Html\LayoutIntentClassifier()
);
$rowStackSafetyDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    array('id' => 'policy:row', 'type' => 'FRAME', 'name' => 'Card Row', 'box' => array('width' => 960, 'height' => 360), 'children' => array(array('id' => 'policy:card', 'type' => 'FRAME'))),
    array('id' => 'policy:section', 'type' => 'FRAME', 'name' => 'Section'),
    array('width' => '960px', 'height' => '360px', 'display' => 'flex', 'flex-direction' => 'row'),
    390.0
);
$assert('responsive_oversized_desktop_geometry_safety' === ($rowStackSafetyDecision['reason_code'] ?? null), 'responsive-breakpoint-safety-policy-row-stack-decision');
$assert(in_array('height:auto', $rowStackSafetyDecision['declarations'] ?? array(), true), 'responsive-breakpoint-safety-policy-row-stack-keeps-auto-height');
$assert(in_array('flex-wrap:nowrap', $rowStackSafetyDecision['declarations'] ?? array(), true), 'responsive-breakpoint-safety-policy-row-stack-does-not-wrap-into-horizontal-columns');
$assert(! in_array('min-height:360px', $rowStackSafetyDecision['declarations'] ?? array(), true), 'responsive-breakpoint-safety-policy-row-stack-drops-min-height');
$separatorSafetyDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    array('id' => 'policy:separator', 'type' => 'FRAME', 'name' => 'Separator', 'box' => array('width' => 943, 'height' => 4), 'children' => array(array('id' => 'policy:line', 'type' => 'VECTOR'))),
    array('id' => 'policy:heading', 'type' => 'FRAME', 'name' => 'Heading with Separator'),
    array('width' => '943px', 'height' => '4px', 'display' => 'flex', 'flex-direction' => 'row', 'margin-left' => '80px'),
    390.0
);
$assert(in_array('margin-left:0', $separatorSafetyDecision['declarations'] ?? array(), true), 'responsive-breakpoint-safety-policy-overwide-margin-reset');
$fluidRowStackSafetyDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    array(
        'id' => 'policy:fluid-row',
        'type' => 'FRAME',
        'name' => 'Hero Row',
        'children' => array(
            array('id' => 'policy:heading', 'type' => 'TEXT', 'box' => array('width' => 703)),
            array('id' => 'policy:panel', 'type' => 'FRAME', 'box' => array('width' => 481)),
        ),
    ),
    array('id' => 'policy:page', 'type' => 'FRAME', 'name' => 'Page'),
    array('width' => '100%', 'display' => 'flex', 'flex-direction' => 'row'),
    390.0
);
$assert('responsive_generic_mobile_safety' === ($fluidRowStackSafetyDecision['reason_code'] ?? null), 'responsive-breakpoint-safety-policy-fluid-row-stack-decision');
$assert(
    array('width:100%', 'max-width:100%', 'height:auto', 'flex-direction:column', 'align-items:stretch', 'flex-wrap:nowrap') === ($fluidRowStackSafetyDecision['declarations'] ?? array()),
    'responsive-breakpoint-safety-policy-fluid-row-stacks-overwide-child'
);
$previewRowStackSafetyDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    array(
        'id' => 'policy:preview',
        'type' => 'INSTANCE',
        'name' => 'Featured Preview',
        'children' => array(
            array('id' => 'policy:preview:image', 'type' => 'INSTANCE', 'box' => array('width' => 176)),
            array('id' => 'policy:preview:content', 'type' => 'FRAME', 'box' => array('width' => 281)),
        ),
    ),
    array('id' => 'policy:preview-list', 'type' => 'FRAME', 'name' => 'Column'),
    array('width' => '481px', 'display' => 'flex', 'flex-direction' => 'row'),
    390.0
);
$assert('responsive_preview_card_width_safety' === ($previewRowStackSafetyDecision['reason_code'] ?? null), 'responsive-breakpoint-safety-policy-preview-row-decision');
$assert(
    array('width:100%', 'height:auto', 'flex-direction:column', 'align-items:stretch', 'flex-wrap:nowrap') === ($previewRowStackSafetyDecision['declarations'] ?? array()),
    'responsive-breakpoint-safety-policy-preview-row-stacks'
);
$paginationSafetyDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    array(
        'id' => 'policy:pagination',
        'type' => 'INSTANCE',
        'name' => 'Pagination',
        'children' => array(
            array('id' => 'policy:previous', 'type' => 'INSTANCE'),
            array('id' => 'policy:numbers', 'type' => 'FRAME'),
            array('id' => 'policy:next', 'type' => 'INSTANCE'),
        ),
    ),
    array('id' => 'policy:page', 'type' => 'FRAME', 'name' => 'Page'),
    array('width' => '1216px', 'height' => '40px', 'display' => 'flex', 'flex-direction' => 'row'),
    390.0
);
$assert('responsive_pagination_overflow_safety' === ($paginationSafetyDecision['reason_code'] ?? null), 'responsive-breakpoint-safety-policy-pagination-decision');
$assert(in_array('grid-template-columns:auto minmax(0,1fr) auto', $paginationSafetyDecision['declarations'] ?? array(), true), 'responsive-breakpoint-safety-policy-pagination-keeps-controls-visible');
$paginationNumbersSafetyDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    array('id' => 'policy:numbers', 'type' => 'FRAME', 'name' => 'Pagination numbers', 'children' => array(array('id' => 'policy:number', 'type' => 'INSTANCE'))),
    array('id' => 'policy:pagination', 'type' => 'INSTANCE', 'name' => 'Pagination'),
    array('width' => '292px', 'height' => '40px', 'display' => 'flex', 'flex-direction' => 'row'),
    390.0
);
$assert(
    array('width:100%', 'max-width:100%', 'min-width:0', 'overflow-x:auto') === ($paginationNumbersSafetyDecision['declarations'] ?? array()),
    'responsive-breakpoint-safety-policy-pagination-scrolls-numbers-only'
);
$assert(
    array('reason_code' => 'responsive_header_chrome_safety', 'declarations' => $breakpointDimensionPolicy->headerChromeDeclarations(96.0)) === $responsiveBreakpointSafetyPolicy->responsiveChromeFlowDecision(
        array('id' => 'policy:header', 'type' => 'FRAME', 'name' => 'Top Bar', 'box' => array('height' => 96)),
        null,
        array('height' => '96px'),
        null,
        'top bar',
        '',
        true,
        Automattic\BlocksEngine\FigmaTransformer\Html\LayoutIntentClassifier::CHROME_GROUP_ROLE_HEADER,
        null
    ),
    'responsive-breakpoint-safety-policy-header-chrome-decision-seam'
);
$assert(
    array('reason_code' => '', 'declarations' => array()) === $responsiveBreakpointSafetyPolicy->responsiveChromeFlowDecision(
        array('id' => 'policy:header:cta', 'type' => 'INSTANCE', 'name' => 'Button One', 'box' => array('height' => 48)),
        array('id' => 'policy:header', 'type' => 'FRAME', 'name' => 'Header', 'box' => array('height' => 145)),
        array('position' => 'absolute', 'left' => '1180px', 'top' => '72px'),
        array('id' => 'policy:header-mobile:cta', 'type' => 'INSTANCE', 'name' => 'Button One', 'box' => array('height' => 48)),
        'button one',
        'header',
        true,
        null,
        Automattic\BlocksEngine\FigmaTransformer\Html\LayoutIntentClassifier::CHROME_GROUP_ROLE_HEADER
    ),
    'responsive-breakpoint-safety-policy-header-child-preserves-matched-variant-geometry'
);
$assert(
    array('reason_code' => 'responsive_footer_chrome_safety', 'declarations' => array('width:100%', 'max-width:100%', 'height:auto', 'display:flex', 'flex-direction:column', 'align-items:stretch', 'justify-content:flex-start', 'min-height:469px')) === $responsiveBreakpointSafetyPolicy->responsiveChromeFlowDecision(
        array('id' => 'policy:footer', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('height' => 251)),
        null,
        array('height' => '251px'),
        array('id' => 'policy:footer-mobile', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('height' => 469)),
        'footer',
        '',
        true,
        Automattic\BlocksEngine\FigmaTransformer\Html\LayoutIntentClassifier::CHROME_GROUP_ROLE_FOOTER,
        null
    ),
    'responsive-breakpoint-safety-policy-footer-chrome-decision-seam'
);
$assert(
    array('reason_code' => 'responsive_footer_child_chrome_safety', 'declarations' => array('position:relative', 'left:auto', 'right:auto', 'top:auto', 'bottom:auto', 'max-width:100%', 'margin-left:0', 'margin-right:0')) === $responsiveBreakpointSafetyPolicy->responsiveChromeFlowDecision(
        array('id' => 'policy:footer-link', 'type' => 'TEXT', 'name' => 'Footer Link'),
        array('id' => 'policy:footer', 'type' => 'FRAME', 'name' => 'Footer'),
        array('position' => 'absolute', 'left' => '435px', 'top' => '91px'),
        null,
        'footer link',
        'footer',
        false,
        null,
        Automattic\BlocksEngine\FigmaTransformer\Html\LayoutIntentClassifier::CHROME_GROUP_ROLE_FOOTER
    ),
    'responsive-breakpoint-safety-policy-footer-child-chrome-decision-seam'
);
$assert(
    array('reason_code' => '', 'declarations' => array()) === $responsiveBreakpointSafetyPolicy->responsiveChromeFlowDecision(
        array('id' => 'policy:footer-underlay', 'type' => 'RECTANGLE', 'name' => 'Rectangle'),
        array('id' => 'policy:footer', 'type' => 'FRAME', 'name' => 'Footer'),
        array('position' => 'absolute', 'pointer-events' => 'none', 'background' => '#198097'),
        null,
        'rectangle',
        'footer',
        false,
        null,
        Automattic\BlocksEngine\FigmaTransformer\Html\LayoutIntentClassifier::CHROME_GROUP_ROLE_FOOTER
    ),
    'responsive-breakpoint-safety-policy-footer-underlay-preserved-seam'
);
$structuralFooter = static function (string $panelName, string $bandName): array {
    return array(
        'id' => 'policy:structural-footer',
        'type' => 'FRAME',
        'name' => 'Footer',
        'box' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 483),
        'children' => array(
            array('id' => 'policy:structural-panel', 'type' => 'FRAME', 'name' => $panelName, 'box' => array('x' => 112, 'y' => 0, 'width' => 1216, 'height' => 352), 'layout' => array('positioning' => 'absolute')),
            array('id' => 'policy:structural-band', 'type' => 'FRAME', 'name' => $bandName, 'box' => array('x' => 0, 'y' => 352, 'width' => 1440, 'height' => 131), 'layout' => array('positioning' => 'absolute')),
        ),
    );
};
$structuralPanelDecision = static function (array $footer) use ($responsiveBreakpointSafetyPolicy): array {
    return $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
        $footer['children'][0],
        $footer,
        array('width' => '1216px', 'height' => '352px', 'position' => 'absolute'),
        390.0,
        2,
        null,
        null
    );
};
$namedStructuralPanel = $structuralPanelDecision($structuralFooter('Newsletter Signup', 'Frame 19'));
$renamedStructuralPanel = $structuralPanelDecision($structuralFooter('Signup Panel', 'Legal Row'));
$assert('responsive_footer_inset_panel_safety' === ($namedStructuralPanel['reason_code'] ?? null), 'responsive-breakpoint-safety-policy-footer-inset-panel-structural-decision');
$assert($namedStructuralPanel === $renamedStructuralPanel, 'responsive-breakpoint-safety-policy-footer-inset-panel-decision-is-name-independent');
$unstructuredFooter = array(
    'id' => 'policy:unstructured-footer',
    'type' => 'FRAME',
    'name' => 'Footer',
    'box' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 240),
    'children' => array(
        array('id' => 'policy:unstructured-panel', 'type' => 'FRAME', 'name' => 'Newsletter Signup', 'box' => array('x' => 0, 'y' => 0, 'width' => 1440, 'height' => 240), 'layout' => array('positioning' => 'absolute')),
    ),
);
$unstructuredDecision = $responsiveBreakpointSafetyPolicy->responsiveSafetyDecision(
    $unstructuredFooter['children'][0],
    $unstructuredFooter,
    array('width' => '1440px', 'height' => '240px', 'position' => 'absolute'),
    390.0,
    2,
    null,
    null
);
$assert('responsive_footer_inset_panel_safety' !== ($unstructuredDecision['reason_code'] ?? null), 'responsive-breakpoint-safety-policy-footer-panel-name-alone-does-not-trigger-inset-safety');
$assert(
    array('width:calc(100% - 48px)', 'max-width:342px', 'left:24px', 'right:auto') === $responsiveBreakpointSafetyPolicy->mobileCenteredTextFallbackDecision(
        array('id' => 'policy:text', 'type' => 'TEXT', 'name' => 'Hero Title'),
        array('id' => 'policy:parent', 'type' => 'FRAME'),
        array('left' => 'calc(50% - 360px)'),
        390.0,
        'TEXT',
        899.0,
        'absolute',
        null
    ),
    'responsive-breakpoint-safety-policy-centered-text-fallback-seam'
);
$assert(
    array('width:100%') === $breakpointDimensionPolicy->breakpointWidthDeclarations(
        '390px',
        array(),
        array('box' => array('width' => 1440)),
        array('type' => 'FRAME', 'box' => array('width' => 390)),
        null,
        null
    ),
    'breakpoint-dimension-policy-root-fills-viewport'
);
$assert(
    array('width:100%') === $breakpointDimensionPolicy->breakpointWidthDeclarations(
        '390px',
        array(),
        array('box' => array('width' => 1440)),
        array('type' => 'FRAME', 'box' => array('width' => 390)),
        array('box' => array('width' => 1440)),
        array('box' => array('width' => 390))
    ),
    'breakpoint-dimension-policy-parent-fill-uses-percent'
);
$assert(
    array('width:calc(100% - 48px)', 'max-width:1216px', 'margin-left:auto', 'margin-right:auto') === $breakpointDimensionPolicy->breakpointWidthDeclarations(
        '342px',
        array('display' => 'flex'),
        array('box' => array('width' => 1216)),
        array('type' => 'INSTANCE', 'box' => array('width' => 342)),
        array('box' => array('width' => 1440)),
        array('box' => array('width' => 390))
    ),
    'breakpoint-dimension-policy-source-max-centered-gutters'
);
$assert(
    array('width:calc(100% - 106px)', 'max-width:899px', 'left:53px', 'right:auto') === $breakpointDimensionPolicy->breakpointWidthDeclarations(
        '284px',
        array('position' => 'absolute'),
        array('box' => array('width' => 899)),
        array('type' => 'TEXT', 'box' => array('width' => 284)),
        array('box' => array('width' => 1440)),
        array('box' => array('width' => 390))
    ),
    'breakpoint-dimension-policy-absolute-source-max-centered-gutters'
);
$midpointBreakpointResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name'   => 'Midpoint Breakpoint Fixture',
        'assets' => array(),
        'nodes'  => array(
            array(
                'id' => 'bp:desktop', 'type' => 'FRAME', 'name' => 'Home Desktop',
                'box' => array('width' => 1440, 'height' => 900),
                'children' => array(
                    array('id' => 'bp:band', 'type' => 'RECTANGLE', 'name' => 'Band', 'box' => array('x' => -2, 'y' => 0, 'width' => 1444, 'height' => 120), 'layout' => array('positioning' => 'absolute'), 'background' => '#00ff00'),
                    array('id' => 'bp:card', 'type' => 'RECTANGLE', 'name' => 'Card', 'box' => array('width' => 1200, 'height' => 400), 'background' => '#ff0000'),
                ),
            ),
            array(
                'id' => 'bp:mobile', 'type' => 'FRAME', 'name' => 'Home Mobile',
                'box' => array('width' => 390, 'height' => 900),
                'children' => array(
                    array('id' => 'bp:band-m', 'type' => 'RECTANGLE', 'name' => 'Band', 'box' => array('x' => -2, 'y' => 0, 'width' => 394, 'height' => 96), 'layout' => array('positioning' => 'absolute'), 'background' => '#00ff00'),
                    array('id' => 'bp:card-m', 'type' => 'RECTANGLE', 'name' => 'Card', 'box' => array('width' => 350, 'height' => 400), 'background' => '#ff0000'),
                ),
            ),
        ),
    ),
    array(
        'pages' => array(
            array(
                'frame_id'   => 'bp:desktop',
                'name'       => 'Home',
                'path'       => 'index.html',
                'entrypoint' => true,
                'variants'   => array(
                    array('frame_id' => 'bp:desktop', 'viewport_width' => 1440.0, 'primary' => true),
                    array('frame_id' => 'bp:mobile',  'viewport_width' => 390.0,  'primary' => false),
                ),
            ),
        ),
    )
);
$midpointBreakpointCss = '';
foreach ( $midpointBreakpointResult['files'] ?? array() as $midpointBpFile ) {
    if ( is_array($midpointBpFile) && 'style.css' === ($midpointBpFile['path'] ?? null) ) {
        $midpointBreakpointCss = (string) ($midpointBpFile['content'] ?? '');
    }
}
$assert('success' === ($midpointBreakpointResult['status'] ?? null), 'midpoint-breakpoint-transform-success');
// Midpoint of 1440 and 390 = round((1440+390)/2) = 915.
$assert(str_contains($midpointBreakpointCss, '@media (max-width:915px){'), 'midpoint-breakpoint-keyed-at-midpoint');
// The narrow variant's own width (390) must NOT be the breakpoint.
$assert(! str_contains($midpointBreakpointCss, '@media (max-width:390px){'), 'midpoint-breakpoint-not-variant-own-width');
$assert(str_contains($midpointBreakpointCss, '.figma-node-bp-band-band{width:100vw;height:120px;position:absolute;top:0px;left:50%;margin-left:-50vw'), 'responsive-full-bleed-base-uses-viewport-breakout');
$assert(! preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-bp-band-band\{[^}]*\b(?:width:100%|left:0px|margin-left:0px)/', $midpointBreakpointCss), 'responsive-full-bleed-media-preserves-viewport-breakout');

$sourceRelativeBreakpointResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name'   => 'Source-relative Breakpoint Fixture',
        'assets' => array(),
        'nodes'  => array(
            array(
                'id' => 'direction:primary', 'type' => 'FRAME', 'name' => 'Home Primary', 'box' => array('width' => 1440, 'height' => 900),
                'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                'children' => array(
                    array('id' => 'direction:marker', 'type' => 'RECTANGLE', 'name' => 'Range Marker', 'box' => array('width' => 240, 'height' => 80), 'background' => '#111111'),
                    array(
                        'id' => 'direction:footer', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('width' => 1440, 'height' => 180),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                        'children' => array(
                            array('id' => 'direction:footer-band', 'type' => 'FRAME', 'name' => 'Footer Content', 'box' => array('x' => -2, 'y' => 20, 'width' => 1444, 'height' => 120), 'layout' => array('positioning' => 'absolute', 'z_index' => 1), 'background' => '#444444'),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'direction:wide-large', 'type' => 'FRAME', 'name' => 'Home Wide Large', 'box' => array('width' => 2238, 'height' => 900),
                'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                'children' => array(
                    array('id' => 'direction:marker-wide-large', 'type' => 'RECTANGLE', 'name' => 'Range Marker', 'box' => array('width' => 320, 'height' => 80), 'background' => '#333333'),
                    array(
                        'id' => 'direction:footer-wide-large', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('width' => 2238, 'height' => 180),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                        'children' => array(
                            array('id' => 'direction:footer-band-wide-large', 'type' => 'FRAME', 'name' => 'Footer Content', 'box' => array('width' => 2238, 'height' => 120), 'layout' => array('z_index' => 1), 'background' => '#444444'),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'direction:wide-near', 'type' => 'FRAME', 'name' => 'Home Wide Near', 'box' => array('width' => 1800, 'height' => 900),
                'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                'children' => array(
                    array('id' => 'direction:marker-wide-near', 'type' => 'RECTANGLE', 'name' => 'Range Marker', 'box' => array('width' => 280, 'height' => 80), 'background' => '#444444'),
                    array('id' => 'direction:footer-wide-near', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('width' => 1800, 'height' => 180), 'layout' => array('display' => 'flex', 'flex_direction' => 'column'), 'children' => array()),
                ),
            ),
            array(
                'id' => 'direction:narrow-tablet', 'type' => 'FRAME', 'name' => 'Home Narrow Tablet', 'box' => array('width' => 834, 'height' => 900),
                'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                'children' => array(
                    array('id' => 'direction:marker-narrow-tablet', 'type' => 'RECTANGLE', 'name' => 'Range Marker', 'box' => array('width' => 210, 'height' => 80), 'background' => '#555555'),
                    array('id' => 'direction:footer-narrow-tablet', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('width' => 834, 'height' => 180), 'layout' => array('display' => 'flex', 'flex_direction' => 'column'), 'children' => array()),
                ),
            ),
            array(
                'id' => 'direction:narrow', 'type' => 'FRAME', 'name' => 'Home Narrow', 'box' => array('width' => 390, 'height' => 900),
                'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                'children' => array(
                    array('id' => 'direction:marker-narrow', 'type' => 'RECTANGLE', 'name' => 'Range Marker', 'box' => array('width' => 180, 'height' => 80), 'background' => '#222222'),
                    array(
                        'id' => 'direction:footer-narrow', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('width' => 390, 'height' => 180),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                        'children' => array(
                            array('id' => 'direction:footer-band-narrow', 'type' => 'FRAME', 'name' => 'Footer Content', 'box' => array('width' => 390, 'height' => 120), 'layout' => array('z_index' => 1), 'background' => '#444444'),
                        ),
                    ),
                ),
            ),
        ),
    ),
    array('pages' => array(array(
        'frame_id' => 'direction:primary', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true,
        'variants' => array(
            array('frame_id' => 'direction:primary', 'viewport_width' => 1440.0, 'primary' => true),
            // Deliberately adverse order: each direction is least-specific last.
            array('frame_id' => 'direction:wide-large', 'viewport_width' => 2238.0, 'primary' => false),
            array('frame_id' => 'direction:narrow', 'viewport_width' => 390.0, 'primary' => false),
            array('frame_id' => 'direction:wide-near', 'viewport_width' => 1800.0, 'primary' => false),
            array('frame_id' => 'direction:narrow-tablet', 'viewport_width' => 834.0, 'primary' => false),
        ),
    )))
);
$sourceRelativeBreakpointCss = '';
foreach ( $sourceRelativeBreakpointResult['files'] ?? array() as $sourceRelativeBreakpointFile ) {
    if ( is_array($sourceRelativeBreakpointFile) && 'style.css' === ($sourceRelativeBreakpointFile['path'] ?? null) ) {
        $sourceRelativeBreakpointCss = (string) ($sourceRelativeBreakpointFile['content'] ?? '');
    }
}
$assert('success' === ($sourceRelativeBreakpointResult['status'] ?? null), 'source-relative-breakpoint-transform-success');
$assert(str_contains($sourceRelativeBreakpointCss, '.figma-node-direction-marker-range-marker{width:240px;height:80px;background:#111111'), 'source-relative-breakpoint-primary-remains-base');
$sourceRelativeTabletStart = strpos($sourceRelativeBreakpointCss, '@media (max-width:1137px)');
$sourceRelativeMobileStart = strpos($sourceRelativeBreakpointCss, '@media (max-width:915px)');
$sourceRelativeWideNearStart = strpos($sourceRelativeBreakpointCss, '@media (min-width:1620px)');
$sourceRelativeWideLargeStart = strpos($sourceRelativeBreakpointCss, '@media (min-width:1839px)');
$assert(false !== $sourceRelativeTabletStart && false !== $sourceRelativeMobileStart && $sourceRelativeTabletStart < $sourceRelativeMobileStart, 'source-relative-breakpoint-narrow-cascade-orders-tablet-before-mobile');
$assert(false !== $sourceRelativeWideNearStart && false !== $sourceRelativeWideLargeStart && $sourceRelativeWideNearStart < $sourceRelativeWideLargeStart, 'source-relative-breakpoint-wide-cascade-orders-near-before-large');
$assert(preg_match('/@media \(max-width:1137px\)\{[\s\S]*\.figma-node-direction-marker-range-marker\{[^}]*background:#555555/s', $sourceRelativeBreakpointCss) === 1, 'source-relative-breakpoint-tablet-boundary-uses-tablet-variant');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-direction-marker-range-marker\{[^}]*background:#222222/s', $sourceRelativeBreakpointCss) === 1, 'source-relative-breakpoint-mobile-boundary-uses-mobile-variant');
$assert(preg_match('/@media \(min-width:1620px\)\{[\s\S]*\.figma-node-direction-marker-range-marker\{[^}]*background:#444444/s', $sourceRelativeBreakpointCss) === 1, 'source-relative-breakpoint-wide-near-boundary-uses-near-variant');
$assert(preg_match('/@media \(min-width:1839px\)\{[\s\S]*\.figma-node-direction-marker-range-marker\{[^}]*background:#333333/s', $sourceRelativeBreakpointCss) === 1, 'source-relative-breakpoint-wide-large-boundary-uses-large-variant');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-direction-footer-band-footer-content\{[^}]*position:relative[^}]*left:auto[^}]*right:auto[^}]*top:auto[^}]*bottom:auto[^}]*margin-left:0[^}]*margin-right:0/s', $sourceRelativeBreakpointCss) === 1, 'source-relative-breakpoint-flow-release-clears-breakout');
$assert(preg_match('/@media \(min-width:1839px\)\{[\s\S]*\.figma-node-direction-footer-band-footer-content\{[^}]*position:relative[^}]*left:auto[^}]*right:auto[^}]*top:auto[^}]*bottom:auto[^}]*margin-left:0[^}]*margin-right:0/s', $sourceRelativeBreakpointCss) === 1, 'source-relative-breakpoint-wide-flow-release-clears-breakout');

$mobileSafetyBreakpointResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name'   => 'Mobile Safety Breakpoint Fixture',
        'assets' => array(),
        'nodes'  => array(
            array(
                'id' => 'ms:desktop', 'type' => 'FRAME', 'name' => 'Home Desktop',
                'box' => array('width' => 1440, 'height' => 900),
                'children' => array(
                    array(
                        'id' => 'ms:promo', 'type' => 'FRAME', 'name' => 'Floating Promo',
                        'box' => array('x' => 260, 'y' => 120, 'width' => 900, 'height' => 220),
                        'layout' => array('positioning' => 'absolute'),
                        'children' => array(
                            array('id' => 'ms:promo-card', 'type' => 'RECTANGLE', 'name' => 'Promo Card', 'box' => array('width' => 860, 'height' => 180), 'background' => '#ff0000'),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'ms:mobile', 'type' => 'FRAME', 'name' => 'Home Mobile',
                'box' => array('width' => 390, 'height' => 900),
                'children' => array(),
            ),
        ),
    ),
    array(
        'pages' => array(
            array(
                'frame_id'   => 'ms:desktop',
                'name'       => 'Home',
                'path'       => 'index.html',
                'entrypoint' => true,
                'variants'   => array(
                    array('frame_id' => 'ms:desktop', 'viewport_width' => 1440.0, 'primary' => true),
                    array('frame_id' => 'ms:mobile',  'viewport_width' => 390.0,  'primary' => false),
                ),
            ),
        ),
    )
);
$mobileSafetyBreakpointCss = '';
foreach ( $mobileSafetyBreakpointResult['files'] ?? array() as $mobileSafetyBreakpointFile ) {
    if ( is_array($mobileSafetyBreakpointFile) && 'style.css' === ($mobileSafetyBreakpointFile['path'] ?? null) ) {
        $mobileSafetyBreakpointCss = (string) ($mobileSafetyBreakpointFile['content'] ?? '');
    }
}
$assert('success' === ($mobileSafetyBreakpointResult['status'] ?? null), 'mobile-safety-breakpoint-transform-success');
$assert(str_contains($mobileSafetyBreakpointCss, '@media (max-width:390px){'), 'mobile-safety-breakpoint-keyed-at-phone-width');
$assert(! preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-ms-promo-floating-promo\{[^}]*width:calc\(100% - 48px\)/', $mobileSafetyBreakpointCss), 'mobile-safety-breakpoint-does-not-leak-to-midpoint');
$assert(1 === preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-ms-promo-floating-promo\{[^}]*width:calc\(100% - 48px\);max-width:342px/', $mobileSafetyBreakpointCss), 'mobile-safety-breakpoint-clamps-source-max-width-to-phone-content');
$assert(! preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-ms-promo-floating-promo\{[^}]*max-width:900px/', $mobileSafetyBreakpointCss), 'mobile-safety-breakpoint-does-not-emit-desktop-source-max-width');

$rowStackBreakpointResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name'   => 'Row Stack Breakpoint Fixture',
        'assets' => array(),
        'nodes'  => array(
            array(
                'id' => 'rs:desktop', 'type' => 'FRAME', 'name' => 'Home Desktop',
                'box' => array('width' => 1440, 'height' => 900),
                'children' => array(
                    array(
                        'id' => 'rs:row', 'type' => 'FRAME', 'name' => 'Card Row',
                        'box' => array('width' => 960, 'height' => 360),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'row'),
                        'children' => array(
                            array('id' => 'rs:a', 'type' => 'RECTANGLE', 'name' => 'Card A', 'box' => array('width' => 280, 'height' => 320), 'background' => '#ff0000'),
                            array('id' => 'rs:b', 'type' => 'RECTANGLE', 'name' => 'Card B', 'box' => array('width' => 280, 'height' => 320), 'background' => '#00ff00'),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'rs:mobile', 'type' => 'FRAME', 'name' => 'Home Mobile',
                'box' => array('width' => 390, 'height' => 900),
                'children' => array(),
            ),
        ),
    ),
    array(
        'pages' => array(
            array(
                'frame_id'   => 'rs:desktop',
                'name'       => 'Home',
                'path'       => 'index.html',
                'entrypoint' => true,
                'variants'   => array(
                    array('frame_id' => 'rs:desktop', 'viewport_width' => 1440.0, 'primary' => true),
                    array('frame_id' => 'rs:mobile',  'viewport_width' => 390.0,  'primary' => false),
                ),
            ),
        ),
    )
);
$rowStackBreakpointCss = '';
foreach ( $rowStackBreakpointResult['files'] ?? array() as $rowStackBreakpointFile ) {
    if ( is_array($rowStackBreakpointFile) && 'style.css' === ($rowStackBreakpointFile['path'] ?? null) ) {
        $rowStackBreakpointCss = (string) ($rowStackBreakpointFile['content'] ?? '');
    }
}
$assert('success' === ($rowStackBreakpointResult['status'] ?? null), 'row-stack-breakpoint-transform-success');
$assert(1 === preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-rs-row-card-row\{[^}]*height:auto[^}]*flex-wrap:wrap[^}]*align-content:flex-start/', $rowStackBreakpointCss), 'row-stack-breakpoint-wraps-with-auto-height');
$assert(! preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-rs-row-card-row\{[^}]*min-height:/', $rowStackBreakpointCss), 'row-stack-breakpoint-drops-source-min-height');

$paginationResponsiveResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Pagination Responsive Fixture',
        'nodes' => array(
            array(
                'id' => 'preserve:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'box' => array('width' => 1440, 'height' => 120),
                'children' => array(
                    array(
                        'id' => 'preserve:pagination', 'type' => 'FRAME', 'name' => 'Pagination', 'box' => array('width' => 1216, 'height' => 40),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'row', 'justify_content' => 'space-between', 'align_items' => 'center'),
                        'children' => array(
                            array('id' => 'preserve:prev', 'type' => 'TEXT', 'name' => 'Previous', 'box' => array('width' => 68, 'height' => 26), 'figma_text' => array('characters' => 'Previous')),
                            array('id' => 'preserve:pages', 'type' => 'FRAME', 'name' => 'Pagination numbers', 'box' => array('width' => 292, 'height' => 40), 'layout' => array('display' => 'flex', 'flex_direction' => 'row'), 'children' => array(
                                array('id' => 'preserve:one', 'type' => 'TEXT', 'name' => 'Number', 'figma_text' => array('characters' => '1')),
                                array('id' => 'preserve:two', 'type' => 'TEXT', 'name' => 'Number', 'figma_text' => array('characters' => '2')),
                                array('id' => 'preserve:dots', 'type' => 'TEXT', 'name' => 'Number', 'figma_text' => array('characters' => '...')),
                            )),
                            array('id' => 'preserve:next', 'type' => 'TEXT', 'name' => 'Next', 'box' => array('width' => 38, 'height' => 26), 'figma_text' => array('characters' => 'Next')),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'preserve:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'box' => array('width' => 390, 'height' => 120),
                'children' => array(
                    array(
                        'id' => 'preserve:pagination-mobile', 'type' => 'FRAME', 'name' => 'Pagination', 'box' => array('width' => 342, 'height' => 36),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'row', 'justify_content' => 'space-between', 'align_items' => 'center', 'flex_wrap' => 'wrap'),
                        'children' => array(
                            array('id' => 'preserve:prev-mobile', 'type' => 'TEXT', 'name' => 'Previous', 'box' => array('width' => 68, 'height' => 26), 'figma_text' => array('characters' => 'Previous')),
                            array('id' => 'preserve:pages-mobile', 'type' => 'FRAME', 'name' => 'Pagination numbers', 'box' => array('width' => 292, 'height' => 40), 'layout' => array('display' => 'flex', 'flex_direction' => 'row'), 'children' => array(
                                array('id' => 'preserve:one-mobile', 'type' => 'TEXT', 'name' => 'Number', 'figma_text' => array('characters' => '1')),
                                array('id' => 'preserve:two-mobile', 'type' => 'TEXT', 'name' => 'Number', 'figma_text' => array('characters' => '2')),
                                array('id' => 'preserve:dots-mobile', 'type' => 'TEXT', 'name' => 'Number', 'figma_text' => array('characters' => '...')),
                            )),
                            array('id' => 'preserve:next-mobile', 'type' => 'TEXT', 'name' => 'Next', 'box' => array('width' => 38, 'height' => 26), 'figma_text' => array('characters' => 'Next')),
                        ),
                    ),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'preserve:desktop', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
        array('frame_id' => 'preserve:desktop', 'viewport_width' => 1440.0, 'primary' => true),
        array('frame_id' => 'preserve:mobile', 'viewport_width' => 390.0, 'primary' => false),
    ))))
);
$paginationResponsiveCss = '';
foreach ( $paginationResponsiveResult['files'] ?? array() as $paginationResponsiveFile ) {
    if ( is_array($paginationResponsiveFile) && 'style.css' === ($paginationResponsiveFile['path'] ?? null) ) {
        $paginationResponsiveCss = (string) ($paginationResponsiveFile['content'] ?? '');
    }
}
$assert('success' === ($paginationResponsiveResult['status'] ?? null), 'pagination-responsive-transform-success');
$assert(str_contains($paginationResponsiveCss, '.figma-node-preserve-pagination-pagination{width:1216px;height:40px'), 'pagination-responsive-base-row-preserved');
$assert(! preg_match('/\.figma-node-preserve-pagination-pagination\{[^}]*height:36px/', $paginationResponsiveCss), 'pagination-responsive-does-not-override-height');
$assert(! preg_match('/\.figma-node-preserve-pagination-pagination\{[^}]*flex-wrap:wrap/', $paginationResponsiveCss), 'pagination-responsive-does-not-wrap');

$componentResponsiveStructureResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Component Responsive Structure Fixture',
        'nodes' => array(
            array(
                'id' => 'struct:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'box' => array('width' => 1440, 'height' => 600),
                'children' => array(
                    array(
                        'id' => 'struct:section', 'type' => 'INSTANCE', 'name' => 'Feature section', 'source_id' => 'component:desktop-section', 'box' => array('width' => 1216, 'height' => 400),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'row', 'gap' => 44),
                        'children' => array(
                            array('id' => 'struct:lead', 'type' => 'INSTANCE', 'name' => 'Lead card', 'source_id' => 'component:desktop-lead', 'box' => array('width' => 691, 'height' => 300)),
                            array('id' => 'struct:list', 'type' => 'INSTANCE', 'name' => 'Card list', 'source_id' => 'component:desktop-list', 'box' => array('width' => 481, 'height' => 300)),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'struct:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'box' => array('width' => 390, 'height' => 900),
                'children' => array(
                    array(
                        'id' => 'struct:section-mobile', 'type' => 'INSTANCE', 'name' => 'Feature section', 'source_id' => 'component:mobile-section', 'box' => array('width' => 342, 'height' => 820),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'column', 'gap' => 32),
                        'children' => array(
                            array('id' => 'struct:lead-mobile', 'type' => 'INSTANCE', 'name' => 'Lead card', 'source_id' => 'component:mobile-lead', 'box' => array('width' => 342, 'height' => 420)),
                            array('id' => 'struct:list-mobile', 'type' => 'INSTANCE', 'name' => 'Card list', 'source_id' => 'component:mobile-list', 'box' => array('width' => 342, 'height' => 360)),
                        ),
                    ),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'struct:desktop', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
        array('frame_id' => 'struct:desktop', 'viewport_width' => 1440.0, 'primary' => true),
        array('frame_id' => 'struct:mobile', 'viewport_width' => 390.0, 'primary' => false),
    ))))
);
$componentResponsiveStructureCss = '';
foreach ( $componentResponsiveStructureResult['files'] ?? array() as $componentResponsiveStructureFile ) {
    if ( is_array($componentResponsiveStructureFile) && 'style.css' === ($componentResponsiveStructureFile['path'] ?? null) ) {
        $componentResponsiveStructureCss = (string) ($componentResponsiveStructureFile['content'] ?? '');
    }
}
$assert('success' === ($componentResponsiveStructureResult['status'] ?? null), 'component-responsive-structure-transform-success');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-struct-section-feature-section\{[^}]*width:calc\(100% - 48px\)[^}]*max-width:1216px[^}]*margin-left:auto[^}]*margin-right:auto[^}]*height:auto[^}]*flex-direction:column[^}]*gap:32px/s', $componentResponsiveStructureCss) === 1, 'component-responsive-section-fluid-column-centered');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-struct-lead-lead-card\{[^}]*width:100%[^}]*height:auto/s', $componentResponsiveStructureCss) === 1, 'component-responsive-structural-child-maps-across-source-ids');

$reorderedResponsiveStructureResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Reordered Component Responsive Structure Fixture',
        'nodes' => array(
            array(
                'id' => 'reorder:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'box' => array('width' => 1440, 'height' => 600),
                'children' => array(
                    array(
                        'id' => 'reorder:section', 'type' => 'INSTANCE', 'name' => 'Feature section', 'source_id' => 'component:desktop-section', 'box' => array('width' => 1216, 'height' => 400),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'row', 'gap' => 44),
                        'children' => array(
                            array('id' => 'reorder:lead', 'type' => 'INSTANCE', 'name' => 'Lead card', 'source_id' => 'component:desktop-lead', 'box' => array('width' => 691, 'height' => 300)),
                            array('id' => 'reorder:list', 'type' => 'INSTANCE', 'name' => 'Card list', 'source_id' => 'component:desktop-list', 'box' => array('width' => 481, 'height' => 300)),
                        ),
                    ),
                ),
            ),
            array(
                'id' => 'reorder:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'box' => array('width' => 390, 'height' => 900),
                'children' => array(
                    array(
                        'id' => 'reorder:section-mobile', 'type' => 'INSTANCE', 'name' => 'Feature section', 'source_id' => 'component:mobile-section', 'box' => array('width' => 342, 'height' => 820),
                        'layout' => array('display' => 'flex', 'flex_direction' => 'column', 'gap' => 32),
                        'children' => array(
                            array('id' => 'reorder:list-mobile', 'type' => 'INSTANCE', 'name' => 'Card list', 'source_id' => 'component:mobile-list', 'box' => array('width' => 342, 'height' => 360)),
                            array('id' => 'reorder:lead-mobile', 'type' => 'INSTANCE', 'name' => 'Lead card', 'source_id' => 'component:mobile-lead', 'box' => array('width' => 342, 'height' => 420)),
                        ),
                    ),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'reorder:desktop', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
        array('frame_id' => 'reorder:desktop', 'viewport_width' => 1440.0, 'primary' => true),
        array('frame_id' => 'reorder:mobile', 'viewport_width' => 390.0, 'primary' => false),
    ))))
);
$reorderedResponsiveStructureCss = '';
foreach ( $reorderedResponsiveStructureResult['files'] ?? array() as $reorderedResponsiveStructureFile ) {
    if ( is_array($reorderedResponsiveStructureFile) && 'style.css' === ($reorderedResponsiveStructureFile['path'] ?? null) ) {
        $reorderedResponsiveStructureCss = (string) ($reorderedResponsiveStructureFile['content'] ?? '');
    }
}
$assert('success' === ($reorderedResponsiveStructureResult['status'] ?? null), 'reordered-responsive-structure-transform-success');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-reorder-lead-lead-card\{[^}]*width:100%[^}]*height:auto/s', $reorderedResponsiveStructureCss) === 1, 'reordered-responsive-unique-structural-child-maps-across-source-ids');
$assert(! preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-reorder-lead-lead-card\{[^}]*height:360px/s', $reorderedResponsiveStructureCss), 'reordered-responsive-unique-structural-child-avoids-ordinal-mismatch');

$absoluteComponentResponsiveResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Absolute Component Responsive Fixture',
        'nodes' => array(
            array(
                'id' => 'abs:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'box' => array('width' => 1440, 'height' => 600),
                'children' => array(
                    array('id' => 'abs:newsletter', 'type' => 'INSTANCE', 'name' => 'Newsletter signup', 'source_id' => 'component:newsletter-desktop', 'box' => array('x' => 112, 'y' => 0, 'width' => 1216, 'height' => 352), 'layout' => array('positioning' => 'absolute')),
                ),
            ),
            array(
                'id' => 'abs:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'box' => array('width' => 390, 'height' => 600),
                'children' => array(
                    array('id' => 'abs:newsletter-mobile', 'type' => 'INSTANCE', 'name' => 'Newsletter signup', 'source_id' => 'component:newsletter-mobile', 'box' => array('x' => 24, 'y' => 0, 'width' => 342, 'height' => 420), 'layout' => array('positioning' => 'absolute')),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'abs:desktop', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
        array('frame_id' => 'abs:desktop', 'viewport_width' => 1440.0, 'primary' => true),
        array('frame_id' => 'abs:mobile', 'viewport_width' => 390.0, 'primary' => false),
    ))))
);
$absoluteComponentResponsiveCss = '';
foreach ( $absoluteComponentResponsiveResult['files'] ?? array() as $absoluteComponentResponsiveFile ) {
    if ( is_array($absoluteComponentResponsiveFile) && 'style.css' === ($absoluteComponentResponsiveFile['path'] ?? null) ) {
        $absoluteComponentResponsiveCss = (string) ($absoluteComponentResponsiveFile['content'] ?? '');
    }
}
$assert('success' === ($absoluteComponentResponsiveResult['status'] ?? null), 'absolute-component-responsive-transform-success');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-abs-newsletter-newsletter-signup\{[^}]*width:calc\(100% - 48px\)[^}]*max-width:1216px[^}]*left:24px[^}]*right:auto[^}]*height:420px/s', $absoluteComponentResponsiveCss) === 1, 'absolute-component-responsive-width-follows-breakpoint');

$absoluteTextResponsiveResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Absolute Text Responsive Fixture',
        'nodes' => array(
            array(
                'id' => 'abstext:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'box' => array('width' => 1440, 'height' => 600),
                'children' => array(
                    array('id' => 'abstext:copy', 'type' => 'TEXT', 'name' => 'Footer copy', 'box' => array('x' => 435, 'y' => 91, 'width' => 899, 'height' => 25), 'layout' => array('positioning' => 'absolute'), 'figma_text' => array('characters' => 'Footer copy')),
                ),
            ),
            array(
                'id' => 'abstext:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'box' => array('width' => 390, 'height' => 600),
                'children' => array(
                    array('id' => 'abstext:copy-mobile', 'type' => 'TEXT', 'name' => 'Footer copy', 'box' => array('x' => 175, 'y' => 113, 'width' => 284, 'height' => 288), 'layout' => array('positioning' => 'absolute'), 'figma_text' => array('characters' => 'Footer copy')),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'abstext:desktop', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
        array('frame_id' => 'abstext:desktop', 'viewport_width' => 1440.0, 'primary' => true),
        array('frame_id' => 'abstext:mobile', 'viewport_width' => 390.0, 'primary' => false),
    ))))
);
$absoluteTextResponsiveCss = '';
foreach ( $absoluteTextResponsiveResult['files'] ?? array() as $absoluteTextResponsiveFile ) {
    if ( is_array($absoluteTextResponsiveFile) && 'style.css' === ($absoluteTextResponsiveFile['path'] ?? null) ) {
        $absoluteTextResponsiveCss = (string) ($absoluteTextResponsiveFile['content'] ?? '');
    }
}
$assert('success' === ($absoluteTextResponsiveResult['status'] ?? null), 'absolute-text-responsive-transform-success');
$assert(preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-abstext-copy-footer-copy\{[^}]*width:calc\(100% - 106px\)[^}]*max-width:899px[^}]*left:53px[^}]*right:auto/s', $absoluteTextResponsiveCss) === 1, 'absolute-text-responsive-position-centered-gutter');
$assert(! preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-abstext-copy-footer-copy\{[^}]*left:175px/s', $absoluteTextResponsiveCss), 'absolute-text-responsive-suppresses-raw-variant-left');

$responsiveSafetyResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Responsive Safety Fixture',
        'assets' => array(
            'safety-photo' => array(
                'name' => 'Safety Photo',
                'mime_type' => 'image/jpeg',
                'content' => 'safety image bytes',
            ),
        ),
        'nodes' => array(
            array(
                'id' => 'safety:desktop', 'type' => 'FRAME', 'name' => 'Desktop', 'box' => array('width' => 1440, 'height' => 900),
                'children' => array(
                    array(
                        'id' => 'safety:header', 'type' => 'FRAME', 'name' => 'Header', 'box' => array('width' => 1440, 'height' => 92),
                        'children' => array(
                            array('id' => 'safety:logo', 'type' => 'FRAME', 'name' => 'Logo', 'box' => array('x' => 112, 'y' => 28, 'width' => 228, 'height' => 35), 'layout' => array('positioning' => 'absolute')),
                            array(
                                'id' => 'safety:header-actions', 'type' => 'FRAME', 'name' => 'Frame 21', 'box' => array('x' => 404, 'y' => 24, 'width' => 924, 'height' => 44),
                                'layout' => array('positioning' => 'absolute', 'display' => 'flex', 'flex_direction' => 'row', 'justify_content' => 'flex-end', 'align_items' => 'baseline', 'gap' => 48),
                                'children' => array(
                                    array('id' => 'safety:nav', 'type' => 'FRAME', 'name' => 'Navigation', 'box' => array('width' => 559, 'height' => 26), 'layout' => array('display' => 'flex', 'flex_direction' => 'row', 'justify_content' => 'flex-end', 'align_items' => 'center', 'gap' => 32)),
                                ),
                            ),
                        ),
                    ),
                    array(
                        'id' => 'safety:footer', 'type' => 'FRAME', 'name' => 'Footer', 'box' => array('width' => 1440, 'height' => 483),
                        'children' => array(
                            array('id' => 'safety:newsletter', 'type' => 'INSTANCE', 'name' => 'Newsletter signup', 'source_id' => 'component:newsletter-desktop', 'box' => array('x' => 112, 'y' => 0, 'width' => 1216, 'height' => 352), 'layout' => array('positioning' => 'absolute')),
                            array('id' => 'safety:footer-row', 'type' => 'FRAME', 'name' => 'Frame 19', 'box' => array('x' => 0, 'y' => 352, 'width' => 1440, 'height' => 131), 'layout' => array('positioning' => 'absolute', 'display' => 'flex', 'flex_direction' => 'row', 'justify_content' => 'space-between', 'align_items' => 'center')),
                        ),
                    ),
                    array('id' => 'safety:service-image', 'type' => 'RECTANGLE', 'name' => 'Service Image', 'box' => array('width' => 538, 'height' => 381), 'asset_id' => 'safety-photo'),
                ),
            ),
            array(
                'id' => 'safety:mobile', 'type' => 'FRAME', 'name' => 'Mobile', 'box' => array('width' => 390, 'height' => 900),
                'children' => array(
                    array('id' => 'safety:mobile-shell', 'type' => 'FRAME', 'name' => 'Mobile-only shell', 'box' => array('width' => 342, 'height' => 900)),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'safety:desktop', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
        array('frame_id' => 'safety:desktop', 'viewport_width' => 1440.0, 'primary' => true),
        array('frame_id' => 'safety:mobile', 'viewport_width' => 390.0, 'primary' => false),
    ))))
);
$responsiveSafetyCss = '';
foreach ( $responsiveSafetyResult['files'] ?? array() as $responsiveSafetyFile ) {
    if ( is_array($responsiveSafetyFile) && 'style.css' === ($responsiveSafetyFile['path'] ?? null) ) {
        $responsiveSafetyCss = (string) ($responsiveSafetyFile['content'] ?? '');
    }
}
$assert('success' === ($responsiveSafetyResult['status'] ?? null), 'responsive-safety-transform-success');
$assert(preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-safety-header-actions-frame-21\{[^}]*width:100%[^}]*position:relative[^}]*left:auto[^}]*right:auto[^}]*top:auto[^}]*flex-wrap:wrap/s', $responsiveSafetyCss) === 1, 'responsive-safety-header-actions-defixed');
$assert(preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-safety-nav-navigation\{[^}]*width:100%[^}]*max-width:100%[^}]*flex-wrap:wrap/s', $responsiveSafetyCss) === 1, 'responsive-safety-navigation-wraps');
$assert(preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-safety-newsletter-newsletter-signup\{[^}]*width:calc\(100% - 48px\)[^}]*max-width:342px[^}]*left:24px/s', $responsiveSafetyCss) === 1, 'responsive-safety-newsletter-defixed');
$assert(preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-safety-footer-row-frame-19\{[^}]*position:relative[^}]*left:auto[^}]*top:auto[^}]*flex-wrap:wrap/s', $responsiveSafetyCss) === 1, 'responsive-safety-footer-row-defixed');
$assert(preg_match('/@media \(max-width:390px\)\{[\s\S]*\.figma-node-safety-service-image-service-image\{[^}]*width:100%[^}]*max-width:100%[^}]*height:auto[^}]*aspect-ratio:538 \/ 381/s', $responsiveSafetyCss) === 1, 'responsive-safety-clamps-mobile-image-leaf');
$assert(! preg_match('/@media \(max-width:915px\)\{[\s\S]*\.figma-node-safety-newsletter-newsletter-signup\{[^}]*width:calc\(100% - 48px\)/s', $responsiveSafetyCss), 'responsive-safety-fallbacks-do-not-leak-to-midpoint');

$desktopOnlyImageFallbackResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name' => 'Desktop-only image fallback fixture',
        'assets' => array(
            'desktop-only-photo' => array(
                'name' => 'Desktop Only Photo',
                'mime_type' => 'image/jpeg',
                'content' => 'desktop-only image bytes',
            ),
        ),
        'nodes' => array(
            array(
                'id' => 'desktop-only:root', 'type' => 'FRAME', 'name' => 'Desktop page', 'box' => array('width' => 1440, 'height' => 800),
                'layout' => array('display' => 'flex', 'flex_direction' => 'column'),
                'children' => array(
                    array('id' => 'desktop-only:image', 'type' => 'RECTANGLE', 'name' => 'Service Image', 'box' => array('width' => 538, 'height' => 381), 'asset_id' => 'desktop-only-photo'),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'desktop-only:root', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true)))
);
$desktopOnlyImageFallbackCss = '';
foreach ( $desktopOnlyImageFallbackResult['files'] ?? array() as $desktopOnlyImageFallbackFile ) {
    if ( is_array($desktopOnlyImageFallbackFile) && 'style.css' === ($desktopOnlyImageFallbackFile['path'] ?? null) ) {
        $desktopOnlyImageFallbackCss = (string) ($desktopOnlyImageFallbackFile['content'] ?? '');
    }
}
$assert('success' === ($desktopOnlyImageFallbackResult['status'] ?? null), 'desktop-only-image-fallback-transform-success');
$assert(str_contains($desktopOnlyImageFallbackCss, '@media (max-width:1439px)'), 'desktop-only-image-fallback-emits-fluid-containment-range');
$assert(preg_match('/@media \(max-width:767px\)\{[\s\S]*\.figma-node-desktop-only-image-service-image\{(?=[^}]*(?<!-)width:100%)(?=[^}]*max-width:100%)(?=[^}]*height:auto)(?=[^}]*aspect-ratio:538 \/ 381)[^}]*\}/s', $desktopOnlyImageFallbackCss) === 1, 'desktop-only-image-fallback-clamped-at-mobile');

$desktopOnlyAbsoluteFallbackResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name'   => 'Desktop-only absolute fallback fixture',
        'assets' => array(),
        'nodes'  => array(
            array(
                'id' => 'desktop-absolute:root', 'type' => 'FRAME', 'name' => 'Desktop Page', 'box' => array('width' => 1440, 'height' => 800),
                'children' => array(
                    array(
                        'id' => 'desktop-absolute:panel', 'type' => 'FRAME', 'name' => 'Offset Panel', 'box' => array('x' => 360, 'y' => 96, 'width' => 900, 'height' => 120),
                        'layout' => array('positioning' => 'absolute'),
                        'children' => array(
                            array('id' => 'desktop-absolute:text', 'type' => 'TEXT', 'name' => 'Offset Text', 'characters' => 'Fluid text should not retain a desktop left offset.', 'box' => array('x' => 24, 'y' => 24, 'width' => 520, 'height' => 32), 'layout' => array('positioning' => 'absolute')),
                        ),
                    ),
                ),
            ),
        ),
    ),
    array('pages' => array(array('frame_id' => 'desktop-absolute:root', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true)))
);
$desktopOnlyAbsoluteFallbackCss = '';
foreach ( $desktopOnlyAbsoluteFallbackResult['files'] ?? array() as $desktopOnlyAbsoluteFallbackFile ) {
    if ( is_array($desktopOnlyAbsoluteFallbackFile) && 'style.css' === ($desktopOnlyAbsoluteFallbackFile['path'] ?? null) ) {
        $desktopOnlyAbsoluteFallbackCss = (string) ($desktopOnlyAbsoluteFallbackFile['content'] ?? '');
    }
}
$assert('success' === ($desktopOnlyAbsoluteFallbackResult['status'] ?? null), 'desktop-only-absolute-fallback-transform-success');
$assert(preg_match('/@media \(max-width:1439px\)\{[\s\S]*\.figma-node-desktop-absolute-panel-offset-panel\{[^}]*width:100%[^}]*max-width:100%[^}]*left:0[^}]*right:auto/s', $desktopOnlyAbsoluteFallbackCss) === 1, 'desktop-only-absolute-fallback-fluid-container-resets-left');
$assert(preg_match('/@media \(max-width:767px\)\{[\s\S]*\.figma-node-desktop-absolute-panel-offset-panel\{[^}]*width:100%[^}]*max-width:100%[^}]*left:0[^}]*right:auto/s', $desktopOnlyAbsoluteFallbackCss) === 1, 'desktop-only-absolute-fallback-fluid-container-resets-left-at-mobile');
$assert(preg_match('/@media \(max-width:767px\)\{[\s\S]*\.figma-node-desktop-absolute-text-offset-text\{[^}]*width:100%[^}]*max-width:100%[^}]*left:0[^}]*right:auto/s', $desktopOnlyAbsoluteFallbackCss) === 1, 'desktop-only-absolute-fallback-fluid-text-resets-left');
