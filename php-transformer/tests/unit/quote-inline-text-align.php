<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A quote's inline alignment belongs on the quote. The paragraph generated for
// its text is laid out inline, where text-align moves nothing.
$quote = static function (string $css, string $style): string {
    $html = '<!doctype html><html><head><style>blockquote{margin:0;padding:0}' . $css . '</style></head><body><div><blockquote class="q" style="' . $style . '"><span>First line<br>Second</span></blockquote><p>After</p></div></body></html>';
    return (string) (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
};
$assert = static function (bool $condition, string $message, string $markup): void {
    if (!$condition) throw new RuntimeException($message . ': ' . $markup);
};
$centered = $quote('', 'font-size:20px;text-align:center');
$assert(1 === preg_match('/<!-- wp:quote \{[^\n]*?"textAlign":"center"\} -->/', $centered), 'The quote must own the alignment', $centered);
$assert(1 === preg_match('/<blockquote class="[^"]*\bhas-text-align-center\b/', $centered), 'The saved quote must carry the alignment class', $centered);
$assert(0 === preg_match('/<p class="[^"]*\bhas-text-align-/', $centered), 'The inline paragraph must not restate it', $centered);
$owned = $quote('.q{text-align:center}', 'font-size:20px;text-align:center');
$assert(!str_contains($owned, 'has-text-align-'), 'An alignment the author rule already paints is not restated', $owned);
echo "quote inline text align: passed\n";
