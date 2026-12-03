<?php

declare(strict_types=1);

use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphFrameClassifier;
use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphFrameInspector;
use Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphPagePlanner;

require_once __DIR__ . '/../LayoutFrameRoleContract.php';

blocks_engine_figma_transformer_run_layout_frame_role_contract($assert);

// NORMALIZE: raw sectionStatus tokens map onto a clean dev_status with the raw
// value carried for auditability.
$devStatusNormalizer = new \Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphNormalizer();
$devStatusSource = array(
    'name'  => 'Dev Status Site',
    'nodes' => array(
        array(
            'id'       => 'page:dev',
            'type'     => 'CANVAS',
            'name'     => 'Pages',
            'children' => array(
                array(
                    'id'            => 'section:ready',
                    'type'          => 'SECTION',
                    'name'          => 'Ready section',
                    'sectionStatus' => 'BUILD',
                    'children'      => array(
                        array(
                            'id'       => 'frame:ready-home',
                            'type'     => 'FRAME',
                            'name'     => 'Ready Home',
                            'width'    => 1440,
                            'height'   => 1400,
                            'children' => array(
                                array('id' => 'text:ready', 'type' => 'TEXT', 'name' => 'Ready title', 'characters' => 'Ready Hero'),
                            ),
                        ),
                    ),
                ),
                array(
                    'id'                => 'section:done',
                    'type'              => 'SECTION',
                    'name'              => 'Done section',
                    'sectionStatusInfo' => array('status' => 'COMPLETED'),
                    'children'          => array(
                        array(
                            'id'       => 'frame:done-about',
                            'type'     => 'FRAME',
                            'name'     => 'Done About',
                            'width'    => 1440,
                            'height'   => 1300,
                            'children' => array(
                                array('id' => 'text:done', 'type' => 'TEXT', 'name' => 'Done title', 'characters' => 'Done Hero'),
                            ),
                        ),
                    ),
                ),
                array(
                    'id'       => 'frame:wip',
                    'type'     => 'FRAME',
                    'name'     => 'WIP Draft',
                    'width'    => 1440,
                    'height'   => 1200,
                    'children' => array(
                        array('id' => 'text:wip', 'type' => 'TEXT', 'name' => 'WIP title', 'characters' => 'WIP Hero'),
                    ),
                ),
            ),
        ),
    ),
);
$devStatusNormalized = $devStatusNormalizer->normalize($devStatusSource);
$devStatusNodeMap = is_array($devStatusNormalized['node_map'] ?? null) ? $devStatusNormalized['node_map'] : array();
$assert('ready_for_dev' === ($devStatusNodeMap['section:ready']['dev_status'] ?? null), 'dev-status-normalizes-ready-for-dev');
$assert('BUILD' === ($devStatusNodeMap['section:ready']['dev_status_raw'] ?? null), 'dev-status-carries-raw-build-token');
$assert('completed' === ($devStatusNodeMap['section:done']['dev_status'] ?? null), 'dev-status-normalizes-completed');
$assert('COMPLETED' === ($devStatusNodeMap['section:done']['dev_status_raw'] ?? null), 'dev-status-carries-raw-completed-token');
$assert(! array_key_exists('dev_status', $devStatusNodeMap['frame:wip'] ?? array()), 'dev-status-absent-on-unmarked-frame');

// SELECT: dev-status is the PRIMARY signal — marked frames selected (completed
// first), unmarked WIP frame skipped, and selection_source records the signal.
$devStatusPlanner = new ScenegraphPagePlanner();
$devStatusPlan = $devStatusPlanner->plan($devStatusSource, array('include_all_pages' => true));
$devStatusPlanFrameIds = array_map(
    static fn (array $page): string => (string) ($page['frame_id'] ?? ''),
    is_array($devStatusPlan['pages'] ?? null) ? $devStatusPlan['pages'] : array()
);
$assert('dev_status' === ($devStatusPlan['selection_source'] ?? null), 'dev-status-drives-selection-source');
$assert(in_array('frame:ready-home', $devStatusPlanFrameIds, true), 'dev-status-selects-ready-frame');
$assert(in_array('frame:done-about', $devStatusPlanFrameIds, true), 'dev-status-selects-completed-frame');
$assert(! in_array('frame:wip', $devStatusPlanFrameIds, true), 'dev-status-skips-unmarked-wip-frame');
$assert('frame:done-about' === ($devStatusPlanFrameIds[0] ?? null), 'dev-status-completed-frame-ranks-first');

// DIAGNOSE: coverage report + selection_source populated and emitted.
$devStatusCoverage = is_array($devStatusPlan['dev_status_coverage'] ?? null) ? $devStatusPlan['dev_status_coverage'] : array();
$assert(true === ($devStatusCoverage['file_has_dev_status'] ?? null), 'dev-status-coverage-flags-presence');
$assert(1 === ($devStatusCoverage['sections']['ready_for_dev'] ?? null), 'dev-status-coverage-counts-ready-section');
$assert(1 === ($devStatusCoverage['sections']['completed'] ?? null), 'dev-status-coverage-counts-completed-section');
$assert(1 === ($devStatusCoverage['frames_effective']['ready_for_dev'] ?? null), 'dev-status-coverage-counts-ready-frame');
$assert(1 === ($devStatusCoverage['frames_effective']['completed'] ?? null), 'dev-status-coverage-counts-completed-frame');
$devStatusPlanDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    is_array($devStatusPlan['diagnostics'] ?? null) ? $devStatusPlan['diagnostics'] : array()
);
$assert(in_array('figma_dev_status_coverage', $devStatusPlanDiagnosticCodes, true), 'dev-status-coverage-diagnostic-emitted');

