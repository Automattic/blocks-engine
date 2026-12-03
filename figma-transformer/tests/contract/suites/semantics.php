<?php

declare(strict_types=1);

require_once __DIR__ . '/../FormControlContract.php';
require_once __DIR__ . '/../HtmlValidityContract.php';
require_once __DIR__ . '/../SemanticAccessibilityContract.php';
require_once __DIR__ . '/../LinkContract.php';

blocks_engine_figma_transformer_run_form_control_contract($assert, $fileContent);

blocks_engine_figma_transformer_run_html_validity_contract($assert, $fileContent);

blocks_engine_figma_transformer_run_semantic_accessibility_contract($assert, $fileContent);

blocks_engine_figma_transformer_run_link_contract($assert, $fileContent, $artifactQualitySignalCodes);

$landmarkGuardResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Landmark Guard Fixture',
    'nodes' => array(
        array(
            'id'       => 'landmark:root',
            'type'     => 'FRAME',
            'name'     => 'Marketing Page',
            'width'    => 1200,
            'height'   => 900,
            'children' => array(
                array(
                    'id'       => 'landmark:header',
                    'type'     => 'FRAME',
                    'name'     => 'Header',
                    'x'        => 0,
                    'y'        => 0,
                    'width'    => 1200,
                    'height'   => 96,
                    'children' => array(
                        array('id' => 'landmark:logo', 'type' => 'TEXT', 'name' => 'Logo', 'characters' => 'Agency', 'fontSize' => 24),
                        array('id' => 'landmark:about', 'type' => 'TEXT', 'name' => 'Menu Item', 'characters' => 'About', 'fontSize' => 16, 'hyperlink' => array('type' => 'URL', 'url' => 'https://example.com/about')),
                        array('id' => 'landmark:blog', 'type' => 'TEXT', 'name' => 'NewMenuItem', 'characters' => 'Blog', 'fontSize' => 16, 'hyperlink' => array('type' => 'URL', 'url' => 'https://example.com/blog')),
                    ),
                ),
                array(
                    'id'       => 'landmark:content-list',
                    'type'     => 'FRAME',
                    'name'     => 'Content List',
                    'x'        => 150,
                    'y'        => 220,
                    'width'    => 900,
                    'height'   => 300,
                    'children' => array(
                        array('id' => 'landmark:item-a', 'type' => 'TEXT', 'name' => 'List item one', 'characters' => 'Strategy', 'fontSize' => 24),
                        array('id' => 'landmark:item-b', 'type' => 'TEXT', 'name' => 'List item two', 'characters' => 'Design', 'fontSize' => 24),
                        array('id' => 'landmark:item-c', 'type' => 'TEXT', 'name' => 'List item three', 'characters' => 'Build', 'fontSize' => 24),
                    ),
                ),
                array(
                    'id'       => 'landmark:footer',
                    'type'     => 'FRAME',
                    'name'     => 'Footer Legal',
                    'x'        => 0,
                    'y'        => 780,
                    'width'    => 1200,
                    'height'   => 120,
                    'children' => array(
                        array('id' => 'landmark:legal', 'type' => 'TEXT', 'name' => 'Legal', 'characters' => 'All rights reserved.', 'fontSize' => 14),
                    ),
                ),
            ),
        ),
    ),
));
$landmarkGuardHtml = $fileContent($landmarkGuardResult, 'index.html');
$assert(str_contains($landmarkGuardHtml, '<header class="figma-node-landmark-header-header"'), 'landmark-explicit-header-still-header');
$assert(str_contains($landmarkGuardHtml, '<footer class="figma-node-landmark-footer-footer-legal"'), 'landmark-explicit-bottom-footer-still-footer');
$assert(! str_contains($landmarkGuardHtml, '<nav class="figma-node-landmark-about-menu-item"') && ! str_contains($landmarkGuardHtml, '<nav class="figma-node-landmark-blog-newmenuitem"'), 'landmark-menu-items-not-nav');
$assert(! str_contains($landmarkGuardHtml, '<footer class="figma-node-landmark-content-list-content-list"'), 'landmark-content-list-not-footer');

$lateHeaderResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Late Header Landmark Fixture',
    'nodes' => array(
        array(
            'id'       => 'late-header:root',
            'type'     => 'FRAME',
            'name'     => 'Home Page',
            'width'    => 1200,
            'height'   => 1600,
            'children' => array(
                array(
                    'id'       => 'late-header:decorative-bleed',
                    'type'     => 'FRAME',
                    'name'     => 'Hero Bleed',
                    'x'        => 0,
                    'y'        => -24,
                    'width'    => 1200,
                    'height'   => 220,
                    'children' => array(
                        array('id' => 'late-header:decorative-fill', 'type' => 'RECTANGLE', 'name' => 'Rectangle', 'width' => 1200, 'height' => 220),
                    ),
                ),
                array(
                    'id'       => 'late-header:header',
                    'type'     => 'FRAME',
                    'name'     => 'Header',
                    'x'        => 0,
                    'y'        => 0,
                    'width'    => 1200,
                    'height'   => 144,
                    'children' => array(
                        array('id' => 'late-header:logo', 'type' => 'TEXT', 'name' => 'Client Logo or Text', 'characters' => 'Treating The Whole Child', 'fontSize' => 28),
                        array('id' => 'late-header:nav-run', 'type' => 'TEXT', 'name' => 'Main Nav Link', 'characters' => 'News Handouts About Services Reviews FAQ Contact', 'fontSize' => 16),
                        array('id' => 'late-header:cta', 'type' => 'FRAME', 'name' => 'Button One', 'width' => 190, 'height' => 48, 'children' => array(
                            array('id' => 'late-header:cta-label', 'type' => 'TEXT', 'name' => 'Button One', 'characters' => 'Book an Appointment', 'fontSize' => 16),
                        )),
                    ),
                ),
                array(
                    'id'       => 'late-header:body',
                    'type'     => 'FRAME',
                    'name'     => 'Content',
                    'x'        => 0,
                    'y'        => 220,
                    'width'    => 1200,
                    'height'   => 1100,
                    'children' => array(
                        array('id' => 'late-header:heading', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Welcome', 'fontSize' => 48),
                        array('id' => 'late-header:copy', 'type' => 'TEXT', 'name' => 'Copy', 'characters' => 'A content band starts below the site chrome.', 'fontSize' => 18),
                    ),
                ),
            ),
        ),
    ),
));
$lateHeaderHtml = $fileContent($lateHeaderResult, 'index.html');
$assert(str_contains($lateHeaderHtml, '<header class="figma-node-late-header-header-header"'), 'semantic-top-anchored-explicit-header-emits-header');
$assert(! str_contains($lateHeaderHtml, '<div class="figma-node-late-header-header-header"'), 'semantic-top-anchored-explicit-header-not-div');

$linkedContentCardsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Linked Content Cards Fixture',
    'nodes' => array(
        array(
            'id'       => 'linked-cards:root',
            'type'     => 'FRAME',
            'name'     => 'Featured Content',
            'width'    => 1200,
            'height'   => 360,
            'children' => array(
                array('id' => 'linked-cards:item-1', 'type' => 'FRAME', 'name' => 'Story Preview', 'width' => 360, 'height' => 180, 'hyperlink' => array('type' => 'URL', 'url' => 'https://example.com/one'), 'children' => array(
                    array('id' => 'linked-cards:title-1', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'First story', 'fontSize' => 24),
                    array('id' => 'linked-cards:excerpt-1', 'type' => 'TEXT', 'name' => 'Excerpt', 'characters' => 'A short summary for the first story.', 'fontSize' => 16),
                )),
                array('id' => 'linked-cards:item-2', 'type' => 'FRAME', 'name' => 'Story Preview', 'width' => 360, 'height' => 180, 'hyperlink' => array('type' => 'URL', 'url' => 'https://example.com/two'), 'children' => array(
                    array('id' => 'linked-cards:title-2', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Second story', 'fontSize' => 24),
                    array('id' => 'linked-cards:excerpt-2', 'type' => 'TEXT', 'name' => 'Excerpt', 'characters' => 'A short summary for the second story.', 'fontSize' => 16),
                )),
                array('id' => 'linked-cards:item-3', 'type' => 'FRAME', 'name' => 'Story Preview', 'width' => 360, 'height' => 180, 'hyperlink' => array('type' => 'URL', 'url' => 'https://example.com/three'), 'children' => array(
                    array('id' => 'linked-cards:title-3', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Third story', 'fontSize' => 24),
                    array('id' => 'linked-cards:excerpt-3', 'type' => 'TEXT', 'name' => 'Excerpt', 'characters' => 'A short summary for the third story.', 'fontSize' => 16),
                )),
            ),
        ),
    ),
));
$linkedContentCardsHtml = $fileContent($linkedContentCardsResult, 'index.html');
$assert(str_contains($linkedContentCardsHtml, '<ul class="figma-node-linked-cards-root-featured-content"'), 'semantic-linked-content-cards-emit-list');
$assert(3 === substr_count($linkedContentCardsHtml, '<li class="figma-node-linked-cards-item-'), 'semantic-linked-content-card-items');

$navMenuItemsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Navigation Menu Items Fixture',
    'nodes' => array(
        array(
            'id'       => 'nav-menu:page',
            'type'     => 'FRAME',
            'name'     => 'Page',
            'width'    => 900,
            'height'   => 240,
            'children' => array(
                array(
                    'id'       => 'nav-menu:nav',
                    'type'     => 'FRAME',
                    'name'     => 'Navigation',
                    'width'    => 520,
                    'height'   => 48,
                    'children' => array(
                        array('id' => 'nav-menu:item-1', 'type' => 'FRAME', 'name' => 'Menu Item', 'width' => 90, 'height' => 26, 'children' => array(
                            array('id' => 'nav-menu:text-1', 'type' => 'TEXT', 'name' => 'Text', 'characters' => 'News', 'fontSize' => 24, 'fontWeight' => 700),
                        )),
                        array('id' => 'nav-menu:item-2', 'type' => 'FRAME', 'name' => 'Menu Item', 'width' => 110, 'height' => 26, 'children' => array(
                            array('id' => 'nav-menu:text-2', 'type' => 'TEXT', 'name' => 'Text', 'characters' => 'Reviews', 'fontSize' => 24, 'fontWeight' => 700),
                        )),
                    ),
                ),
                array('id' => 'nav-menu:title', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Actual Page Heading', 'fontSize' => 48, 'fontWeight' => 700),
                array('id' => 'nav-menu:copy', 'type' => 'TEXT', 'name' => 'Body', 'characters' => 'Body copy establishes the page text scale.', 'fontSize' => 16),
            ),
        ),
    ),
));
$navMenuItemsHtml = $fileContent($navMenuItemsResult, 'index.html');
$assert(1 === substr_count($navMenuItemsHtml, '<nav class="figma-node-nav-menu-nav-navigation"'), 'semantic-nav-menu-items-single-nav-container');
$assert(! str_contains($navMenuItemsHtml, '<nav class="figma-node-nav-menu-item-1-menu-item"'), 'semantic-nav-menu-item-not-nested-nav');
$assert(str_contains($navMenuItemsHtml, '<div class="figma-node-nav-menu-item-1-menu-item"'), 'semantic-nav-menu-item-stays-structural');
$assert(str_contains($navMenuItemsHtml, '<span class="figma-node-nav-menu-text-1-text'), 'semantic-nav-label-text-inline');
$assert(! str_contains($navMenuItemsHtml, '<h2 class="figma-node-nav-menu-text-1-text"') && ! str_contains($navMenuItemsHtml, '<h3 class="figma-node-nav-menu-text-1-text"') && ! str_contains($navMenuItemsHtml, '<h4 class="figma-node-nav-menu-text-1-text"') && ! str_contains($navMenuItemsHtml, '<h5 class="figma-node-nav-menu-text-1-text"') && ! str_contains($navMenuItemsHtml, '<h6 class="figma-node-nav-menu-text-1-text"'), 'semantic-nav-label-text-not-heading');

$directTextListResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Direct Text List Fixture',
    'nodes' => array(
        array(
            'id'       => 'direct-list:root',
            'type'     => 'FRAME',
            'name'     => 'Footer Shell',
            'width'    => 600,
            'height'   => 120,
            'children' => array(
                array(
                    'id'       => 'direct-list:links',
                    'type'     => 'FRAME',
                    'name'     => 'Frame 29',
                    'width'    => 265,
                    'height'   => 26,
                    'children' => array(
                        array('id' => 'direct-list:about', 'type' => 'TEXT', 'name' => 'Footer text', 'characters' => 'About', 'width' => 48, 'height' => 26, 'fontSize' => 16),
                        array('id' => 'direct-list:contact', 'type' => 'TEXT', 'name' => 'Footer text', 'characters' => 'Contact', 'width' => 64, 'height' => 26, 'fontSize' => 16),
                        array('id' => 'direct-list:privacy', 'type' => 'TEXT', 'name' => 'Footer text', 'characters' => 'Privacy Policy', 'width' => 105, 'height' => 26, 'fontSize' => 16),
                    ),
                ),
            ),
        ),
    ),
));
$directTextListHtml = $fileContent($directTextListResult, 'index.html');
$assert(str_contains($directTextListHtml, '<ul class="figma-node-direct-list-links-frame-29"'), 'semantic-direct-text-list-container');
$assert(3 === substr_count($directTextListHtml, '<li class="figma-node-direct-list-'), 'semantic-direct-text-list-items');
$assert(! preg_match('/<ul class="figma-node-direct-list-links-frame-29"[\s\S]*<(p|h[1-6]) class="figma-node-direct-list-/', $directTextListHtml), 'semantic-direct-text-list-avoids-block-text-children');

$paginationControlResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Flexible Pagination Fixture',
    'nodes' => array(
        array(
            'id'       => 'pager:row',
            'type'     => 'FRAME',
            'name'     => 'Pagination',
            'width'    => 1216,
            'height'   => 40,
            'layoutMode'            => 'HORIZONTAL',
            'primaryAxisAlignItems'  => 'SPACE_BETWEEN',
            'counterAxisAlignItems'  => 'CENTER',
            'children' => array(
                array('id' => 'pager:prev', 'type' => 'FRAME', 'name' => 'Previous', 'width' => 462, 'height' => 20, 'layoutGrow' => 1, 'children' => array(
                    array('id' => 'pager:prev-text', 'type' => 'TEXT', 'name' => 'Text', 'characters' => 'Previous', 'fontSize' => 16),
                )),
                array('id' => 'pager:numbers', 'type' => 'FRAME', 'name' => 'Pagination Numbers', 'width' => 292, 'height' => 40, 'layoutMode' => 'HORIZONTAL', 'children' => array(
                    array('id' => 'pager:n1', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '1', 'fontSize' => 16),
                    array('id' => 'pager:n2', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '2', 'fontSize' => 16),
                    array('id' => 'pager:ellipsis', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '...', 'fontSize' => 16),
                )),
                array('id' => 'pager:next', 'type' => 'FRAME', 'name' => 'Next', 'width' => 462, 'height' => 20, 'layoutGrow' => 1, 'children' => array(
                    array('id' => 'pager:next-text', 'type' => 'TEXT', 'name' => 'Text', 'characters' => 'Next', 'fontSize' => 16),
                )),
            ),
        ),
    ),
));
$paginationControlHtml = $fileContent($paginationControlResult, 'index.html');
$paginationControlCss = $fileContent($paginationControlResult, 'style.css');
$assert(str_contains($paginationControlCss, 'width:auto;height:20px;flex-grow:1'), 'pagination-flex-control-width-auto');
$assert(! str_contains($paginationControlCss, 'width:462px'), 'pagination-flex-control-drops-fixed-edge-widths');
$assert(str_contains($paginationControlHtml, '<span class="figma-node-pager-ellipsis-number'), 'pagination-ellipsis-not-heading');

