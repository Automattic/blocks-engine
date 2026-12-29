<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CapturedDialogBlockGenerator;

$failures = 0;
$case = '';
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$case): void {
    if (!$condition) {
        ++$failures;
        fwrite(STDERR, 'FAIL [' . $case . ']: ' . $message . ('' !== $detail ? "\n" . substr($detail, 0, 1600) : '') . PHP_EOL);
    }
};

$compiler = new ArtifactCompiler();
$projector = new CapturedDialogProjector();
$generator = new CapturedDialogBlockGenerator();
$restingDefinition = $generator->definition('custom/captured-dialog');
$browserDropdown = array();
$browserResting = array();

$captureFiles = static function (string $html, array $state): array {
    return array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))), JSON_UNESCAPED_SLASHES)),
    );
};

$case = 'wired trigger device copies';
$mobileId = 'card-menu' . CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . 'mobile';
$tabletId = 'card-menu' . CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . 'tablet';
$button = static fn(string $id, string $device, string $panel = ''): string => '<button type="button" class="' . $device . '" id="' . $id . '"'
    . ('' === $panel ? '' : ' aria-controls="' . $panel . '" ' . CaptureEvidence::DIALOG_TRIGGER . '="' . $panel . '"') . '>Card actions</button>';
$dropdownPanel = static fn(string $id, string $label): string => '<div hidden id="' . $id . '" class="data-blocks-engine-capture-dropdown action-menu" '
    . CaptureEvidence::DIALOG_PANEL . '="' . $id . '" ' . CaptureEvidence::OBSERVED_PLACEMENT . '="true" '
    . CaptureEvidence::DIALOG_ANCHOR . "='{\"x\":0,\"y\":30}'" . '><a href="#item">' . $label . '</a></div>';
$desktopPanel = $dropdownPanel('card-panel', 'Shared action');
foreach (array(false, true) as $separateTabletPanel) {
    $deviceHtml = '<main><article>' . $button('card-menu', 'desktop', 'card-panel') . $button($mobileId, 'mobile')
        . $button($tabletId, 'tablet', $separateTabletPanel ? 'tablet-panel' : '') . '</article>' . $desktopPanel
        . ($separateTabletPanel ? $dropdownPanel('tablet-panel', 'Tablet action') : '')
        . $button('other-menu' . CaptureEvidence::VARIANT_ID_SUFFIX_PREFIX . 'mobile', 'unrelated') . '</main>';
    $deviceFiles = $captureFiles($deviceHtml, array(
        'status' => 'captured',
        'trigger' => array('selector' => '#card-menu', 'tag' => 'button', 'label' => 'Card actions'),
        'dialog' => array('presentation' => 'dropdown', 'html' => $desktopPanel, 'htmlBytes' => strlen($desktopPanel), 'htmlTruncated' => false),
    ));
    $deviceProjection = $projector->project($deviceFiles);
    $projectedDeviceHtml = $deviceProjection['files'][0]['content'];
    $assert(($separateTabletPanel ? 2 : 1) === $deviceProjection['projected_count'], 'device copies do not duplicate dialogs', $projectedDeviceHtml);
    $sharedIds = 'card-menu ' . $mobileId . ($separateTabletPanel ? '' : ' ' . $tabletId);
    $assert(str_contains($projectedDeviceHtml, 'data-blocks-engine-triggers="' . $sharedIds . '"'), 'the shared panel names exactly its responsive openers', $projectedDeviceHtml);
    if ($separateTabletPanel) {
        $assert(str_contains($projectedDeviceHtml, 'data-blocks-engine-triggers="' . $tabletId . '"'), 'a device with its own wired panel keeps it', $projectedDeviceHtml);
        $document = new DOMDocument();
        $document->loadHTML($projectedDeviceHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
        $mobile = $document->getElementById($mobileId);
        $target = $document->getElementById('card-menu')?->getAttribute('aria-controls');
        $assert($mobile?->hasAttribute(CaptureEvidence::DIALOG_TRIGGER) && $mobile->getAttribute('aria-controls') === $target, 'the mobile control still names the shared panel if its id is lost', $projectedDeviceHtml);
        $compiledDeviceHtml = render_core_dialogs($compiler->compile(array('entrypoint' => 'website/index.html', 'files' => $deviceFiles))->toArray()['serialized_blocks']);
        $document->loadHTML($compiledDeviceHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
        $assert('' !== (string) $target && $target === $document->getElementById($mobileId)?->getAttribute('aria-controls'), 'the published Core Button wrapper retains the mobile target independently of its id', $compiledDeviceHtml);
        $browserDropdown['deviceCopies'] = $compiledDeviceHtml;
    }
}

$nativePanel = static function () use ($captureFiles): array {
    $dialog = '<dialog class="box" aria-labelledby="t" open="" style="display: block !important; visibility: visible !important;">'
        . '<button type="button" class="close" aria-label="Close">×</button><h2 id="t">Tell us more</h2>'
        . '<form action="https://example.test/submit" method="POST"><label>Your name<input name="name"></label><button type="submit">Send</button></form></dialog>';
    $html = '<html lang="en"><head><style>.box{border:0;padding:38px;background:#fff}</style></head><body><main><section class="contact"><h2>Got an idea?</h2>'
        . '<button type="button" class="open" data-blocks-engine-capture-disclosure-label="Tell us more" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-controls="data-blocks-engine-capture-dialog-0" aria-expanded="false" aria-haspopup="dialog">Write to us</button>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="data-blocks-engine-capture-dialog-0" data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0">' . $dialog . '</div>'
        . '<button type="button" hidden="" data-blocks-engine-capture-dialog-close="data-blocks-engine-capture-dialog-0" aria-label="Close Tell us more">Close</button></section></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'main > section > button', 'tag' => 'button', 'label' => 'Write to us', 'ariaHaspopup' => '', 'dataBindings' => array()),
        'dialog' => array('selector' => 'main > section > dialog', 'tag' => 'dialog', 'presentation' => 'modal', 'html' => $dialog, 'htmlBytes' => strlen($dialog), 'htmlTruncated' => false),
    );
    return $captureFiles($html, $state);
};

$sharedPanel = static function () use ($captureFiles): array {
    $links = '<a href="#services">Services</a><a href="#work">Work</a>';
    $existing = htmlspecialchars((string) json_encode(array(
        'resting' => array('style' => null, 'class' => 'data-blocks-engine-capture-dropdown', 'hidden' => false),
        'opened' => array('style' => 'display: flex;', 'class' => 'data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown'),
    )), ENT_QUOTES);
    $html = '<html lang="en"><head><style>header{display:flex;justify-content:space-between}nav{display:flex;gap:28px}.menu-toggle{display:none}'
        . '@media(max-width:650px){.menu-toggle{display:block}header nav{display:none}.menu-toggle[aria-expanded=true]+nav{display:flex}}</style></head><body>'
        . '<header><a class="brand" href="/">Brand</a>'
        . '<button class="menu-toggle" type="button" aria-expanded="false" aria-controls="nav" aria-haspopup="menu" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-trigger="nav">Menu</button>'
        . '<nav id="nav" aria-label="Main navigation" class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" hidden="" data-blocks-engine-capture-observed-placement="true" data-blocks-engine-capture-dialog-panel="nav" data-blocks-engine-capture-existing-panel="' . $existing . '">' . $links . '</nav>'
        . '</header><main><h1 id="services">Services</h1><h2 id="work">Work</h2></main></body></html>';
    $panelHtml = '<nav id="nav" aria-label="Main navigation" style="display: flex !important;">' . $links . '</nav>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'body > header > button', 'tag' => 'button', 'label' => 'Menu', 'ariaHaspopup' => '', 'dataBindings' => array()),
        'dialog' => array('selector' => '#nav', 'tag' => 'nav', 'presentation' => 'dropdown', 'html' => $panelHtml, 'htmlBytes' => strlen($panelHtml), 'htmlTruncated' => false),
    );
    return array($captureFiles($html, $state), $links);
};

[$sharedFiles, $links] = $sharedPanel();

$classHiddenPanel = static function () use ($captureFiles): array {
    $html = <<<'HTML'
<html><head><style>.hidden{display:none}@media(min-width:1024px){.lg\:hidden{display:none}}</style></head><body>
<header><a href="/">Site</a>
<button id="menuBtn" class="lg:hidden" aria-label="Toggle menu" aria-controls="menuPanel" aria-expanded="false" aria-haspopup="menu" data-blocks-engine-capture-dialog-trigger="menuPanel">Menu</button>
<div id="menuPanel" class="lg:hidden data-blocks-engine-capture-dropdown" style="display: block ; visibility: visible !important;"
  data-blocks-engine-capture-existing-panel='{"resting":{"html":"<p>Closed content</p>","style":null,"class":"hidden lg:hidden data-blocks-engine-capture-dropdown","hidden":false},"opened":{"style":"display: block ; visibility: visible !important;","class":"lg:hidden data-blocks-engine-capture-dropdown"}}'
  hidden data-blocks-engine-capture-dialog-panel="menuPanel"><a href="/about">About</a><a href="/contact">Contact</a></div>
</header><main><h1>Home</h1></main></body></html>
HTML;
    $html = str_replace('id="menuBtn"', 'id="menuBtn" data-blocks-engine-capture-dialog-panel-state="' . htmlspecialchars(json_encode(array('html' => '<a href="/about">About</a><a href="/contact">Contact</a>', 'class' => 'lg:hidden data-blocks-engine-capture-dropdown', 'style' => 'display: block ; visibility: visible !important;')), ENT_QUOTES) . '"', $html);
    $html = str_replace('</head>', '<script data-blocks-engine-capture-disclosure-runtime="true">' . file_get_contents(__DIR__ . '/../fixtures/capture-disclosure-runtime.js') . '</script></head>', $html);
    $panelHtml = '<div id="menuPanel" class="lg:hidden" style="display: block ; visibility: visible !important;"><a href="/about">About</a><a href="/contact">Contact</a></div>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => '#menuBtn', 'tag' => 'button', 'label' => 'Toggle menu', 'ariaHaspopup' => 'menu', 'dataBindings' => array()),
        'dialog' => array('selector' => '#menuPanel', 'tag' => 'div', 'presentation' => 'dropdown', 'html' => $panelHtml, 'htmlBytes' => strlen($panelHtml), 'htmlTruncated' => false),
    );
    return $captureFiles($html, $state);
};

