<?php
declare(strict_types=1);

/**
 * A panel the capture painted wherever it painted its toggle was open, even
 * when the toggle still says aria-expanded="false". Without that evidence, or
 * when a wrapper clips the panel, the disclosure stays closed.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/** Compiles a filter disclosure; $boxes is node => viewport => [width, height, display]. */
$compile = static function (array $boxes, array $limits = array()): string {
    $html = '<!doctype html><html><head><title>Filter</title></head><body><main><h1>Goods</h1>'
        . '<div class="filter" data-blocks-engine-node-id="root"><button type="button" data-blocks-engine-node-id="toggle" aria-expanded="false" aria-controls="panel-category">Category</button>'
        . '<div data-blocks-engine-node-id="wrap"><div id="panel-category" data-blocks-engine-node-id="panel"><p>Hardware (1)</p><p>Labels (4)</p></div></div></div></main></body></html>';
    $nodes = array();
    foreach ( $boxes as $id => $viewports ) {
        $observed = array();
        foreach ( $viewports as $name => [$width, $height, $display] ) {
            $observed[$name] = array(
                'border_box' => array('x' => 0.0, 'y' => 0.0, 'width' => (float) $width, 'height' => (float) $height),
                'used_styles' => array('display' => $display, 'visibility' => 'visible', 'position' => 'static'),
            );
        }
        $nodes[$id] = array('children' => array(), 'viewports' => $observed);
    }
    $files = array('index.html' => $html);
    if ( array() !== $nodes ) {
        $files['box-tree/index.json'] = json_encode(array(
            'schema' => 'blocks-engine/box-tree/v2', 'source_path' => 'index.html', 'source_hash' => hash('sha256', $html),
            'viewports' => array('desktop' => array('width' => 1440, 'height' => 900), 'mobile' => array('width' => 390, 'height' => 844)), 'nodes' => $nodes,
        ), JSON_THROW_ON_ERROR);
    }
    $blocks = (string) (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files, 'compiler_limits' => $limits))->toArray()['serialized_blocks'];
    return 1 === preg_match('~<!-- wp:details.*?<summary>~s', $blocks, $match) ? $match[0] : 'no details: ' . $blocks;
};
$both = static fn (int $width, int $height, string $display = 'block'): array => array('desktop' => array($width, $height, $display), 'mobile' => array($width, $height, $display));
$gone = array(0, 0, 'none');

$open = array('root' => $both(264, 217), 'toggle' => $both(264, 51), 'wrap' => $both(264, 166), 'panel' => $both(264, 166));
$desktopOnly = array('desktop' => array(264, 166, 'block'), 'mobile' => $gone);
$cases = array(
    'painted panel' => array($open, true),
    'evidence beyond the report total' => array($open, true, array('max_report_total_bytes' => 1)),
    'the whole filter is desktop-only' => array(array('root' => $desktopOnly, 'toggle' => $desktopOnly, 'wrap' => $desktopOnly, 'panel' => $desktopOnly), true),
    'no box evidence' => array(array(), false),
    'hidden panel' => array(array('panel' => $both(0, 0, 'none')) + $open, false),
    'collapsed wrapper' => array(array('wrap' => $both(264, 0)) + $open, false),
    'panel closed on the phone' => array(array('panel' => $desktopOnly) + $open, false),
);
$failures = array();
foreach ( $cases as $label => $case ) {
    [$boxes, $expected] = $case;
    $details = $compile($boxes, $case[2] ?? array());
    $isOpen = str_contains($details, '"showContent":true') && 1 === preg_match('~<details[^>]*\sopen[\s>=]~', $details);
    if ( ! str_starts_with($details, '<!-- wp:details') || $expected !== $isOpen ) {
        $failures[] = $label . ': expected ' . ($expected ? 'open' : 'closed') . ', got ' . $details;
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Painted disclosure panel passed\n";