// Section refinement (#247 / #288 follow-up): a page with a few genuine
// top-level bands wrapped around many deeply-nested containers (rows, columns,
// cards, wrappers) emits <section> only for the top-level bands. Nested
// structural frames stay <div>, so the page has single-digit sections rather
// than one per container (the real FSE fixture over-emitted 347 <section>s).
$buildNestedContainer = static function (string $idPrefix, int $depth) use (&$buildNestedContainer): array {
    $node = array(
        'id'     => $idPrefix,
        'type'   => 'FRAME',
        'name'   => 'Wrapper ' . $idPrefix,
        'x'      => 0,
        'y'      => 0,
        'width'  => 1000,
        'height' => 400,
    );
    if ( $depth > 0 ) {
        $node['children'] = array(
            $buildNestedContainer($idPrefix . '-row', $depth - 1),
            $buildNestedContainer($idPrefix . '-col', $depth - 1),
        );
    } else {
        $node['children'] = array(
            array('id' => $idPrefix . '-t', 'type' => 'TEXT', 'name' => 'Copy ' . $idPrefix, 'characters' => 'Some descriptive body copy for the band.', 'fontSize' => 16),
        );
    }

    return $node;
};
// Distinct top-level bands (different heading copy, different child shape and
// nesting depth) so they read as separate content regions, not as repeated
// list items. Each carries a deep wrapper tree of nested frames.
$makeBand = static function (string $id, string $name, float $y, int $wrapDepth, int $headingSize, string $body, float $height = 800.0) use ($buildNestedContainer): array {
    return array(
        'id'       => $id,
        'type'     => 'FRAME',
        'name'     => $name,
        'x'        => 0,
        'y'        => $y,
        'width'    => 1200,
        'height'   => $height,
        'children' => array(
            // A heading run plus a deeply-nested wrapper tree per band. Each
            // wrapper subtree contains many nested frames that, under the old
            // "every FRAME is a <section>" rule, each became a <section>.
            array('id' => $id . '-head', 'type' => 'TEXT', 'name' => $name . ' Heading', 'characters' => $name, 'fontSize' => $headingSize, 'fontWeight' => 700),
            array('id' => $id . '-sub', 'type' => 'TEXT', 'name' => $name . ' Sub', 'characters' => $body, 'fontSize' => 18),
            $buildNestedContainer($id . '-wrap', $wrapDepth),
        ),
    );
};
$nestingResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Section Refinement Fixture',
    'nodes' => array(
        array(
            'id'       => 'sr:root',
            'type'     => 'FRAME',
            'name'     => 'Page Root',
            'x'        => 0,
            'y'        => 0,
            'width'    => 1200,
            'height'   => 4000,
            'children' => array(
                // Distinct heights so the bands read as separate regions, not a
                // repeated card list, while each nests a deep wrapper subtree.
                $makeBand('sr:band-1', 'Overview Band', 0.0, 4, 40, 'A broad introduction to what this page is about.', 600.0),
                $makeBand('sr:band-2', 'Features Band', 700.0, 3, 34, 'The key capabilities, grouped for scanning.', 1000.0),
                $makeBand('sr:band-3', 'Pricing Band', 1800.0, 2, 30, 'Plans and prices laid out side by side.', 1400.0),
            ),
        ),
    ),
));
$nestingHtml = $fileContent($nestingResult, 'index.html');
$assert('success' === ($nestingResult['status'] ?? null), 'section-refinement-transform-success');
$nestingSectionCount = substr_count($nestingHtml, '<section');
// Exactly the three top-level bands are sections; the dozens of nested wrapper
// frames are not. A small, hand-authored-looking count, not hundreds.
$assert(3 === $nestingSectionCount, 'section-refinement-only-top-level-bands-are-sections');
$assert(str_contains($nestingHtml, '<section class="figma-node-sr-band-1-overview-band"'), 'section-refinement-band-1-is-section');
$assert(str_contains($nestingHtml, '<section class="figma-node-sr-band-3-pricing-band"'), 'section-refinement-band-3-is-section');
// Nested structural wrappers (depth >= 2) default to <div>, never <section>.
$assert(str_contains($nestingHtml, '<div class="figma-node-sr-band-1-wrap-wrapper-sr-band-1-wrap'), 'section-refinement-nested-wrapper-is-div');
$assert(! str_contains($nestingHtml, '<section class="figma-node-sr-band-1-wrap'), 'section-refinement-no-nested-section');
// A page whose top-level bands are emitted as root-level nodes (no single page
// wrapper) still gets each band as a <section> via the depth-0 path.
$rootLevelBandsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Root Level Bands Fixture',
    'nodes' => array(
        $makeBand('rl:band-1', 'Intro Band', 0.0, 3, 40, 'The opening statement for the whole page.', 700.0),
        $makeBand('rl:band-2', 'Detail Band', 900.0, 2, 30, 'Deeper detail in its own distinct region.', 1200.0),
    ),
));
$rootLevelHtml = $fileContent($rootLevelBandsResult, 'index.html');
$assert(2 === substr_count($rootLevelHtml, '<section'), 'section-refinement-root-level-bands-are-sections');

