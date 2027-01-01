<?php
declare(strict_types=1);

/**
 * One popup copy serves every device: it holds the styles of each device and
 * a row only one of them gives a box, so it is the markup of neither state
 * the capture opened. Each state is matched with the copy as its own device
 * shows it, and both observations prove one fold. The tablet was not
 * observed: the desktop's boxes stand for it while the same rules reach both.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';
require __DIR__ . '/../fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

const VIEWPORTS = array('desktop' => array('width' => 1440, 'height' => 900), 'tablet' => array('width' => 768, 'height' => 1024), 'mobile' => array('width' => 390, 'height' => 844));

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$context}\n");
};
$json = static fn (array $value): string => htmlspecialchars((string) json_encode($value, JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$inline = static fn (string $style): string => ' data-blocks-engine-capture-device-inline="' . $json(array('mobile' => $style)) . '"';

/** The popup as one device shows it, numbered for its state, or the page's one copy for all of them. */
$panel = static function (string $device) use ($inline): string {
    $index = 0;
    $id = static function () use (&$index, $device): string {
        return 'page' === $device ? '' : ' data-blocks-engine-node-id="state-' . $device . ':n' . $index++ . '"';
    };
    $style = array('desktop' => ' style="color:#222"', 'mobile' => ' style="color:#111"', 'page' => ' style="color:#222"' . $inline('color:#111'))[$device];
    $state = 'page' === $device ? ' role="button" tabindex="0"' : '';
    $rows = 'page' === $device ? '<div class="row"' . $inline('margin:0;display:contents') . ' style="margin:0"><p>One</p><p>Two</p></div>'
        : ('desktop' === $device ? '<div class="row" style="margin:0"' . $id() . '><p' . $id() . '>One</p><p' . $id() . '>Two</p></div>' : '<p' . $id() . '>One</p><p' . $id() . '>Two</p>');
    return '<dialog id="panel" aria-label="Panel"' . $id() . '><div class="slot"' . $id() . '><div class="outer"' . $id() . '><div class="inner"' . $id() . $style . '><p' . $id() . '>First line</p><p' . $id() . '>Second line</p></div></div></div>'
        . $rows . '<span class="close"' . $state . $id() . '>Close</span></dialog>';
};
$tree = static function (string $device) use ($panel): array {
    $markup = $panel($device);
    preg_match_all('/state-' . $device . ':n\d+/', $markup, $ids);
    $size = VIEWPORTS[$device];
    $nodes = array_fill_keys($ids[0], array('box' => array(10, 100, $size['width'] - 20, 80)));
    return json_decode(box_tree_fixture_sidecar('interaction-states.json', $markup, $nodes, '', array($device => $size))['content'], true, 512, JSON_THROW_ON_ERROR);
};
$compile = static function (string $css, array $devices, string $script = '') use ($panel, $tree, $json): string {
    $closed = $panel('page');
    $html = '<!doctype html><html lang="en"><head><style>.outer{font-family:serif}' . $css . '</style></head><body><main><h1>Title</h1>'
        . '<button id="opener" type="button" aria-haspopup="dialog" data-blocks-engine-capture-dialog-panel-state="' . $json(array('html' => $closed, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog')) . '"'
        . ' data-blocks-engine-capture-disclosure-label="Open" data-blocks-engine-capture-dialog-trigger="key" aria-controls="key" aria-expanded="false">Open</button>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="key" data-blocks-engine-capture-dialog-panel="key">' . $closed . '</div></main>' . $script . '</body></html>';
    $states = array();
    $trees = array();
    $shared = array();
    foreach ($devices as $device) {
        $markup = $panel($device);
        $states[$device] = captured_components(array(array(
            'status' => 'captured',
            'trigger' => array('selector' => '#opener', 'tag' => 'button', 'id' => 'opener', 'label' => 'Open', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
            'dialog' => array('selector' => '#panel', 'tag' => 'dialog', 'id' => 'panel', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $markup, 'htmlBytes' => strlen($markup), 'htmlTruncated' => false),
        )))[0];
        $states[$device]['states'][1]['boxTree'] = array('ref' => 'sha256:' . $device);
        $trees['sha256:' . $device] = $tree($device);
        $shared[] = array('ref' => $device);
    }
    $report = array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'sharedComponents' => $states, 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => $shared)), 'stateBoxTrees' => $trees);
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        box_tree_fixture_sidecar('website/index.html', $html, array('n0' => array()), 'box-tree/website/index.json', VIEWPORTS),
        array('path' => 'capture-receipt.json', 'role' => ArtifactNormalizer::CAPTURE_REPORT_ROLE, 'content' => (string) json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'role' => ArtifactNormalizer::CAPTURE_REPORT_ROLE, 'content' => (string) json_encode($report, JSON_THROW_ON_ERROR)),
    )))->toArray();
    $blocks = (string) $result['serialized_blocks'];
    return $blocks;
};
$folded = static fn (string $blocks): bool => 1 === preg_match('/class="(?=[^"]*\bouter\b)[^"]*\binner\b/', $blocks);

$both = $compile('', array('desktop', 'mobile'));
$assert(1 === substr_count($both, 'First line') && $folded($both), 'the states of both devices prove one fold in the copy they share', $both);
$assert(! str_contains($both, 'state-desktop') && ! str_contains($both, 'state-mobile'), 'no state id reaches the output', $both);
$assert(! $folded($compile('', array('desktop'))), 'a width with no observation on either side of it is not proven');
$assert(! $folded($compile('@media (min-width:600px) and (max-width:900px){.outer{letter-spacing:1px}}', array('desktop', 'mobile'))), 'a rule only some widths take keeps the box at the unobserved one');
$assert(! $folded($compile('.inner{max-width:50vw}', array('desktop', 'mobile'))), 'so does a size read from the window');

// A box that fills its parent's width does so whatever its padding, its full
// height is its content's in a parent of no height, and a property set from
// the window only counts where something reads it.
$devices = array('desktop', 'mobile');
$assert($folded($compile('.inner{height:100%}', $devices)), 'a full height in a parent of no height of its own is its content\'s at any width');
$assert(! $folded($compile('.outer{min-height:50px}.inner{height:100%}', $devices)), 'in a parent of a least height it may not be');
$assert($folded($compile('.inner{padding-bottom:var(--room,0)}', $devices)), 'padding takes nothing from the width of a box that states none');
$assert(! $folded($compile('.inner{width:100%;padding-left:var(--room,0)}', $devices)), 'but may from one that states its full width');
$assert($folded($compile('.outer{--half:50vw}', $devices)), 'a property set from the window that nothing reads changes no box');
$assert(! $folded($compile('.outer{--half:50vw}.inner{--most:var(--half);max-width:var(--most)}', $devices)), 'one a size reads through another property may');
$assert(! $folded($compile('.phone .outer{letter-spacing:1px}', $devices, '<script>if (innerWidth < 900) document.body.classList.add("phone")</script>')), 'nor is a rule proven that waits for a class the page root has on one device');

// A gap keeps nothing apart in a plain block, so it may differ there.
$tablet = '@media (min-width:600px) and (max-width:900px)';
$assert($folded($compile($tablet . '{.inner{column-gap:0}}', $devices)), 'a gap only some widths take changes no plain block');
$assert(! $folded($compile($tablet . '{.inner{column-gap:0}}.inner{columns:1}', $devices)), 'it may where the box is laid out in columns');

if (0 !== $failures) exit(1);
echo "box-tree-captured-dialog-devices: ok\n";
