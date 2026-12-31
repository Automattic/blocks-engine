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

// Only a container that holds an empty Group needs the copy: a `*` child rule
// of another container matches the Group's name, not its place. A state the
// container is not in yet still counts.
[, $css] = $compile('<style>.grid{display:grid}.grid>*{margin:0 80px 18px}.grid:hover>*{opacity:.9}.md\:list>*{margin-right:8px}.md\:grid>.rule{height:5px}.rule{background:#333}</style><section class="grid md:grid"><h2>Title</h2><div class="rule"></div><p>Text</p></section><section class="md:list"><h2>More</h2><p>Text</p></section>');
$copies = static fn (string $declaration): int => preg_match('/editor-styles-wrapper\)[^{}]*__placeholder[^{}]*\{[^{}]*' . preg_quote($declaration, '/') . '/', $css);
$assert(1 === $copies('margin:0 80px 18px') && 1 === $copies('opacity:.9') && 1 === $copies('height:5px'), 'rules of the container that holds the empty Group cross the editor element', $css);
$assert(0 === $copies('margin-right:8px'), 'a rule of a container without an empty Group is not repeated', $css);

// The element is one more step between a container and its empty child, so a
// rule for the container's grandchildren must not take it for a child.
[, $css] = $compile('<style>.row{display:flex}.row>*>*{margin-top:4px}@media(max-width:600px){.row>div>div{margin-top:2px}}.row>.cell>*{margin-top:3px}</style><section class="row"><div class="cell"><div class="text">Text</div><div style="height:5px;background:#333"></div></div><div style="height:5px;background:#333"></div></section>');
$guard = ':not\(:where\(div:not\(\[class\],\[id\],\[style\]\):has\(>\.wp-block-group__placeholder\)\)\)';
$assert(1 === preg_match('/\.row\s*>\s*\*' . $guard . '>[^{}]*\{[^{}]*margin-top:4px/', $css), 'a grandchild rule does not count the editor element as a child', $css);
$assert(1 === preg_match('/@media[^{}]*600px[^{}]*\{(\.row[^{}]*)\{[^{}]*margin-top:2px/', $css, $byName) && ! str_contains($byName[1], 'placeholder') && ! str_contains($byName[1], '>div'), 'a step by element name is projected to a class, which cannot match it either', $css);
$assert(0 === preg_match('/\.cell[^{},>]*' . $guard . '/', $css), 'a step by class cannot match the element', $css);

if ( 0 < $failures ) {
    fwrite(STDERR, $failures . ' failed, ' . $passes . ' passed' . PHP_EOL);
    exit(1);
}
echo 'OK: ' . $passes . ' passed' . PHP_EOL;
