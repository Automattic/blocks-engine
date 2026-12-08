<?php
declare(strict_types=1);

/**
 * A device-selected capture scopes every rule in a device stylesheet behind
 * `:where([data-blocks-engine-capture-device-document="…"])`. That gate is
 * engine evidence the output document still carries, not an author scope. A
 * type reset such as `button{margin:0}` keeps sharing its zero through the
 * global zero-box class, as it does without the gate, rather than becoming
 * per-instance inline spacing.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$compile = static function (string $gate): string {
    $css = $gate . 'button{margin:0;padding:0}' . $gate . '.skip{color:#116dff;background:#fff;border-radius:24px;padding:0 24px;font-size:14px;position:absolute;top:60px;left:50%}';
    $html = '<!doctype html><html><head><title>T</title><link rel="stylesheet" href="/a.css"></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">'
        . '<button id="skip" class="skip" type="button">Skip to Main Content</button><main><h1>Hello</h1></main></div></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 'a.css', 'kind' => 'css', 'content' => $css),
    )))->toArray();
    $markup = (string) $result['serialized_blocks'];
    $start = strpos($markup, '<!-- wp:buttons');
    return false === $start ? '' : substr($markup, $start, (int) strpos($markup, '-->', $start) - $start);
};

foreach (array('' => 'ungated', ':where([data-blocks-engine-capture-device-document="desktop"]) ' => 'device-gated') as $gate => $label) {
    $buttons = $compile($gate);
    $assert(str_contains($buttons, 'blocks-engine-zero-core-buttons-margin-tb'), 'The ' . $label . ' reset shares its zero margin through the global class. Got: ' . $buttons);
    $assert(! str_contains($buttons, '"margin"'), 'The ' . $label . ' reset adds no inline margin. Got: ' . $buttons);
}

echo "capture device-gated global zero reset: ok\n";