$panel = '<div id="panel" class="panel" role="dialog"><div class="paint"></div><nav class="menu"><a href="/a">Alpha</a><a href="/b">Beta</a></nav></div>';
$sourceBoxFiles = static function (string $wiredCopy) use ($panel, $captureFiles): array {
    $html = '<html><head><style>#panel{left:10px;width:200px;--panel-paint:rgb(233, 220, 211)}'
        . '.panel{position:fixed;top:0;height:100vh}.panel .paint{position:absolute;inset:0;background-color:var(--panel-paint)}</style></head>'
        . '<body><header><a href="/">Home</a><button id="menu" type="button" aria-label="Open menu" aria-haspopup="dialog" aria-expanded="false" aria-controls="wired"'
        . ' data-blocks-engine-capture-dialog-trigger="wired" data-blocks-engine-capture-disclosure-label="Open menu"><span></span></button>'
        . $wiredCopy . '</header><main><p>Body</p></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => '#menu', 'tag' => 'button', 'label' => 'Open menu', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
        'dialog' => array('selector' => '#panel', 'tag' => 'div', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false),
    );

    return $captureFiles($html, $state);
};
$sourceBoxWired = '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="wired" data-blocks-engine-capture-dialog-panel="wired">' . $panel . '</div>';

$openPanelFiles = static function (string $css, string $triggerAttributes = '', string $panelTag = '<div id="panel" class="panel" role="dialog">', string $closedCopy = '') use ($captureFiles): array {
    $panel = $panelTag . '<nav class="menu"><a href="/a">Alpha</a><a href="/b">Beta</a></nav></div>';
    $wired = '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="wired" data-blocks-engine-capture-dialog-panel="wired">' . $panel . '</div>';
    $html = '<html><head><style>' . $css . '</style></head><body><header><a href="/">Home</a>'
        . '<button id="menu" type="button" aria-label="Open menu" aria-haspopup="dialog" aria-expanded="false" aria-controls="wired"'
        . ' data-blocks-engine-capture-dialog-trigger="wired" data-blocks-engine-capture-disclosure-label="Open menu"' . $triggerAttributes . '><span></span></button>'
        . $wired . $closedCopy . '</header><main><p>Body</p></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => '#menu', 'tag' => 'button', 'label' => 'Open menu', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
        'dialog' => array('selector' => '#panel', 'tag' => 'div', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false),
    );
    return $captureFiles($html, $state);
};

// The source script moves the drawer with an inline transform, so no rule states where it opens.
$parkedDrawerCss = '.panel{position:fixed;top:0;left:100%;right:0;width:300px;height:100%;display:flex;background:#eee}@media (min-width:768px){#menu{display:none}}';

/** The rendered `<dialog>` opening tag of the compiled dialog block, or ''. */
$openingTag = static function (array $result): string {
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
    $all = render_core_dialogs(implode('', array_column(array_merge($plan['pages'] ?? array(), $plan['template_parts'] ?? array()), 'canonical_block_markup')));
    preg_match_all('/<dialog [^>]*>/', $all, $matches);
    foreach ( $matches[0] as $tag ) {
        // The block's rendered dialog, not the projected source HTML.
        if ( ! str_contains($tag, 'data-blocks-engine-captured-dialog=') ) {
            return $tag;
        }
    }

    return '';
};

$recordedState = ' data-blocks-engine-capture-dialog-ancestor-state="' . htmlspecialchars((string) json_encode(array(array('tag' => 'body', 'closed' => array('class' => ''), 'opened' => array('class' => 'nav-open')))), ENT_QUOTES) . '"';

