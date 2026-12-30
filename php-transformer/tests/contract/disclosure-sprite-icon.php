<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/../fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = 'body{margin:0}.trigger{position:absolute;right:24px;top:390px;padding:0;border:0;background:none}.icon svg{display:block;width:24px;height:24px;fill:#c00}';
$trigger = '<button type="button" id="opener" class="trigger" aria-haspopup="true" aria-controls="actions" aria-label="Actions" data-blocks-engine-capture-disclosure-label="Actions"><div class="icon"><svg class="glyph"><use xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="/icons.svg#actions-icon"></use></svg></div></button>';
$popup = '<ul id="actions" hidden><li>Copy</li></ul>';
$sprite = '<svg xmlns="http://www.w3.org/2000/svg"><symbol id="actions-icon" viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/></symbol></svg>';
$html = '<!doctype html><html><head><title>Actions</title><style>' . $css . '</style></head><body><main>' . $trigger . $popup . '<script src="app.js"></script></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $html,
    'icons.svg' => $sprite,
    'app.js' => 'document.querySelector(".trigger").addEventListener("click", () => { document.querySelector("#actions").hidden = false; });',
)))->toArray();
// Feed the same hidden list through capture's in-place dropdown projection.
$resting = htmlspecialchars(json_encode(array(
    'resting' => array('style' => null, 'class' => 'data-blocks-engine-capture-dropdown', 'hidden' => true),
    'opened' => array('style' => null, 'class' => 'data-blocks-engine-capture-dropdown', 'hidden' => false),
), JSON_THROW_ON_ERROR), ENT_QUOTES);
$capturedPopup = '<ul id="actions" hidden class="data-blocks-engine-capture-dropdown" data-blocks-engine-capture-dialog-panel="actions" data-blocks-engine-capture-existing-panel="' . $resting . '"><li>Copy</li></ul>';
$components = captured_components(array(array(
    'status' => 'captured',
    'trigger' => array('selector' => '#opener', 'tag' => 'button', 'label' => 'Actions', 'dataBindings' => array()),
    'dialog' => array('html' => '<li>Copy</li>', 'htmlBytes' => 13, 'htmlTruncated' => false, 'presentation' => 'dropdown'),
)));
$projected = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => str_replace(array($popup, 'id="opener"', '<script src="app.js"></script>'), array($capturedPopup, 'id="opener" data-blocks-engine-capture-dialog-trigger="actions"', ''), $html),
    'icons.svg' => $sprite,
    'capture-receipt.json' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'index.html'))), JSON_THROW_ON_ERROR),
    'interaction-states.json' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => $components))), JSON_THROW_ON_ERROR),
)))->toArray();
$checkNativeTree = static function (array $blocks) use (&$checkNativeTree): ?array {
    $control = null;
    foreach ($blocks as $block) {
        if (!str_starts_with($block['blockName'], 'core/')) {
            throw new RuntimeException('Expected a native disclosure tree, found ' . $block['blockName']);
        }
        $childControl = $checkNativeTree($block['innerBlocks'] ?? array());
        $box = $block['attrs']['metadata']['blocksEngineControlBox'] ?? array();
        if ('opener' === ($box['id'] ?? null)) {
            $control = $block;
        } elseif (null !== $childControl) {
            $control = $childControl;
        }
    }
    return $control;
};
$control = $checkNativeTree($projected['blocks']);
$box = $control['attrs']['metadata']['blocksEngineControlBox'] ?? array();
if ('core/group' !== ($control['blockName'] ?? null) || 'actions' !== ($box['aria-controls'] ?? null)
    || 'true' !== ($box['aria-haspopup'] ?? null) || 'button' !== ($box['type'] ?? null)
    || 'Actions' !== ($box['aria-label'] ?? null)) {
    throw new RuntimeException('The disclosure must keep its native group and bound control attributes.');
}
$hasImage = static function (array $blocks) use (&$hasImage): bool {
    foreach ($blocks as $block) {
        if ('core/image' === $block['blockName'] || $hasImage($block['innerBlocks'] ?? array())) {
            return true;
        }
    }
    return false;
};
if (!$hasImage($control['innerBlocks'])) {
    throw new RuntimeException('The native control must contain an editable core/image.');
}
$preview = static function (array $compiled): array {
    $markup = $compiled['serialized_blocks'];
    // In this static preview, restore the control box as the front-end
    // render filter does. Saved core groups do not carry these attributes.
    $markup = preg_replace_callback('/<!-- wp:group ((?:(?!-->).)*) -->\s*<div\b[^>]*>/s', static function (array $match): string {
        $box = json_decode($match[1], true)['metadata']['blocksEngineControlBox'] ?? null;
        if (!is_array($box)) return $match[0];
        $tag = '<div';
        foreach ($box as $name => $value) $tag .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
        return $tag . '>';
    }, $markup);
    $css = '';
    foreach ($compiled['assets'] as $asset) {
        if ('css' === $asset['kind']) $css .= $asset['content'] . "\n";
        if ('svg' === $asset['kind']) {
            $markup = str_replace($asset['path'], 'data:image/svg+xml;base64,' . base64_encode($asset['content']), $markup);
        }
    }
    // Model the reported WordPress output boundary: inline sprite nodes do
    // not survive, but the standalone image asset is not filtered.
    $markup = preg_replace('/<use\b[^>]*>.*?<\/use>|<defs\b[^>]*>.*?<\/defs>/is', '', $markup);
    if (!is_string($markup)) throw new RuntimeException('Could not prepare the rendered markup.');
    return array($markup, $css);
};
$retainedOutput = $preview($result);
$projectedOutput = $preview($projected);
if (!preg_match('/<button\b[^>]*id="opener"[^>]*>\s*<div\b[^>]*>\s*<img\b[^>]*src="data:image\/svg\+xml;base64,/', $retainedOutput[0])) {
    throw new RuntimeException('The retained disclosure must reference its materialized icon asset.');
}
if (str_contains($projected['serialized_blocks'], 'blocksEngineInlineSvg')
    || !preg_match('/<img\b[^>]*src="data:image\/svg\+xml;base64,/', $projectedOutput[0])) {
    throw new RuntimeException('The native disclosure must carry a standalone sprite asset.');
}
$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $file = tempnam(HeadlessChrome::tempDirectory(), 'disclosure-sprite-');
    if (false === $file) throw new RuntimeException('Could not create browser probe.');
    rename($file, $file . '.html');
    $file .= '.html';
    try {
        // The source uses the same symbol, placed inline to avoid file://
        // cross-document restrictions on SVG use.
        $sourceMarkup = str_replace('/icons.svg#', '#', $trigger) . '<div hidden>' . $sprite . '</div>' . $popup;
        foreach (array('source' => array($sourceMarkup, $css), 'retained output' => $retainedOutput, 'projected output' => $projectedOutput) as $name => [$body, $style]) {
            $probe = <<<'HTML'
<script>addEventListener('load', () => {
    const trigger = document.querySelector('#opener[aria-controls="actions"]');
    const icon = trigger?.querySelector('svg.glyph, img.glyph, .glyph > img');
    const r = icon?.getBoundingClientRect();
    const box = trigger?.getBoundingClientRect();
    let drawn = icon instanceof SVGElement && icon.querySelector('use')?.getBBox().width > 0;
    if (icon instanceof HTMLImageElement && icon.naturalWidth > 0) {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 24;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(icon, 0, 0, 24, 24);
        drawn = ctx.getImageData(0, 0, 24, 24).data.some((value, index) => index % 4 === 3 && value > 0);
    }
    parent.document.body.dataset.metric = JSON.stringify(r ? {
        control: [box.x, box.y, box.width, box.height],
        icon: [r.x, r.y, r.width, r.height],
        painted: drawn && getComputedStyle(icon).visibility === 'visible'
    } : null);
});</script>
HTML;
            $frame = '<!doctype html><style>' . $style . '</style>' . $body . $probe;
            file_put_contents($file, '<!doctype html><body><iframe style="border:0;width:390px;height:680px" srcdoc="' . htmlspecialchars($frame, ENT_QUOTES) . '"></iframe>');
            $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            preg_match('/data-metric="([^"]+)"/', (string) $output, $match);
            $metric = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
            $expectedBox = array(342, 390, 24, 24);
            if ($expectedBox !== ($metric['control'] ?? null) || $expectedBox !== ($metric['icon'] ?? null) || true !== ($metric['painted'] ?? null)) {
                throw new RuntimeException($name . ' must keep its control box and paint a 24×24 icon at (342,390); got ' . json_encode($metric));
            }
        }
    } finally {
        unlink($file);
    }
}
echo "Disclosure sprite icon contract passed.\n";
