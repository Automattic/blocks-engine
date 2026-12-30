<?php
declare(strict_types=1);

/**
 * The editor renders an unadorned element around an empty Group. A rule that
 * reaches the Group as a child of its container has to cross that element, or
 * the Group loses its place in the grid and its margins.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};
$compile = static function (string $html): array {
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $css = implode("\n", array_map(static fn (array $asset): string => is_string($asset['content'] ?? null) ? $asset['content'] : '', $result['assets'] ?? array()));

    return array( (string) ( $result['serialized_blocks'] ?? '' ), $css );
};

[, $css] = $compile('<style>.grid{display:grid}.grid>.rule{margin:0 80px 18px;height:5px;background:#333}.grid>.text{color:#111}.grid>.rule+.text{color:#222}</style><section class="grid"><h2>Title</h2><div class="rule"></div><p class="text">Text</p></section>');
$editor = static fn (string $subject): string => '/:where\(:root \.editor-styles-wrapper\) \.grid>:where\(div:not\(\[class\],\[id\],\[style\]\)\):where\(:has\(>\.wp-block-group__placeholder\)\)>' . $subject . '/';
$assert(1 === preg_match($editor('\.rule[^{}+]*\{[^{}]*margin:0 80px 18px'), $css), 'a child rule for an empty Group also crosses the editor element', $css);
$assert(0 === preg_match($editor('\.text'), $css), 'a child rule for another block is not repeated', $css);
$assert(0 === preg_match($editor('\.rule[^{}]*\+'), $css), 'a sibling of the empty Group is not reached through its element', $css);

if ( 0 < $failures ) {
    fwrite(STDERR, $failures . ' failed, ' . $passes . ' passed' . PHP_EOL);
    exit(1);
}
echo 'OK: ' . $passes . ' passed' . PHP_EOL;
