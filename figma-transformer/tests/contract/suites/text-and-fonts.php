<?php

declare(strict_types=1);

require_once __DIR__ . '/../TextLayoutContract.php';

$quadraticCommandBlob = chr(0)
    . chr(1) . pack('g', 0.0) . pack('g', 0.0)
    . chr(3) . pack('g', 4.0) . pack('g', 8.0) . pack('g', 8.0) . pack('g', 0.0)
    . chr(0);

blocks_engine_figma_transformer_run_text_layout_contract($assert, $fileContent, $quadraticCommandBlob);

blocks_engine_figma_transformer_run_text_style_contract($assert, $fileContent, $artifactQualitySignal, $artifactQualitySignalCodes);

blocks_engine_figma_transformer_run_inline_text_style_contract($assert, $fileContent);

// Font embedding: a known web font (Inter) resolves to a weight-aware Google Fonts
// @font-face import, while an unknown family (Skolar Latin) stays actionable. This
// mirrors the David Perell .fig matrix where Inter + Skolar Latin rendered in a
// fallback system font because no font CSS was emitted.
$fontEmbeddingResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Font Embedding Fixture',
    'nodes' => array(
        array(
            'id'       => 'fe:1',
            'type'     => 'FRAME',
            'name'     => 'Typography frame',
            'children' => array(
                array('id' => 'fe:2', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Bold heading', 'fontName' => array('family' => 'Inter', 'style' => 'Bold'), 'fontSize' => 48),
                array('id' => 'fe:3', 'type' => 'TEXT', 'name' => 'Body', 'characters' => 'Regular body copy', 'fontName' => array('family' => 'Inter', 'style' => 'Regular'), 'fontSize' => 18),
                array('id' => 'fe:4', 'type' => 'TEXT', 'name' => 'Serif accent', 'characters' => 'Serif accent', 'fontName' => array('family' => 'Skolar Latin', 'style' => 'Medium'), 'fontSize' => 24, 'style' => array('fontWeight' => 500)),
            ),
        ),
    ),
));
$fontEmbeddingCss = $fileContent($fontEmbeddingResult, 'style.css');
$fontEmbeddingDiagnostics = $fontEmbeddingResult['source_reports']['figma']['html']['transform_diagnostics'] ?? array();
$fontEmbeddingFonts = $fontEmbeddingDiagnostics['fonts'] ?? array();
$fontEmbeddingCodes = array_map(static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''), $fontEmbeddingResult['diagnostics'] ?? array());
$fontEmbeddingCoverage = array();
foreach ( is_array($fontEmbeddingFonts['coverage'] ?? null) ? $fontEmbeddingFonts['coverage'] : array() as $coverageEntry ) {
    $fontEmbeddingCoverage[(string) ($coverageEntry['family'] ?? '')] = $coverageEntry;
}
$assert(str_contains($fontEmbeddingCss, "@import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap');"), 'font-embedding-inter-cdn-import');
$assert(str_contains($fontEmbeddingCss, 'font-family:"Inter", sans-serif'), 'font-embedding-inter-fallback-stack');
$assert(str_contains($fontEmbeddingCss, 'font-family:"Skolar Latin", sans-serif'), 'font-embedding-skolar-fallback-stack');
$assert(true === ($fontEmbeddingFonts['materialized'] ?? null), 'font-embedding-materialized');
$assert(false === ($fontEmbeddingFonts['css_supplied'] ?? null), 'font-embedding-not-operator-supplied');
$assert(array('Inter') === ($fontEmbeddingFonts['resolved_css'] ?? null), 'font-embedding-inter-resolved');
$assert(array('Skolar Latin') === ($fontEmbeddingFonts['missing_css'] ?? null), 'font-embedding-skolar-unresolved');
$assert('cdn_google_fonts' === ($fontEmbeddingCoverage['Inter']['resolution'] ?? null) && array(400, 700) === ($fontEmbeddingCoverage['Inter']['weights'] ?? null), 'font-embedding-inter-coverage-weights');
$assert(true === ($fontEmbeddingCoverage['Skolar Latin']['needs_operator_font'] ?? null), 'font-embedding-skolar-needs-operator-font');
$assert(in_array('font_css_missing_for_source_font', $fontEmbeddingCodes, true) && 1 === count(array_filter($fontEmbeddingCodes, static fn (string $code): bool => 'font_css_missing_for_source_font' === $code)), 'font-embedding-single-unresolved-diagnostic');
$fontOverrideResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Font Override Fixture',
    'nodes' => array(
        array('id' => 'fo:1', 'type' => 'TEXT', 'name' => 'Override text', 'characters' => 'Override', 'fontName' => array('family' => 'Inter', 'style' => 'Regular'), 'fontSize' => 20),
    ),
), array('font_css' => '@font-face{font-family:"Inter";src:url("assets/inter.woff2") format("woff2")}'));
$fontOverrideCss = $fileContent($fontOverrideResult, 'style.css');
$fontOverrideFonts = $fontOverrideResult['source_reports']['figma']['html']['transform_diagnostics']['fonts'] ?? array();
$assert(str_starts_with($fontOverrideCss, '@font-face{font-family:"Inter";src:url("assets/inter.woff2") format("woff2")}'), 'font-embedding-operator-override-passthrough');
$assert(! str_contains($fontOverrideCss, 'fonts.googleapis.com'), 'font-embedding-operator-override-skips-cdn');
$assert(true === ($fontOverrideFonts['css_supplied'] ?? null) && array() === ($fontOverrideFonts['missing_css'] ?? null), 'font-embedding-operator-override-clears-missing');

