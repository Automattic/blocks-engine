<?php
declare(strict_types=1);

// A field whose label sits in its own caption row, beside the wrapper holding
// the input, keeps that row as authored flow content. The label must then
// render once, at its source position, not again inside the lowered control.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$state = htmlspecialchars('{"version":1,"kind":"input","type":"text","value":"","defaultValue":"","checked":false,"defaultChecked":false,"indeterminate":false}', ENT_QUOTES);

foreach (array(
    'captured core search' => ' data-blocks-engine-capture-native-control-state="' . $state . '"',
    'authored input' => '',
) as $case => $capture) {
    foreach (array('positional' => array('', ''), 'associated' => array(' for="name"', ' id="name"')) as $association => [$for, $id]) {
        $html = '<!doctype html><html><head><style>.field input{width:100%;padding:12px}</style></head><body><main><form class="card">'
            . '<div class="field"><div class="row"><label class="caption"' . $for . '>Account name</label></div>'
            . '<div class="box"><svg width="16" height="16" viewBox="0 0 16 16"><circle cx="8" cy="8" r="4"/></svg>'
            . '<input' . $id . ' type="text" placeholder="Name" value=""' . $capture . '></div></div>'
            . '<button type="submit">Go</button></form></main></body></html>';
        $markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
        $document = new DOMDocument();
        $document->loadHTML('<body>' . $markup . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $label = "$case, $association";
        $assert(1 === substr_count(strip_tags($markup), 'Account name'), "$label: the caption renders once: $markup");
        $assert(1 === $xpath->query('//*[contains(concat(" ", @class, " "), " row ")]//*[contains(concat(" ", @class, " "), " caption ")][normalize-space()="Account name"]')->length, "$label: the caption stays in its source row with its classes: $markup");
        $assert(!str_contains($markup, '"showLabel":true') && !str_contains($markup, '"labelClassName"'), "$label: the control paints no second caption: $markup");
        $assert(1 === preg_match('/<!-- wp:(search|custom\/authored-input) [^>]*"placeholder":"Name"/', $markup), "$label: the control is still lowered: $markup");
    }
}

// A label the walk reaches beside its control still rides on the control.
$markup = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.field input{width:100%;padding:12px}</style></head><body><main><form>'
    . '<div class="field"><label class="caption">Account name</label><input type="text" placeholder="Name"></div>'
    . '<button type="submit">Go</button></form></main></body></html>')->toArray()['serialized_blocks'];
$assert(1 === substr_count(strip_tags($markup), 'Account name') && str_contains($markup, '"labelClassName":"caption"'), 'A sibling label rides on its control: ' . $markup);

// A label of the form itself stands above the row that holds its field.
$markup = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.row{display:flex;border:1px solid}</style></head><body><main><form>'
    . '<label for="place">Town or postcode</label><div class="row"><input id="place" type="text" placeholder="e.g. Clifton"><button type="submit">Check</button></div>'
    . '</form></main></body></html>')->toArray()['serialized_blocks'];
$document = new DOMDocument();
$document->loadHTML('<body>' . $markup . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
$labels = (new DOMXPath($document))->query('//form/label[@for="place"][normalize-space()="Town or postcode"]');
$assert(1 === $labels->length && 1 === substr_count(strip_tags($markup), 'Town or postcode'), 'A label above the row stays above the row: ' . $markup);

// A provider replaces only the row; the page keeps the label beside it.
$controls = (new HtmlTransformer())->transform('<!doctype html><html><head><style>.row{display:flex;border:1px solid;padding:6px}.row input{flex:1;padding:8px}</style></head><body><main><form>'
    . '<div class="field"><label for="place">Town or postcode</label><div class="row"><input id="place" name="place" type="text" placeholder="e.g. Clifton"><button type="submit">Check</button></div></div>'
    . '</form></main></body></html>')->toArray()['fallbacks'][0];
$assert(!str_contains($controls['binding']['search_block_markup'], 'Town or postcode') && 'Town or postcode' === $controls['controls'][0]['label'] && false === ($controls['controls'][0]['label_visible'] ?? null), 'The provider names its field by a label the page shows, without showing it again: ' . json_encode($controls['controls'][0]));

echo "Form caption row label once: passed\n";
