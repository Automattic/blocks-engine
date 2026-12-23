<?php
declare(strict_types=1);

/**
 * A coloured text run in a list item is saved as a generated `mark`. The
 * author's `mark` rules (a reset library's highlight padding and colour) style
 * the marks the source authored, never the generated one: the source rendered
 * that run as a plain span.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$markup = (string) (new HtmlTransformer())->transform(
    '<style>mark{padding:.2em;background-color:#fcf8e3}strong{font-weight:700;color:#111}span{color:#333}</style>'
    . '<ul><li><strong>Alpha words</strong></li><li><strong><span style="color:#444">Beta words</span></strong></li><li>Text with <mark>gamma words</mark></li></ul>'
)->toArray()['serialized_blocks'];

$carrier = static fn (string $text): string => preg_match('/<mark\b([^>]*)>' . $text . '/', $markup, $match) ? $match[1] : '';
$failures = array();
foreach ( array( 'Alpha words', 'Beta words' ) as $text ) {
    if ( ! str_contains($carrier($text), 'role="none"') ) {
        $failures[] = $text . ': the run is saved as a generated mark';
    }
    if ( str_contains($carrier($text), 'blocks-engine-source-mark-') ) {
        $failures[] = $text . ': a generated mark is not a source mark';
    }
}
if ( ! str_contains($carrier('gamma words'), 'blocks-engine-source-mark-') ) {
    $failures[] = 'gamma words: the authored mark keeps its author rules';
}
if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures) . "\n" . $markup);
}
echo "PASS: list item generated mark\n";
