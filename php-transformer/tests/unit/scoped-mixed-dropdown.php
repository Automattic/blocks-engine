<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDependencyParityReport;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$html = require dirname(__DIR__) . '/fixtures/scoped-mixed-dropdown.php';
$assert = static function (bool $value, string $message): void { if (!$value) throw new RuntimeException($message); };
$files = static function (string $source): array {
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'missing', 'label' => 'Open menu', 'tag' => 'div', 'ariaHaspopup' => 'menu'),
        'dialog' => array('html' => '<div>Report snapshot</div>', 'htmlBytes' => strlen('<div>Report snapshot</div>'), 'htmlTruncated' => false, 'presentation' => 'dropdown'),
    );
    return array(
        array('path' => 'website/index.html', 'content' => $source),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))))),
    );
};
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files($html)))->toArray();
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';
$savedMarkup = $result['serialized_blocks'];
$markup = render_core_dialogs($savedMarkup);
$assert(0 === $result['metrics']['fallback_count'], 'mixed panels lower entirely to editable native blocks');
$assert(2 === substr_count($savedMarkup, '"blocksEngineDialog"'), 'one existing captured dropdown block per source scope');
$assert(!str_contains(json_encode($result['assets']), 'function triggers()'), 'known generated helper is retired after all scoped controls bind');
$assert(str_contains($markup, 'data-blocks-engine-placement="in-place"') && str_contains($markup, 'data-blocks-engine-capture-dialog-ancestor-unverified="ancestor-limit"'), 'source placement and unverified ancestor evidence remain explicit');
$assert(str_contains($savedMarkup, '<!-- wp:separator') && str_contains($savedMarkup, 'Ordinary action') && str_contains($savedMarkup, 'Social') && str_contains($savedMarkup, '"blocksEngineInlineSvg":{"svg":"\u003csvg') && str_contains($savedMarkup, 'stroke=\u0022currentColor'), 'mixed separators, action, social artwork and opener artwork survive');
libxml_use_internal_errors(true);
$dom = new DOMDocument();
$dom->loadHTML('<body>' . $markup . '</body>');
$xpath = new DOMXPath($dom);
$panels = $xpath->query('//*[@data-blocks-engine-triggers]');
$assert(2 === $panels->length, 'both scoped native endpoints survive');
foreach ($panels as $panel) {
    $assert('div' === $panel->tagName, 'source panel DOM tag remains unchanged');
    foreach (explode(' ', $panel->getAttribute('data-blocks-engine-triggers')) as $id) {
        $triggers = $xpath->query('//*[@id="' . $id . '"]');
        $assert(1 === $triggers->length && $triggers->item(0)->getAttribute('aria-controls') === $panel->getAttribute('id'), 'each unique native opener controls its actual endpoint');
    }
}
$assert('pass' === $result['source_reports']['runtime_dependency_parity']['status'], 'native scope target parity passes');
(new WordPressSitePlanResolver())->resolve($result['source_reports']['wordpress_site_plan'], array('theme_uri' => 'https://example.test/theme', 'require_proven_dynamic_client_assets' => true));

$projector = new CapturedDialogProjector();
foreach (array(
    str_replace('data-blocks-engine-capture-disclosure-runtime="true"', 'data-unknown-runtime="true"', $html),
    str_replace('function triggers(){', 'window.unknownSourceControl=true;function triggers(){', $html),
    str_replace('</head>', '<script>document.querySelector("[data-blocks-engine-capture-dialog-trigger]").addEventListener("click",function(){window.sourceAction=true;});</script></head>', $html),
    str_replace('</head>', '<script src="https://example.test/native-control.js"></script></head>', $html),
    str_replace('role="button"', 'role="region"', $html),
    str_replace('Ordinary action</button>', 'Ordinary action</button><button onclick="window.sourceAction=true">Source action</button>', $html),
) as $negative) {
    $projected = $projector->project($files($negative));
    $assert(0 === $projected['projected_count'] && str_contains($projected['files'][0]['content'], 'function triggers()'), 'unknown/competing runtime, non-control, ambiguous endpoint and native JS controls are not falsely adopted');
}
// The capture's own document scripts select a device, resolve fragments and
// replay entrances. They do not drive panels, so the panels are still adopted;
// a script that only borrows such a marker to drive them still prevents it.
$captureScripts = '';
foreach (array('device-selection', 'device-body', 'responsive-fragments', 'viewport-entrances') as $marker) {
    $captureScripts .= '<script data-blocks-engine-capture-' . $marker . '="">document.documentElement.classList.add("ready");</script>';
}
$projected = $projector->project($files(str_replace('</head>', $captureScripts . '</head>', $html)));
$assert(2 === $projected['projected_count'] && !str_contains($projected['files'][0]['content'], 'function triggers()'), "the capture's own document scripts do not prevent native adoption");
$driver = '<script data-blocks-engine-capture-device-body="">document.querySelector("[data-blocks-engine-capture-dialog-trigger]").click();</script>';
$assert(0 === $projector->project($files(str_replace('</head>', $driver . '</head>', $html)))['projected_count'], 'a marked script that drives the panels prevents native adoption');

