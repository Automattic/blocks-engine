<?php
declare(strict_types=1);

/**
 * A reset such as `.root *{box-sizing:inherit!important}` gives a source button
 * its root's box model. The native button adds a wrapper that the reset does
 * not reach, so the keyword must be resolved against the source instead.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$linkRule = static function (string $css): string {
    $html = '<!doctype html><html><head><style>' . $css
        . '.open{background:none;border:none;display:flex;align-items:center;height:56px;padding:16px;width:100%}</style></head>'
        . '<body><section class="root"><div class="box"><button class="open"><span>Write a comment</span></button></div></section></body></html>';
    $result = (new HtmlTransformer())->transform($html)->toArray();
    foreach ($result['assets'] as $asset) {
        if (str_contains((string) ($asset['path'] ?? ''), 'engine-support')
            && preg_match('/>\.wp-block-button__link\{(box-sizing:[^;}]*);width:100%;max-width:100%/', (string) $asset['content'], $match)) {
            return $match[1];
        }
    }
    throw new RuntimeException('The full-width button must state its box model.');
};
$assert = static function (string $expected, string $actual, string $message): void {
    if ($expected !== $actual) throw new RuntimeException($message . ' Expected ' . $expected . ', got ' . $actual);
};
$assert('box-sizing:border-box!important', $linkRule('.root{box-sizing:border-box}.root *{box-sizing:inherit!important}'), 'An inherited border-box root sizes the button.');
$assert('box-sizing:content-box', $linkRule('.root{box-sizing:content-box}.root *{box-sizing:inherit}'), 'An inherited content-box root sizes the button.');
$assert('box-sizing:content-box', $linkRule('.root *{box-sizing:inherit}'), 'A root with no box model has the initial value.');
$assert('box-sizing:border-box', $linkRule(''), 'A button with no authored box model keeps its own default.');
echo "button inherited box sizing: passed\n";
