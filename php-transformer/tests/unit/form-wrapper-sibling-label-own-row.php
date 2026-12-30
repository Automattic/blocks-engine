<?php
declare(strict_types=1);

// A field label that stands beside the wrapper holding its input
// (<label class="caption">icon + text</label><div class="box"><input></div>)
// is the field's caption row. It must keep its own row with its classes on
// its own element and its inline icon, not wrap the input inside the box.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$state = htmlspecialchars('{"version":1,"kind":"input","type":"text","value":"","defaultValue":"","checked":false,"defaultChecked":false,"indeterminate":false}', ENT_QUOTES);
$classIs = static fn (string $class): string => 'contains(concat(" ", @class, " "), " ' . $class . ' ")';

foreach (array(
    'captured core search' => ' data-blocks-engine-capture-native-control-state="' . $state . '"',
    'authored input' => '',
) as $case => $capture) {
    $html = '<!doctype html><html><head><style>.stack{display:flex;flex-direction:column;gap:6px}.caption{display:flex;align-items:center;gap:6px}.caption svg{width:14px;height:14px}.box{position:relative}.box input{width:100%;padding:10px}.toggle{position:absolute;right:8px;top:50%}</style></head><body><main><form class="stack">'
        . '<div class="stack"><label class="caption"><svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor"><circle cx="12" cy="7" r="4"></circle></svg><span>Account name</span></label>'
        . '<div class="box"><input type="text" placeholder="Name" value=""' . $capture . '><button type="button" class="toggle">Show</button></div></div>'
        . '<button type="submit">Go</button></form></main></body></html>';
    $markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    $document = new DOMDocument();
    $document->loadHTML('<body>' . $markup . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);

    $assert(1 === substr_count(strip_tags($markup), 'Account name'), "$case: the caption renders once: $markup");
    $assert(!str_contains($markup, '"showLabel":true') && !str_contains($markup, '"labelClassName"'), "$case: the control does not wrap itself in the caption: $markup");
    $caption = $xpath->query('//*[' . $classIs('caption') . '][normalize-space()="Account name"]');
    $assert(1 === $caption->length, "$case: the caption keeps its classes on its own element: $markup");
    $assert(1 === $xpath->query('.//img', $caption->item(0))->length, "$case: the caption keeps its inline icon: $markup");
    $assert(0 === $xpath->query('ancestor::*[' . $classIs('box') . ']', $caption->item(0))->length, "$case: the caption stays outside the input's box: $markup");
    $box = $xpath->query('//*[' . $classIs('box') . ']');
    $assert(1 === $box->length && 'Show' === trim($box->item(0)->textContent), "$case: the box keeps the control and its button alone: $markup");
    $assert(1 === preg_match('/<!-- wp:(search|custom\/authored-input) [^>]*"placeholder":"Name"/', $markup), "$case: the control is still lowered: $markup");
    $assert(strpos($markup, 'Account name') < strpos($markup, '"placeholder":"Name"'), "$case: the caption row precedes the field: $markup");
}

echo "Form wrapper-sibling label own row: passed\n";