$reportedDropdownFiles = static function (?string $presentation, string $rootClass = 'menu-panel') use ($captureFiles): array {
    $panel = '<div class="' . $rootClass . '"><a href="/one">One</a><a href="/two">Two</a></div>';
    $dialog = array('html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false);
    if (null !== $presentation) {
        $dialog['presentation'] = $presentation;
    }
    return $captureFiles('<header><nav><button type="button" aria-label="Menu">Menu</button></nav></header><main><p>Body</p></main>', array(
        'status' => 'captured',
        'trigger' => array('selector' => 'body > header > nav > button', 'tag' => 'button', 'ariaHaspopup' => '', 'label' => 'Menu', 'dataBindings' => array()),
        'dialog' => $dialog,
    ));
};

$reportOptions = array('site' => array('name' => 'Dropdown Site', 'slug' => 'dropdown-site')) + array('entrypoint' => 'website/index.html');

// A mega menu captured open: the source keeps the panel root displayed and
// hides its column (`.mega>.mega-col:not(.e-active)`), so the root's resting
// class alone does not close it. The column was serialized with its opened
// class, as the Elementor nested menu on royk160 was (#8255).
$restingDescendantFiles = static function () use ($captureFiles): array {
    $key = 'data-blocks-engine-capture-dialog-1';
    $opened = '<div class="mega-col e-active"><div class="col"><h3>Airco</h3><p>Cooling installed and serviced across the region.</p></div>'
        . '<div class="card"><h3>Not sure yet?</h3><p>Ask our advisers which system suits your home.</p></div></div>';
    $openedStyle = 'display: flex ; visibility: visible !important;';
    $existing = htmlspecialchars((string) json_encode(array(
        'resting' => array('style' => null, 'class' => 'mega data-blocks-engine-capture-dropdown', 'hidden' => false),
        'opened' => array('style' => $openedStyle, 'class' => 'mega e-active data-blocks-engine-capture-dropdown'),
    )), ENT_QUOTES);
    $panelState = htmlspecialchars((string) json_encode(array('html' => $opened, 'style' => $openedStyle, 'class' => 'mega e-active data-blocks-engine-capture-dropdown')), ENT_QUOTES);
    $html = '<html><head><style>.menu{position:relative;display:flex;gap:16px}.mega{position:absolute;top:100%;left:0;right:0;display:flex}.mega>.mega-col:not(.e-active){display:none}</style></head><body>'
        . '<header><div class="menu"><p class="brand">Brand</p><p class="label">Services</p>'
        . '<button id="services-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="' . $key . '" data-blocks-engine-capture-dialog-ancestor-unverified="ancestor-limit" data-blocks-engine-capture-dialog-panel-state="' . $panelState . '" data-blocks-engine-capture-disclosure-label="Services menu" data-blocks-engine-capture-dialog-trigger="' . $key . '">Open Services</button>'
        . '<div class="mega e-active data-blocks-engine-capture-dropdown" style="' . $openedStyle . '" data-blocks-engine-capture-existing-panel="' . $existing . '" id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '">' . $opened . '</div>'
        . '</div></header><main><h1>Hero</h1></main></body></html>';
    $dialog = '<div class="mega e-active">' . $opened . '</div>';
    return $captureFiles($html, array(
        'status' => 'captured',
        'trigger' => array('selector' => '#services-toggle', 'tag' => 'button', 'id' => 'services-toggle', 'ariaHaspopup' => 'true', 'label' => 'Services menu', 'dataBindings' => array()),
        'dialog' => array('tag' => 'div', 'role' => 'menu', 'presentation' => 'dropdown', 'html' => $dialog, 'htmlBytes' => strlen($dialog), 'htmlTruncated' => false),
    ));
};

$ancestorState = array(array('selector' => 'body > header', 'tag' => 'header', 'depth' => 2, 'closed' => array('class' => 'top bg-transparent'), 'opened' => array('class' => 'top bg-dark')));
$wiredDropdownFiles = static function (string $panelClass, string $ancestorJson, bool $observedPlacement = false) use ($captureFiles): array {
    $trigger = '<button type="button" aria-label="Toggle menu" data-blocks-engine-capture-dialog-ancestor-state="' . htmlspecialchars($ancestorJson, ENT_QUOTES) . '" data-blocks-engine-capture-disclosure-label="Toggle menu" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-controls="data-blocks-engine-capture-dialog-0" aria-expanded="false" aria-haspopup="menu">Menu</button>';
    $panel = '<div class="' . $panelClass . '" hidden id="data-blocks-engine-capture-dialog-0"' . ($observedPlacement ? ' data-blocks-engine-capture-observed-placement="true"' : '') . ' data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0"><div><a href="/one">One</a></div><div><a href="/two">Two</a></div></div>';
    $html = '<html><body><header class="top bg-transparent"><div>' . $trigger . '</div>' . $panel . '</header><main><p>Body</p></main></body></html>';
    return $captureFiles($html, array(
        'status' => 'captured',
        'trigger' => array('selector' => 'body > header > div > button', 'tag' => 'button', 'ariaHaspopup' => 'menu', 'label' => 'Toggle menu', 'dataBindings' => array()),
        'dialog' => array('html' => '<div><a href="/one">One</a></div>', 'htmlBytes' => strlen('<div><a href="/one">One</a></div>'), 'htmlTruncated' => false, 'presentation' => 'dropdown'),
    ));
};

$wiredOptions = array('site' => array('name' => 'Wired Site', 'slug' => 'wired-site')) + array('entrypoint' => 'website/index.html');

// A phone menu in the page flow whose links lead to sections of the same page.
// Its closed state is a class on the panel; on wide screens it rests visible.
$sectionLinksState = array('style' => null, 'class' => 'nav data-blocks-engine-capture-dropdown', 'hidden' => false);
$sectionLinksHtml = '<!doctype html><html lang="en"><head><style>body{margin:0}.menu-toggle{display:none}section{height:1500px}'
    . '@media(max-width:650px){.menu-toggle{display:block}.nav{display:none}.nav.open{display:grid}.nav a{padding:12px}}</style></head><body><header><a class="brand" href="/">Brand</a>'
    . '<button class="menu-toggle" type="button" aria-controls="primary-navigation" aria-expanded="false" aria-haspopup="menu" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-trigger="primary-navigation">Menu</button>'
    . '<nav class="nav open data-blocks-engine-capture-dropdown" id="primary-navigation" aria-label="Main navigation" hidden data-blocks-engine-capture-observed-placement="true" data-blocks-engine-capture-dialog-panel="primary-navigation" data-blocks-engine-capture-existing-panel="'
    . htmlspecialchars(json_encode(array('resting' => $sectionLinksState, 'opened' => array('style' => null, 'class' => 'nav open data-blocks-engine-capture-dropdown')), JSON_THROW_ON_ERROR), ENT_QUOTES) . '">'
    . '<a href="#about">About</a><a href="/#services">Services</a><a href="#more">More</a><a href="#">Bare</a><a href="#missing">Missing</a><a href="/news">News</a><a id="ask" href="#ask-dialog">Ask</a><a id="more" href="#top">Top</a></nav></header>'
    . '<main><section id="about"><h1>About</h1></section><section id="services"><h2>Services</h2></section></main></body></html>';
$sectionLinksPanel = '<nav class="nav open" id="primary-navigation" aria-label="Main navigation"><a href="#about">About</a></nav>';
$sectionLinksFiles = $captureFiles($sectionLinksHtml, array(
    'status' => 'captured',
    'trigger' => array('selector' => 'body > header > button', 'tag' => 'button', 'label' => 'Menu', 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('selector' => '#primary-navigation', 'tag' => 'nav', 'presentation' => 'dropdown', 'html' => $sectionLinksPanel, 'htmlBytes' => strlen($sectionLinksPanel), 'htmlTruncated' => false),
));

$unsafeAncestor = static function (string $name) use ($ancestorState): array {
    $unsafe = $ancestorState;
    $unsafe[0]['opened'][$name] = 'sample';
    $unsafe[0]['closed'][$name] = '';
    return $unsafe;
};

$indexFiles = static fn (string $html): array => array(array('path' => 'index.html', 'content' => $html));

$indexOptions = array('entrypoint' => 'index.html');
$stagedOptions = array('staged' => true, 'entrypoint' => 'website/index.html');

// Existing navigation panels are serialized open by capture, but their
// resting snapshot (including an absent inline style) owns static projection.
$existingHtml = <<<'HTML'
<html><head><style>.submenu{display:none}.nav-item:hover .submenu,.nav-item:focus-within .submenu{display:block}</style></head><body>
<nav><ul><li class="nav-item"><a href="#" aria-controls="more-panel" data-blocks-engine-capture-dialog-trigger="more-panel">More</a>
<div id="more-panel" class="submenu is-open data-blocks-engine-capture-dropdown" style="display:block;visibility:visible!important" data-dropdown-shown="true" data-blocks-engine-capture-dialog-panel="more-panel" data-blocks-engine-capture-existing-panel='{"resting":{"style":null,"class":"submenu data-blocks-engine-capture-dropdown","hidden":false},"opened":{"style":"display:block;visibility:visible!important","class":"submenu is-open data-blocks-engine-capture-dropdown"}}'><a href="/contact">Contact</a><a href="/team">Team</a></div>
</li></ul></nav></body></html>
HTML;

// Wix places its overflow panel beside the main list, not inside the More item.
$overflowHtml = <<<'HTML'
<html><head><meta charset="utf-8"><style>.I6KBLC{visibility:hidden;height:0}.I6KBLC.ZV7oTb{height:auto}</style></head><body>
<header><wix-dropdown-menu class="wixui-dropdown-menu" data-dropmode="dropDown"><nav aria-label="Site">
<ul><li><a href="/">Home</a></li><li><a href="/courses">Courses</a></li>
<li id="comp-lb7a1wvz__more__" data-index="__more__" data-blocks-engine-capture-dialog-trigger="comp-lb7a1wvzdropWrapper" aria-controls="comp-lb7a1wvzdropWrapper"><div tabindex="0" role="button" aria-haspopup="menu">المزيد</div></li></ul>
<div class="I6KBLC ZV7oTb data-blocks-engine-capture-dropdown" id="comp-lb7a1wvzdropWrapper" data-dropdown-shown="true" data-blocks-engine-capture-dialog-panel="comp-lb7a1wvzdropWrapper" data-blocks-engine-capture-existing-panel='{"resting":{"style":null,"class":"I6KBLC data-blocks-engine-capture-dropdown","hidden":false},"opened":{"style":"display:block;visibility:visible !important","class":"I6KBLC ZV7oTb data-blocks-engine-capture-dropdown"}}' style="display:block;visibility:visible !important">
<ul class="NXpZQk wixui-dropdown-menu__submenu"><li><a href="/contact">تواصل معنا</a></li><li><a href="/team">Team</a></li></ul></div>
</nav></wix-dropdown-menu></header><main><p>Body</p></main></body></html>
HTML;

// Core renders a navigation as a list and a link's anchor on its item.
$renderNavigation = static fn (array $result): string => render_core_dialogs((string) preg_replace_callback('/<!-- (\/)?wp:navigation(-link)?(?: (\{.*?\}))? \/?-->/', static function (array $match): string {
    if ('' !== $match[1]) return '</ul></nav>';
    $attrs = json_decode($match[3] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    if ('' === $match[2]) return '<nav class="' . ($attrs['className'] ?? '') . '"><ul>';
    return '<li' . (isset($attrs['anchor']) ? ' id="' . $attrs['anchor'] . '"' : '') . '><a href="' . $attrs['url'] . '">' . $attrs['label'] . '</a></li>';
}, (string) ($result['serialized_blocks'] ?? '')));

// The same overflow menu on a page whose footer navigation links to a captured
// modal by its fragment. The capture wired that link to the modal's panel. The
// modal is a native `<dialog>`, or an ordinary element the source styles as one.
$requestDialog = '<dialog id="request-dialog" aria-label="Request"><p>Tell us more.</p></dialog>';
$requestState = array('html' => $requestDialog, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog');
$requestResting = $requestState + array('hidden' => true);
$clickOpenerHtml = str_replace('</main>', '</main><footer><nav aria-label="Footer"><a href="/about">About</a>'
    . '<a href="#request-dialog" data-blocks-engine-capture-dialog-trigger="request-panel" aria-controls="request-panel" aria-expanded="false" aria-haspopup="dialog" data-blocks-engine-capture-dialog-panel-state="' . htmlspecialchars(json_encode($requestState, JSON_THROW_ON_ERROR), ENT_QUOTES) . '">Request a call</a></nav>'
    . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="request-panel" data-blocks-engine-capture-dialog-panel="request-panel" data-blocks-engine-capture-existing-panel="' . htmlspecialchars(json_encode(array('resting' => $requestResting, 'opened' => $requestResting), JSON_THROW_ON_ERROR), ENT_QUOTES) . '">' . $requestDialog . '</div></footer>', $overflowHtml);

// Real capture shape: the candidate opener was rejected at the ancestor limit,
// so there is no verified trigger binding to drive restoration or interaction.
$unverifiedHtml = <<<'HTML'
<html><body><header><nav>
<div data-testid="linkElement" class="qMvpu5" tabindex="0" aria-haspopup="menu" role="button" data-blocks-engine-capture-dialog-ancestor-unverified="ancestor-limit" data-blocks-engine-capture-dialog-panel-state='{"style":"display:block;visibility:visible!important","class":"dva_z0 mmODQd data-blocks-engine-capture-dropdown"}' data-blocks-engine-capture-disclosure-label="More">More</div>
<div class="dva_z0 mmODQd data-blocks-engine-capture-dropdown" id="data-blocks-engine-capture-dialog-0" data-dropdown-shown="true" style="inset: 49px 0px auto auto; display: block ; visibility: visible !important;" data-blocks-engine-capture-existing-panel='{"resting":{"style":null,"class":"dva_z0 data-blocks-engine-capture-dropdown","hidden":false},"opened":{"style":"inset: 49px 0px auto auto; display: block ; visibility: visible !important;","class":"dva_z0 mmODQd data-blocks-engine-capture-dropdown"}}' data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0"><a href="/contact">Contact Us</a><a href="/toa">TOA</a></div>
</nav></header></body></html>
HTML;

// Without the shown marker, the recorded opened attributes still prove that
// capture left this dropdown open. Already-resting and non-dropdown panels do not.
$withoutShown = str_replace(' data-dropdown-shown="true"', '', $unverifiedHtml);

$restingHtml = str_replace(array('class="dva_z0 mmODQd data-blocks-engine-capture-dropdown"', ' style="inset: 49px 0px auto auto; display: block ; visibility: visible !important;"'), array('class="dva_z0 data-blocks-engine-capture-dropdown"', ''), $withoutShown);

$expectUntouched = static function (array $result, array $files) use ($assert, $projector): void {
    $untouched = $projector->project($files);
    $assert($files[0]['content'] === $untouched['files'][0]['content'], 'panel stays byte-identical');
};

// Rows: scenario, capture files, compile options, expected outcome.
$panelCases = array(
    array('native dialog panel', $nativePanel(), array('entrypoint' => 'website/index.html'), static function (array $result, array $files) use ($assert, $projector): void {
        $projected = (string) ($projector->project($files)['files'][0]['content'] ?? '');
        $assert(1 === substr_count($projected, '<dialog'), 'the panel and the native dialog it wraps project as one dialog', $projected);
        $assert(1 === preg_match('/<dialog[^>]*class="[^"]*\bbox\b/', $projected), 'the projected dialog keeps the source dialog class', $projected);
        $assert(! str_contains($projected, 'display: block !important'), 'the capture snapshot forced-visible style is not carried into the projected dialog', $projected);

        $json = json_encode($result, JSON_UNESCAPED_SLASHES) ?: '';
        $assert(! str_contains($json, '"tag":"dialog","selector"'), 'no unsupported dialog fallback is reported', '');
        $markup = implode('', array_column($result['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup'));
        $assert(str_contains($markup, 'Tell us more') && str_contains($markup, 'Your name'), 'the dialog content lowers into the page', $markup);
    }),
    array('shared resting panel', $sharedFiles, array('entrypoint' => 'website/index.html'), static function (array $result, array $files) use ($assert, $projector, $links): void {
        $projected = (string) ($projector->project($files)['files'][0]['content'] ?? '');
        $assert(! str_contains($projected, '<dialog'), 'the shared resting panel is not moved into a dialog box', $projected);
        $assert(1 === preg_match('/<header>.*<nav id="nav" aria-label="Main navigation" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="([^"]+)"[^>]*data-blocks-engine-placement="in-place" data-blocks-engine-resting="authored"[^>]*>' . preg_quote($links, '/') . '<\/nav><\/header>/s', $projected, $adopted), 'the panel stays in place in the header as the in-place dropdown itself', $projected);
        $assert(1 === preg_match('/<button[^>]*aria-controls="nav"[^>]*id="' . preg_quote($adopted[1] ?? '-', '/') . '"/', $projected), 'the captured toggle opens and closes the in-place panel', $projected);
        $assert(! str_contains($projected, 'style="display: flex !important;"') && ! preg_match('/<nav id="nav"[^>]*\shidden/', $projected), 'the panel is restored to its visible resting state', $projected);

        $markup = implode('', array_column($result['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup'))
            . json_encode($result['source_reports']['wordpress_site_plan']['template_parts'] ?? array(), JSON_UNESCAPED_SLASHES);
        $markup = stripslashes($markup);
        // Saving a menu must not depend on whether its host is inside a dropdown.
        $plan = $result['source_reports']['wordpress_site_plan'];
        $menus = array_values(array_filter($plan['menus'], static fn(array $menu): bool => isset($menu['token'])));
        $assert(1 === count($menus), 'the in-place dropdown owns a saved navigation entity');
        $assert(isset($menus[0]['token']) && str_contains($markup, '{{wordpress-site-plan:navigation:' . $menus[0]['token'] . '}}'), 'the dropdown navigation references its saved entity', $markup);
        $assert(str_contains($menus[0]['block_markup'] ?? '', 'Services') && str_contains($menus[0]['block_markup'] ?? '', 'Work'), 'the saved entity preserves both panel links');
        $documents = implode('', array_column($plan['pages'], 'canonical_block_markup'))
            . implode('', array_column($plan['template_parts'], 'canonical_block_markup'));
        $blocks = new Automattic\BlocksEngine\PhpTransformer\Support\BlockMarkupIndex($documents);
        $hosts = array();
        foreach ($blocks->ranges() as $range) {
            $block = substr($documents, $range['offset'], $range['length']);
            if (preg_match('/^<!-- wp:navigation (\{.*?\}) \/-->$/s', $block, $match)) $hosts[] = json_decode($match[1], true);
        }
        $assert(1 === count($hosts), 'saving the panel leaves exactly one navigation host, not an inline or duplicate copy');
        $assert('nav' === ($hosts[0]['anchor'] ?? null) && 'never' === ($hosts[0]['overlayMenu'] ?? null), 'the saved reference retains the source anchor and does not add a Core overlay');
        $assert(!str_contains($menus[0]['block_markup'] ?? '', 'wp:group') && !str_contains($menus[0]['block_markup'] ?? '', 'wp:navigation '), 'the entity holds only items, not the placement shell or navigation host');
        $assert(1 === preg_match('/<!-- wp:group \{"metadata":\{"blocksEngineDialog":\{"adopt":true[^>]*"data-blocks-engine-placement":"in-place"[^>]*"data-blocks-engine-resting":"authored"[^>]*--><div class="wp-block-group">\s*<!-- wp:navigation \{[^}]*"anchor":"nav"/', $markup), 'the panel converts to the header navigation, adopted as its toggle\'s in-place dropdown', $markup);
        $assert(! str_contains($markup, '<dialog') && ! str_contains($markup, 'data-blocks-engine-capture'), 'no dialog box or capture-only attribute is left', $markup);
    }),
    array('class hidden resting panel', $classHiddenPanel(), array('entrypoint' => 'website/index.html'), static function (array $result, array $files) use ($assert, $projector, $restingDefinition, &$browserResting): void {
        // Projection: the panel becomes a captured dropdown bound to its trigger.
        $projection = $projector->project($files);
        $projected = (string) ($projection['files'][0]['content'] ?? '');
        $assert(1 === $projection['projected_count'], 'the class-hidden panel is projected as a captured dialog', $projected);
        $document = new DOMDocument();
        @$document->loadHTML($projected);
        $xpath = new DOMXPath($document);
        $dialog = $xpath->query('//*[@data-blocks-engine-captured-dialog="true"]')->item(0);
        $button = $document->getElementById('menuBtn');
        $assert($dialog instanceof DOMElement && $button instanceof DOMElement, 'the projected dialog and its trigger exist', $projected);
        if ($dialog instanceof DOMElement && $button instanceof DOMElement) {
            $assert($button->getAttribute('aria-controls') === $dialog->getAttribute('id'), 'the trigger controls the projected dialog', $projected);
            $assert('menuBtn' === $dialog->getAttribute('data-blocks-engine-triggers'), 'the dialog is bound to #menuBtn', $projected);
            $assert('dropdown' === $dialog->getAttribute('data-blocks-engine-presentation') && 'in-place' === $dialog->getAttribute('data-blocks-engine-placement'), 'the dialog is a dropdown kept at its source place', $projected);
            $assert('header' === strtolower($dialog->parentNode->nodeName), 'the dialog stays in the header', $projected);
            $assert(! $dialog->hasAttribute('open'), 'the dialog is closed', $projected);
            // The adopted panel is itself the dialog, at its resting presentation.
            $assert('menuPanel' === $dialog->getAttribute('id') && 'hidden lg:hidden' === $dialog->getAttribute('class') && ! $dialog->hasAttribute('style') && ! $dialog->hasAttribute('hidden'), 'the dialog is the panel at its resting presentation', $projected);
        }

        $assert(! str_contains($projected, '<script'), 'the current disclosure body is recognized and retired');
        $assert(str_contains($projected, 'captured-dialog-closed-content"><p>Closed content</p>') && str_contains($projected, 'captured-dialog-open-content"><a href="/about">About</a>'), 'both observed content states survive native projection', $projected);

        // Conversion: the saved markup holds a closed captured dialog that toggles the panel.
        $plan = $result['source_reports']['wordpress_site_plan'] ?? array();
        $markup = implode('', array_column($plan['pages'] ?? array(), 'canonical_block_markup')) . implode('', array_column($plan['template_parts'] ?? array(), 'canonical_block_markup'));
        $runtime = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
        $findPanel = static function (array $blocks) use (&$findPanel): ?array {
            foreach ($blocks as $block) {
                if (isset($block['attrs']['metadata']['blocksEngineDialog'])) return $block;
                if (null !== ($found = $findPanel($block['innerBlocks'] ?? array()))) return $found;
            }
            return null;
        };
        $panel = $findPanel($runtime->parseBlocks($markup));
        $assert('core/group' === ($panel['blockName'] ?? null), 'the panel converts to an editable core Group', $markup);
        $shell = $panel['attrs']['metadata']['blocksEngineDialog']['attributes'] ?? array();
        $attrs = array('triggerIds' => explode(' ', $shell['data-blocks-engine-triggers'] ?? ''), 'presentation' => $shell['data-blocks-engine-presentation'] ?? '', 'placement' => $shell['data-blocks-engine-placement'] ?? '', 'resting' => $shell['data-blocks-engine-resting'] ?? '', 'restingState' => json_decode($shell['data-blocks-engine-resting-state'] ?? '', true));
        $match = array($runtime->serializeBlocks(array($panel)), json_encode($attrs), $panel['innerHTML'] ?? 'open', $runtime->serializeBlocks($panel['innerBlocks'] ?? array()));
        $assert(is_array($attrs) && array('menuBtn') === ($attrs['triggerIds'] ?? null), 'the saved dialog is bound to #menuBtn', $match[1] ?? $markup);
        $assert(is_array($attrs) && 'dropdown' === ($attrs['presentation'] ?? null) && 'in-place' === ($attrs['placement'] ?? null), 'the saved dialog is an in-place dropdown', $match[1] ?? $markup);
        $assert(! preg_match('/(?:^|\s)open(?:[\s=]|$)/', $match[2] ?? 'open'), 'the saved dialog is closed', $match[2] ?? $markup);
        $assert(! str_contains($markup, 'data-blocks-engine-capture'), 'no capture-only attribute or class survives', $markup);
        // The resting class sits only on the panel the dialog toggles: closed it is
        // `hidden lg:hidden`, open the dialog swaps it for the opened class.
        $assert(! str_contains(str_replace($match[0] ?? '', '', $markup), 'hidden lg:hidden'), 'the resting class appears on no element outside the dialog', $markup);
        $assert(1 === preg_match('/^<!-- wp:group \{"anchor":"menuPanel","className":"hidden lg:hidden[^"]*"/', $match[0] ?? ''), 'the resting class is on the adopted panel block', $match[0] ?? $markup);
        $assert(true === ($panel['attrs']['metadata']['blocksEngineDialog']['adopt'] ?? null) && true === ($panel['attrs']['metadata']['blocksEngineDialog']['self'] ?? null) && 1 === substr_count($markup, '"anchor":"menuPanel"'), 'the panel Group is itself the dialog, with no shell Group around it', $match[0] ?? $markup);
        $resting = is_array($attrs) ? ($attrs['restingState'] ?? null) : null;
        $assert('hidden lg:hidden' === ($resting['closed']['class'] ?? null) && 'lg:hidden' === ($resting['opened']['class'] ?? null) && 'authored' === ($attrs['resting'] ?? null), 'the dialog opens the panel by replacing its resting class', json_encode($attrs));


        $assert(str_contains($markup, 'captured-dialog-closed-content') && str_contains($markup, 'Closed content') && str_contains($markup, 'captured-dialog-open-content'), 'both observed content states remain editable after conversion', $markup);
        $assert(str_contains($restingDefinition['assets']['style.css'], ':not([open]) > .captured-dialog-open-content') && str_contains($restingDefinition['assets']['style.css'], '[open] > .captured-dialog-closed-content'), 'native open state selects the matching content without destroying either editable copy');
        $browserResting = array(
            'source' => $files[0]['content'],
            'markup' => \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($markup),
            'script' => $restingDefinition['view_js'],
            'css' => $restingDefinition['assets']['style.css'],
        );
    }),
    array('source box with duplicate panel ID', $sourceBoxFiles($sourceBoxWired), $stagedOptions, static function (array $result, array $files) use ($assert, $projector): void {
        $projected = (string) ($projector->project($files)['files'][0]['content'] ?? '');
        $assert(1 === preg_match('/<dialog[^>]*class="[^"]*\bblocks-engine-editor-anchor-panel\b/', $projected), 'a dialog whose source id another copy holds carries it as its anchor class', $projected);
        $css = json_encode($result, JSON_UNESCAPED_SLASHES) ?: '';
        $assert(1 === preg_match('/:is\(#panel,\.blocks-engine-editor-anchor-panel\)/', stripslashes($css)), 'the id rule keeps the anchor class alternative', '');
        $assert(str_contains(stripslashes($css), 'data-blocks-engine-placement="source"'), 'the dialog is marked as placing itself', '');
    }),
    array('source box with free panel ID', $sourceBoxFiles(''), array('compile' => false), static function (array $result, array $files) use ($assert, $projector): void {
        $free = (string) ($projector->project($files)['files'][0]['content'] ?? '');
        $assert(! str_contains($free, 'blocks-engine-editor-anchor-panel'), 'a dialog whose source id no element holds gets no anchor class', $free);
    }),
    array('closed state under a data ancestor', $openPanelFiles(
        '[data-mode="a"] .panel[data-closed="true"]{display:none}[data-mode="a"] .panel:not(.open){clip:auto}[data-mode="a"] .panel[data-kind="menu"]{width:320px}.panel{position:fixed}',
        '',
        '<div id="panel" class="panel open" role="dialog" data-kind="menu" data-closed="false">',
        '<div data-mode="a"><div id="panel" class="panel" role="dialog" data-kind="menu" data-closed="true"></div></div>'
    ), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $css = stripslashes(json_encode($result, JSON_UNESCAPED_SLASHES) ?: '');
        $both = ':where(:is(#panel,.blocks-engine-editor-anchor-panel)';
        $specificity = '(?::not\(\.be-c-0\)){3}';
        $assert(1 === preg_match('/dialog\[data-blocks-engine-placement="source"\] > \[data-blocks-engine-dialog-close="added"\]\{position:absolute;[^}]*z-index:/', $css), 'the added close button is placed above the panel layers', '');
        $assert(1 === preg_match('/<dialog [^>]*data-blocks-engine-triggers=/', $openingTag($result)), 'the open copy carries the hook the guard names', $openingTag($result));
        foreach (array('display:none', 'clip:auto') as $closed) {
            $assert(1 === preg_match('/' . preg_quote($both . ':not([data-blocks-engine-triggers])', '/') . '\)' . $specificity . '\{' . $closed . '/', $css), 'a rule for the closed panel skips its open copy: ' . $closed);
        }
        $assert(1 === preg_match('/' . preg_quote($both, '/') . '\)' . $specificity . '\{width:320px/', $css), 'a rule the open copy still meets reaches it');
    }),
    array('rest state by ID', $openPanelFiles('#panel{position:fixed;top:0;left:10px;width:200px;display:none;transform:translateX(-100%)}body.nav-open #panel{display:block;transform:none}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $byId = $openingTag($result);
        $assert('' !== $byId, 'a panel hidden at rest by an id rule still becomes a dialog block', $byId);
        $assert(str_contains($byId, 'style="display:block;transform:none"'), 'the open dialog carries the state rule values over the id rest rule', $byId);
        $assert(str_contains($byId, 'data-blocks-engine-placement="source"'), 'a panel positioned only by id rules places itself', $byId);
    }),
    array('rest state by class', $openPanelFiles('.panel{position:fixed;display:none;opacity:0}body.nav-open .panel{display:flex;opacity:1}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $byClass = $openingTag($result);
        $assert(str_contains($byClass, 'style="display:flex;opacity:1"'), 'the open dialog carries the state rule values over the class rest rule', $byClass);
    }),
    array('positioned without rest rule', $openPanelFiles('#panel{position:fixed;top:0;left:10px;width:200px}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $positioned = $openingTag($result);
        $assert(str_contains($positioned, 'data-blocks-engine-placement="source"') && ! str_contains($positioned, 'style='), 'an id-positioned panel with no rest state places itself and gets no open values', $positioned);
    }),
    // A phone-only control opens the panel, and only the phone's sheet styles it.
    array('panel of a phone-only trigger', array_map(static fn(array $file): array => array('content' => str_replace('<style>', '<style data-blocks-engine-capture-device-style="mobile" data-blocks-engine-capture-source-media="all">', $file['content'])) + $file, $openPanelFiles(
        '.panel{position:fixed;top:0;left:0;width:320px}',
        ' data-blocks-engine-capture-device-only="mobile"'
    )), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $phone = $openingTag($result);
        $assert(str_contains($phone, 'data-blocks-engine-placement="source"'), 'a panel positioned by the sheet of the device that opens it places itself', $phone);
    }),
    array('script-moved drawer parked by its insets', $openPanelFiles($parkedDrawerCss), $stagedOptions, static function (array $result) use ($assert, $openingTag, $parkedDrawerCss, &$browserDropdown): void {
        $drawer = $openingTag($result);
        $assert(str_contains($drawer, 'style="left:auto;right:0"'), 'a drawer parked past the right edge opens flush with that edge', $drawer);
        $browserDropdown['parkedDrawer'] = '<style>' . $parkedDrawerCss . '</style>' . render_core_dialogs((string) preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $match): string {
            $attrs = json_decode($match[1], true);
            return '<a href="' . $attrs['url'] . '">' . $attrs['label'] . '</a>';
        }, (string) ($result['serialized_blocks'] ?? '')));
    }),
    array('drawer parked by its own width', $openPanelFiles('#panel{position:fixed;top:0;left:-280px;width:280px;height:100%}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $drawer = $openingTag($result);
        $assert(str_contains($drawer, 'style="left:0;right:auto"'), 'a drawer parked before the left edge opens flush with that edge', $drawer);
    }),
    array('sheet parked below the page', $openPanelFiles('#panel{position:fixed;inset:100% 0 -100%}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $sheet = $openingTag($result);
        $assert(str_contains($sheet, 'style="top:0;bottom:0"'), 'a full sheet moved below the page fills it when open', $sheet);
    }),
    array('parked drawer with an opening rule', $openPanelFiles('#panel{position:fixed;top:0;left:-100%;width:80%}body.nav-open #panel{left:10%}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $ruled = $openingTag($result);
        $assert(str_contains($ruled, 'style="left:10%"'), 'the authored open inset wins over the parked edge', $ruled);
    }),
    array('panel its transform brings back', $openPanelFiles('#panel{position:fixed;top:0;left:100%;width:300px;transform:translateX(-300px)}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $visible = $openingTag($result);
        $assert('' !== $visible && ! str_contains($visible, 'style='), 'a transformed panel is not treated as parked', $visible);
    }),
    array('flyout beside its item', $openPanelFiles('#panel{position:absolute;top:0;left:100%;width:300px}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $flyout = $openingTag($result);
        $assert('' !== $flyout && ! str_contains($flyout, 'style='), 'an absolute left:100% is a flyout, not a parked drawer', $flyout);
    }),
    array('preserved centring transform', $openPanelFiles('.panel{position:fixed;top:50%;left:50%;transform:translate(-50%,-50%)}body.nav-open .panel{transform:translate(-50%,-50%) scale(1)}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $centred = $openingTag($result);
        $assert(! str_contains($centred, 'transform:'), 'a transform the open state keeps is not treated as a rest offset', $centred);
    }),
    array('in-view centring with no-js rule', $openPanelFiles('#panel{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%)}.no-js #panel{transform:none}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $centredNoJs = $openingTag($result);
        $assert(! str_contains($centredNoJs, 'style='), 'a centring translate is in view, so another state rule does not un-centre the modal', $centredNoJs);
    }),
    array('competing opacity rules', $openPanelFiles('#panel{opacity:0;position:fixed}body.nav-open #panel{opacity:1}.dark-theme #panel{opacity:.5}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $theme = $openingTag($result);
        $assert('' !== $theme && ! str_contains($theme, 'opacity:'), 'state rules that disagree carry nothing', $theme);
    }),
    array('competing display rules', $openPanelFiles('#panel{display:none;position:fixed}body.nav-open #panel{display:flex}.no-js #panel{display:block}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $noJs = $openingTag($result);
        $assert('' !== $noJs && ! str_contains($noJs, 'display:'), 'state rules that disagree on display carry nothing', $noJs);
    }),
    array('recorded opened class', $openPanelFiles('#panel{display:none;position:fixed}body.nav-open #panel{display:flex}.no-js #panel{display:block}', $recordedState), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $recorded = $openingTag($result);
        $assert(str_contains($recorded, 'style="display:flex"'), 'the state rule naming the recorded opened class wins over other state rules', $recorded);
    }),
    array('unreachable trigger', $openPanelFiles('#menu{display:none}#panel{display:none;position:fixed}body.nav-open #panel{display:block}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $unreachable = $openingTag($result);
        $assert('' === $unreachable, 'a dialog whose trigger never shows is still dropped', $unreachable);
    }),
    array('trigger visible only on phones', $openPanelFiles('#menu{display:none}@media (max-width:767px){#menu{display:block}}#panel{display:none;position:fixed}body.nav-open #panel{display:block}'), $stagedOptions, static function (array $result) use ($assert, $openingTag): void {
        $phoneTrigger = $openingTag($result);
        $assert(str_contains($phoneTrigger, 'style="display:block"'), 'a dialog whose trigger shows at some viewport is kept', $phoneTrigger);
    }),
    array('reported dropdown', $reportedDropdownFiles('dropdown'), $reportOptions, static function (array $result, array $files) use ($assert): void {
        $savedBlocks = (string) ($result['serialized_blocks'] ?? '');
        $blocks = render_core_dialogs($savedBlocks);
        $assert(1 === preg_match('/<dialog[^>]*data-blocks-engine-presentation="dropdown"[^>]*data-blocks-engine-placement="under-header"/', $blocks), 'a dropdown panel keeps its presentation and drops under its header', $blocks);
        $assert(str_contains($savedBlocks, '"data-blocks-engine-presentation":"dropdown"') && str_contains($savedBlocks, '"data-blocks-engine-placement":"under-header"'), 'the dropdown presentation and placement are saved as block attributes so the editor round trips them', $blocks);
        $assert(! str_contains($blocks, 'data-blocks-engine-dialog-close') && ! str_contains($blocks, '"addCloseButton"'), 'a dropdown gets no generated Close control: its source trigger stays reachable', $blocks);
    }),
    array('source-positioned dropdown', $reportedDropdownFiles('dropdown', 'absolute top-full left-0'), $reportOptions, static function (array $result, array $files) use ($assert): void {
        $placedBlocks = render_core_dialogs((string) ($result['serialized_blocks'] ?? ''));
        $assert(str_contains($placedBlocks, 'data-blocks-engine-presentation="dropdown"') && str_contains($placedBlocks, 'data-blocks-engine-placement="source"'), 'a dropdown panel that positions itself is still a dropdown and keeps its own placement', $placedBlocks);
    }),
    array('default modal', $reportedDropdownFiles(null), $reportOptions, static function (array $result, array $files) use ($assert, &$browserDropdown): void {
        $modalBlocks = render_core_dialogs((string) ($result['serialized_blocks'] ?? ''));
        $assert(! str_contains($modalBlocks, 'data-blocks-engine-presentation') && ! str_contains($modalBlocks, 'data-blocks-engine-placement'), 'a dialog without a dropdown presentation is left alone', $modalBlocks);
        $assert(str_contains($modalBlocks, 'data-blocks-engine-dialog-close="added"') && str_contains((string) $result['serialized_blocks'], '"addCloseButton":true'), 'a modal without a source close control still gets the generated Close control', $modalBlocks);
        $browserDropdown['modal'] = $modalBlocks;
    }),
    array('explicit modal', $reportedDropdownFiles('modal'), $reportOptions, static function (array $result, array $files) use ($assert, &$browserDropdown): void {
        $explicitModal = render_core_dialogs((string) ($result['serialized_blocks'] ?? ''));
        $assert($explicitModal === $browserDropdown['modal'], 'an observed modal presentation keeps exactly the existing modal output', $explicitModal);
    }),
    array('authored rest with an opened descendant', $restingDescendantFiles(), $reportOptions, static function (array $result, array $files) use ($assert, &$browserDropdown): void {
        $parts = render_core_dialogs(implode('', array_column($result['source_reports']['wordpress_site_plan']['template_parts'] ?? array(), 'canonical_block_markup')));
        $assert(1 === preg_match('/<header\b.*?<\/header>/s', $parts, $header), 'the mega menu lowers into the header part', $parts);
        $assert(1 === preg_match('/<div[^>]*class="[^"]*\bmega\b[^"]*"[^>]*data-blocks-engine-presentation="dropdown"[^>]*data-blocks-engine-triggers="services-toggle"[^>]*data-blocks-engine-resting="authored"/', $parts), 'the panel is adopted in place at its authored rest and bound to its toggle', $parts);
        $assert(str_contains($parts, 'mega-col e-active'), 'the column keeps the opened class it was captured with', $parts);
        $browserDropdown['restingDescendant'] = $header[0] ?? '';
    }),
    array('wired under-header dropdown', $wiredDropdownFiles('px-5 data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown', json_encode($ancestorState)), $wiredOptions, static function (array $result, array $files) use ($assert, &$browserDropdown): void {
        $wired = render_core_dialogs((string) ($result['serialized_blocks'] ?? ''));
        $assert(1 === preg_match('/<dialog[^>]*data-blocks-engine-presentation="dropdown"/', $wired), 'an in-place wired data-blocks-engine-capture-dropdown panel keeps its dropdown presentation', $wired);
        $assert(str_contains(html_entity_decode($wired, ENT_QUOTES), 'data-blocks-engine-ancestor-state="[{"tag":"header","closed":{"class":"top bg-transparent"},"opened":{"class":"top bg-dark"}}]"'), 'the recorded ancestor open state is saved on the dialog block without source-DOM paths', $wired);
        $assert(1 === preg_match('/<dialog[^>]*data-blocks-engine-ancestor-state="\[\{&quot;tag&quot;:&quot;header&quot;/', $wired), 'the dialog markup carries the ancestor open state for the view script', $wired);
        $assert(! str_contains($wired, 'data-blocks-engine-dialog-close'), 'a wired dropdown gets no generated Close control', $wired);
        $browserDropdown['underHeader'] = $wired;
    }),
    array('wired in-place dropdown', $wiredDropdownFiles('px-5 data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown', json_encode($ancestorState), true), $wiredOptions, static function (array $result, array $files) use ($assert, &$browserDropdown): void {
        $inPlace = render_core_dialogs((string) ($result['serialized_blocks'] ?? ''));
        $assert(1 === preg_match('/<header[^>]*>.*<dialog[^>]*data-blocks-engine-placement="in-place".*<\/dialog>.*<\/header>/s', $inPlace), 'a dropdown at its observed source place stays inside its source parent', $inPlace);
        $browserDropdown['inPlace'] = $inPlace;
    }),
    array('section links in a dropdown', $sectionLinksFiles, array('entrypoint' => 'website/index.html'), static function (array $result, array $files) use ($assert, $projector, &$browserDropdown): void {
        $projected = (string) $projector->project($files)['files'][0]['content'];
        $assert(1 === preg_match('/<nav class="nav" [^>]*data-blocks-engine-presentation="dropdown"[^>]*data-blocks-engine-resting="authored"/', $projected), 'the phone menu is adopted in place at its authored rest', $projected);
        $browserDropdown['sectionLinks'] = $projected;
    }),
    array('wired modal', $wiredDropdownFiles('data-blocks-engine-capture-dialog', '[]'), $wiredOptions, static function (array $result, array $files) use ($assert): void {
        $wiredModal = render_core_dialogs((string) ($result['serialized_blocks'] ?? ''));
        $assert(str_contains($wiredModal, '<dialog') && ! str_contains($wiredModal, 'data-blocks-engine-presentation') && ! str_contains($wiredModal, 'ancestor-state'), 'a wired modal panel without the dropdown marker or ancestor state is left alone', $wiredModal);
    }),
    array('unsafe ancestor attribute onclick', $wiredDropdownFiles('data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown', json_encode($unsafeAncestor('onclick'))), $wiredOptions, static function (array $result, array $files) use ($assert): void {
        $wiredUnsafe = (string) ($result['serialized_blocks'] ?? '');
        $assert(! str_contains($wiredUnsafe, 'ancestor-state') && false === stripos($wiredUnsafe, 'onclick'), 'ancestor rows with excluded attributes are dropped', $wiredUnsafe);
    }),
    array('unsafe ancestor attribute data-wp-interactive', $wiredDropdownFiles('data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown', json_encode($unsafeAncestor('data-wp-interactive'))), $wiredOptions, static function (array $result, array $files) use ($assert): void {
        $wiredUnsafe = (string) ($result['serialized_blocks'] ?? '');
        $assert(! str_contains($wiredUnsafe, 'ancestor-state') && false === stripos($wiredUnsafe, 'data-wp-interactive'), 'ancestor rows with excluded attributes are dropped', $wiredUnsafe);
    }),
    array('unsafe ancestor attribute DATA-WP-CONTEXT', $wiredDropdownFiles('data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown', json_encode($unsafeAncestor('DATA-WP-CONTEXT'))), $wiredOptions, static function (array $result, array $files) use ($assert): void {
        $wiredUnsafe = (string) ($result['serialized_blocks'] ?? '');
        $assert(! str_contains($wiredUnsafe, 'ancestor-state') && false === stripos($wiredUnsafe, 'DATA-WP-CONTEXT'), 'ancestor rows with excluded attributes are dropped', $wiredUnsafe);
    }),
    array('unsafe ancestor attribute data-wp-bind--title', $wiredDropdownFiles('data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown', json_encode($unsafeAncestor('data-wp-bind--title'))), $wiredOptions, static function (array $result, array $files) use ($assert): void {
        $wiredUnsafe = (string) ($result['serialized_blocks'] ?? '');
        $assert(! str_contains($wiredUnsafe, 'ancestor-state') && false === stripos($wiredUnsafe, 'data-wp-bind--title'), 'ancestor rows with excluded attributes are dropped', $wiredUnsafe);
    }),
    array('existing dropdown snapshot', $indexFiles($existingHtml), $indexOptions, static function (array $result, array $files) use ($assert, $projector, &$browserDropdown): void {
        $existingProjection = $projector->project($files);
        $existingDom = new DOMDocument();
        @$existingDom->loadHTML($existingProjection['files'][0]['content']);
        $existingPanel = $existingDom->getElementById('more-panel');
        $assert($existingPanel instanceof DOMElement && !$existingPanel->hasAttribute('style') && !str_contains($existingPanel->getAttribute('class'), 'is-open') && 'true' !== $existingPanel->getAttribute('data-dropdown-shown'), 'navigation-owned projection restores the declared resting panel before conversion');
        $existingMarkup = (string) ($result['serialized_blocks'] ?? '');
        $assert(!preg_match('/<[^>]+(?:class="[^"]*is-open|data-dropdown-shown="true"|style="[^"]*visibility:\\s*visible)/', $existingMarkup), 'an existing nav dropdown must not emit its opened attributes at rest', $existingMarkup);
        $assert(str_contains($existingMarkup, 'navigation-submenu') && str_contains($existingMarkup, 'Contact') && str_contains($existingMarkup, 'Team'), 'the closed panel retains its native hover/focus submenu and links', $existingMarkup);
        $browserDropdown['existingPanel'] = $existingProjection['files'][0]['content'];
    }),
    array('overflow dropdown snapshot', $indexFiles($overflowHtml), $indexOptions, static function (array $result, array $files) use ($assert, $projector, &$browserDropdown): void {
        $overflowMarkup = (string) ($result['serialized_blocks'] ?? '');
        $overflowDialog = core_dialog_match($overflowMarkup);
        $assert(!preg_match('/<[^>]+(?:class="[^"]*ZV7oTb|data-dropdown-shown="true"|style="[^"]*visibility:\s*visible)|"className":"[^"]*ZV7oTb/', $overflowMarkup), 'the Wix overflow panel never emits its opened attributes at rest', $overflowMarkup);
        $assert(str_contains($overflowMarkup, '"data-blocks-engine-resting":"authored"') && str_contains($overflowMarkup, '"data-blocks-engine-triggers":"comp-lb7a1wvz__more__"'), 'the Wix overflow panel is adopted at its authored rest and bound to More', $overflowMarkup);
        $assert(str_contains($overflowMarkup, 'id="comp-lb7a1wvz__more__"') && str_contains($overflowMarkup, 'role="button" tabindex="0"'), 'More retains a focusable control within the bound list item', $overflowMarkup);
        $assert(str_contains($overflowDialog[4] ?? '', '"url":"/contact"') && str_contains($overflowDialog[4] ?? '', '"url":"/team"'), 'both overflow destinations belong to the adopted panel', $overflowMarkup);
        $browserDropdown['overflowPanel'] = $projector->project($files)['files'][0]['content'];
    }),
    array('modal opened from a navigation link', $indexFiles($clickOpenerHtml), $indexOptions, static function (array $result, array $files) use ($assert, $renderNavigation, &$browserDropdown): void {
        $rendered = $renderNavigation($result);
        $assert(1 === preg_match('/<li id="([^"]+)"><a href="#request-dialog">/', $rendered, $item) && str_contains($rendered, 'data-blocks-engine-triggers="' . $item[1] . '"'), 'the modal is bound to the navigation item that holds its link', $rendered);
        $browserDropdown['clickOpener'] = $rendered;
        $browserDropdown['clickOpenerTrigger'] = $item[1] ?? '';
    }),
    array('ordinary modal opened from a navigation link', $indexFiles(str_replace(array('<dialog id="request-dialog"', '&lt;dialog id=\&quot;request-dialog\&quot;', '</dialog>', '&lt;\/dialog&gt;'), array('<div role="dialog" id="request-dialog"', '&lt;div role=\&quot;dialog\&quot; id=\&quot;request-dialog\&quot;', '</div>', '&lt;\/div&gt;'), $clickOpenerHtml)), $indexOptions, static function (array $result, array $files) use ($assert, $renderNavigation, &$browserDropdown): void {
        $rendered = $renderNavigation($result);
        $assert(1 === preg_match('/<li id="([^"]+)"><a href="#request-dialog">/', $rendered, $item) && ! str_contains($rendered, '<dialog') && str_contains($rendered, 'data-blocks-engine-triggers="' . $item[1] . '"'), 'the ordinary modal is bound to the navigation item that holds its link', $rendered);
        $browserDropdown['ordinaryClickOpener'] = $rendered;
        $browserDropdown['ordinaryClickOpenerTrigger'] = $item[1] ?? '';
    }),
    array('unverified dropdown snapshot', $indexFiles($unverifiedHtml), $indexOptions, static function (array $result, array $files) use ($assert, $projector): void {
        $unverifiedProjection = $projector->project($files);
        $unverifiedDom = new DOMDocument();
        @$unverifiedDom->loadHTML($unverifiedProjection['files'][0]['content']);
        $unverifiedPanel = $unverifiedDom->getElementById('data-blocks-engine-capture-dialog-0');
        $assert($unverifiedPanel instanceof DOMElement && !$unverifiedPanel->hasAttribute('style') && 'dva_z0 data-blocks-engine-capture-dropdown' === $unverifiedPanel->getAttribute('class') && !$unverifiedPanel->hasAttribute('data-dropdown-shown'), 'an unverified-trigger panel restores its declared resting presentation');
        $assert($unverifiedPanel instanceof DOMElement && $unverifiedPanel->hasAttribute('hidden'), 'a panel without a verified interaction owner stays closed even when resting.hidden is false');
        $unverifiedMarkup = (string) ($result['serialized_blocks'] ?? '');
        $assert(!preg_match('/<[^>]+(?:class="[^"]*mmODQd|data-dropdown-shown="true"|style="[^"]*visibility:\\s*visible)/', $unverifiedMarkup), 'the unowned panel never emits the opened envelope as static markup', $unverifiedMarkup);
        // The panel is a core group whose control box publishes the source attributes.
        $assert(str_contains($unverifiedMarkup, '"hidden":"","id":"data-blocks-engine-capture-dialog-0"'), 'the compiled unowned panel remains hidden at rest', $unverifiedMarkup);
        $assert(!str_contains($unverifiedMarkup, 'data-blocks-engine-triggers=') && !str_contains($unverifiedMarkup, 'navigation-submenu'), 'unverified evidence does not invent an interaction owner', $unverifiedMarkup);
    }),
    array('unowned open snapshot without shown marker', $indexFiles($withoutShown), array('compile' => false), static function (array $result, array $files) use ($assert, $projector): void {
        $openedProjection = $projector->project($files);
        $assert(str_contains($openedProjection['files'][0]['content'], 'hidden=""'), 'opened snapshot attributes alone identify the unowned dropdown envelope');
    }),
    array('already resting snapshot', $indexFiles($restingHtml), array('compile' => false), $expectUntouched),
    array('non-dropdown snapshot', $indexFiles(str_replace(' data-blocks-engine-capture-dropdown', '', $unverifiedHtml)), array('compile' => false), $expectUntouched),
    array('unmarked snapshot', $indexFiles(str_replace(' data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0"', '', $unverifiedHtml)), array('compile' => false), $expectUntouched),
);
foreach ($panelCases as [$case, $files, $options, $expect]) {
    $artifact = array_diff_key($options, array('compile' => true, 'staged' => true)) + array('files' => $files);
    if ($options['staged'] ?? false) {
        $shared = $compiler->prepareShared($artifact);
        $result = $compiler->compose($shared, $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared)))->toArray();
    } else {
        $result = ($options['compile'] ?? true) ? $compiler->compile($artifact)->toArray() : array();
    }
    $expect($result, $files);
}

