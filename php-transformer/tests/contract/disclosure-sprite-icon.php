<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

$css = 'body{margin:0}.trigger{position:absolute;right:24px;top:390px;padding:0;border:0;background:none}.icon svg{display:block;width:24px;height:24px;fill:#c00}';
$trigger = '<button type="button" id="opener" class="trigger" aria-controls="actions" aria-label="Actions" data-blocks-engine-capture-disclosure-label="Actions"><div class="icon"><svg class="glyph"><use xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="/icons.svg#actions-icon"></use></svg></div></button>';
$popup = '<ul id="actions" hidden><li>Copy</li></ul>';
$sprite = '<svg xmlns="http://www.w3.org/2000/svg"><symbol id="actions-icon" viewBox="0 0 24 24"><path d="M4 4h16v16H4z"/></symbol></svg>';
$html = '<!doctype html><html><head><title>Actions</title><style>' . $css . '</style></head><body><main>' . $trigger . $popup . '<script src="app.js"></script></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $html,
    'icons.svg' => $sprite,
    'app.js' => 'document.querySelector(".trigger").addEventListener("click", () => { document.querySelector("#actions").hidden = false; });',
)))->toArray();
$projectedPopup = '<dialog id="actions" data-blocks-engine-captured-dialog="true" data-blocks-engine-triggers="opener">Copy</dialog>';
$projected = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => str_replace($popup, $projectedPopup, $html),
    'icons.svg' => $sprite,
    'app.js' => 'document.querySelector(".trigger").addEventListener("click", () => { document.querySelector("#actions").showModal(); });',
)))->toArray();
$preview = static function (array $compiled): array {
    $markup = $compiled['serialized_blocks'];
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
    const icon = trigger?.querySelector('.icon .glyph');
    const r = icon?.getBoundingClientRect();
    let drawn = icon instanceof SVGElement && icon.querySelector('use')?.getBBox().width > 0;
    if (icon instanceof HTMLImageElement && icon.naturalWidth > 0) {
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 24;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(icon, 0, 0, 24, 24);
        drawn = ctx.getImageData(0, 0, 24, 24).data.some((value, index) => index % 4 === 3 && value > 0);
    }
    parent.document.body.dataset.metric = JSON.stringify(r ? [r.x,r.y,r.width,r.height,drawn && getComputedStyle(icon).visibility === 'visible'] : null);
});</script>
HTML;
            $frame = '<!doctype html><style>' . $style . '</style>' . $body . $probe;
            file_put_contents($file, '<!doctype html><body><iframe style="border:0;width:390px;height:680px" srcdoc="' . htmlspecialchars($frame, ENT_QUOTES) . '"></iframe>');
            $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            preg_match('/data-metric="([^"]+)"/', (string) $output, $match);
            $metric = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
            if (array(342, 390, 24, 24, true) !== $metric) {
                throw new RuntimeException($name . ' must show a non-empty 24×24 icon at (342,390); got ' . json_encode($metric));
            }
        }
    } finally {
        unlink($file);
    }
}
if (!preg_match('/<button\b[^>]*id="opener"[^>]*>\s*<div\b[^>]*>\s*<img\b[^>]*src="data:image\/svg\+xml;base64,/', $retainedOutput[0])) {
    throw new RuntimeException('The retained disclosure must reference its materialized icon asset.');
}
if (str_contains($projected['serialized_blocks'], 'blocksEngineInlineSvg')
    || !str_contains($projected['serialized_blocks'], 'assets/materialized-svg/')) {
    throw new RuntimeException('The native dialog trigger must not use the inline image render filter for sprite artwork.');
}
echo "Disclosure sprite icon contract passed.\n";
