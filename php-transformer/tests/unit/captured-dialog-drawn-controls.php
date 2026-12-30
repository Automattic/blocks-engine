<?php
declare(strict_types=1);

// A captured popup whose opener is a link with no target holding a label and
// an SVG icon, and whose close control is a div that draws only an icon. Both
// are buttons by role alone, and the owner edits their label and icon as core
// blocks. captured-dialog-drawn-controls-browser.mjs operates the result.

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/fixtures/captured-components.php';
require_once dirname(__DIR__) . '/fixtures/render-core-dialogs.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

$failures = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures): void {
    if ($ok) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . "\n" . $detail . "\n");
};

$key = 'data-blocks-engine-capture-dialog-0';
$css = '.cta{display:inline-flex;align-items:center;justify-content:center;width:240px;height:44px;background:#224;color:#fff;text-decoration:none}'
    . '.cta .inner{display:flex;align-items:center;gap:8px}.cta .icon{display:block;width:14px;height:14px}.cta .icon svg{display:block;width:100%;height:100%;fill:currentColor}'
    . '.sheet{position:relative;width:300px;padding:40px;background:#fff}#dismiss{position:absolute;top:8px;right:8px;width:24px;height:24px}#dismiss svg{display:block;width:100%;height:100%}';
$panel = '<div class="sheet"><h2>Join us</h2><div id="dismiss" data-blocks-engine-capture-dialog-close="' . $key . '" role="button" tabindex="0">'
    . '<div class="art" role="button" tabindex="0" aria-label="Back to the site"><svg viewBox="0 0 20 20" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M2 2L18 18M18 2L2 18" stroke="#c00" stroke-width="3"/></svg></div>'
    . '</div><p>We reply within a day.</p></div>';
$opener = static fn (string $target): string => '<a class="cta" role="button" tabindex="0"' . $target . ' aria-label="Take part" aria-haspopup="dialog" aria-expanded="false" aria-controls="' . $key . '" data-blocks-engine-capture-dialog-trigger="' . $key . '">'
    . '<span class="inner"><span class="text">Take part</span><span class="icon" aria-hidden="true"><svg viewBox="0 0 60 60" xmlns="http://www.w3.org/2000/svg"><path d="M10 5L50 30L10 55z"/></svg></span></span></a>';
$page = static fn (string $opener): string => '<!doctype html><html lang="en"><head><style>' . $css . '</style></head><body><main><h1>Workshops</h1><p>Pick a day.</p>' . $opener
    . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '">' . $panel . '</div></main></body></html>';
$compile = static function (string $html) use ($panel): array {
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'main > a', 'tag' => 'a', 'label' => 'Take part', 'ariaHaspopup' => 'dialog'),
        'dialog' => array('selector' => '.sheet', 'tag' => 'div', 'presentation' => 'modal', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false),
    );
    return (new ArtifactCompiler())->compile(array('entry_path' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))))),
    )))->toArray();
};
/** Control box blocks by the capture attribute that marks each control. */
$controls = static function (array $blocks) use (&$controls): array {
    $found = array();
    foreach ($blocks as $block) {
        $box = $block['attrs']['metadata']['blocksEngineControlBox'] ?? array();
        foreach (array('opener' => 'data-blocks-engine-capture-dialog-trigger', 'closer' => 'data-blocks-engine-capture-dialog-close') as $kind => $name) {
            if (isset($box[$name])) $found[$kind] = $block;
        }
        $found += $controls($block['innerBlocks'] ?? array());
    }
    return $found;
};
/** Names of the blocks inside a control. */
$names = static function (array $block) use (&$names): array {
    $found = array();
    foreach ($block['innerBlocks'] ?? array() as $inner) $found = array_merge($found, array($inner['blockName']), $names($inner));
    return $found;
};

$result = $compile($page($opener('')));
$markup = (string) $result['serialized_blocks'];
$found = $controls((new Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime())->parseBlocks($markup));
$assert(!str_contains($markup, '/authored-button') && !str_contains($markup, '<!-- wp:html'), 'neither control is a generated or raw HTML block', $markup);
$assert(isset($found['opener'], $found['closer']), 'both controls are core containers', $markup);
if (isset($found['opener'], $found['closer'])) {
    $assert(in_array('core/paragraph', $names($found['opener']), true) && in_array('core/image', $names($found['opener']), true), 'the opener holds an editable label and icon', json_encode($names($found['opener'])));
    $assert(in_array('core/image', $names($found['closer']), true), 'the close control holds an editable icon', json_encode($names($found['closer'])));
    $assert('a' === ($found['opener']['attrs']['metadata']['blocksEngineControlTagName'] ?? null), 'the opener publishes as its source tag', $markup);
    $closer = $found['closer']['attrs'];
    $assert('Back to the site' === ($closer['metadata']['blocksEngineControlBox']['aria-label'] ?? null), 'the close control takes the name of the box repeating its role', json_encode($closer));
    $assert(str_contains((string) ($closer['className'] ?? ''), 'blocks-engine-editor-anchor-dismiss'), 'author #id rules reach the control in the editor', json_encode($closer));
}
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? 'pass'), 'the blocks are valid', $markup);

// A link with a target stays a link the owner can edit as one.
$linked = (string) $compile($page($opener(' href="/join/"')))['serialized_blocks'];
$assert(!isset($controls((new Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime())->parseBlocks($linked))['opener']), 'a link with a target is no control box', $linked);

$styles = '';
foreach ($result['assets'] ?? array() as $asset) if (str_ends_with((string) ($asset['path'] ?? ''), '.css')) $styles .= ($asset['content'] ?? '') . "\n";
$definition = (new CapturedDialogBlockContract())->definition('custom/captured-dialog');
file_put_contents(sys_get_temp_dir() . '/captured-dialog-drawn-controls.json', json_encode(array(
    'source' => $page($opener('')), 'html' => render_core_dialogs($markup),
    'css' => $definition['assets']['style.css'] . $styles, 'script' => $definition['view_js'],
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

if (0 < $failures) exit(1);
echo "Captured dialog drawn controls passed\n";