// Generated assets share the block definition for the same block name.
$assetCases = array(
    array('closed visibility', 'site/captured-dialog', array(), static function (array $definition, string $css, string $view) use ($assert): void {
        $assert(str_contains($css, 'dialog[data-blocks-engine-triggers]:not([open])'), 'the guard targets closed generated dialogs only', $css);
        $assert(1 === preg_match('/display:none!important/', $css), 'the guard beats author display utilities', $css);
        $assert(! str_contains($css, '[open]{') && ! str_contains($css, ':not([open]){display:block'), 'open dialogs keep their author layout', $css);

        $assert(str_contains($view, 'function closeControl') && str_contains($view, "indexOf( 'close' )"), 'a converted source close button closes the dialog by its accessible name', $view);
        $assert(str_contains($view, "hasAttribute( 'data-blocks-engine-dialog-close' )"), 'the explicit close marker still closes the dialog');
    }),
    array('dropdown presentation and runtime', 'site/captured-dialog', array(), static function (array $definition, string $css, string $view) use ($assert): void {
        $assert('file:./style.css' === ($definition['block_json']['style'] ?? null), 'the dialog block ships a stylesheet');
        $assert(str_contains($css, '[data-blocks-engine-presentation="dropdown"]'), 'the stylesheet targets dropdown dialogs', $css);
        foreach (array('position:fixed', 'margin:0', 'max-width:none', 'box-sizing:border-box', 'width:100%', 'background-color:var(--blocks-engine-dropdown-background', 'color:inherit', 'z-index:var(--blocks-engine-dropdown-layer', 'position:static') as $needle) {
            $assert(str_contains($css, $needle), 'dropdown dialog style resets the user agent look: ' . $needle, $css);
        }
        $assert(1 === preg_match('/:where\(dialog\[data-blocks-engine-presentation="dropdown"\]\[data-blocks-engine-placement="under-header"\]\)/', $css) && 1 === preg_match('/:where\(dialog\[data-blocks-engine-presentation="dropdown"\]\[data-blocks-engine-placement="in-place"\]\)/', $css), 'the resets have no specificity, so source classes still win', $css);

        $assert(str_contains($view, '--blocks-engine-dropdown-background') && str_contains($view, 'backgroundColor'), 'the view script resolves the background from the trigger ancestors', $view);
        $assert(str_contains($view, '--blocks-engine-dropdown-top'), 'the view script places the panel under the header', $view);
        $assert(str_contains($view, 'data-blocks-engine-ancestor-state') && str_contains($view, "addEventListener( 'close'"), 'the view script replays the ancestor open state and restores it on close', $view);
        $assert(str_contains($view, 'maskedDeclarations') && str_contains($view, 'CSS.escape'), 'inline block paint that masks a replayed open class is lifted while open and restored on close', $view);
        $assert(str_contains($view, 'getKeyframes') && str_contains($css, 'backdrop-filter:var(--blocks-engine-dropdown-backdrop'), 'the panel takes the settled paint and backdrop of its painted ancestor', $css);

        $assert(str_contains($view, 'dialog.show()') && str_contains($view, 'dialog.showModal()'), 'the view script opens dropdowns non-modally and keeps modals modal', $view);

        $mountHarness = <<<'JS'
const attrs = new Map();
const header = { tagName: 'HEADER', getAttribute: name => attrs.get(name) ?? null, setAttribute: (name, value) => attrs.set(name, value) };
const trigger = { parentElement: header, matches: () => true, getAttribute: () => null, setAttribute() {}, addEventListener() {} };
const directives = ['data-wp-interactive', 'DATA-WP-CONTEXT', 'data-wp-bind--title'];
const rows = directives.map(name => ({ tag: 'header', closed: { [name]: 'sample' }, opened: { [name]: 'sample' } }));
rows.push({ tag: 'header', closed: { 'data-hook': 'kept' }, opened: { 'data-hook': 'opened' } });
const props = { 'data-blocks-engine-triggers': 'trigger', 'data-blocks-engine-ancestor-state': JSON.stringify(rows) };
const dialog = { dataset: {}, getAttribute: name => props[name] ?? null, addEventListener() {} };
const document = { readyState: 'complete', getElementById: () => trigger, querySelectorAll: () => [dialog] };
JS;
        $process = proc_open(array('node'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start dialog mount test.');
        fwrite($pipes[0], $mountHarness . "\n" . $view . "\nconsole.log(JSON.stringify([...attrs]));");
        fclose($pipes[0]);
        $mounted = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $assert(0 === proc_close($process) && array(array('data-hook', 'kept')) === json_decode($mounted, true), 'The generated view mounts only passive ancestor state.', $error);
    }),
    array('source modal box reset', 'test/captured-dialog', array(), static function (array $definition, string $css, string $view) use ($assert): void {
        $assert(
            str_contains($css, ':where(dialog:not([data-blocks-engine-presentation])[data-blocks-engine-placement="source"]){inset:auto;max-width:none;max-height:none;margin:0;padding:0;border-width:0}'),
            'a self-placed modal drops the user agent box geometry under zero-specificity rules',
            $css
        );
    }),
    array('editor at rest and selected', 'site/captured-dialog', array(), static function (array $definition) use ($assert): void {
        $editor = (string) ( $definition['assets']['index.js'] ?? '' );
        $assert(in_array('wp-data', $definition['script_dependencies']['index.js'] ?? array(), true), 'the editor script depends on wp-data');

        $harness = <<<'JS'
const editor = require( 'fs' ).readFileSync( 0, 'utf8' );
const state = { blockSelected: false, innerSelected: false, calls: [] };
let settings = null;
const InnerBlocks = function InnerBlocks() { return null; };
InnerBlocks.Content = function InnerBlocksContent() { return null; };
global.window = { wp: {
    blocks: { registerBlockType: ( name, value ) => { settings = value; } },
    element: { createElement: ( type, props, ...children ) => ( { type, props: props || {}, children } ) },
    blockEditor: { InnerBlocks, useBlockProps: ( props ) => Object.assign( { 'data-block': 'wrapper' }, props || {} ) },
    data: { useSelect: ( selector ) => selector( ( store ) => ( {
        isBlockSelected: ( id ) => { state.calls.push( [ store, 'isBlockSelected', id ] ); return state.blockSelected; },
        hasSelectedInnerBlock: ( id, deep ) => { state.calls.push( [ store, 'hasSelectedInnerBlock', id, deep ] ); return state.innerSelected && true === deep; },
    } ) ) },
} };
eval( editor );
function walk( node, visit, hidden ) {
    if ( ! node || 'object' !== typeof node ) return;
    const style = node.props.style || {};
    const nowHidden = hidden || true === node.props.hidden || 'none' === style.display;
    visit( node, nowHidden );
    node.children.flat().forEach( ( child ) => walk( child, visit, nowHidden ) );
}
function render( blockSelected, innerSelected ) {
    state.blockSelected = blockSelected; state.innerSelected = innerSelected; state.calls = [];
    const tree = settings.edit( { clientId: 'dialog-1', isSelected: blockSelected, attributes: { ariaLabel: 'Main menu' }, setAttributes() {} } );
    const out = { strong: false, inner: 0, visibleInner: 0, wrapperClass: tree && tree.props.className, calls: state.calls };
    walk( tree, ( node, hidden ) => {
        if ( 'strong' === node.type ) out.strong = true;
        if ( InnerBlocks === node.type ) { out.inner++; if ( ! hidden ) out.visibleInner++; }
    }, false );
    return out;
}
const label = settings.__experimentalLabel ? settings.__experimentalLabel( { ariaLabel: 'Main menu' }, { context: 'list-view' } ) : null;
const fallback = settings.__experimentalLabel ? settings.__experimentalLabel( { ariaLabel: '' }, { context: 'list-view' } ) : 'missing';
process.stdout.write( JSON.stringify( { rest: render( false, false ), selected: render( true, false ), descendant: render( false, true ), label, fallback: fallback || null } ) );
JS;

        $process = proc_open(array('node', '-e', $harness), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $assert(is_resource($process), 'node runs the generated editor script');
        if ( is_resource($process) ) {
            fwrite($pipes[0], $editor);
            fclose($pipes[0]);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $assert(0 === $exit, 'the generated editor script executes', $stderr);
            $result = json_decode($stdout, true);
            $assert(is_array($result), 'the harness reports its renders', $stdout . $stderr);
            if ( is_array($result) ) {
                $rest = $result['rest'];
                $assert(false === $rest['strong'], 'at rest no label element renders', json_encode($rest));
                $assert(1 === $rest['inner'] && 0 === $rest['visibleInner'], 'at rest the inner blocks stay mounted but hidden', json_encode($rest));
                $assert(str_contains((string) $rest['wrapperClass'], 'blocks-engine-captured-dialog-editor'), 'the block wrapper keeps the editor class', json_encode($rest));
                $assert(in_array(array('core/block-editor', 'hasSelectedInnerBlock', 'dialog-1', true), $rest['calls'], true), 'descendant selection is read deeply from core/block-editor', json_encode($rest['calls']));
                $assert(1 === $result['selected']['visibleInner'] && false === $result['selected']['strong'], 'a selected dialog shows its inner blocks', json_encode($result['selected']));
                $assert(1 === $result['descendant']['visibleInner'], 'a dialog with a selected descendant shows its inner blocks', json_encode($result['descendant']));
                $assert('Main menu' === $result['label'], 'List View and the toolbar name the dialog by its ariaLabel', json_encode($result['label']));
                $assert(null === $result['fallback'], 'without an ariaLabel the editor falls back to the block title', json_encode($result['fallback']));
            }
        }
    }),
);
$definitions = array();
foreach ($assetCases as [$case, $blockName, $options, $expect]) {
    $definition = $definitions[$blockName] ??= $generator->definition($blockName);
    $expect($definition, (string) ($definition['assets']['style.css'] ?? ''), (string) ($definition['view_js'] ?? ''));
}

if (0 !== $failures) {
    exit(1);
}

// Fixtures for the standalone Playwright contracts. Reuse the asserted output.
file_put_contents(sys_get_temp_dir() . '/captured-dialog-resting-content.json', json_encode($browserResting, JSON_THROW_ON_ERROR));
$fixtureCss = '.top{position:fixed;top:0;left:0;right:0;z-index:50}.bg-transparent{background-color:transparent}.bg-dark{background-color:rgb(2,6,23)}.px-5{padding-left:20px;padding-right:20px}.page-layer{position:fixed;inset:0;z-index:30;pointer-events:none}';
$definition = $definitions['site/captured-dialog'];
$browserDropdown['css'] = (string) ($definition['assets']['style.css'] ?? '') . $fixtureCss;
$browserDropdown['script'] = (string) ($definition['view_js'] ?? '');
file_put_contents(sys_get_temp_dir() . '/captured-dialog-dropdown-panel.json', json_encode($browserDropdown, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

echo "captured-dialog-panels: ok\n";
