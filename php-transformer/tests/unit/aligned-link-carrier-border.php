<?php
declare(strict_types=1);

/**
 * A link that fills its centred line alone keeps a paragraph box to hold the
 * alignment. The link still draws its own border, so the paragraph must not
 * draw it again: the row would grow by the border's width.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$compile = static function (string $rules): string {
    $html = '<!doctype html><html><head><style>.btn{display:inline-block;padding:6px 15px;text-align:center;border:1px solid #ccc;border-radius:4px}' . $rules . '</style></head><body><main>'
        . '<div class="col"><a class="btn" data-toggle="collapse" href="#sort" role="button" aria-expanded="false">Sort by <svg width="17" height="17" viewBox="0 0 17 17"><path d="M0 0h17v17z"/></svg></a></div>'
        . '<div id="sort"><p>Sorted</p></div></main></body></html>';
    $blocks = (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    return 1 === preg_match('~<!-- wp:paragraph [^\n]*?<a [^>]*>~', $blocks, $match) ? $match[0] : $blocks;
};
$failures = array();
$check = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) $failures[] = $message;
};

$carrier = $compile('');
$check(str_contains($carrier, 'blocks-engine-source-box-paragraph'), 'the aligned link keeps a paragraph box: ' . $carrier);
$check(str_contains($carrier, 'has-text-align-center'), 'the paragraph keeps the alignment: ' . $carrier);
$check(! str_contains($carrier, '"border"') && ! str_contains($carrier, 'border-width') && ! str_contains($carrier, 'has-border-color'), 'the paragraph must not repeat the link border: ' . $carrier);
$check(1 === preg_match('~<a [^>]*class="btn~', $carrier), 'the link keeps the class that draws its border: ' . $carrier);

// A parent > child rule is projected onto the paragraph, which owns that box.
$owned = $compile('.col>a{border:2px solid #900}');
$check(str_contains($owned, 'border-width:2px'), 'a parent > child border stays on the paragraph: ' . $owned);

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Aligned link carrier border passed\n";