// FALLBACK: with NO dev-status anywhere, heuristics drive selection unchanged.
$heuristicSource = array(
    'name'  => 'Heuristic Site',
    'nodes' => array(
        array(
            'id'       => 'page:heur',
            'type'     => 'CANVAS',
            'name'     => 'Pages',
            'children' => array(
                array(
                    'id'       => 'frame:heur-home',
                    'type'     => 'FRAME',
                    'name'     => 'Home',
                    'width'    => 1440,
                    'height'   => 1400,
                    'children' => array(
                        array('id' => 'text:heur', 'type' => 'TEXT', 'name' => 'Heur title', 'characters' => 'Heur Hero'),
                    ),
                ),
            ),
        ),
    ),
);
$heuristicPlan = $devStatusPlanner->plan($heuristicSource, array('include_all_pages' => true));
$heuristicFrameIds = array_map(
    static fn (array $page): string => (string) ($page['frame_id'] ?? ''),
    is_array($heuristicPlan['pages'] ?? null) ? $heuristicPlan['pages'] : array()
);
$heuristicDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    is_array($heuristicPlan['diagnostics'] ?? null) ? $heuristicPlan['diagnostics'] : array()
);
$assert('heuristic' === ($heuristicPlan['selection_source'] ?? null), 'no-dev-status-falls-back-to-heuristic');
$assert(false === ($heuristicPlan['dev_status_coverage']['file_has_dev_status'] ?? null), 'no-dev-status-coverage-flags-absence');
$assert(array('frame:heur-home') === $heuristicFrameIds, 'no-dev-status-selects-heuristic-frame');
$assert(! in_array('figma_dev_status_coverage', $heuristicDiagnosticCodes, true), 'no-dev-status-omits-coverage-diagnostic');

// MATRIX: the standalone selector reports the driving signal and prefers
// dev-status candidates when present.
$matrixDevStatusCandidates = array(
    array('id' => 'm:ready', 'name' => 'Ready Home', 'type' => 'FRAME', 'score' => 100, 'width' => 1440, 'height' => 1400, 'text_count' => 4, 'dev_status' => 'ready_for_dev', 'parent' => array('type' => 'SECTION'), 'page' => array('name' => 'Pages')),
    array('id' => 'm:done', 'name' => 'Done About', 'type' => 'FRAME', 'score' => 90, 'width' => 1440, 'height' => 1300, 'text_count' => 3, 'dev_status' => 'completed', 'parent' => array('type' => 'SECTION'), 'page' => array('name' => 'Pages')),
    array('id' => 'm:wip', 'name' => 'WIP Draft', 'type' => 'FRAME', 'score' => 500, 'width' => 1440, 'height' => 1200, 'text_count' => 5, 'parent' => array('type' => 'CANVAS'), 'page' => array('name' => 'Pages')),
);
$assert('dev_status' === matrix_selection_source($matrixDevStatusCandidates), 'matrix-reports-dev-status-source');
$matrixDevStatusSelection = matrix_select_frame_ids(array('candidates' => $matrixDevStatusCandidates), 5);
$assert(in_array('m:done', $matrixDevStatusSelection, true) && in_array('m:ready', $matrixDevStatusSelection, true), 'matrix-selects-dev-status-frames');
$assert(! in_array('m:wip', $matrixDevStatusSelection, true), 'matrix-skips-unmarked-frame-despite-higher-score');
$assert('heuristic' === matrix_selection_source(array(
    array('id' => 'h:home', 'name' => 'Home', 'type' => 'FRAME', 'score' => 100, 'parent' => array('type' => 'CANVAS'), 'page' => array('name' => 'Pages')),
)), 'matrix-reports-heuristic-source-without-dev-status');

// INSPECT: candidates must surface the frame's own dev_status so the matrix
// frame-selector (which keys on $candidate['dev_status']) can prefer dev-marked
// frames. Without this the inspector handed the selector statusless candidates,
// so selection_source stayed 'heuristic' even when the file had dev statuses.
$inspectorDevStatusSource = array(
    'name'  => 'Inspector Dev Status',
    'nodes' => array(
        array(
            'id'       => 'canvas:1',
            'type'     => 'CANVAS',
            'name'     => 'Page 1',
            'children' => array(
                array('id' => 'frame:build', 'type' => 'FRAME', 'name' => 'Marked Home', 'width' => 1440, 'height' => 1400, 'sectionStatus' => 'BUILD', 'children' => array()),
                array('id' => 'frame:plain', 'type' => 'FRAME', 'name' => 'Plain Page', 'width' => 1440, 'height' => 1200, 'children' => array()),
            ),
        ),
    ),
);
$inspectorDevStatusResult = ( new Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphFrameInspector() )->inspect($inspectorDevStatusSource);
$inspectorCandidates = array();
foreach ( ( is_array($inspectorDevStatusResult['candidates'] ?? null) ? $inspectorDevStatusResult['candidates'] : array() ) as $inspectorCandidate ) {
    if ( is_array($inspectorCandidate) && isset($inspectorCandidate['id']) ) {
        $inspectorCandidates[(string) $inspectorCandidate['id']] = $inspectorCandidate;
    }
}
$assert('ready_for_dev' === ($inspectorCandidates['frame:build']['dev_status'] ?? null), 'inspector-surfaces-dev-status-on-candidate');
$assert(! array_key_exists('dev_status', $inspectorCandidates['frame:plain'] ?? array()), 'inspector-omits-dev-status-on-unmarked-candidate');
$assert('dev_status' === matrix_selection_source(array_values($inspectorCandidates)), 'inspector-candidates-drive-dev-status-selection');

