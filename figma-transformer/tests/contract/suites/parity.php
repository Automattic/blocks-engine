<?php

declare(strict_types=1);

use Automattic\BlocksEngine\FigmaTransformer\Parity\ParityReportBuilder;
use Automattic\BlocksEngine\FigmaTransformer\Parity\VisualAttributionReportBuilder;

$parityBuilder = new ParityReportBuilder();
$pendingParity = $parityBuilder->build(array(
    'status'    => 'pending',
    'reason'    => 'queued_for_browser_runner',
    'artifacts' => array(
        'report_path' => 'artifacts/parity-report.json',
    ),
    'dom_boxes_path' => 'artifacts/dom-boxes.json',
    'layout_report_path' => 'artifacts/layout-report.json',
    'render_evidence_path' => 'artifacts/render-evidence.json',
    'layout_mismatch_count' => 3,
    'layout_top_nodes' => array(
        array('id' => '1:2', 'name' => 'Hero title'),
    ),
));
$layoutOnlyParity = $parityBuilder->build(array(
    'status' => 'pass',
    'dom_boxes_path' => 'artifacts/dom-boxes.json',
    'layout_mismatch_count' => 0,
));
$screenshotCandidateParity = $parityBuilder->build(array(
    'source_screenshot_path' => 'artifacts/source-candidate.png',
    'source_screenshot_exists' => false,
    'source_screenshot_readable' => false,
    'generated_screenshot_path' => 'artifacts/generated-candidate.png',
    'generated_screenshot_exists' => false,
    'generated_screenshot_readable' => false,
));
$comparedParity = $parityBuilder->build(array(
    'status'    => 'compared',
    'artifacts' => array(
        'source_screenshot_path'    => 'artifacts/source.png',
        'generated_screenshot_path' => 'artifacts/generated.png',
        'diff_image_path'           => 'artifacts/diff.png',
    ),
    'source_screenshot_path' => 'artifacts/source.png',
    'generated_screenshot_path' => 'artifacts/generated.png',
    'diff_image_path' => 'artifacts/diff.png',
    'frame_id' => '1:1',
    'viewport' => array(
        'width' => 1200,
        'height' => 800,
    ),
    'diff_summary' => array(
        'changed_pixels' => 42,
    ),
    'pixel_mismatch_count' => 42,
    'pixel_mismatch_ratio' => 0.01,
    'threshold' => 0.02,
));
$passingParity = $parityBuilder->build(array(
    'status' => 'pass',
    'source_screenshot_url' => 'https://example.com/artifacts/source.png',
    'generated_screenshot_artifact' => 'homeboy://runs/123/generated.png',
    'diff_image_artifact' => 'homeboy://runs/123/diff.png',
    'pixel_mismatch_count' => 10,
    'pixel_mismatch_ratio' => 0.005,
    'threshold' => 0.01,
));
$failingParity = $parityBuilder->build(array(
    'status' => 'fail',
    'pixel_mismatch_count' => 500,
    'pixel_mismatch_ratio' => 0.05,
    'threshold' => 0.01,
));
$notRunParity = $parityBuilder->build();
$unknownParity = $parityBuilder->build(array(
    'status' => 'browser_timeout',
));
$assert('pending' === ($pendingParity['status'] ?? null), 'parity-pending-status');
$assert('artifacts/parity-report.json' === ($pendingParity['artifacts']['report_path'] ?? null), 'parity-pending-artifact-path');
$assert('artifacts/dom-boxes.json' === ($pendingParity['artifacts']['dom_boxes_path'] ?? null), 'parity-dom-boxes-artifact-path');
$assert('artifacts/layout-report.json' === ($pendingParity['artifacts']['layout_report_path'] ?? null), 'parity-layout-report-artifact-path');
$assert('artifacts/render-evidence.json' === ($pendingParity['artifacts']['render_evidence_path'] ?? null), 'parity-render-evidence-artifact-path');
$assert(3 === ($pendingParity['layout_diagnostics']['mismatch_count'] ?? null), 'parity-layout-mismatch-count');
$assert('1:2' === ($pendingParity['layout_diagnostics']['top_nodes'][0]['id'] ?? null), 'parity-layout-top-node');
$assert('fail' === ($pendingParity['layout_evidence']['status'] ?? null), 'parity-layout-evidence-status-fail');
$assert('pending' === ($pendingParity['render_style_evidence']['status'] ?? null), 'parity-render-style-evidence-pending');
$assert('not_run' === ($pendingParity['visual_pixel_status'] ?? null), 'parity-pending-visual-pixel-not-run');
$assert('pass' === ($layoutOnlyParity['layout_evidence']['status'] ?? null), 'parity-layout-only-layout-evidence-pass');
$assert(0 === ($layoutOnlyParity['layout_evidence']['mismatch_count'] ?? null), 'parity-layout-only-layout-count-zero');
$assert(! array_key_exists('pixel_mismatch_count', $layoutOnlyParity['metrics'] ?? array()), 'parity-layout-only-no-pixel-count');
$assert('not_run' === ($layoutOnlyParity['visual_pixel_status'] ?? null), 'parity-layout-only-visual-pixel-not-run');
$assert('not_run' === ($layoutOnlyParity['render_style_evidence']['status'] ?? null), 'parity-layout-only-render-style-not-run');
$assert('pending' === ($screenshotCandidateParity['status'] ?? null), 'parity-screenshot-candidate-pending');
$assert('screenshot_evidence_configured' === ($screenshotCandidateParity['reason'] ?? null), 'parity-screenshot-candidate-reason');
$assert('not_run' === ($screenshotCandidateParity['visual_pixel_status'] ?? null), 'parity-screenshot-candidate-visual-not-run');
$assert('artifacts/source-candidate.png' === ($screenshotCandidateParity['source']['screenshot_path'] ?? null), 'parity-screenshot-candidate-source-path');
$assert(false === ($screenshotCandidateParity['source']['screenshot_exists'] ?? null), 'parity-screenshot-candidate-source-exists-false');
$assert(false === ($screenshotCandidateParity['generated']['screenshot_readable'] ?? null), 'parity-screenshot-candidate-generated-readable-false');
$assert('compared' === ($comparedParity['status'] ?? null), 'parity-compared-status');
$assert('artifacts/source.png' === ($comparedParity['source']['screenshot_path'] ?? null), 'parity-source-screenshot-path');
$assert('artifacts/generated.png' === ($comparedParity['generated']['screenshot_path'] ?? null), 'parity-generated-screenshot-path');
$assert('artifacts/diff.png' === ($comparedParity['diff']['image_path'] ?? null), 'parity-diff-image-path');
$assert('1:1' === ($comparedParity['source']['frame_id'] ?? null), 'parity-source-frame-id');
$assert(1200 === ($comparedParity['viewport']['width'] ?? null), 'parity-viewport-width');
$assert(42 === ($comparedParity['diff_summary']['changed_pixels'] ?? null), 'parity-diff-summary');
$assert(42 === ($comparedParity['metrics']['pixel_mismatch_count'] ?? null), 'parity-pixel-mismatch-count');
$assert(0.01 === ($comparedParity['metrics']['pixel_mismatch_ratio'] ?? null), 'parity-pixel-mismatch-ratio');
$assert(true === ($comparedParity['diff_summary']['passed'] ?? null), 'parity-compared-passed-threshold');
$assert('pass' === ($passingParity['status'] ?? null), 'parity-pass-status');
$assert('https://example.com/artifacts/source.png' === ($passingParity['source']['screenshot_url'] ?? null), 'parity-pass-source-url');
$assert('homeboy://runs/123/generated.png' === ($passingParity['generated']['screenshot_artifact'] ?? null), 'parity-pass-generated-artifact');
$assert('homeboy://runs/123/diff.png' === ($passingParity['diff']['image_artifact'] ?? null), 'parity-pass-diff-artifact');
$assert(true === ($passingParity['diff_summary']['passed'] ?? null), 'parity-pass-threshold');
$assert('fail' === ($failingParity['status'] ?? null), 'parity-fail-status');
$assert(false === ($failingParity['diff_summary']['passed'] ?? null), 'parity-fail-threshold');
$assert('not_run' === ($notRunParity['status'] ?? null), 'parity-not-run-status');
$assert('pending' === ($unknownParity['status'] ?? null), 'parity-unknown-status-falls-back-to-pending');

