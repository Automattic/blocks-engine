<?php
declare(strict_types=1);

// RichText rebuilds an inline's `style`. A text metric it leaves out falls
// back to the inherited one, so the run changes width and centred or
// right-aligned lines move.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach (array(
    'whole line' => array('<p class="t"><span style="font-kerning:normal">AVATAR</span></p>', 'font-kerning:normal'),
    'part of a line' => array('<p class="t">Lead <span style="font-kerning:normal">AVATAR</span></p>', 'font-kerning:normal'),
    'format tag' => array('<p class="t">Lead <strong style="font-kerning:normal">AVATAR</strong></p>', 'font-kerning:normal'),
    'over its own class' => array('<p>Lead <span class="t" style="font-kerning:auto">AVATAR</span></p>', 'font-kerning:auto'),
    'word spacing' => array('<p>Lead <span style="word-spacing:4px">two words</span></p>', 'word-spacing:4px'),
    'restates the inherited value' => array('<p class="t">Lead <span style="font-kerning:none">AVATAR</span></p>', null),
    'restates initial values' => array('<p>Lead <span style="font-kerning:auto;word-spacing:0px;font-variant-caps:normal">AVATAR</span></p>', null),
    'inherits' => array('<p class="t">Lead <span style="font-kerning:inherit">AVATAR</span></p>', null),
    'none authored' => array('<p class="t">Lead <span style="letter-spacing:1px">AVATAR</span></p>', null),
) as $label => [$block, $expected]) {
    $markup = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>.t{font-kerning:none}</style></head><body><main>' . $block . '</main></body></html>')->toArray()['serialized_blocks'];
    $passes = null === $expected
        ? !preg_match('/(?:font-kerning|font-variant-caps|word-spacing)\s*:/', $markup)
        : 1 === preg_match('/<mark\b[^>]*style="[^"]*' . preg_quote($expected, '/') . '[;"]/', $markup);
    if (!$passes) {
        fwrite(STDERR, "FAIL: {$label}: " . (null === $expected ? 'no text metric to carry' : "the RichText mark must carry {$expected}") . "\n{$markup}\n");
        exit(1);
    }
}
echo "rich-text-inline-text-metrics: passed\n";