// INSPECT: candidates must surface role + page_type so the matrix frame-selector
// can exclude design-system frames and prefer real pages by WP template type.
// Same plumbing pattern as dev_status (#283): the classifier runs on each
// candidate at inspect time so the selector sees role/page_type without needing
// to re-run classification downstream.
$inspectorRoleSource = array(
    'name'  => 'Inspector Role Classification',
    'nodes' => array(
        array(
            'id'       => 'canvas:rc',
            'type'     => 'CANVAS',
            'name'     => 'Pages',
            'children' => array(
                array('id' => 'frame:sg', 'type' => 'FRAME', 'name' => 'Style Guide', 'width' => 1440, 'height' => 2000, 'children' => array(
                    array('id' => 'sg:text', 'type' => 'TEXT', 'name' => 'Colors', 'characters' => 'Brand Colors'),
                )),
                array('id' => 'frame:home', 'type' => 'FRAME', 'name' => 'Home Page', 'width' => 1440, 'height' => 1600, 'children' => array(
                    array('id' => 'home:text', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome'),
                )),
                array('id' => 'frame:post', 'type' => 'FRAME', 'name' => 'Blog Post', 'width' => 1440, 'height' => 2400, 'children' => array(
                    array('id' => 'post:text', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'A Post'),
                )),
            ),
        ),
    ),
);
$inspectorRoleResult = ( new Automattic\BlocksEngine\FigmaTransformer\Scenegraph\ScenegraphFrameInspector() )->inspect($inspectorRoleSource);
$inspectorRoleCandidates = array();
foreach ( ( is_array($inspectorRoleResult['candidates'] ?? null) ? $inspectorRoleResult['candidates'] : array() ) as $rc ) {
    if ( is_array($rc) && isset($rc['id']) ) {
        $inspectorRoleCandidates[(string) $rc['id']] = $rc;
    }
}
// Design-system frames carry role=design_system and no page_type.
$assert(ScenegraphFrameClassifier::ROLE_DESIGN_SYSTEM === ($inspectorRoleCandidates['frame:sg']['role'] ?? null), 'inspector-surfaces-design-system-role');
$assert(! array_key_exists('page_type', $inspectorRoleCandidates['frame:sg'] ?? array()), 'inspector-omits-page-type-on-design-system');
// Real page frames carry role=page and the correct WP-template page_type.
$assert(ScenegraphFrameClassifier::ROLE_PAGE === ($inspectorRoleCandidates['frame:home']['role'] ?? null), 'inspector-surfaces-page-role-on-home');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_FRONT_PAGE === ($inspectorRoleCandidates['frame:home']['page_type'] ?? null), 'inspector-surfaces-front-page-type-on-home');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_SINGLE === ($inspectorRoleCandidates['frame:post']['page_type'] ?? null), 'inspector-surfaces-single-type-on-blog-post');
// Matrix selector must exclude design-system candidates before page selection.
$inspectorRoleCandidateList = array_values($inspectorRoleCandidates);
$matrixRoleIds = matrix_select_frame_ids(array('candidates' => $inspectorRoleCandidateList), 5);
$assert(! in_array('frame:sg', $matrixRoleIds, true), 'matrix-excludes-design-system-from-selection');
$assert(in_array('frame:home', $matrixRoleIds, true), 'matrix-selects-home-page-candidate');
$assert(in_array('frame:post', $matrixRoleIds, true), 'matrix-selects-blog-post-candidate');

// FRAME ROLE CLASSIFICATION (#247): top-level frames are classified into roles
// before any pixels are emitted. A "Style Guide" frame is a design_system frame
// (EXCLUDED from page selection); real pages each carry a WP-template-aligned
// page_type derived from name first, then content shape.
$classificationSource = array(
    'name'  => 'Classification Site',
    'nodes' => array(
        array(
            'id'       => 'canvas:cls',
            'type'     => 'CANVAS',
            'name'     => 'Pages',
            'children' => array(
                // Style guide: name-driven design_system, excluded from pages.
                array(
                    'id'       => 'frame:styleguide',
                    'type'     => 'FRAME',
                    'name'     => 'Style Guide',
                    'width'    => 1440,
                    'height'   => 2000,
                    'children' => array(
                        array('id' => 'sg:text', 'type' => 'TEXT', 'name' => 'Colors', 'characters' => 'Brand Colors'),
                    ),
                ),
                // Homepage → front_page.
                array(
                    'id'       => 'frame:homepage',
                    'type'     => 'FRAME',
                    'name'     => 'Homepage',
                    'width'    => 1440,
                    'height'   => 1600,
                    'children' => array(
                        array('id' => 'hp:text', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome Home'),
                    ),
                ),
                // Blog Post → single.
                array(
                    'id'       => 'frame:blogpost',
                    'type'     => 'FRAME',
                    'name'     => 'Blog Post',
                    'width'    => 1440,
                    'height'   => 2400,
                    'children' => array(
                        array('id' => 'bp:text', 'type' => 'TEXT', 'name' => 'Article Title', 'characters' => 'A Long Read'),
                    ),
                ),
                // Archive → archive.
                array(
                    'id'       => 'frame:archive',
                    'type'     => 'FRAME',
                    'name'     => 'Archive',
                    'width'    => 1440,
                    'height'   => 1800,
                    'children' => array(
                        array('id' => 'ar:text', 'type' => 'TEXT', 'name' => 'Latest Posts', 'characters' => 'Latest Posts'),
                    ),
                ),
                // About → generic page.
                array(
                    'id'       => 'frame:about',
                    'type'     => 'FRAME',
                    'name'     => 'About',
                    'width'    => 1440,
                    'height'   => 1500,
                    'children' => array(
                        array('id' => 'ab:text', 'type' => 'TEXT', 'name' => 'About copy', 'characters' => 'About us'),
                    ),
                ),
            ),
        ),
    ),
);
$classificationPlan = ( new ScenegraphPagePlanner() )->plan($classificationSource, array('include_all_pages' => true));
$classificationPages = is_array($classificationPlan['pages'] ?? null) ? $classificationPlan['pages'] : array();
$classificationByFrame = array();
foreach ( $classificationPages as $classificationPage ) {
    if ( is_array($classificationPage) && isset($classificationPage['frame_id']) ) {
        $classificationByFrame[(string) $classificationPage['frame_id']] = $classificationPage;
    }
}
$classificationFrameIds = array_keys($classificationByFrame);

$assert(! in_array('frame:styleguide', $classificationFrameIds, true), 'classification-style-guide-excluded-from-pages');
$assert(isset($classificationByFrame['frame:homepage']), 'classification-homepage-selected-as-page');
$assert(ScenegraphFrameClassifier::ROLE_PAGE === ($classificationByFrame['frame:homepage']['role'] ?? null), 'classification-homepage-role-page');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_FRONT_PAGE === ($classificationByFrame['frame:homepage']['page_type'] ?? null), 'classification-homepage-front-page');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_SINGLE === ($classificationByFrame['frame:blogpost']['page_type'] ?? null), 'classification-blog-post-single');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_ARCHIVE === ($classificationByFrame['frame:archive']['page_type'] ?? null), 'classification-archive-archive');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_PAGE === ($classificationByFrame['frame:about']['page_type'] ?? null), 'classification-about-generic-page');
$assert(is_array($classificationByFrame['frame:homepage']['classification_signals'] ?? null) && in_array('name:front_page', $classificationByFrame['frame:homepage']['classification_signals'], true), 'classification-homepage-signal-explained');

