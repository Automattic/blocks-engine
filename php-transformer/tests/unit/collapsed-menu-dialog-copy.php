<?php
declare(strict_types=1);

/**
 * A header menu that collapses below a width behind a toggle whose captured
 * dialog holds a copy of the same menu, in a capture with one document per
 * device (Automattic/blocks-engine#8828).
 *
 * The collapse rule keys on an attribute only the front end renders
 * (`.bar[data-collapse] .menu{display:none}`). The dialog survives as the
 * toggle's native dialog, so the copy inside it is the dialog's content, not
 * a device variant of the inline menu: the inline menu must collapse where the
 * source collapses it, in the editor and on the front end, and the toggle must
 * open a dialog that lists the links. This test writes the fixture for
 * collapsed-menu-dialog-copy-browser.mjs, which checks both renderings in
 * Chromium at 390, 768 and 1280 px.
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

$devices = array('desktop' => 1, 'middle' => 2, 'mobile' => 3);
$opened = 'height: 900px; display: block; visibility: visible !important;';
$links = array('/about/' => 'About', '/work/' => 'Work', '/contact/' => 'Contact');
$linkRun = '<div class="menu-links">' . implode('', array_map(static fn (string $href, string $label): string => '<a class="link" href="' . $href . '">' . $label . '</a>', array_keys($links), $links)) . '</div>';
$document = static function (string $device) use ($opened, $linkRun): string {
    $key = 'site-menu-' . $device;
    $resting = array(
        'resting' => array('style' => null, 'class' => 'overlay ' . CaptureEvidence::DROPDOWN_CLASS, 'hidden' => false),
        'opened' => array('style' => $opened, 'class' => 'overlay ' . CaptureEvidence::DROPDOWN_CLASS),
    );
    return '<div class="data-blocks-engine-capture-' . $device . '-document" ' . CaptureEvidence::DOCUMENT_SCOPE . '="">'
        . '<header class="bar" data-collapse="medium"><a class="brand" href="/">Example</a>'
        . '<nav class="menu">' . $linkRun . '</nav>'
        . '<div class="menu-button" role="button" tabindex="0" aria-label="Menu" aria-controls="' . $key . '" aria-haspopup="menu" aria-expanded="false" '
        . CaptureEvidence::DIALOG_ANCESTOR_UNVERIFIED . '="ancestor-restoration-unverified" data-blocks-engine-capture-disclosure-label="Menu" '
        . CaptureEvidence::DIALOG_TRIGGER . '="' . $key . '"><span class="line"></span><span class="line"></span></div>'
        . '<div class="overlay ' . CaptureEvidence::DROPDOWN_CLASS . '" id="' . $key . '" style="' . $opened . '" '
        . CaptureEvidence::EXISTING_PANEL . '="' . htmlspecialchars(json_encode($resting, JSON_THROW_ON_ERROR), ENT_QUOTES) . '" '
        . CaptureEvidence::DIALOG_PANEL . '="' . $key . '"><nav class="menu" data-menu-open="">' . $linkRun . '</nav></div>'
        . '</header><main><h1>Profile</h1><p>Intro text.</p></main></div>';
};
$html = '<!doctype html><html><head><title>Profile</title><link rel="stylesheet" href="site.css"></head><body>'
    . implode('', array_map($document, array_keys($devices))) . '</body></html>';
$css = 'body{margin:0;font-family:Arial}.bar{position:relative;display:flex;justify-content:space-between;align-items:center;height:60px;padding:0 20px;background:#fff}'
    . '@media (max-width:991px){.bar[data-collapse="medium"] .menu{display:none}.bar[data-collapse="medium"] .menu-button{display:block}}'
    // The menu's own display follows the collapse rule, as a site stylesheet
    // follows its framework's: the collapse still wins on specificity.
    . '.menu{position:relative;display:flex}.link{padding:10px 16px}.menu-button{display:none;width:40px;height:40px;cursor:pointer}'
    . '.line{display:block;height:3px;margin:8px 0;background:#000}'
    . '.overlay{display:none;position:absolute;top:100%;left:0;right:0;overflow:hidden;z-index:10;background:#fff}'
    . '[data-menu-open]{position:absolute;top:0;left:0;right:0;display:block!important;background:#fff}main{padding:20px}'
    . '@media (max-width:991px){.menu{position:absolute;top:100%;left:0;right:0;background:#fff}}';
$evidence = array();
foreach ($devices as $device => $index) {
    $evidence[] = array(
        'status' => 'captured',
        'trigger' => array('selector' => "body > div:nth-of-type({$index}) > header > div.menu-button", 'tag' => 'div', 'role' => 'button', 'ariaHaspopup' => 'menu', 'ariaControls' => "site-menu-{$device}", 'label' => 'Menu', 'dataBindings' => array()),
        'dialog' => array('selector' => "#site-menu-{$device}", 'tag' => 'div', 'id' => "site-menu-{$device}", 'role' => 'menu', 'presentation' => 'dropdown', 'html' => '<div class="overlay" id="site-menu-' . $device . '" style="' . $opened . '"><nav class="menu" data-menu-open="">' . $linkRun . '</nav></div>'),
    );
}
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $html),
    array('path' => 'site.css', 'content' => $css),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => 'https://example.test/', 'path' => 'index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components($evidence)))))),
)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? array();
$markup = implode('', array_column($plan['template_parts'] ?? array(), 'canonical_block_markup')) . implode('', array_column($plan['pages'] ?? array(), 'canonical_block_markup'));
$frontCss = $editorCss = '';
foreach ($plan['assets'] ?? array() as $asset) {
    if ('css' !== ($asset['kind'] ?? null)) continue;
    $target = $asset['stylesheet_target'] ?? 'both';
    if ('editor' !== $target) $frontCss .= (string) ($asset['content'] ?? '');
    if ('frontend' !== $target) $editorCss .= (string) ($asset['content'] ?? '');
}

$assert(3 === substr_count($markup, '"blocksEngineDialog"'), 'each device document keeps its toggle dialog', $markup);
foreach (array_keys($devices) as $device) {
    $assert(1 === preg_match('/"anchor":"site-menu-' . $device . '"[^>]*-->(?:(?!<!-- \/wp:group).)*<!-- wp:navigation /s', $markup), "the {$device} dialog keeps its copy of the menu", $markup);
}

// Model Core rendering each saved menu. The editor canvas renders no runtime
// attribute; the front end renders the header's `data-collapse`.
$renderNavigation = static function (array $match) use ($links): string {
    $attributes = json_decode($match[1], true);
    $items = implode('', array_map(static fn (string $href, string $label): string => '<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content" href="' . $href . '">' . $label . '</a></li>', array_keys($links), $links));
    return '<nav class="wp-block-navigation ' . htmlspecialchars((string) ($attributes['className'] ?? ''), ENT_QUOTES) . '"><ul class="wp-block-navigation__container">' . $items . '</ul></nav>';
};
$probeMarkup = (string) preg_replace_callback('/<!-- wp:navigation (\{.*?\}) \/-->/', $renderNavigation, $markup);
$deviceCss = '.' . CaptureEvidence::MOBILE_DOCUMENT_CLASS . ',.data-blocks-engine-capture-middle-document{display:none}'
    . '@media (min-width:768px) and (max-width:991px){.' . CaptureEvidence::DESKTOP_DOCUMENT_CLASS . '{display:none}.data-blocks-engine-capture-middle-document{display:block}}'
    . '@media (max-width:767px){.' . CaptureEvidence::DESKTOP_DOCUMENT_CLASS . '{display:none}.' . CaptureEvidence::MOBILE_DOCUMENT_CLASS . '{display:block}}';
$editorHtml = StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($probeMarkup);
$frontHtml = str_replace('<header class="wp-block-group bar', '<header data-collapse="medium" class="wp-block-group bar', StaticStyleParityRunner::candidateHtmlFromSerializedBlocks(render_core_dialogs($probeMarkup)), $count);
$assert(3 === $count, 'the front end renders each header with its runtime attribute');
$definition = (new CapturedDialogBlockGenerator())->definition('custom/captured-dialog');
file_put_contents(sys_get_temp_dir() . '/collapsed-menu-dialog-copy.json', json_encode(array(
    'editor' => array('markup' => '<div class="editor-styles-wrapper">' . $editorHtml . '</div>', 'css' => $editorCss . $deviceCss),
    'front' => array('markup' => $frontHtml, 'css' => $frontCss . $deviceCss . (string) ($definition['assets']['style.css'] ?? ''), 'script' => (string) ($definition['view_js'] ?? '')),
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

if (0 !== $failures) exit(1);
echo "collapsed-menu-dialog-copy: ok\n";
