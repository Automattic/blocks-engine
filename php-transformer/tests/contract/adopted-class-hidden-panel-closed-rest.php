<?php
declare(strict_types=1);

// A phone menu panel that the source rests closed with a utility class
// (`.hidden{display:none}`) and opens from a toggle is adopted in place as
// the dialog, at its authored rest. The dialog runtime owns that closed
// state, so the frozen-hidden-state repair must not reveal the panel: a
// `#panel{display:revert!important}` rule would beat the resting class and
// leave the menu open under the header at every width.

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$links = '<a href="#one" class="block">First section</a><a href="#two" class="block">Second section</a><a href="#three" class="block">Third section</a>';
$opened = array('style' => 'display: block ; visibility: visible !important;', 'class' => 'lg:hidden panel data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown');
$panelState = htmlspecialchars(json_encode(array('html' => $links) + $opened, JSON_THROW_ON_ERROR), ENT_QUOTES);
$snapshot = htmlspecialchars(json_encode(array(
    'resting' => array('style' => null, 'class' => 'hidden lg:hidden panel data-blocks-engine-capture-dropdown', 'hidden' => false),
    'opened' => $opened,
), JSON_THROW_ON_ERROR), ENT_QUOTES);
$css = '.hidden{display:none}.block{display:block}.flex{display:flex}.panel{background:#fff;padding:12px 16px}'
    . '@media (min-width:1024px){.lg\:flex{display:flex}.lg\:hidden{display:none}}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body>'
    . '<header><div class="flex"><a href="#top">Brand</a>'
    . '<nav aria-label="Main" class="hidden lg:flex"><a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a></nav>'
    . '<button id="menu-btn" type="button" aria-expanded="false" aria-controls="menu-panel" aria-haspopup="menu" class="lg:hidden" aria-label="Open menu" data-blocks-engine-capture-dialog-trigger="menu-panel" data-blocks-engine-capture-dialog-panel-state="' . $panelState . '">Menu</button>'
    . '</div>'
    . '<div id="menu-panel" class="' . $opened['class'] . '" style="' . $opened['style'] . '" data-blocks-engine-capture-existing-panel="' . $snapshot . '" data-blocks-engine-capture-observed-placement="true" hidden="" data-blocks-engine-capture-dialog-panel="menu-panel">' . $links . '</div>'
    . '</header><main><h1 id="top">Page</h1><p id="one">A</p><p id="two">B</p><p id="three">C</p></main></body></html>';
$components = captured_components(array(array('status' => 'captured', 'trigger' => array('selector' => '#menu-btn', 'tag' => 'button', 'label' => 'Open menu', 'dataBindings' => array()), 'dialog' => array('html' => $links, 'htmlBytes' => strlen($links), 'htmlTruncated' => false, 'presentation' => 'dropdown'))));
$input = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $html,
    'capture-receipt.json' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'index.html')))),
    'interaction-states.json' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => $components)))),
));

$result = (new ArtifactCompiler())->compile($input)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$reveals = array();
foreach ($result['assets'] ?? array() as $asset) {
    if (preg_match_all('/[^{}]*#menu-panel[^{}]*\{[^}]*display:\s*revert[^}]*\}/', (string) ($asset['content'] ?? ''), $matches)) {
        array_push($reveals, ...$matches[0]);
    }
}

$assert(str_contains($markup, '"id":"menu-panel","data-blocks-engine-presentation":"dropdown"') && str_contains($markup, '"data-blocks-engine-resting":"authored"'), 'the class-hidden panel is adopted as an in-place dropdown at its authored rest', $markup);
$assert(str_contains($markup, 'First section') && str_contains($markup, 'Third section'), 'the panel links survive');
$assert(array() === $reveals, 'no stylesheet reveals the adopted panel over its resting class', implode(' | ', $reveals));

if ($failures > 0) exit(1);
echo "adopted-class-hidden-panel-closed-rest: ok\n";