// COVERAGE: the page plan reports per-role and per-page-type counts, names the
// excluded design-system frame, and the diagnostic explains the exclusion.
$classificationCoverage = is_array($classificationPlan['classification_coverage'] ?? null) ? $classificationPlan['classification_coverage'] : array();
$assert('blocks-engine/figma-transformer/frame-classification/v1' === ($classificationCoverage['schema'] ?? null), 'classification-coverage-schema');
$assert(1 === ($classificationCoverage['roles'][ScenegraphFrameClassifier::ROLE_DESIGN_SYSTEM] ?? null), 'classification-coverage-counts-design-system');
$assert(4 === ($classificationCoverage['roles'][ScenegraphFrameClassifier::ROLE_PAGE] ?? null), 'classification-coverage-counts-pages');
$assert(1 === ($classificationCoverage['page_types'][ScenegraphFrameClassifier::PAGE_TYPE_FRONT_PAGE] ?? null), 'classification-coverage-counts-front-page');
$assert(1 === ($classificationCoverage['page_types'][ScenegraphFrameClassifier::PAGE_TYPE_SINGLE] ?? null), 'classification-coverage-counts-single');
$assert(1 === ($classificationCoverage['page_types'][ScenegraphFrameClassifier::PAGE_TYPE_ARCHIVE] ?? null), 'classification-coverage-counts-archive');
$assert(1 === ($classificationCoverage['page_types'][ScenegraphFrameClassifier::PAGE_TYPE_PAGE] ?? null), 'classification-coverage-counts-page');
$assert(in_array('frame:styleguide', $classificationCoverage['excluded_design_system_frame_ids'] ?? array(), true), 'classification-coverage-names-excluded-frame');
$classificationDiagnosticCodes = array_map(
    static fn (array $diagnostic): string => (string) ($diagnostic['code'] ?? ''),
    is_array($classificationPlan['diagnostics'] ?? null) ? $classificationPlan['diagnostics'] : array()
);
$assert(in_array('figma_frame_classification_coverage', $classificationDiagnosticCodes, true), 'classification-coverage-diagnostic-emitted');

