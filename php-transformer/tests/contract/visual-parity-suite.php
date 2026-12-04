<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\VisualParityReportContract;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\TypographyVisualProbe;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\TypographyVisualProbeComparator;

$visualParityFixture = array(
    'schema'     => VisualParityReportContract::FIXTURE_SCHEMA,
    'name'       => 'visual-parity-contract-fixture',
    'source'     => array('html_path' => 'source/index.html', 'renderer' => 'playwright'),
    'target'     => array('url' => 'https://example.test/', 'renderer' => 'wordpress'),
    'viewports'  => array(
        array('id' => 'mobile', 'width' => 390, 'height' => 844),
        array('id' => 'desktop', 'width' => 1440, 'height' => 1000),
    ),
    'capture'    => array(
        array('kind' => 'button', 'selector' => '.hero .button'),
        array('kind' => 'menu', 'selector' => 'nav'),
        array('kind' => 'card', 'selector' => '.feature-card'),
        array('kind' => 'form', 'selector' => 'form'),
    ),
    'matchers'   => array(
        array('kind' => 'selector', 'source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'min_confidence' => 0.9),
    ),
    'thresholds' => array('max_mismatch_percent' => 0.5, 'max_style_deltas' => 4, 'min_match_confidence' => 0.75, 'severity_gate' => 'error'),
);
VisualParityReportContract::assertFixture($visualParityFixture);

$visualParityReport = array(
    'schema'                => VisualParityReportContract::REPORT_SCHEMA,
    'status'                => 'warning',
    'severity'              => 'warning',
    'source_render'         => array('kind' => 'source', 'route' => '/', 'html_path' => 'source/index.html', 'renderer' => 'playwright', 'screenshot_path' => 'screens/source-desktop.png'),
    'target_render'         => array('kind' => 'target', 'route' => '/', 'url' => 'https://example.test/', 'renderer' => 'wordpress', 'screenshot_path' => 'screens/target-desktop.png'),
    'viewports'             => array(
        array('id' => 'desktop', 'width' => 1440, 'height' => 1000, 'source_screenshot_path' => 'screens/source-desktop.png', 'target_screenshot_path' => 'screens/target-desktop.png', 'diff_screenshot_path' => 'screens/diff-desktop.png'),
    ),
    'matches'               => array(
        array('kind' => 'button', 'source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'confidence' => 0.96, 'button' => array('label' => 'Book now', 'href' => '/book', 'variant' => 'primary', 'icon_position' => 'none')),
        array('kind' => 'menu', 'source_selector' => 'nav.primary', 'target_selector' => '.wp-block-navigation', 'confidence' => 0.92, 'menu' => array('orientation' => 'horizontal', 'item_count' => 3, 'labels' => array('Home', 'Services', 'Contact'), 'has_submenus' => false)),
        array('kind' => 'card', 'source_selector' => '.feature-card', 'target_selector' => '.wp-block-group.feature-card', 'confidence' => 0.88, 'card' => array('heading' => 'Therapy', 'media_present' => true, 'link_present' => true, 'action_count' => 1)),
        array('kind' => 'form', 'source_selector' => 'form.contact', 'target_selector' => '.wp-block-html form', 'confidence' => 0.84, 'form' => array('action' => '/contact', 'method' => 'post', 'control_count' => 3, 'control_types' => array('email', 'select', 'submit'), 'required_count' => 1)),
    ),
    'computed_style_deltas' => array(
        array('viewport_id' => 'desktop', 'source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'property' => 'border-radius', 'source_value' => '999px', 'target_value' => '4px', 'delta' => 'rounded-to-square', 'severity' => 'warning'),
    ),
    'visual_diff'           => array('available' => true, 'mismatch_percent' => 0.42, 'mismatch_pixels' => 420, 'total_pixels' => 100000, 'ssim' => 0.98, 'threshold' => 0.5, 'diff_screenshot_path' => 'screens/diff-desktop.png'),
    'capture_diagnostics'   => array('runner' => 'visual-parity-fixture-runner', 'browser' => 'chromium', 'timing_ms' => 123.4, 'artifact_paths' => array('screens/source-desktop.png', 'screens/target-desktop.png'), 'warnings' => array()),
    'findings'              => array(
        array(
            'id'                 => 'style-button-radius',
            'severity'           => 'warning',
            'category'           => 'style',
            'summary'            => 'Button radius changed.',
            'reason_code'        => 'button_radius_changed',
            'repair_bucket'      => 'style_token_alignment',
            'pattern_family'     => 'button_shape',
            'confidence'         => 0.91,
            'kind'               => 'button',
            'selector_evidence'  => array('source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'source_text' => 'Book now', 'target_text' => 'Book now'),
            'property_evidence'  => array(array('property' => 'border-radius', 'source_value' => '999px', 'target_value' => '4px', 'delta' => 'rounded-to-square')),
            'recommendation_ids' => array('rec-button-radius'),
        ),
    ),
    'recommendations'       => array(
        array('id' => 'rec-button-radius', 'priority' => 'medium', 'summary' => 'Align target button radius with the source button treatment.', 'repair_bucket' => 'style_token_alignment', 'pattern_family' => 'button_shape', 'confidence' => 0.86, 'finding_ids' => array('style-button-radius')),
    ),
);
VisualParityReportContract::assertReport($visualParityReport);

$invalidVisualParityReport = $visualParityReport;
$invalidVisualParityReport['matches'][0]['kind'] = 'woocommerce-button';
try {
    VisualParityReportContract::assertReport($invalidVisualParityReport);
    $assert(false, 'visual parity report rejects product-specific match kinds');
} catch ( \InvalidArgumentException $exception ) {
    $assert(str_contains($exception->getMessage(), 'unsupported component kind'), 'visual parity report rejects product-specific match kinds', $exception->getMessage());
}

$invalidVisualParityReport = $visualParityReport;
$invalidVisualParityReport['findings'][0]['confidence'] = 1.5;
try {
    VisualParityReportContract::assertReport($invalidVisualParityReport);
    $assert(false, 'visual parity report rejects out-of-range finding confidence');
} catch ( \InvalidArgumentException $exception ) {
    $assert(str_contains($exception->getMessage(), 'numeric between 0 and 1'), 'visual parity report rejects out-of-range finding confidence', $exception->getMessage());
}

// Typography visual probe comparator emits reports through the shared
// VisualParityReportContract: findings when source vs target typography drifts,
// none when they align.
$typographyProbe = new TypographyVisualProbe();
$typographyComparator = new TypographyVisualProbeComparator();
$typographySource = '<style>body{font-family:"Inter",sans-serif}h1{font-family:"Playfair Display",serif;font-size:48px;font-weight:700}p{font-size:18px}</style><body><article><h1>Welcome Home</h1><p>Intro body copy here.</p></article></body>';
$typographyTarget = '<style>body{font-family:Arial,sans-serif}h1{font-size:32px;font-weight:400}p{font-size:18px}</style><body><article><h1>Welcome Home</h1><p>Intro body copy here.</p></article></body>';

$typographyMismatchReport = $typographyComparator->compare(
    $typographyProbe->extract($typographySource),
    $typographyProbe->extract($typographyTarget)
);
VisualParityReportContract::assertReport($typographyMismatchReport);
$assert(VisualParityReportContract::REPORT_SCHEMA === ($typographyMismatchReport['schema'] ?? ''), 'typography probe emits the visual parity report contract schema');
$assert('warning' === ($typographyMismatchReport['status'] ?? ''), 'typography probe report warns when source vs target typography differs');
$assert(count($typographyMismatchReport['findings'] ?? array()) > 0, 'typography probe emits findings on typography drift');
$typographyCategories = array_map(static fn (array $finding): string => (string) ($finding['category'] ?? ''), $typographyMismatchReport['findings'] ?? array());
$assert(in_array('typography', $typographyCategories, true), 'typography probe findings use the typography category');
$typographyMatchKinds = array_map(static fn (array $match): string => (string) ($match['kind'] ?? ''), $typographyMismatchReport['matches'] ?? array());
$assert(array() === array_diff($typographyMatchKinds, array('generic')), 'typography probe matches use the generic component kind');

$typographyMatchReport = $typographyComparator->compare(
    $typographyProbe->extract($typographySource),
    $typographyProbe->extract($typographySource)
);
VisualParityReportContract::assertReport($typographyMatchReport);
$assert('pass' === ($typographyMatchReport['status'] ?? ''), 'typography probe report passes when source and target typography match');
$assert(array() === ($typographyMatchReport['findings'] ?? array('non-empty')), 'typography probe emits no findings when typography matches');

fwrite(STDOUT, "visual-parity contract passed.\n");