// HIDDEN LAYER SKIP: a designer-hidden child (node-level visible:false) must
// not emit to HTML, while a sibling without an explicit visible:false renders.
$hiddenLayerResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Hidden Layer Skip Fixture',
    'nodes' => array(
        array(
            'id'         => 'vis:frame',
            'type'       => 'FRAME',
            'name'       => 'Visibility frame',
            'width'      => 400,
            'height'     => 200,
            'layoutMode' => 'VERTICAL',
            'children'   => array(
                array(
                    'id'         => 'vis:visible-child',
                    'type'       => 'TEXT',
                    'name'       => 'Shown copy',
                    'characters' => 'Visible content stays',
                ),
                array(
                    'id'         => 'vis:hidden-child',
                    'type'       => 'TEXT',
                    'name'       => 'Hidden copy',
                    'visible'    => false,
                    'characters' => 'Hidden content must vanish',
                ),
            ),
        ),
    ),
));
$hiddenLayerHtml = $fileContent($hiddenLayerResult, 'index.html');
$assert('success' === ($hiddenLayerResult['status'] ?? null), 'hidden-layer-skip-transform-success');
$assert(str_contains($hiddenLayerHtml, 'data-figma-node-id="vis:visible-child"'), 'visible-sibling-emitted');
$assert(str_contains($hiddenLayerHtml, 'Visible content stays'), 'visible-sibling-text-emitted');
$assert(! str_contains($hiddenLayerHtml, 'data-figma-node-id="vis:hidden-child"'), 'hidden-node-id-not-emitted');
$assert(! str_contains($hiddenLayerHtml, 'Hidden content must vanish'), 'hidden-node-text-not-emitted');

// ──────────────────────────────────────────────────────────────────────────────
// PARITY FIX 2 — ul/ol CSS reset present in BOTH emit() and emitSite() paths.
// ──────────────────────────────────────────────────────────────────────────────
// Single-page path (emit()).
$ulResetSingleResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'UL Reset Single-Page Fixture',
    'nodes' => array(
        array(
            'id'   => 'ul:root',
            'type' => 'FRAME',
            'name' => 'Grid Root',
            'width'  => 1440,
            'height' => 900,
            'children' => array(
                array('id' => 'ul:item', 'type' => 'RECTANGLE', 'name' => 'Card', 'width' => 400, 'height' => 300),
            ),
        ),
    ),
));
$ulResetSingleCss = $fileContent($ulResetSingleResult, 'style.css');
$assert('success' === ($ulResetSingleResult['status'] ?? null), 'ul-reset-single-page-transform-success');
$assert(str_contains($ulResetSingleCss, 'ul,ol{margin:0;padding:0;list-style:none}'), 'ul-reset-single-page-present');

// Multi-page / emitSite() path.
$ulResetSiteResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emitSite(
    array(
        'name'   => 'UL Reset Site Fixture',
        'assets' => array(),
        'nodes'  => array(
            array('id' => 'ulsite:frame', 'type' => 'FRAME', 'name' => 'Home Page', 'width' => 1440, 'height' => 900, 'children' => array()),
        ),
    ),
    array(
        'pages' => array(
            array('frame_id' => 'ulsite:frame', 'name' => 'Home', 'path' => 'index.html', 'entrypoint' => true, 'variants' => array(
                array('frame_id' => 'ulsite:frame', 'viewport_width' => 1440.0, 'primary' => true),
            )),
        ),
    )
);
$ulResetSiteCss = '';
foreach ( $ulResetSiteResult['files'] ?? array() as $ulResetSiteFile ) {
    if ( is_array($ulResetSiteFile) && 'style.css' === ($ulResetSiteFile['path'] ?? null) ) {
        $ulResetSiteCss = (string) ($ulResetSiteFile['content'] ?? '');
    }
}
$assert('success' === ($ulResetSiteResult['status'] ?? null), 'ul-reset-site-path-transform-success');
$assert(str_contains($ulResetSiteCss, 'ul,ol{margin:0;padding:0;list-style:none}'), 'ul-reset-site-path-present');