// Barlow variant resolver: Barlow Condensed and Barlow Semi Condensed are distinct
// Google Fonts families (not axis parameters) and must emit separate CDN family specs.
$barlowVariantsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Barlow Variants Fixture',
    'nodes' => array(
        array(
            'id'       => 'bv:1',
            'type'     => 'FRAME',
            'name'     => 'Barlow frame',
            'children' => array(
                array('id' => 'bv:2', 'type' => 'TEXT', 'name' => 'Barlow heading', 'characters' => 'Barlow heading', 'fontName' => array('family' => 'Barlow', 'style' => 'Bold'), 'fontSize' => 32),
                array('id' => 'bv:3', 'type' => 'TEXT', 'name' => 'Barlow Condensed text', 'characters' => 'Condensed', 'fontName' => array('family' => 'Barlow Condensed', 'style' => 'Regular'), 'fontSize' => 16),
                array('id' => 'bv:4', 'type' => 'TEXT', 'name' => 'Barlow Semi Condensed text', 'characters' => 'Semi condensed', 'fontName' => array('family' => 'Barlow Semi Condensed', 'style' => 'Medium'), 'fontSize' => 16, 'style' => array('fontWeight' => 500)),
            ),
        ),
    ),
));
$barlowVariantsCss = $fileContent($barlowVariantsResult, 'style.css');
$barlowVariantsFonts = $barlowVariantsResult['source_reports']['figma']['html']['transform_diagnostics']['fonts'] ?? array();
$barlowVariantsCoverage = array();
foreach ( is_array($barlowVariantsFonts['coverage'] ?? null) ? $barlowVariantsFonts['coverage'] : array() as $coverageEntry ) {
    $barlowVariantsCoverage[(string) ($coverageEntry['family'] ?? '')] = $coverageEntry;
}
$assert(str_contains($barlowVariantsCss, 'family=Barlow+Condensed'), 'barlow-condensed-cdn-import');
$assert(str_contains($barlowVariantsCss, 'family=Barlow+Semi+Condensed'), 'barlow-semi-condensed-cdn-import');
$assert('cdn_google_fonts' === ($barlowVariantsCoverage['Barlow']['resolution'] ?? null), 'barlow-resolved-via-cdn');
$assert('cdn_google_fonts' === ($barlowVariantsCoverage['Barlow Condensed']['resolution'] ?? null), 'barlow-condensed-resolved-via-cdn');
$assert('cdn_google_fonts' === ($barlowVariantsCoverage['Barlow Semi Condensed']['resolution'] ?? null), 'barlow-semi-condensed-resolved-via-cdn');
$assert(false === ($barlowVariantsCoverage['Barlow Condensed']['needs_operator_font'] ?? null), 'barlow-condensed-no-operator-font-needed');
$assert(false === ($barlowVariantsCoverage['Barlow Semi Condensed']['needs_operator_font'] ?? null), 'barlow-semi-condensed-no-operator-font-needed');
$assert(array() === ($barlowVariantsFonts['missing_css'] ?? null), 'barlow-variants-all-resolved');

$multiPageGoogleFontsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Multi Page Google Fonts Fixture',
    'nodes' => array(
        array(
            'id'       => 'mpgf:home',
            'type'     => 'FRAME',
            'name'     => 'Home Desktop',
            'width'    => 1200,
            'height'   => 400,
            'children' => array(
                array('id' => 'mpgf:home-heading', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Home', 'fontName' => array('family' => 'Barlow Condensed', 'style' => 'Bold'), 'fontSize' => 48),
                array('id' => 'mpgf:home-body', 'type' => 'TEXT', 'name' => 'Body', 'characters' => 'Home body', 'fontName' => array('family' => 'Plus Jakarta Sans', 'style' => 'Medium'), 'fontSize' => 18),
            ),
        ),
        array(
            'id'       => 'mpgf:about',
            'type'     => 'FRAME',
            'name'     => 'About Desktop',
            'width'    => 1200,
            'height'   => 400,
            'children' => array(
                array('id' => 'mpgf:about-heading', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'About', 'fontName' => array('family' => 'Plus Jakarta Sans', 'style' => 'Bold'), 'fontSize' => 40),
                array('id' => 'mpgf:about-body', 'type' => 'TEXT', 'name' => 'Body', 'characters' => 'About body', 'fontName' => array('family' => 'Plus Jakarta Sans', 'style' => 'Medium'), 'fontSize' => 18),
            ),
        ),
    ),
), array('multi_page' => true, 'frame_ids' => array('mpgf:home', 'mpgf:about'), 'entry_frame_id' => 'mpgf:home'));
$multiPageGoogleFontsCss = $fileContent($multiPageGoogleFontsResult, 'style.css');
$assert(str_contains($multiPageGoogleFontsCss, "@import url('https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700&family=Plus+Jakarta+Sans:wght@500;700&display=swap');"), 'multi-page-google-fonts-import-keeps-semicolon-weights');
$assert(! str_contains($multiPageGoogleFontsCss, "family=Plus+Jakarta+Sans:wght@500\n700"), 'multi-page-google-fonts-import-not-split-at-weight-semicolon');

// Syne: a Google Fonts family that resolves via CDN.
// Cabinet Grotesk: a Fontshare-only font not present in the Google Fonts metadata
// endpoint — it appears as unresolved (needs_operator_font: true) when no operator
// font_css is supplied.
$syneResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Syne Cabinet Grotesk Fixture',
    'nodes' => array(
        array(
            'id'       => 'sc:1',
            'type'     => 'FRAME',
            'name'     => 'Design frame',
            'children' => array(
                array('id' => 'sc:2', 'type' => 'TEXT', 'name' => 'Syne text', 'characters' => 'Syne heading', 'fontName' => array('family' => 'Syne', 'style' => 'Bold'), 'fontSize' => 40),
                array('id' => 'sc:3', 'type' => 'TEXT', 'name' => 'Cabinet Grotesk text', 'characters' => 'Cabinet body', 'fontName' => array('family' => 'Cabinet Grotesk', 'style' => 'Regular'), 'fontSize' => 16),
            ),
        ),
    ),
));
$syneFonts = $syneResult['source_reports']['figma']['html']['transform_diagnostics']['fonts'] ?? array();
$syneCoverage = array();
foreach ( is_array($syneFonts['coverage'] ?? null) ? $syneFonts['coverage'] : array() as $coverageEntry ) {
    $syneCoverage[(string) ($coverageEntry['family'] ?? '')] = $coverageEntry;
}
$assert('cdn_google_fonts' === ($syneCoverage['Syne']['resolution'] ?? null), 'syne-resolved-via-cdn');
$assert('unresolved' === ($syneCoverage['Cabinet Grotesk']['resolution'] ?? null), 'cabinet-grotesk-not-on-google-fonts');
$assert(true === ($syneCoverage['Cabinet Grotesk']['needs_operator_font'] ?? null), 'cabinet-grotesk-needs-operator-font');