// Single-viewport input remains backward compatible: no breakpoints list, aggregate mirrors status.
$assert(array() === ($comparedParity['breakpoints'] ?? null), 'parity-single-viewport-no-breakpoints');
$assert('compared' === ($comparedParity['aggregate_status'] ?? null), 'parity-single-viewport-aggregate-mirrors-status');
$assert('not_run' === ($notRunParity['aggregate_status'] ?? null), 'parity-not-run-aggregate-mirrors-status');

// Multi-breakpoint envelope: each entry is normalized and rolled up into aggregate_status.
$multiBreakpointPass = $parityBuilder->build(array(
    'status'   => 'pass',
    'frame_id' => '10:0',
    'breakpoints' => array(
        array(
            'status'   => 'pass',
            'frame_id' => '10:1',
            'source_screenshot_url'    => 'https://artifacts.example.test/mobile-source.png',
            'generated_screenshot_url' => 'https://artifacts.example.test/mobile-generated.png',
            'diff_image_url'           => 'https://artifacts.example.test/mobile-diff.png',
            'pixel_mismatch_count'     => 8,
            'pixel_mismatch_ratio'     => 0.004,
            'threshold'                => 0.01,
            'viewport'                 => array('width' => 375, 'height' => 812),
        ),
        array(
            'status'   => 'pass',
            'frame_id' => '10:2',
            'pixel_mismatch_count' => 12,
            'pixel_mismatch_ratio' => 0.006,
            'threshold'            => 0.01,
            'viewport'             => array('width' => 1200, 'height' => 800),
        ),
    ),
));
$multiBreakpointFail = $parityBuilder->build(array(
    'status' => 'compared',
    'breakpoints' => array(
        array(
            'status'               => 'pass',
            'pixel_mismatch_ratio' => 0.004,
            'threshold'            => 0.01,
            'viewport'             => array('width' => 375, 'height' => 812),
        ),
        array(
            'status'               => 'fail',
            'pixel_mismatch_ratio' => 0.08,
            'threshold'            => 0.01,
            'viewport'             => array('width' => 1200, 'height' => 800),
        ),
    ),
));
$multiBreakpointPending = $parityBuilder->build(array(
    'status' => 'pending',
    'breakpoints' => array(
        array(
            'status'               => 'pass',
            'pixel_mismatch_ratio' => 0.004,
            'threshold'            => 0.01,
            'viewport'             => array('width' => 375, 'height' => 812),
        ),
        array(
            'status'   => 'not_run',
            'viewport' => array('width' => 1200, 'height' => 800),
        ),
    ),
));