$paginationSemanticsResult = blocks_engine_figma_transformer_transform_scenegraph(array(
    'name'  => 'Pagination Semantics Fixture',
    'nodes' => array(
        array(
            'id' => 'pag:root', 'type' => 'FRAME', 'name' => 'Root', 'width' => 1200, 'height' => 220,
            'layoutMode' => 'VERTICAL', 'itemSpacing' => 32,
            'children' => array(
                array(
                    'id' => 'pag:heading-row', 'type' => 'FRAME', 'name' => 'Heading with Separator', 'width' => 1200, 'height' => 48,
                    'layoutMode' => 'HORIZONTAL', 'counterAxisAlignItems' => 'CENTER', 'itemSpacing' => 24,
                    'children' => array(
                        array('id' => 'pag:heading', 'type' => 'TEXT', 'name' => 'Heading', 'characters' => 'Trending', 'width' => 169, 'height' => 48, 'fontSize' => 48, 'fontWeight' => 700, 'lineHeightPx' => 57.6),
                        array(
                            'id' => 'pag:separator-frame', 'type' => 'FRAME', 'name' => 'Frame 27', 'width' => 943, 'height' => 4,
                            'layoutMode' => 'HORIZONTAL', 'counterAxisAlignItems' => 'CENTER', 'paddingTop' => 4, 'paddingBottom' => 4,
                            'children' => array(
                                array('id' => 'pag:separator-vector', 'type' => 'VECTOR', 'name' => 'Vector 10', 'width' => 943, 'height' => 1),
                            ),
                        ),
                    ),
                ),
                array(
                    'id' => 'pag:controls', 'type' => 'FRAME', 'name' => 'Pagination', 'width' => 1216, 'height' => 40,
                    'layoutMode' => 'HORIZONTAL', 'primaryAxisAlignItems' => 'SPACE_BETWEEN', 'counterAxisAlignItems' => 'CENTER',
                    'children' => array(
                        array(
                            'id' => 'pag:previous', 'type' => 'FRAME', 'name' => 'Button', 'width' => 462, 'height' => 20,
                            'layoutMode' => 'HORIZONTAL',
                            'children' => array(
                                array(
                                    'id' => 'pag:previous-base', 'type' => 'FRAME', 'name' => '_Button base', 'width' => 100, 'height' => 20,
                                    'layoutMode' => 'HORIZONTAL', 'counterAxisAlignItems' => 'CENTER', 'primaryAxisAlignItems' => 'CENTER', 'itemSpacing' => 12,
                                    'children' => array(array('id' => 'pag:previous-text', 'type' => 'TEXT', 'name' => 'Text', 'characters' => 'Previous', 'width' => 68, 'height' => 26, 'fontSize' => 16)),
                                ),
                            ),
                        ),
                        array(
                            'id' => 'pag:numbers', 'type' => 'FRAME', 'name' => 'Pagination numbers', 'width' => 292, 'height' => 40,
                            'layoutMode' => 'HORIZONTAL', 'itemSpacing' => 2,
                            'children' => array(
                                array('id' => 'pag:n1', 'type' => 'FRAME', 'name' => '_Pagination number base', 'width' => 40, 'height' => 40, 'children' => array(array('id' => 'pag:t1', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '1'))),
                                array('id' => 'pag:n2', 'type' => 'FRAME', 'name' => '_Pagination number base', 'width' => 40, 'height' => 40, 'children' => array(array('id' => 'pag:t2', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '2'))),
                                array('id' => 'pag:n3', 'type' => 'FRAME', 'name' => '_Pagination number base', 'width' => 40, 'height' => 40, 'children' => array(array('id' => 'pag:t3', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '3'))),
                                array('id' => 'pag:n4', 'type' => 'FRAME', 'name' => '_Pagination number base', 'width' => 40, 'height' => 40, 'children' => array(array('id' => 'pag:t4', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '...'))),
                            ),
                        ),
                        array(
                            'id' => 'pag:next', 'type' => 'FRAME', 'name' => 'Button', 'width' => 462, 'height' => 20,
                            'layoutMode' => 'HORIZONTAL', 'primaryAxisAlignItems' => 'MAX',
                            'children' => array(
                                array(
                                    'id' => 'pag:next-base', 'type' => 'FRAME', 'name' => '_Button base', 'width' => 70, 'height' => 20,
                                    'layoutMode' => 'HORIZONTAL', 'counterAxisAlignItems' => 'CENTER', 'primaryAxisAlignItems' => 'CENTER', 'itemSpacing' => 12,
                                    'children' => array(array('id' => 'pag:next-text', 'type' => 'TEXT', 'name' => 'Text', 'characters' => 'Next', 'width' => 38, 'height' => 26, 'fontSize' => 16)),
                                ),
                            ),
                        ),
                    ),
                ),
            ),
        ),
    ),
));
$paginationSemanticsHtml = $fileContent($paginationSemanticsResult, 'index.html');
$paginationSemanticsCss = $fileContent($paginationSemanticsResult, 'style.css');
$assert('success' === ($paginationSemanticsResult['status'] ?? null), 'pagination-semantics-transform-success');
$assert(! preg_match('/<button[^>]*data-figma-node-id="pag:previous"[\s\S]*<button[^>]*data-figma-node-id="pag:previous-base"/', $paginationSemanticsHtml), 'pagination-previous-avoids-nested-button');
$assert(! preg_match('/<button[^>]*data-figma-node-id="pag:next"[\s\S]*<button[^>]*data-figma-node-id="pag:next-base"/', $paginationSemanticsHtml), 'pagination-next-avoids-nested-button');
$assert(str_contains($paginationSemanticsHtml, '<nav class="figma-node-pag-controls-pagination"') && str_contains($paginationSemanticsHtml, 'aria-label="Pagination"'), 'pagination-emits-labeled-navigation-landmark');
$assert(str_contains($paginationSemanticsHtml, '<ul class="figma-node-pag-numbers-pagination-numbers"'), 'pagination-numbers-still-list');
$paginationNumbersRule = blocks_engine_figma_transformer_contract_css_rule($paginationSemanticsCss, '.figma-node-pag-numbers-pagination-numbers');
$paginationNumberBaseRule = blocks_engine_figma_transformer_contract_css_rule($paginationSemanticsCss, '.figma-node-pag-n1-pagination-number-base');
$assert(! str_contains($paginationNumbersRule, 'list-style:disc') && ! str_contains($paginationNumbersRule, 'padding-left:1.5em'), 'pagination-numbers-avoid-content-list-marker-css');
$assert(! str_contains($paginationNumberBaseRule, 'display:list-item') && ! str_contains($paginationSemanticsCss, '.figma-node-pag-n1-pagination-number-base::before'), 'pagination-number-base-avoids-content-list-marker-display');
$assert(str_contains($paginationSemanticsCss, '.figma-node-pag-separator-frame-frame-27{') && str_contains($paginationSemanticsCss, 'align-self:center') && str_contains($paginationSemanticsCss, 'margin-top:-4.8px'), 'heading-separator-line-box-offset');

