<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NativeSelectRuntime;

$assert = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$state = htmlspecialchars(json_encode(array('version' => 1, 'kind' => 'select', 'options' => array(array('selected' => false, 'defaultSelected' => true), array('selected' => true, 'defaultSelected' => false)))), ENT_QUOTES);
$result = (new HtmlTransformer())->transform('<select id="plan" name="plan" multiple required data-hook="yes" data-blocks-engine-capture-native-control-state="' . $state . '"><optgroup label="Plans"><option value="" selected></option><option value="pro" disabled>Pro &amp; Plus</option></optgroup></select>')->toArray();
$block = $result['blocks'][0];
$assert('core/list' === $block['blockName'], 'Native select must be an editable core list');
$assert(array('core/list-item', 'core/list-item') === array_column($block['innerBlocks'], 'blockName'), 'Blank and named options are editable core items');
$assert(!str_contains($result['serialized_blocks'], 'authored-select'), 'No select companion is emitted');
$assert(true === $block['innerBlocks'][0]['attrs']['metadata']['blocksEngineSelectOption']['selected'], 'Default selected is retained');
$assert(false === $block['innerBlocks'][0]['attrs']['metadata']['blocksEngineSelectOption']['initialSelected'], 'Current selected remains distinct');

// Run the generated public theme filter with the WordPress escaping surface.
function add_filter($name, $callback, ...$args) { $GLOBALS['select_filter'] = $callback; }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_html($text) { return esc_attr($text); }
function wp_strip_all_tags($text) { return strip_tags($text); }
function wp_json_encode($data, $flags = 0) { return json_encode($data, $flags); }
function wp_kses_post($text) { return $text; }
function wp_enqueue_script($handle) {}
eval(\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy::source() . NativeSelectRuntime::source(array(array('block_markup' => $result['serialized_blocks']))));
$render = $GLOBALS['select_filter'];
foreach (array('form', 'option') as $change) {
    $edited = $block;
    if ('form' === $change) $edited['attrs']['metadata']['blocksEngineSelect']['form'] = 'another-form';
    else $edited['innerBlocks'][0]['attrs']['metadata']['blocksEngineSelectOption']['value'] = 'different';
    $assert('Core list' === $render('Core list', $edited), 'Unrecorded select metadata keeps Core list output');
}
$html = $render('', $block);
$assert(str_contains($html, '<select id="plan" name="plan" required multiple data-hook="yes"'), 'Native identity, form semantics and hooks survive');
$assert(str_contains($html, '<optgroup label="Plans"><option value="" selected></option><option value="pro" disabled>Pro &amp; Plus</option>'), 'Groups, blank values and disabled choices survive');
$assert(str_contains($html, 'data-blocks-engine-control-state='), 'Current state is replayable without overwriting defaults');
$block['innerBlocks'][1]['innerHTML'] = '<li>Edited &amp; editable</li>';
$assert(str_contains($render('', $block), '>Edited &amp; editable</option>'), 'Core editor label changes reach native output');
$renderOption = static function (array $optionAttrs, array $selectAttrs = array()) use ($render, $block): string {
    $block['attrs']['metadata']['blocksEngineSelect'] = array_replace($block['attrs']['metadata']['blocksEngineSelect'], $selectAttrs);
    $block['innerBlocks'][1]['attrs']['metadata'] = $optionAttrs;
    return $render('Core list', $block);
};
foreach (array('text', 1, true, null, array('ignored'), array('unknown' => true)) as $value) {
    $assert('Core list' === $renderOption(array('blocksEngineSelectOption' => $value)), 'Unrecorded option metadata retains Core output');
}
foreach (array(
    'value' => array(array(), 1, true, null),
    'selected' => array(array(true), 1, 'true', null),
    'disabled' => array(array(true), 1, 'true', null),
    'initialSelected' => array(array(true), 1, 'true', null),
    'group' => array('text', 1, true, null, array('index' => array(1), 'label' => 'Group')),
) as $key => $values) {
    foreach ($values as $value) {
        $option = $block['innerBlocks'][1]['attrs']['metadata']['blocksEngineSelectOption'];
        $assert('Core list' === $renderOption(array('blocksEngineSelectOption' => array_replace($option, array($key => $value)))), 'Select rejects malformed option ' . $key);
    }
}
foreach (array(
    'dataAttributes' => array('text', 1, true, null, array('data-hook' => array('nested'))),
    'size' => array(array(), 1, true, null),
    'labelMarkup' => array(array(), 1, true, null),
) as $key => $values) {
    foreach ($values as $value) {
        $assert('Core list' === $renderOption($block['innerBlocks'][1]['attrs']['metadata'], array($key => $value)), 'Select rejects malformed ' . $key);
    }
}
// Even a matching record must use trunk's passive attribute policy and typed fields.
$recorded = $block;
$recorded['attrs']['metadata']['blocksEngineSelect']['dataAttributes'] = array(
    'data-hook' => 'yes',
    'data-wp-test' => 'ignored',
    'data-blocks-engine-test' => 'ignored',
    'data-nested' => array('ignored'),
);
$recorded['innerBlocks'][1]['attrs']['metadata']['blocksEngineSelectOption']['disabled'] = 'true';
$markup = (new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime())->serializeBlocks(array($recorded));
eval(NativeSelectRuntime::source(array(array('block_markup' => $markup))));
$html = $GLOBALS['select_filter']('Core list', $recorded);
$assert(str_contains($html, 'data-hook="yes"') && !str_contains($html, '="ignored"') && !str_contains($html, 'data-nested'), 'Matching records replay only passive string data attributes');
$assert(str_contains($html, '<option value="pro">Edited &amp; editable</option>'), 'Matching records do not coerce wrong-typed option flags');

// Ordinary forms retain saved native markup, not just equivalent theme output.
$form = (new HtmlTransformer())->transform('<form action="/filter"><select name="type"><option value="">All</option><option value="house" selected>House</option></select></form>')->toArray();
$formHtml = $form['serialized_blocks'];
$assert(!str_contains($formHtml, '"blocksEngineSelect":'), 'Ordinary native controls retain their existing save contract');
$assert(str_contains($formHtml, '<option value="">All</option><option value="house" selected>House</option>'), 'Ordinary form option values survive native rendering without capture metadata');
echo "Core native select regression passed\n";
