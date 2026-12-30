<?php
declare(strict_types=1);

/**
 * Rich text editors write a blank line as `<div><span><br></span></div>`. In a
 * list item it was dropped, which left an empty block that the page's own
 * `:empty` rule then sized, or no line at all.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$blocks = static function (string $body): string {
    $html = '<!doctype html><html><head><style>.t{font-size:18px;line-height:1.5;margin:0}.t:empty{height:24px}.s{display:block}</style></head>'
        . '<body><ul><li><p class="t">One</p>' . $body . '</li></ul><p>After</p></body></html>';
    return (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$line = '/<div[^>]*class="wp-block-group t[^>]*>\s*<!-- wp:paragraph[^>]*-->\s*<p[^>]*><mark[^>]*>\x{200B}<\/mark><\/p>/u';
$kept = $blocks('<div class="t"><span class="s"><br role="presentation"></span></div>');
$assert(1 === preg_match($line, $kept), 'A blank line in a list item keeps one line of text height: ' . $kept);
$assert(1 === substr_count($kept, "\u{200B}"), 'One break makes one blank line.');
$empty = $blocks('<div class="t"><span class="s"></span></div>');
$assert(!str_contains($empty, "\u{200B}"), 'A span without a break has no line to keep: ' . $empty);
$beside = $blocks('<div class="t"><b>Two</b><span class="s"><br></span></div>');
$assert(!str_contains($beside, "\u{200B}"), 'A break that ends a line of text adds no blank line: ' . $beside);
// A list that holds more than items becomes Groups; its blank items keep their line too.
$mixed = (string) (new HtmlTransformer())->transform('<ul><li>One</li><div style="float:right">x</div><li><br></li><li></li><li>Two</li></ul>')->toArray()['serialized_blocks'];
$assert(3 === substr_count($mixed, '<li') && 1 === substr_count($mixed, "\u{200B}"), 'A blank item of a list lowered to Groups keeps its line: ' . $mixed);
echo "list item blank line: passed\n";
