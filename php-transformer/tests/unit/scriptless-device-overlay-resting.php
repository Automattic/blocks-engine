<?php
declare(strict_types=1);

/**
 * A device-document dropdown captured open, compiled after every script was
 * removed (Automattic/blocks-engine#8782).
 *
 * The capture records the menu overlay of each device document in its opened
 * presentation (an inline height and display) together with its resting
 * snapshot, and binds the trigger to it. The disclosure runtime that would
 * close the overlay is not on the page, because an inert client-script policy
 * removed every script before compilation. The overlay must still rest closed
 * as a native dialog: its opened inline geometry must not become a class rule
 * that keeps it open over the page. This test writes the fixture for
 * scriptless-device-overlay-resting-browser.mjs, which checks in Chromium that
 * the overlay is hidden at rest, clicks reach the page beneath it, and the
 * menu still opens and closes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/../fixtures/captured-components.php';
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CapturedDialogBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n" . ('' !== $context ? substr($context, 0, 1600) . "\n" : ''));
};

$opened = 'height: 2754.11px; display: block; visibility: visible !important;';
$menu = '<nav class="menu"><a href="/about/">About</a><a href="/contact/">Contact</a></nav>';
$document = static function (string $device, string $class) use ($opened, $menu): string {
    $key = 'site-menu-' . $device;
    $resting = array(
        'resting' => array('style' => null, 'class' => 'overlay ' . CaptureEvidence::DROPDOWN_CLASS, 'hidden' => false),
        'opened' => array('style' => $opened, 'class' => 'overlay ' . CaptureEvidence::DROPDOWN_CLASS),
    );
    return '<div class="' . $class . '" ' . CaptureEvidence::DEVICE_DOCUMENT . '="' . $device . '" ' . CaptureEvidence::DOCUMENT_SCOPE . '="">'
        . '<header class="bar"><a class="brand" href="/">Example</a>'
        . '<div class="menu-button" role="button" tabindex="0" aria-label="Menu" aria-controls="' . $key . '" aria-haspopup="menu" aria-expanded="false" '
        . CaptureEvidence::DIALOG_ANCESTOR_UNVERIFIED . '="ancestor-restoration-unverified" data-blocks-engine-capture-disclosure-label="Menu" '
        . CaptureEvidence::DIALOG_TRIGGER . '="' . $key . '"><span class="line"></span><span class="line"></span></div>'
        . '<div class="overlay ' . CaptureEvidence::DROPDOWN_CLASS . '" id="' . $key . '" style="' . $opened . '" '
        . CaptureEvidence::EXISTING_PANEL . '="' . htmlspecialchars(json_encode($resting, JSON_THROW_ON_ERROR), ENT_QUOTES) . '" '
        . CaptureEvidence::DIALOG_PANEL . '="' . $key . '">' . $menu . '</div>'
        . '</header><main><h1>Profile</h1><p><a class="story" href="/story/">Read the story</a></p></main></div>';
};
// No script survives on the page: the inert client-script policy removed the
// capture's disclosure and responsive-fragment runtimes.
$html = '<!doctype html><html><head><title>Profile</title><link rel="stylesheet" href="site.css"></head><body>'
    . $document('desktop', CaptureEvidence::DESKTOP_DOCUMENT_CLASS)
    . $document('mobile', CaptureEvidence::MOBILE_DOCUMENT_CLASS)
    . '</body></html>';
$css = 'body{margin:0;font-family:Arial}.bar{position:relative;display:flex;justify-content:space-between;align-items:center;height:60px;padding:0 20px;background:#fff}'
    . '.menu-button{width:40px;height:40px;cursor:pointer}.line{display:block;height:3px;margin:8px 0;background:#000}'
    . '.overlay{display:none;position:absolute;top:100%;left:0;right:0;overflow:hidden;z-index:10;background:#fff}.menu a{display:block;padding:12px 20px}'
    . 'main{padding:20px}.story{display:inline-block;padding:10px}'
    . '@media (max-width:767px){[' . CaptureEvidence::DEVICE_DOCUMENT . '="desktop"]{display:none}}'
    . '@media (min-width:768px){[' . CaptureEvidence::DEVICE_DOCUMENT . '="mobile"]{display:none}}';
$evidence = array(
    'status' => 'captured',
    'trigger' => array('selector' => 'body > div:nth-of-type(1) > header > div', 'tag' => 'div', 'role' => 'button', 'ariaHaspopup' => 'menu', 'ariaControls' => 'site-menu-desktop', 'label' => 'Menu', 'dataBindings' => array()),
    'dialog' => array('selector' => '#site-menu-desktop', 'tag' => 'div', 'id' => 'site-menu-desktop', 'role' => 'menu', 'presentation' => 'dropdown', 'html' => '<div class="overlay" id="site-menu-desktop" style="' . $opened . '">' . $menu . '</div>'),
);
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $html),
    array('path' => 'site.css', 'content' => $css),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => 'https://example.test/', 'path' => 'index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($evidence))))))),
)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$markup = implode('', array_column($plan['template_parts'] ?? array(), 'canonical_block_markup')) . implode('', array_column($plan['pages'] ?? array(), 'canonical_block_markup'));
$themeCss = '';
foreach ($plan['assets'] ?? array() as $asset) {
    if ('css' === ($asset['kind'] ?? null)) $themeCss .= (string) ($asset['content'] ?? '');
}

$assert(2 === substr_count($markup, '"blocksEngineDialog"'), 'each device document rests its overlay as one native dialog', $markup);
$assert(!str_contains($themeCss, '2754.11px'), 'the opened overlay height does not ship as a resting class rule', $themeCss);
$assert(!preg_match('/visibility:\s*visible\s*!important/', $themeCss), 'the opened overlay visibility does not ship as a resting class rule');
$assert(!str_contains($markup, CaptureEvidence::EXISTING_PANEL), 'the capture snapshot is consumed, not shipped');
$published = render_core_dialogs($markup);
foreach (array('desktop', 'mobile') as $device) {
    $assert(1 === substr_count($published, 'aria-controls="site-menu-' . $device . '"'), "the {$device} trigger keeps controlling its own overlay", $published);
}

// Model Core rendering the saved menu and the device documents' runtime
// attributes for the render-free browser probe.
$probeMarkup = preg_replace('/<!-- wp:navigation \{[^}]*"ref":"[^"]*"\} \/-->/', $menu, $markup);
$assert(2 === substr_count($probeMarkup, $menu), 'each overlay keeps its menu', $markup);
$deviceCss = '@media (max-width:767px){.' . CaptureEvidence::DESKTOP_DOCUMENT_CLASS . '{display:none}}@media (min-width:768px){.' . CaptureEvidence::MOBILE_DOCUMENT_CLASS . '{display:none}}';
$definition = (new CapturedDialogBlockGenerator())->definition('custom/captured-dialog');
file_put_contents(sys_get_temp_dir() . '/scriptless-device-overlay-resting.json', json_encode(array(
    'markup' => StaticStyleParityRunner::candidateHtmlFromSerializedBlocks(render_core_dialogs($probeMarkup)),
    'css' => $themeCss . $deviceCss . (string) ($definition['assets']['style.css'] ?? ''),
    'script' => (string) ($definition['view_js'] ?? ''),
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

if (0 !== $failures) exit(1);
echo "scriptless-device-overlay-resting: ok\n";
