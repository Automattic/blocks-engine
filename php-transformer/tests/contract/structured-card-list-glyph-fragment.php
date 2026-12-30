<?php
declare(strict_types=1);

/**
 * A list whose items pair an icon-font glyph with a label (`<i class="fas
 * fa-phone"></i><span>…</span>`) lowers as a structured card list once a
 * universal rule (Tailwind's `*,::before,::after{border-color}` preflight)
 * makes the label span a styling hook. The glyph element has no text, so the
 * per-fragment paragraph path dropped it and the label moved into its place
 * (#8497). It must keep its glyph, ahead of the label, like the same item
 * outside a list.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$css = '@font-face{font-family:ContractIcons;font-weight:900;src:url(icons.woff2)}'
    . '.fas{font-family:ContractIcons;font-weight:900}.fa-pin:before{content:"\\f3c5"}.fa-phone:before{content:"\\f095"}'
    . '*,::after,::before{border-color:#e5e7eb}.flex{display:flex}.gap-3{gap:12px}.items-start{align-items:flex-start}';
$html = '<html><head><style>' . $css . '</style></head><body><footer><h4>Office</h4><ul>'
    . '<li class="flex items-start gap-3"><i class="fas fa-pin"></i><span>Street address</span></li>'
    . '<li class="flex gap-3"><i class="fas fa-phone"></i><span>+00 000 000</span></li>'
    . '<li class="flex gap-3"><i class="spacer"></i><span>No icon</span></li>'
    . '</ul></footer></body></html>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');

$assert(str_contains($markup, '<!-- wp:group {"className":"flex items-start gap-3'), 'the items lower as structured card groups (fixture premise): ' . $markup);
foreach ( array( 'fa-pin' => 'Street address', 'fa-phone' => '+00 000 000' ) as $glyph => $label ) {
    $assert(1 === preg_match('/<mark class="fas ' . $glyph . ' has-inline-color" style="[^"]*font-family:ContractIcons[^"]*" role="none"><\/mark>/', $markup), $glyph . ' keeps its glyph mark: ' . $markup);
    $assert(strpos($markup, $glyph) < strpos($markup, $label), $glyph . ' stays ahead of its label');
}
$assert(str_contains($markup, 'No icon') && ! str_contains($markup, 'spacer'), 'an empty fragment that paints nothing is still omitted');
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? null), 'the list stays editor-valid');

echo "Structured card list glyph fragment contracts passed.\n";