$paginationActiveUnderlayResult = ( new Automattic\BlocksEngine\FigmaTransformer\Html\StaticHtmlEmitter() )->emit(array(
    'schema' => 'blocks-engine/figma-transformer/scenegraph/v1',
    'nodes'  => array(
        array(
            'id' => 'active:content', 'type' => 'FRAME', 'name' => 'Content',
            'box' => array('width' => 40, 'height' => 40, 'coordinate_space' => 'local'),
            'layout' => array(
                'display' => 'flex', 'flex_direction' => 'row', 'justify_content' => 'center', 'align_items' => 'center',
            ),
            'children' => array(
                array(
                    'id' => 'active:ellipse', 'type' => 'ELLIPSE', 'name' => 'Ellipse',
                    'box' => array('x' => 2, 'y' => 2, 'width' => 36, 'height' => 36, 'coordinate_space' => 'local'),
                    'layout' => array('positioning' => 'absolute'),
                    'figma_paints' => array('fills' => array(array('type' => 'SOLID', 'color' => array('r' => 0, 'g' => 0, 'b' => 0, 'a' => 1)))),
                ),
                array(
                    'id' => 'active:number', 'type' => 'TEXT', 'name' => 'Number', 'characters' => '1',
                    'box' => array('x' => 16.5, 'y' => 14, 'width' => 7, 'height' => 12, 'coordinate_space' => 'local'),
                    'figma_text' => array('characters' => '1', 'style' => array('font_size' => 16, 'font_weight' => 700, 'color' => '#ffffff')),
                ),
            ),
        ),
    ),
));
$paginationActiveUnderlayCss = $fileContent($paginationActiveUnderlayResult, 'style.css');
$assert('success' === ($paginationActiveUnderlayResult['status'] ?? null), 'pagination-active-underlay-transform-success');
$assert(str_contains($paginationActiveUnderlayCss, '.figma-node-active-ellipse-ellipse{') && str_contains($paginationActiveUnderlayCss, 'z-index:1') && str_contains($paginationActiveUnderlayCss, 'pointer-events:none'), 'pagination-active-ellipse-underlay-z-index');
$assert(str_contains($paginationActiveUnderlayCss, '.figma-node-active-number-number{') && str_contains($paginationActiveUnderlayCss, 'z-index:2'), 'pagination-active-number-above-underlay');