// System / web-safe fonts resolve via the generated system-fonts table
// (scripts/generate-system-fonts.php, sourced from Modern Font Stacks + the
// classic web-safe set). Helvetica Neue and Segoe UI are OS system faces that
// are NOT on Google Fonts: they must resolve `web_safe` with no @import and no
// operator-font diagnostic, carrying their generated fallback stacks. This
// mirrors the FSE Pilot Build Theme .fig parity diagnostic where Helvetica Neue
// was reported unresolved. Critically, a genuinely-unknown brand/custom face
// ("Acme Brand Sans") that is neither on Google Fonts nor in the system table
// must STILL resolve `unresolved` and raise font_css_missing_for_source_font —
// the generated table widens known-system coverage, it does not silence the
// parity signal for real custom typefaces.
$systemFontResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'System Font Fixture',
    'nodes' => array(
        array(
            'id'       => 'sf:1',
            'type'     => 'FRAME',
            'name'     => 'System font frame',
            'children' => array(
                array('id' => 'sf:2', 'type' => 'TEXT', 'name' => 'Helvetica Neue heading', 'characters' => 'Helvetica Neue heading', 'fontName' => array('family' => 'Helvetica Neue', 'style' => 'Bold'), 'fontSize' => 40),
                array('id' => 'sf:3', 'type' => 'TEXT', 'name' => 'Segoe UI body', 'characters' => 'Segoe UI body copy', 'fontName' => array('family' => 'Segoe UI', 'style' => 'Regular'), 'fontSize' => 16),
                array('id' => 'sf:4', 'type' => 'TEXT', 'name' => 'SF Mono code', 'characters' => 'SF Mono code', 'fontName' => array('family' => 'SF Mono', 'style' => 'Regular'), 'fontSize' => 14),
                array('id' => 'sf:5', 'type' => 'TEXT', 'name' => 'SF Pro Text label', 'characters' => 'SF Pro Text label', 'fontName' => array('family' => 'SF Pro Text', 'style' => 'Semibold'), 'fontSize' => 14),
                array('id' => 'sf:6', 'type' => 'TEXT', 'name' => 'SF UI Text label', 'characters' => 'SF UI Text label', 'fontName' => array('family' => 'SF UI Text', 'style' => 'Regular'), 'fontSize' => 14),
                array('id' => 'sf:7', 'type' => 'TEXT', 'name' => 'Brand heading', 'characters' => 'Brand heading', 'fontName' => array('family' => 'Acme Brand Sans', 'style' => 'Regular'), 'fontSize' => 24),
            ),
        ),
    ),
));
$systemFontCss = $fileContent($systemFontResult, 'style.css');
$systemFontFonts = $systemFontResult['source_reports']['figma']['html']['transform_diagnostics']['fonts'] ?? array();
$systemFontCodes = array_map(static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''), $systemFontResult['diagnostics'] ?? array());
$systemFontCoverage = array();
foreach ( is_array($systemFontFonts['coverage'] ?? null) ? $systemFontFonts['coverage'] : array() as $coverageEntry ) {
    $systemFontCoverage[(string) ($coverageEntry['family'] ?? '')] = $coverageEntry;
}
$assert('web_safe' === ($systemFontCoverage['Helvetica Neue']['resolution'] ?? null), 'helvetica-neue-resolves-web-safe');
$assert(false === ($systemFontCoverage['Helvetica Neue']['needs_operator_font'] ?? null), 'helvetica-neue-no-operator-font-needed');
$assert('"Helvetica Neue", Helvetica, Arial, sans-serif' === ($systemFontCoverage['Helvetica Neue']['fallback_stack'] ?? null), 'helvetica-neue-system-fallback-stack');
$assert('web_safe' === ($systemFontCoverage['Segoe UI']['resolution'] ?? null), 'segoe-ui-resolves-web-safe');
$assert(false === ($systemFontCoverage['Segoe UI']['needs_operator_font'] ?? null), 'segoe-ui-no-operator-font-needed');
$assert('"Segoe UI", Tahoma, Geneva, Verdana, sans-serif' === ($systemFontCoverage['Segoe UI']['fallback_stack'] ?? null), 'segoe-ui-system-fallback-stack');
$assert('web_safe' === ($systemFontCoverage['SF Mono']['resolution'] ?? null), 'sf-mono-resolves-web-safe');
$assert(false === ($systemFontCoverage['SF Mono']['needs_operator_font'] ?? null), 'sf-mono-no-operator-font-needed');
$assert('"SF Mono", Menlo, Monaco, Consolas, "Courier New", monospace' === ($systemFontCoverage['SF Mono']['fallback_stack'] ?? null), 'sf-mono-system-fallback-stack');
$assert('web_safe' === ($systemFontCoverage['SF Pro Text']['resolution'] ?? null), 'sf-pro-text-resolves-web-safe');
$assert(false === ($systemFontCoverage['SF Pro Text']['needs_operator_font'] ?? null), 'sf-pro-text-no-operator-font-needed');
$assert('"SF Pro Text", "SF Pro Display", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif' === ($systemFontCoverage['SF Pro Text']['fallback_stack'] ?? null), 'sf-pro-text-system-fallback-stack');
$assert('web_safe' === ($systemFontCoverage['SF UI Text']['resolution'] ?? null), 'sf-ui-text-resolves-web-safe');
$assert(false === ($systemFontCoverage['SF UI Text']['needs_operator_font'] ?? null), 'sf-ui-text-no-operator-font-needed');
$assert('"SF UI Text", "SF Pro Text", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif' === ($systemFontCoverage['SF UI Text']['fallback_stack'] ?? null), 'sf-ui-text-system-fallback-stack');
$assert(array() === array_values(array_intersect(array('Helvetica Neue', 'Segoe UI', 'SF Mono', 'SF Pro Text', 'SF UI Text'), $systemFontFonts['missing_css'] ?? array())), 'system-fonts-not-in-missing-css');
$assert(! str_contains($systemFontCss, 'Helvetica+Neue') && ! str_contains($systemFontCss, 'Segoe+UI') && ! str_contains($systemFontCss, 'SF+Mono') && ! str_contains($systemFontCss, 'SF+Pro+Text') && ! str_contains($systemFontCss, 'SF+UI+Text') && ! str_contains($systemFontCss, 'fonts.googleapis.com'), 'system-fonts-emit-no-cdn-import');
// Boundary: a genuinely-unknown custom typeface stays unresolved and keeps the diagnostic.
$assert('unresolved' === ($systemFontCoverage['Acme Brand Sans']['resolution'] ?? null), 'custom-font-stays-unresolved');
$assert(true === ($systemFontCoverage['Acme Brand Sans']['needs_operator_font'] ?? null), 'custom-font-needs-operator-font');
$assert(in_array('Acme Brand Sans', $systemFontFonts['missing_css'] ?? array(), true), 'custom-font-in-missing-css');
$assert(in_array('font_css_missing_for_source_font', $systemFontCodes, true), 'custom-font-raises-missing-diagnostic');

$fluidParagraphResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Fluid Paragraph Fixture',
    'nodes' => array(
        array(
            'id'         => 'fluid-copy:page',
            'type'       => 'FRAME',
            'name'       => 'Article Page',
            'width'      => 1200,
            'height'     => 600,
            'layoutMode' => 'VERTICAL',
            'children'   => array(
                array(
                    'id'       => 'fluid-copy:paragraph',
                    'type'     => 'TEXT',
                    'name'     => 'Paragraph',
                    'width'    => 640,
                    'height'   => 116,
                    'fontSize' => 18,
                    'characters' => 'Responsive prose should keep source words intact and wrap in CSS instead of baking desktop soft line breaks.',
                    'figma_text' => array(
                        'characters'     => 'Responsive prose should keep source words intact and wrap in CSS instead of baking desktop soft line breaks.',
                        'derived_layout' => array(
                            'lines' => array(
                                array('start' => 0, 'end' => 27),
                                array('start' => 27, 'end' => 59),
                                array('start' => 59, 'end' => 101),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$fluidParagraphHtml = $fileContent($fluidParagraphResult, 'index.html');
$fluidParagraphCss = $fileContent($fluidParagraphResult, 'style.css');
$fluidParagraphRule = blocks_engine_figma_transformer_contract_css_rule($fluidParagraphCss, '.figma-node-fluid-copy-paragraph-paragraph');
$assert(str_contains($fluidParagraphRule, 'width:100%') && str_contains($fluidParagraphRule, 'max-width:min(640px,72ch)') && str_contains($fluidParagraphRule, 'overflow-wrap:break-word') && str_contains($fluidParagraphRule, 'hyphens:auto') && ! str_contains($fluidParagraphRule, 'height:116px') && ! str_contains($fluidParagraphRule, 'white-space:'), 'fluid-paragraph-uses-intrinsic-max-width');
$assert(str_contains($fluidParagraphRule, 'flex-shrink:1') && str_contains($fluidParagraphRule, 'min-width:0'), 'fluid-paragraph-can-shrink-in-flex-flow');
$assert(str_contains($fluidParagraphHtml, 'source words intact') && ! str_contains($fluidParagraphHtml, "source\nwords"), 'fluid-paragraph-avoids-derived-soft-wrap-content');

// PER-FAMILY FONT OVERRIDES — verify that $familyOverrides fills in gaps
// without displacing the GF auto-import for other families. The design uses
// two font families: Inter (resolvable via Google Fonts CDN) and Brand Sans
// (not in GF, supplied via font_family_overrides). Expectations:
//   1. Emitted CSS contains the GF @import for Inter.
//   2. Emitted CSS contains the operator-supplied Brand Sans CSS.
//   3. family_overrides_applied in transform_diagnostics.fonts = ['Brand Sans'].
//   4. Inter is not in missing_css (unresolved_families).
//   5. Brand Sans is not in missing_css (unresolved_families).
$fontFamilyOverridesResult = blocks_engine_figma_transformer_transform_scenegraph(
    array(
        'name'  => 'Per-Family Font Override Fixture',
        'nodes' => array(
            array(
                'id'       => 'pffo:frame',
                'type'     => 'FRAME',
                'name'     => 'Hero',
                'width'    => 1200,
                'height'   => 600,
                'children' => array(
                    array(
                        'id'         => 'pffo:text-inter',
                        'type'       => 'TEXT',
                        'name'       => 'Inter Heading',
                        'characters' => 'Hello World',
                        'fontName'   => array('family' => 'Inter', 'style' => 'Regular'),
                        'fontSize'   => 32,
                        'fontWeight' => 400,
                    ),
                    array(
                        'id'         => 'pffo:text-brand',
                        'type'       => 'TEXT',
                        'name'       => 'Brand Heading',
                        'characters' => 'Brand Copy',
                        'fontName'   => array('family' => 'Brand Sans', 'style' => 'Regular'),
                        'fontSize'   => 24,
                        'fontWeight' => 400,
                    ),
                ),
            ),
        ),
    ),
    array(
        'font_family_overrides' => array(
            'brand sans' => "@import url('https://api.fontshare.com/v2/css?f[]=brand-sans@400&display=swap');",
        ),
    )
);
$fontFamilyOverridesCss = $fileContent($fontFamilyOverridesResult, 'style.css');
$fontFamilyOverridesFonts = $fontFamilyOverridesResult['source_reports']['figma']['html']['transform_diagnostics']['fonts'] ?? array();
$assert('success' === ($fontFamilyOverridesResult['status'] ?? null), 'per-family-override-transform-success');
$assert(str_contains($fontFamilyOverridesCss, 'fonts.googleapis.com'), 'per-family-override-css-contains-gf-import');
$assert(str_contains($fontFamilyOverridesCss, 'Inter'), 'per-family-override-css-gf-import-includes-inter');
$assert(str_contains($fontFamilyOverridesCss, "api.fontshare.com"), 'per-family-override-css-contains-operator-css');
$assert(array('Brand Sans') === ($fontFamilyOverridesFonts['family_overrides_applied'] ?? null), 'per-family-override-family-overrides-applied');
$assert(! in_array('Inter', $fontFamilyOverridesFonts['missing_css'] ?? array(), true), 'per-family-override-inter-not-unresolved');
$assert(! in_array('Brand Sans', $fontFamilyOverridesFonts['missing_css'] ?? array(), true), 'per-family-override-brand-sans-not-unresolved');
