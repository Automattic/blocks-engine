<?php
declare(strict_types=1);

// A phone menu panel that a toggle opens is adopted in place as the dialog.
// Its links are menu items even when the source pads and rounds each one
// like a button: they lower to core/navigation inside the adopted panel, not
// to a core/buttons row. The panel can name itself a menu (`id="menu-panel"`)
// or its toggle can declare `aria-haspopup="menu"`. WordPress copies the
// panel's classes onto the menu's inner list, and the reset that keeps the
// panel's padding stated once must still match when the toggle opens the
// panel and its runtime drops the resting `hidden` class.

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$compile = static function (string $panelId, string $popup): array {
    $links = '<a href="#one" class="block item">First section</a><a href="#two" class="block item">Second section</a><a href="#three" class="block item">Third section</a>';
    $opened = array('style' => 'display: block ; visibility: visible !important;', 'class' => 'lg:hidden panel data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown');
    $panelState = htmlspecialchars(json_encode(array('html' => $links) + $opened, JSON_THROW_ON_ERROR), ENT_QUOTES);
    $snapshot = htmlspecialchars(json_encode(array(
        'resting' => array('style' => null, 'class' => 'hidden lg:hidden panel data-blocks-engine-capture-dropdown', 'hidden' => false),
        'opened' => $opened,
    ), JSON_THROW_ON_ERROR), ENT_QUOTES);
    $css = '.hidden{display:none}.block{display:block}.flex{display:flex}.panel{background:#fff;padding:12px 16px}'
        . '.item{padding:10px 12px;border-radius:12px;font-weight:500}'
        . '@media (min-width:1024px){.lg\:flex{display:flex}.lg\:hidden{display:none}}';
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body>'
        . '<header><div class="flex"><a href="#top">Brand</a>'
        . '<nav aria-label="Main" class="hidden lg:flex"><a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a></nav>'
        . '<button id="toggle" type="button" aria-expanded="false" aria-controls="' . $panelId . '"' . $popup . ' class="lg:hidden" aria-label="Open" data-blocks-engine-capture-dialog-trigger="' . $panelId . '" data-blocks-engine-capture-dialog-panel-state="' . $panelState . '">Open</button>'
        . '</div>'
        . '<div id="' . $panelId . '" class="' . $opened['class'] . '" style="' . $opened['style'] . '" data-blocks-engine-capture-existing-panel="' . $snapshot . '" data-blocks-engine-capture-observed-placement="true" hidden="" data-blocks-engine-capture-dialog-panel="' . $panelId . '">' . $links . '</div>'
        . '</header><main><h1 id="top">Page</h1><p id="one">A</p><p id="two">B</p><p id="three">C</p></main></body></html>';
    $components = captured_components(array(array('status' => 'captured', 'trigger' => array('selector' => '#toggle', 'tag' => 'button', 'label' => 'Open', 'dataBindings' => array()), 'dialog' => array('html' => $links, 'htmlBytes' => strlen($links), 'htmlTruncated' => false, 'presentation' => 'dropdown'))));
    $input = array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $html,
        'capture-receipt.json' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'index.html')))),
        'interaction-states.json' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => $components)))),
    ));

    $result = (new ArtifactCompiler())->compile($input)->toArray();
    $resets = array();
    foreach ($result['assets'] ?? array() as $asset) {
        if (preg_match_all('/([^{}]*\.panel[^{}]*\.wp-block-navigation__container)\s*\{[^}]*padding:\s*0\s*!important/', (string) ($asset['content'] ?? ''), $matches)) {
            array_push($resets, ...array_map('trim', $matches[1]));
        }
    }

    return array((string) ($result['serialized_blocks'] ?? ''), $resets);
};

$find = static function (array $blocks, callable $match) use (&$find): ?array {
    foreach ($blocks as $block) {
        if ($match($block)) return $block;
        $found = $find($block['innerBlocks'] ?? array(), $match);
        if (null !== $found) return $found;
    }
    return null;
};
$names = static function (array $blocks) use (&$names): array {
    $found = array();
    foreach ($blocks as $block) {
        $found[] = (string) ($block['blockName'] ?? '');
        array_push($found, ...$names($block['innerBlocks'] ?? array()));
    }
    return $found;
};

foreach (array(
    'menu-named panel' => array('menu-panel', ''),
    'aria-haspopup="menu" toggle' => array('sheet', ' aria-haspopup="menu"'),
) as $case => [$panelId, $popup]) {
    [$markup, $resets] = $compile($panelId, $popup);
    $blocks = (new Runtime())->parseBlocks($markup);
    $shell = $find($blocks, static fn(array $block): bool => true === ($block['attrs']['metadata']['blocksEngineDialog']['adopt'] ?? null));
    $assert(null !== $shell && $panelId === ($shell['attrs']['metadata']['blocksEngineDialog']['attributes']['id'] ?? null) && 'authored' === ($shell['attrs']['metadata']['blocksEngineDialog']['attributes']['data-blocks-engine-resting'] ?? null), $case . ': the panel is adopted in place at its authored rest', $markup);
    $inside = $names($shell['innerBlocks'] ?? array());
    $assert(in_array('core/navigation', $inside, true) && 3 === count(array_keys($inside, 'core/navigation-link', true)), $case . ': the panel links are navigation inside the adopted panel', implode(', ', $inside));
    $assert(! in_array('core/buttons', $inside, true) && ! in_array('core/button', $inside, true), $case . ': the panel links are not a buttons row', implode(', ', $inside));
    $assert(str_contains($markup, 'Second section'), $case . ': the panel labels survive');
    $assert(array() !== $resets, $case . ': the inner list sheds the padding the panel states', $markup);
    foreach ($resets as $selector) {
        $assert(! preg_match('/\.hidden(?![\w-])/', $selector), $case . ': the inner list reset matches the opened panel, not only its resting class', $selector);
    }
}

if ($failures > 0) exit(1);
echo "adopted-menu-panel-padded-links-navigation: ok\n";