$assert(2 === count($multiBreakpointPass['breakpoints'] ?? array()), 'parity-breakpoints-count');
$assert(375 === ($multiBreakpointPass['breakpoints'][0]['viewport']['width'] ?? null), 'parity-breakpoint-viewport-width');
$assert('10:1' === ($multiBreakpointPass['breakpoints'][0]['frame_id'] ?? null), 'parity-breakpoint-frame-id');
$assert('https://artifacts.example.test/mobile-source.png' === ($multiBreakpointPass['breakpoints'][0]['source']['screenshot_url'] ?? null), 'parity-breakpoint-source-url');
$assert('https://artifacts.example.test/mobile-diff.png' === ($multiBreakpointPass['breakpoints'][0]['diff']['image_url'] ?? null), 'parity-breakpoint-diff-url');
$assert(8 === ($multiBreakpointPass['breakpoints'][0]['metrics']['pixel_mismatch_count'] ?? null), 'parity-breakpoint-pixel-count');
$assert(true === ($multiBreakpointPass['breakpoints'][0]['diff_summary']['passed'] ?? null), 'parity-breakpoint-passed-threshold');
$assert('pass' === ($multiBreakpointPass['breakpoints'][1]['status'] ?? null), 'parity-breakpoint-second-pass');
$assert('pass' === ($multiBreakpointPass['aggregate_status'] ?? null), 'parity-aggregate-all-pass');
$assert('fail' === ($multiBreakpointFail['aggregate_status'] ?? null), 'parity-aggregate-any-fail');
$assert('pending' === ($multiBreakpointPending['aggregate_status'] ?? null), 'parity-aggregate-partial-not-run-pending');

