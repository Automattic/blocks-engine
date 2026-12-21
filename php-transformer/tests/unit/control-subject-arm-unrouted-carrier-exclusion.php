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
// button of a retained native form. The form keeps its own control, so the
// utility rule's control projection is not routed to the submit carrier, but a
// compound such as `.small` still reaches it through its subject classes.
// That one unrouted carrier must not make the projection enumerate an arm per
// standalone button: the subject arm excludes it instead.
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
$assert(1 === preg_match_all('/blocks-engine-control-[a-f0-9]+-\d+/', $arm), 'The projection names one carrier marker, not one per standalone button: ' . $arm);
$assert(str_contains($arm, '.' . EngineMarker::subjectClassClass('small')), 'The projection targets the .small subject class');

// Semantics: the projection reaches every standalone button's link and never
// the retained form's submit control, whichever classes that carrier exports.
$finding = array_values(array_filter($result['fallbacks'], static fn (array $row): bool => 'html_form_fallback' === ($row['diagnostic_code'] ?? '')))[0] ?? array();
$submitClasses = array();
foreach ($finding['controls'] ?? array() as $control) {
    if (is_array($control['control_carrier_classes'] ?? null)) $submitClasses = $control['control_carrier_classes'];
}
$assert(1 === preg_match('/^blocks-engine-control-[a-f0-9]+-\d+$/', $submitClasses[0] ?? ''), 'The retained submit exports its control marker');
// The exported list may also name the submit's subject classes (see
// form-submit-control-projection.php); test the carrier that has them all.
$submitClasses = array_values(array_unique(array_merge($submitClasses, array('blocks-engine-role-control', 'blocks-engine-subject', 'blocks-engine-subject-tag-button', EngineMarker::subjectClassClass('btn'), EngineMarker::subjectClassClass('small')))));
$candidate = \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner::candidateHtmlFromSerializedBlocks((string) $result['serialized_blocks']);
$candidate .= '<div class="' . implode(' ', $submitClasses) . '" id="retained-submit"><button class="wp-block-button__link">Send</button></div>';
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
    $label = $carrier instanceof DOMElement && 'retained-submit' === $carrier->getAttribute('id') ? 'Send' : trim($link->textContent);
    $reached[$label] = CssSelectorMatcher::matches($link, $parsed)['matches'];
}
$assert(array('One' => true, 'Two' => true, 'Three' => true, 'Four' => true, 'Send' => false) === $reached, 'The projection reaches exactly the standalone buttons: ' . json_encode($reached));

echo "Control subject arm unrouted carrier exclusion passed\n";
