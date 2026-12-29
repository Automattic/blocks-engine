<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) throw new RuntimeException($message);
};

// A utility class shared by several standalone buttons and by the submit
// button of a captured native form. The form keeps its own control, but a form
// provider may publish the submit as a button, which carries the source's
// subject classes like any other. One subject arm reaches them all, without
// naming a carrier marker per button.
$state = htmlspecialchars('{"version":1,"kind":"input","rendered":false,"type":"text","value":"","defaultValue":"","checked":false,"defaultChecked":false,"indeterminate":false}', ENT_QUOTES);
$css = 'body{margin:0;font:16px/1.5 sans-serif}.btn{border-radius:8px;background:#064e3b;color:#fff}.small{font-size:12px;line-height:16px}'
    . '.field{border:1px solid #999}.a{margin:1px}.b{margin:2px}.c{margin:3px}.d{margin:4px}';
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><div>'
    . '<button type="button" class="btn small a">One</button> <button type="button" class="btn small b">Two</button> '
    . '<button type="button" class="btn small c">Three</button> <button type="button" class="btn small d">Four</button></div>'
    . '<form><input type="text" class="field" data-blocks-engine-capture-native-control-state="' . $state . '"><button type="submit" class="btn small">Send</button></form>'
    . '</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$styles = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'inline-style' === ($asset['source'] ?? '')), 'content'));

$prelude = null;
foreach (explode('}', $styles) as $rule) {
    if (str_starts_with(trim($rule), '.small,')) $prelude = substr(trim($rule), 0, (int) strpos(trim($rule), '{'));
}
$assert(null !== $prelude, 'Fixture emits the .small utility rule');
$selectors = CssStylesheetTransformer::splitSelectorList((string) $prelude) ?? array();
$projection = array_values(array_filter($selectors, static fn (string $selector): bool => str_contains($selector, 'wp-block-button__link')));
$assert(1 === count($projection), 'The .small rule has one native button projection arm');
$arm = trim($projection[0]);
$assert(! str_contains($arm, 'blocks-engine-control-'), 'The projection names no carrier marker: ' . $arm);
$assert(str_contains($arm, '.' . EngineMarker::subjectClassClass('small')), 'The projection targets the .small subject class');

// Semantics: the projection reaches every standalone button's link and the
// submit's, through the classes its carrier exports.
$finding = array_values(array_filter($result['fallbacks'], static fn (array $row): bool => 'html_form_fallback' === ($row['diagnostic_code'] ?? '')))[0] ?? array();
$submitClasses = array();
foreach ($finding['controls'] ?? array() as $control) {
    if (is_array($control['control_carrier_classes'] ?? null)) $submitClasses = $control['control_carrier_classes'];
}
$assert(1 === preg_match('/^blocks-engine-control-[a-f0-9]+-\d+$/', $submitClasses[0] ?? ''), 'The submit exports its control marker');
$candidate = \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner::candidateHtmlFromSerializedBlocks((string) $result['serialized_blocks']);
$candidate .= '<div class="' . implode(' ', $submitClasses) . '" id="published-submit"><button class="wp-block-button__link">Send</button></div>';
$dom = new DOMDocument();
$previous = libxml_use_internal_errors(true);
$dom->loadHTML('<?xml encoding="utf-8" ?><body>' . $candidate . '</body>');
libxml_clear_errors();
libxml_use_internal_errors($previous);
$parsed = CssSelectorMatcher::parse($arm);
$assert(true === $parsed['supported'], 'The projection arm is matchable');
$reached = array();
foreach ((new DOMXPath($dom))->query('//*[contains(concat(" ", normalize-space(@class), " "), " wp-block-button__link ")]') ?: array() as $link) {
    if (!$link instanceof DOMElement) continue;
    $carrier = $link->parentNode;
    $label = $carrier instanceof DOMElement && 'published-submit' === $carrier->getAttribute('id') ? 'Send' : trim($link->textContent);
    $reached[$label] = CssSelectorMatcher::matches($link, $parsed)['matches'];
}
$assert(array('One' => true, 'Two' => true, 'Three' => true, 'Four' => true, 'Send' => true) === $reached, 'The projection reaches every button: ' . json_encode($reached));

echo "Control subject arm shared with a native form submit passed\n";