$ambiguousScope = str_replace('<div id="mobile-menu-panel"', '<div id="mobile-menu-panel"></div><div id="mobile-menu-panel"', $html);
$partial = $projector->project($files($ambiguousScope));
$assert(1 === $partial['projected_count'], 'An ambiguous mobile endpoint does not veto the independent desktop scope.');

// A listing page has one menu per card, and two controls can open one shared
// menu that the capture saw in two states. Every menu keeps its opener.
$snapshot = htmlspecialchars(json_encode(array('resting' => array('style' => null, 'class' => 'share', 'hidden' => true), 'opened' => array('style' => 'display: block', 'class' => 'share'))), ENT_QUOTES);
$cards = '';
foreach (array('shared', 'shared', ...range(1, 38)) as $index => $name) {
    $key = 'card-' . $name;
    $cards .= '<div><button aria-label="Share" data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-expanded="false" aria-haspopup="true" data-blocks-engine-capture-dialog-panel-state="' . htmlspecialchars(json_encode(array('html' => '<li>Copy ' . $index . '</li>')), ENT_QUOTES) . '"></button>'
        . (0 === $index ? '' : '<ul id="' . $key . '" class="share data-blocks-engine-capture-dropdown" role="menu" hidden data-blocks-engine-capture-existing-panel="' . $snapshot . '" data-blocks-engine-capture-dialog-panel="' . $key . '"><li>Copy</li></ul>') . '</div>';
}
$projected = $projector->project($files(preg_replace('~<main>~', '<main>' . $cards, $html, 1)));
$assert(41 === $projected['projected_count'], 'a scope with forty card openers keeps every menu, projected ' . $projected['projected_count']);

$duplicateCopies = str_replace(array('desktop-menu-panel', 'mobile-menu-panel'), 'shared-menu-panel', $html);
$duplicateResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files($duplicateCopies)))->toArray();
$duplicateDom = new DOMDocument();
$duplicateDom->loadHTML('<body>' . render_core_dialogs($duplicateResult['serialized_blocks']) . '</body>');
$duplicatePanels = (new DOMXPath($duplicateDom))->query('//*[@data-blocks-engine-triggers]');
$assert(2 === $duplicatePanels->length && $duplicatePanels->item(0)->getAttribute('id') !== $duplicatePanels->item(1)->getAttribute('id'), 'duplicate captured endpoint IDs are disambiguated by native source-scope ownership');
$reporter = new RuntimeDependencyParityReport();
$source = '<div id="control" role="button" aria-controls="target"></div><div id="target"><p>Panel</p></div>';
$missing = $reporter->fromArtifact(array(), $source, '<div id="control" role="button" aria-controls="target"></div>', 'index.html');
$assert('warning' === $missing['status'] && '#target' === $missing['findings'][0]['selector'] && 'idref' === $missing['findings'][0]['dependency_kind'], 'explicit DOM IDREF detects a missing panel without analyzing JS');
$scopedSource = '<div class="data-blocks-engine-capture-desktop-document"><div id="target"></div></div><div class="data-blocks-engine-capture-mobile-document">' . $source . '</div>';
$wrongScope = $reporter->fromArtifact(array(), $scopedSource, '<div class="data-blocks-engine-capture-desktop-document"><div id="target"></div></div><div class="data-blocks-engine-capture-mobile-document"><div id="control" aria-controls="target"></div></div>', 'index.html');
$assert('warning' === $wrongScope['status'], 'a target in the desktop copy cannot satisfy a mobile control');
// A phone runtime can build a control's popup only when it opens, so the
// captured phone copy has the control without its target. Nothing was lost.
$targetInDesktopOnly = '<div class="data-blocks-engine-capture-desktop-document"><div id="control" role="button" aria-controls="target"></div><div id="target"><p>Panel</p></div></div><div class="data-blocks-engine-capture-mobile-document"><div id="control" role="button" aria-controls="target"></div></div>';
$unchanged = $reporter->fromArtifact(array(), $targetInDesktopOnly, $targetInDesktopOnly, 'index.html');
$assert('pass' === $unchanged['status'], 'a control whose source document scope never had its target is not a lost target');
$desktopLost = $reporter->fromArtifact(array(), $targetInDesktopOnly, str_replace('<div id="target"><p>Panel</p></div>', '', $targetInDesktopOnly), 'index.html');
$assert('warning' === $desktopLost['status'] && 1 === count($desktopLost['findings']), 'the scope whose source copy had the target still reports its loss');
echo "Scoped mixed-dropdown native binding and IDREF contracts passed\n";