$scopedHomeSource = array(
    'name'  => 'Scoped Home Site',
    'nodes' => array(
        array(
            'id'       => 'canvas:scoped-home',
            'type'     => 'CANVAS',
            'name'     => 'Design System Resources',
            'children' => array(
                array(
                    'id'       => 'frame:scoped-home',
                    'type'     => 'FRAME',
                    'name'     => 'Home',
                    'width'    => 1440,
                    'height'   => 2400,
                    'children' => array(
                        array('id' => 'scoped-home:text', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Marketing home page'),
                    ),
                ),
                array(
                    'id'       => 'frame:scoped-button',
                    'type'     => 'FRAME',
                    'name'     => 'Button',
                    'width'    => 320,
                    'height'   => 900,
                    'children' => array(
                        array('id' => 'scoped-button:text', 'type' => 'TEXT', 'name' => 'Label', 'characters' => 'Button'),
                    ),
                ),
            ),
        ),
    ),
);
$scopedHomePlan = ( new ScenegraphPagePlanner() )->plan($scopedHomeSource, array('include_all_pages' => true));
$scopedHomePages = is_array($scopedHomePlan['pages'] ?? null) ? $scopedHomePlan['pages'] : array();
$scopedHomeFrameIds = array_map(static fn (array $page): string => (string) ($page['frame_id'] ?? ''), $scopedHomePages);
$assert(in_array('frame:scoped-home', $scopedHomeFrameIds, true), 'classification-scoped-home-page-intent-overrides-design-system-scope');
$assert(! in_array('frame:scoped-button', $scopedHomeFrameIds, true), 'classification-scoped-generic-component-remains-design-system');

// CONTENT-SHAPE: classification is generic — a design-system frame with a
// GENERIC name still classifies as design_system from a swatch grid, and an
// unnamed list-of-cards page classifies as archive from its repeating structure.
$contentShapeSwatch = array();
for ( $swatchIndex = 0; $swatchIndex < 8; ++$swatchIndex ) {
    $contentShapeSwatch[] = array('id' => 'swatch:' . $swatchIndex, 'type' => 'RECTANGLE', 'name' => 'Swatch ' . $swatchIndex, 'width' => 80, 'height' => 80);
}
$contentShapeCards = array();
for ( $cardIndex = 0; $cardIndex < 4; ++$cardIndex ) {
    $contentShapeCards[] = array(
        'id'       => 'card:' . $cardIndex,
        'type'     => 'FRAME',
        'name'     => 'Card ' . $cardIndex,
        'width'    => 360,
        'height'   => 420,
        'children' => array(
            array('id' => 'card-img:' . $cardIndex, 'type' => 'RECTANGLE', 'name' => 'Thumb', 'width' => 360, 'height' => 200, 'fills' => array(array('type' => 'IMAGE', 'imageRef' => 'hash:' . $cardIndex))),
            array('id' => 'card-title:' . $cardIndex, 'type' => 'TEXT', 'name' => 'Card Title', 'characters' => 'Post ' . $cardIndex),
        ),
    );
}
$contentShapeSource = array(
    'name'  => 'Content Shape Site',
    'nodes' => array(
        array(
            'id'       => 'canvas:shape',
            'type'     => 'CANVAS',
            'name'     => 'Pages',
            'children' => array(
                array(
                    'id'       => 'frame:palette',
                    'type'     => 'FRAME',
                    'name'     => 'Foundations',
                    'width'    => 1440,
                    'height'   => 1600,
                    'children' => $contentShapeSwatch,
                ),
                array(
                    'id'       => 'frame:list',
                    'type'     => 'FRAME',
                    'name'     => 'Updates',
                    'width'    => 1440,
                    'height'   => 1800,
                    'children' => $contentShapeCards,
                ),
            ),
        ),
    ),
);
$contentShapePlan = ( new ScenegraphPagePlanner() )->plan($contentShapeSource, array('include_all_pages' => true));
$contentShapePages = is_array($contentShapePlan['pages'] ?? null) ? $contentShapePlan['pages'] : array();
$contentShapeByFrame = array();
foreach ( $contentShapePages as $contentShapePage ) {
    if ( is_array($contentShapePage) && isset($contentShapePage['frame_id']) ) {
        $contentShapeByFrame[(string) $contentShapePage['frame_id']] = $contentShapePage;
    }
}
$assert(! isset($contentShapeByFrame['frame:palette']), 'classification-content-swatch-grid-excluded');
$contentShapeCoverage = is_array($contentShapePlan['classification_coverage'] ?? null) ? $contentShapePlan['classification_coverage'] : array();
$assert(in_array('frame:palette', $contentShapeCoverage['excluded_design_system_frame_ids'] ?? array(), true), 'classification-content-swatch-grid-design-system');
$assert(ScenegraphFrameClassifier::PAGE_TYPE_ARCHIVE === ($contentShapeByFrame['frame:list']['page_type'] ?? null), 'classification-content-card-list-archive');
$assert(in_array('content:card_list', $contentShapeByFrame['frame:list']['classification_signals'] ?? array(), true), 'classification-content-card-list-signal');

$internalOnlySource = array(
    'nodes' => array(
        array(
            'id'       => 'canvas:public',
            'type'     => 'CANVAS',
            'name'     => 'Design',
            'children' => array(
                array(
                    'id'       => 'frame:public-home',
                    'type'     => 'FRAME',
                    'name'     => 'Home',
                    'width'    => 1440,
                    'height'   => 1600,
                    'children' => array(array('id' => 'home:text', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome')),
                ),
            ),
        ),
        array(
            'id'       => 'canvas:internal',
            'type'     => 'CANVAS',
            'name'     => 'Internal Only Canvas',
            'children' => array(
                array(
                    'id'       => 'frame:internal-button',
                    'type'     => 'FRAME',
                    'name'     => 'Button',
                    'width'    => 918,
                    'height'   => 2507,
                    'children' => array(array('id' => 'button:text', 'type' => 'TEXT', 'name' => 'Spec', 'characters' => 'Button state notes')),
                ),
            ),
        ),
    ),
);
$internalOnlyPlan = ( new ScenegraphPagePlanner() )->plan($internalOnlySource, array('include_all_pages' => true));
$internalOnlyFrameIds = array_map(
    static fn (array $page): string => (string) ($page['frame_id'] ?? ''),
    is_array($internalOnlyPlan['pages'] ?? null) ? $internalOnlyPlan['pages'] : array()
);
$assert(in_array('frame:public-home', $internalOnlyFrameIds, true), 'page-plan-internal-only-keeps-public-page');
$assert(! in_array('frame:internal-button', $internalOnlyFrameIds, true), 'page-plan-internal-only-canvas-filtered');
$internalOnlyFiltered = array_values(array_filter(
    is_array($internalOnlyPlan['source_frame_evidence']['filtered_candidates'] ?? null) ? $internalOnlyPlan['source_frame_evidence']['filtered_candidates'] : array(),
    static fn (array $evidence): bool => 'frame:internal-button' === ($evidence['frame_id'] ?? null)
));
$assert('internal_only_scope' === ($internalOnlyFiltered[0]['reason'] ?? null), 'page-plan-internal-only-source-frame-evidence-reason');
$assert('Internal Only Canvas' === ($internalOnlyFiltered[0]['scope_name'] ?? null), 'page-plan-internal-only-source-frame-evidence-scope');

// MULTI-PAGE SELECTION (#280/#242 FSE Pilot acceptance): `--multi-page` (no
// `frame_ids`) selects the TOP-LEVEL page frames on a canvas, groups each
// page's desktop+mobile variants into ONE responsive page, excludes the
// design-system frame, and ignores both nested annotation frames and oversized
// decorative boards. Backward compat: the SAME scenegraph with neither
// `multi_page` nor `frame_ids` still slices to a single page.
$multiPageSource = array(
    'name'  => 'Multi Page Selection Site',
    'nodes' => array(
        array(
            'id'       => 'canvas:mockups',
            'type'     => 'CANVAS',
            'name'     => 'Mockups (dev handoff)',
            'children' => array(
                // Home: a desktop + mobile pair → one responsive page. The
                // desktop frame also carries a NESTED annotation frame that must
                // never be selected as a page of its own.
                array(
                    'id'       => 'frame:home-desktop',
                    'type'     => 'FRAME',
                    'name'     => 'Home Page – Desktop',
                    'width'    => 1440,
                    'height'   => 3200,
                    'children' => array(
                        array('id' => 'home:hero', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome'),
                        array(
                            'id'       => 'frame:home-annotation',
                            'type'     => 'FRAME',
                            'name'     => 'Buttons',
                            'width'    => 240,
                            'height'   => 120,
                            'children' => array(
                                array('id' => 'home:btn', 'type' => 'TEXT', 'name' => 'Button label', 'characters' => 'Click'),
                            ),
                        ),
                    ),
                ),
                array(
                    'id'       => 'frame:home-mobile',
                    'type'     => 'FRAME',
                    'name'     => 'Home Page – Mobile',
                    'width'    => 390,
                    'height'   => 5200,
                    'children' => array(
                        array('id' => 'home-m:hero', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome'),
                    ),
                ),
                // Contact: a second desktop + mobile pair → one responsive page.
                array(
                    'id'       => 'frame:contact-desktop',
                    'type'     => 'FRAME',
                    'name'     => 'Contact – Desktop',
                    'width'    => 1440,
                    'height'   => 2000,
                    'children' => array(
                        array('id' => 'contact:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Contact us'),
                    ),
                ),
                array(
                    'id'       => 'frame:contact-mobile',
                    'type'     => 'FRAME',
                    'name'     => 'Contact – Mobile',
                    'width'    => 390,
                    'height'   => 2600,
                    'children' => array(
                        array('id' => 'contact-m:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Contact us'),
                    ),
                ),
                // Design-system frame: excluded from page selection by role.
                array(
                    'id'       => 'frame:styleguide',
                    'type'     => 'FRAME',
                    'name'     => 'Style Guide',
                    'width'    => 1440,
                    'height'   => 2000,
                    'children' => array(
                        array('id' => 'sg:swatch', 'type' => 'TEXT', 'name' => 'Colors', 'characters' => 'Brand Colors'),
                    ),
                ),
                // Oversized decorative divider board: off the page-width band, so
                // excluded as a non-page even though it is top-level on the canvas.
                array(
                    'id'       => 'frame:title-card',
                    'type'     => 'FRAME',
                    'name'     => 'Title Card',
                    'width'    => 2238,
                    'height'   => 291,
                    'children' => array(
                        array('id' => 'tc:label', 'type' => 'TEXT', 'name' => 'Section label', 'characters' => 'Mockups'),
                    ),
                ),
            ),
        ),
    ),
);
$multiPagePlan = ( new ScenegraphPagePlanner() )->plan($multiPageSource, array('multi_page' => true, 'max_pages' => 20));
$multiPageByFrame = array();
foreach ( $multiPagePlan['pages'] ?? array() as $multiPagePage ) {
    if ( is_array($multiPagePage) && isset($multiPagePage['frame_id']) ) {
        $multiPageByFrame[(string) $multiPagePage['frame_id']] = $multiPagePage;
    }
}
$multiPageFrameIds = array_keys($multiPageByFrame);
// (a) One responsive page per distinct page name (Home, Contact).
$assert(2 === ($multiPagePlan['page_count'] ?? null), 'multi-page-selects-one-page-per-distinct-name');
$assert(isset($multiPageByFrame['frame:home-desktop']), 'multi-page-home-primary-is-desktop');
$assert(true === ($multiPageByFrame['frame:home-desktop']['responsive'] ?? null)
    && 2 === ($multiPageByFrame['frame:home-desktop']['breakpoint_count'] ?? null), 'multi-page-home-groups-desktop-mobile');
$assert(array('frame:home-desktop', 'frame:home-mobile')
    === array_map(static fn (array $variant): string => (string) ($variant['frame_id'] ?? ''), $multiPageByFrame['frame:home-desktop']['variants'] ?? array()), 'multi-page-home-variants-widest-first');
$assert(isset($multiPageByFrame['frame:contact-desktop'])
    && true === ($multiPageByFrame['frame:contact-desktop']['responsive'] ?? null), 'multi-page-contact-groups-desktop-mobile');
// The `front_page`-classified page owns the index.html entrypoint, not whichever
// page merely ranked first.
$assert(ScenegraphFrameClassifier::PAGE_TYPE_FRONT_PAGE === ($multiPageByFrame['frame:home-desktop']['page_type'] ?? null), 'multi-page-home-classified-front-page');
$assert(true === ($multiPageByFrame['frame:home-desktop']['entrypoint'] ?? null)
    && 'index.html' === ($multiPageByFrame['frame:home-desktop']['path'] ?? null), 'multi-page-front-page-is-entrypoint');
$assert(false === ($multiPageByFrame['frame:contact-desktop']['entrypoint'] ?? null), 'multi-page-non-front-page-not-entrypoint');
// Responsive page slugs/paths strip the breakpoint token.
$assert('home-page' === ($multiPageByFrame['frame:home-desktop']['slug'] ?? null), 'multi-page-home-slug-normalized');
$assert('contact' === ($multiPageByFrame['frame:contact-desktop']['slug'] ?? null)
    && 'contact.html' === ($multiPageByFrame['frame:contact-desktop']['path'] ?? null), 'multi-page-contact-slug-and-path-normalized');
// (b) Nested annotation frame is NOT a page.
$assert(! in_array('frame:home-annotation', $multiPageFrameIds, true), 'multi-page-nested-frame-not-a-page');
// (c) Design-system frame is excluded from pages (and reported as such).
$assert(! in_array('frame:styleguide', $multiPageFrameIds, true), 'multi-page-design-system-excluded');
$assert(in_array('frame:styleguide', $multiPagePlan['classification_coverage']['excluded_design_system_frame_ids'] ?? array(), true), 'multi-page-design-system-reported-excluded');
// Oversized decorative board is excluded as a non-page.
$assert(! in_array('frame:title-card', $multiPageFrameIds, true), 'multi-page-oversized-divider-not-a-page');
// (d) Backward compat: no multi_page / no frame_ids → single page.
$singlePagePlan = ( new ScenegraphPagePlanner() )->plan($multiPageSource);
$assert(1 === ($singlePagePlan['page_count'] ?? null), 'multi-page-backward-compat-single-page-default');

// ORPHAN MOBILE MENU EXCLUSION: when a .fig file has responsive desktop+mobile
// page pairs AND contains an extra lone mobile-width frame whose name matches a
// nav/menu component pattern and whose page_type is unknown, the orphan frame
// must be excluded from page selection. The 5 real pages must be completely
// unaffected. This is the regression that the FSE Pilot "Mobile Menu" frame
// triggered — a component demo of the open-menu state, not a real page.
$orphanMenuSource = array(
    'name'  => 'FSE Pilot Orphan Menu Demo',
    'nodes' => array(
        array(
            'id'       => 'canvas:fse',
            'type'     => 'CANVAS',
            'name'     => 'FSE Pilot',
            'children' => array(
                // Home Page: responsive desktop + mobile pair.
                array(
                    'id'       => 'frame:home-d',
                    'type'     => 'FRAME',
                    'name'     => 'Home Page – Desktop',
                    'width'    => 1440,
                    'height'   => 3200,
                    'children' => array(
                        array('id' => 'home-d:hero', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome'),
                    ),
                ),
                array(
                    'id'       => 'frame:home-m',
                    'type'     => 'FRAME',
                    'name'     => 'Home Page – Mobile',
                    'width'    => 390,
                    'height'   => 5200,
                    'children' => array(
                        array('id' => 'home-m:hero', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome'),
                    ),
                ),
                // Blog Post: responsive pair.
                array(
                    'id'       => 'frame:blog-d',
                    'type'     => 'FRAME',
                    'name'     => 'Blog Post – Desktop',
                    'width'    => 1440,
                    'height'   => 4000,
                    'children' => array(
                        array('id' => 'blog-d:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Post Title'),
                    ),
                ),
                array(
                    'id'       => 'frame:blog-m',
                    'type'     => 'FRAME',
                    'name'     => 'Blog Post – Mobile',
                    'width'    => 390,
                    'height'   => 6000,
                    'children' => array(
                        array('id' => 'blog-m:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Post Title'),
                    ),
                ),
                // Orphan mobile menu frame: a component demo of the open-menu
                // state — lone mobile-width, no desktop sibling, unknown page_type.
                // Matches the FSE Pilot node 4210:11834 "Mobile Menu" pattern.
                array(
                    'id'       => 'frame:mobile-menu',
                    'type'     => 'FRAME',
                    'name'     => 'Mobile Menu',
                    'width'    => 390,
                    'height'   => 844,
                    'children' => array(
                        array('id' => 'mm:link1', 'type' => 'TEXT', 'name' => 'Nav link', 'characters' => 'Home'),
                        array('id' => 'mm:link2', 'type' => 'TEXT', 'name' => 'Nav link', 'characters' => 'About'),
                    ),
                ),
            ),
        ),
    ),
);
$orphanMenuPlan = ( new ScenegraphPagePlanner() )->plan($orphanMenuSource, array('multi_page' => true, 'max_pages' => 20));
$orphanMenuByFrame = array();
foreach ( $orphanMenuPlan['pages'] ?? array() as $orphanMenuPage ) {
    if ( is_array($orphanMenuPage) && isset($orphanMenuPage['frame_id']) ) {
        $orphanMenuByFrame[(string) $orphanMenuPage['frame_id']] = $orphanMenuPage;
    }
}
$orphanMenuFrameIds = array_keys($orphanMenuByFrame);
// Real pages: the two responsive pairs must be selected.
$assert(2 === ($orphanMenuPlan['page_count'] ?? null), 'orphan-menu-two-real-pages-selected');
$assert(isset($orphanMenuByFrame['frame:home-d']), 'orphan-menu-home-desktop-selected');
$assert(true === ($orphanMenuByFrame['frame:home-d']['responsive'] ?? null), 'orphan-menu-home-is-responsive');
$assert(isset($orphanMenuByFrame['frame:blog-d']), 'orphan-menu-blog-desktop-selected');
$assert(true === ($orphanMenuByFrame['frame:blog-d']['responsive'] ?? null), 'orphan-menu-blog-is-responsive');
// Orphan mobile menu frame must be excluded from page selection.
$assert(! in_array('frame:mobile-menu', $orphanMenuFrameIds, true), 'orphan-menu-mobile-menu-excluded');

// REGRESSION GUARD — mobile-only site: when the file has NO responsive pairs
// (all frames are mobile-width with no desktop counterpart), a mobile-width
// frame with a menu-like name must NOT be excluded, because the file is a
// genuine mobile-only design, not a file with orphan component demos.
$mobileOnlySource = array(
    'name'  => 'Mobile Only Site',
    'nodes' => array(
        array(
            'id'       => 'canvas:mob',
            'type'     => 'CANVAS',
            'name'     => 'Mobile Pages',
            'children' => array(
                // A genuine mobile-only home page.
                array(
                    'id'       => 'frame:mob-home',
                    'type'     => 'FRAME',
                    'name'     => 'Home',
                    'width'    => 390,
                    'height'   => 3200,
                    'children' => array(
                        array('id' => 'mob-home:hero', 'type' => 'TEXT', 'name' => 'Hero', 'characters' => 'Welcome'),
                    ),
                ),
                // A genuine mobile-only page whose name contains "Mobile Menu" —
                // must NOT be filtered because the file has no responsive pairs.
                array(
                    'id'       => 'frame:mob-menu',
                    'type'     => 'FRAME',
                    'name'     => 'Mobile Menu',
                    'width'    => 390,
                    'height'   => 844,
                    'children' => array(
                        array('id' => 'mob-menu:link', 'type' => 'TEXT', 'name' => 'Link', 'characters' => 'Home'),
                    ),
                ),
            ),
        ),
    ),
);
$mobileOnlyPlan = ( new ScenegraphPagePlanner() )->plan($mobileOnlySource, array('multi_page' => true, 'max_pages' => 20));
$mobileOnlyByFrame = array();
foreach ( $mobileOnlyPlan['pages'] ?? array() as $mobileOnlyPage ) {
    if ( is_array($mobileOnlyPage) && isset($mobileOnlyPage['frame_id']) ) {
        $mobileOnlyByFrame[(string) $mobileOnlyPage['frame_id']] = $mobileOnlyPage;
    }
}
// Both frames must survive in a mobile-only file (no responsive pairs present).
$assert(isset($mobileOnlyByFrame['frame:mob-home']), 'mobile-only-home-selected');
$assert(isset($mobileOnlyByFrame['frame:mob-menu']), 'mobile-only-menu-page-not-excluded');
$assert(2 === ($mobileOnlyPlan['page_count'] ?? null), 'mobile-only-two-pages-selected');

// CROSS-CANVAS EXPLORATION FILTER: files commonly retain full-page drafts in
// revision canvases (Design, Design v2, Design v3) plus wireframes/dev-reference
// canvases. Same normalized page identity + device + width across canvases is an
// alternate draft of one page, not separate site routes. Unique reference-only
// pages still survive because there is no design duplicate to supersede them.
$crossCanvasSource = array(
    'name'  => 'Cross Canvas Exploration Site',
    'nodes' => array(
        array(
            'id'       => 'canvas:wireframes',
            'type'     => 'CANVAS',
            'name'     => 'Wireframes',
            'children' => array(
                array('id' => 'frame:w-course', 'type' => 'FRAME', 'name' => 'Course', 'width' => 1440, 'height' => 1900, 'children' => array(
                    array('id' => 'w-course:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Course'),
                )),
                array('id' => 'frame:w-about', 'type' => 'FRAME', 'name' => 'About', 'width' => 1440, 'height' => 1500, 'children' => array(
                    array('id' => 'w-about:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'About'),
                )),
            ),
        ),
        array(
            'id'       => 'canvas:design-v2',
            'type'     => 'CANVAS',
            'name'     => 'Design v2',
            'children' => array(
                array('id' => 'frame:v2-course', 'type' => 'FRAME', 'name' => 'Course', 'width' => 1440, 'height' => 2050, 'children' => array(
                    array('id' => 'v2-course:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Course'),
                )),
            ),
        ),
        array(
            'id'       => 'canvas:design-v3',
            'type'     => 'CANVAS',
            'name'     => 'Design v3',
            'children' => array(
                array('id' => 'frame:v3-course', 'type' => 'FRAME', 'name' => 'Course', 'width' => 1440, 'height' => 2200, 'children' => array(
                    array('id' => 'v3-course:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Course'),
                )),
                array('id' => 'frame:v3-course-mobile', 'type' => 'FRAME', 'name' => 'Course - Mobile', 'width' => 390, 'height' => 2600, 'children' => array(
                    array('id' => 'v3-course-mobile:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Course'),
                )),
            ),
        ),
        array(
            'id'       => 'canvas:backgrounds',
            'type'     => 'CANVAS',
            'name'     => 'Backgrounds - for dev',
            'children' => array(
                array('id' => 'frame:bg-course', 'type' => 'FRAME', 'name' => 'Course', 'width' => 1440, 'height' => 2100, 'children' => array(
                    array('id' => 'bg-course:title', 'type' => 'TEXT', 'name' => 'Title', 'characters' => 'Course background'),
                )),
            ),
        ),
    ),
);
$crossCanvasPlan = ( new ScenegraphPagePlanner() )->plan($crossCanvasSource, array('multi_page' => true, 'max_pages' => 20));
$crossCanvasByFrame = array();
foreach ( $crossCanvasPlan['pages'] ?? array() as $crossCanvasPage ) {
    if ( is_array($crossCanvasPage) && isset($crossCanvasPage['frame_id']) ) {
        $crossCanvasByFrame[(string) $crossCanvasPage['frame_id']] = $crossCanvasPage;
    }
}
$crossCanvasFrameIds = array_keys($crossCanvasByFrame);
$assert(isset($crossCanvasByFrame['frame:v3-course']), 'cross-canvas-keeps-latest-design-frame');
$assert(isset($crossCanvasByFrame['frame:w-about']), 'cross-canvas-keeps-unique-wireframe-only-page');
$assert(isset($crossCanvasByFrame['frame:v3-course']['variants']) && array('frame:v3-course', 'frame:v3-course-mobile') === array_map(static fn (array $variant): string => (string) ($variant['frame_id'] ?? ''), $crossCanvasByFrame['frame:v3-course']['variants']), 'cross-canvas-preserves-responsive-variants');
$assert(! in_array('frame:w-course', $crossCanvasFrameIds, true), 'cross-canvas-filters-wireframe-duplicate');
$assert(! in_array('frame:v2-course', $crossCanvasFrameIds, true), 'cross-canvas-filters-older-design-duplicate');
$assert(! in_array('frame:bg-course', $crossCanvasFrameIds, true), 'cross-canvas-filters-dev-reference-duplicate');
$crossCanvasFilteredReasons = array();
foreach ( $crossCanvasPlan['source_frame_evidence']['filtered_candidates'] ?? array() as $evidence ) {
    if ( is_array($evidence) ) {
        $crossCanvasFilteredReasons[(string) ($evidence['frame_id'] ?? '')] = (string) ($evidence['reason'] ?? '');
    }
}
$assert('cross_canvas_exploration_frame' === ($crossCanvasFilteredReasons['frame:w-course'] ?? null), 'cross-canvas-source-frame-evidence-wireframe-reason');
$assert('cross_canvas_exploration_frame' === ($crossCanvasFilteredReasons['frame:v2-course'] ?? null), 'cross-canvas-source-frame-evidence-older-design-reason');

$frameInspector = new ScenegraphFrameInspector();
$assert('6-blog' === $frameInspector->normalizedPageName('6_Blog_1440') && '6-blog' === $frameInspector->normalizedPageName('6_Blog_375'), 'responsive-name-normalizes-underscore-width-suffixes');
