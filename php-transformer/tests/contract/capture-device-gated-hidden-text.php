<?php
declare(strict_types=1);

/**
 * A device-selected capture scopes each device stylesheet behind the
 * device-document gate. That gate is engine evidence the output document
 * still carries, not author data state. A text span it hides stays a hidden
 * RichText marker, exactly like the same rule without the gate. It does not
 * receive a frozen attribute marker that turns it into its own group. A data
 * attribute the author wrote still freezes as before.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$compile = static function (string $css): string {
    $html = '<!doctype html><html><head><title>T</title><link rel="stylesheet" href="/a.css" media="not all" data-blocks-engine-capture-device-style="desktop mobile" data-blocks-engine-capture-source-media="all"></head><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="" data-region="top">'
        . '<div id="top" class="anchor" role="region" tabindex="-1" aria-label="top of page"><span class="label">top of page</span></div><main><h1>Hello</h1></main></div></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 'a.css', 'kind' => 'css', 'content' => $css),
    )))->toArray();
    return (string) $result['serialized_blocks'];
};
$hiddenMarker = static fn (string $markup): bool => 1 === preg_match('/<!-- wp:paragraph \{"className":"blocks-engine-hidden-richtext-marker[^>]*--><p[^>]*><mark[^>]*display:none[^>]*>top of page<\/mark>/', $markup);
$frozenGroup = static fn (string $markup): bool => 1 === preg_match('/<!-- wp:group \{"className":"label [^"]*blocks-engine-attribute-/', $markup);

$plain = $compile('.label{display:none}');
$assert($hiddenMarker($plain), 'Baseline: an ungated hidden span is a hidden RichText marker. Got: ' . $plain);

foreach (array(
    ':where([data-blocks-engine-capture-device-document="desktop"]) .label{display:none}',
    '[data-blocks-engine-capture-device-document="desktop"] .label{display:none}',
) as $css) {
    $markup = $compile($css);
    $assert($hiddenMarker($markup), 'A device-gated hidden span is a hidden RichText marker for ' . $css . '. Got: ' . $markup);
    $assert(! $frozenGroup($markup), 'The device gate does not freeze an attribute marker for ' . $css . '.');
}

$authored = $compile('[data-region="top"] .label{display:none}');
$assert($frozenGroup($authored), 'An author data predicate still freezes the subject. Got: ' . $authored);

echo "capture device-gated hidden text: ok\n";