if ( function_exists('imagecreatetruecolor') && function_exists('imagepng') ) {
    $sourceImagePath = tempnam(sys_get_temp_dir(), 'figma-source-') . '.png';
    $generatedImagePath = tempnam(sys_get_temp_dir(), 'figma-generated-') . '.png';
    $sourceImage = imagecreatetruecolor(4, 4);
    $generatedImage = imagecreatetruecolor(4, 4);
    $whiteSource = imagecolorallocate($sourceImage, 255, 255, 255);
    $whiteGenerated = imagecolorallocate($generatedImage, 255, 255, 255);
    imagefilledrectangle($sourceImage, 0, 0, 3, 3, $whiteSource);
    imagefilledrectangle($generatedImage, 0, 0, 3, 3, $whiteGenerated);
    imagesetpixel($generatedImage, 1, 1, imagecolorallocate($generatedImage, 0, 0, 0));
    imagepng($sourceImage, $sourceImagePath);
    imagepng($generatedImage, $generatedImagePath);

    $visualAttribution = ( new VisualAttributionReportBuilder() )->build(
        array(
            'source_reports' => array(
                'figma' => array(
                    'html' => array(
                        'node_style_diagnostics' => array(
                            array(
                                'node' => array('id' => 'node:1', 'name' => 'Node 1', 'type' => 'RECTANGLE', 'class' => 'figma-node-node-1'),
                                'expected' => array('width' => '2px', 'height' => '2px', 'x' => '1px', 'y' => '1px', 'background' => '#ffffff'),
                                'emitted' => array('width' => '2px', 'height' => '2px', 'x' => '1px', 'y' => '1px', 'background' => '#ffffff'),
                                'mismatches' => array(),
                            ),
                        ),
                    ),
                ),
            ),
        ),
        $sourceImagePath,
        $generatedImagePath,
        array('threshold' => 24, 'material_threshold' => 96, 'severe_threshold' => 192, 'limit' => 5)
    );
    @unlink($sourceImagePath);
    @unlink($generatedImagePath);

    $assert('blocks-engine/figma-transformer/visual-attribution/v1' === ($visualAttribution['schema'] ?? null), 'visual-attribution-schema');
    $assert('success' === ($visualAttribution['status'] ?? null), 'visual-attribution-success');
    $assert(1 === ($visualAttribution['top_nodes'][0]['diff']['mismatch_pixels'] ?? null), 'visual-attribution-node-mismatch-count');
    $assert(1 === ($visualAttribution['top_nodes'][0]['diff']['material_mismatch_pixels'] ?? null), 'visual-attribution-node-material-mismatch-count');
    $assert(1 === ($visualAttribution['top_nodes'][0]['diff']['severe_mismatch_pixels'] ?? null), 'visual-attribution-node-severe-mismatch-count');
    $assert(741 === ($visualAttribution['top_nodes'][0]['diff']['material_delta_score'] ?? null), 'visual-attribution-node-material-delta-score');
    $assert(array('gt24' => 1, 'gt48' => 1, 'gt96' => 1, 'gt192' => 1) === ($visualAttribution['top_nodes'][0]['diff']['severity_buckets'] ?? null), 'visual-attribution-node-severity-buckets');
    $assert(1 === ($visualAttribution['totals']['material_mismatch_pixels'] ?? null), 'visual-attribution-totals-material-mismatch-count');
    $assert(array('background', 'positioned') === ($visualAttribution['top_nodes'][0]['features'] ?? null), 'visual-attribution-node-features');
}
