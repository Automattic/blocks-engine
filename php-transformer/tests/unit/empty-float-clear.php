<?php
declare(strict_types=1);

/**
 * An empty element whose author stylesheet sets `clear` ends the float
 * context, so the floats' container keeps its height. It renders nothing
 * itself, yet dropping it collapses the container under the following
 * content (#4778).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

$markup = static function (string $rule): string {
    $html = '<style>.wrap{width:600px}.left{float:left;width:150px;height:300px}.right{float:right;width:430px;height:600px}.clr{' . $rule . '}</style>'
        . '<main><div class="wrap"><div class="left"><p>Menu</p></div><div class="right"><h2>Article</h2><p>Body text.</p></div><div class="clr"></div></div>'
        . '<footer><p>Footer text</p></footer></main>';
    return (string) ( ( new HtmlTransformer() )->transform($html)->toArray()['serialized_blocks'] ?? '' );
};

foreach ( array( 'clear:both', 'clear:left', 'clear:right' ) as $rule ) {
    $assert(1 === preg_match('/<div[^>]*class="[^"]*\bclr\b/', $markup($rule)), "An empty element with stylesheet `{$rule}` survives as a block.");
}
$assert(1 !== preg_match('/<div[^>]*class="[^"]*\bclr\b/', $markup('clear:none')), 'An empty element with `clear:none` is still dropped.');

// The same `clear` declared inline on the element counts as well (#7649).
// The element survives, and its carrier class restates the declaration.
$inlineCarriedClear = static function (string $style): ?string {
    $html = '<style>.wrap{width:600px}.left{float:left;width:150px;height:300px}.right{float:right;width:430px;height:600px}</style>'
        . '<main><div class="wrap"><div class="left"><p>Menu</p></div><div class="right"><h2>Article</h2><p>Body text.</p></div><div style="' . $style . '"></div></div>'
        . '<footer><p>Footer text</p></footer></main>';
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $serialized = (string) ( $result['serialized_blocks'] ?? '' );
    if ( ! str_contains($serialized, 'blocks-engine-empty-visual-group') ) {
        return null;
    }
    if ( 1 !== preg_match('/<div class="[^"]*\b(be-inline-geometry-[0-9a-f-]+)[^"]*\bblocks-engine-empty-visual-group\b/', $serialized, $match) ) {
        return '';
    }
    $css = implode("\n", array_map(static fn (array $asset): string => (string) ( $asset['content'] ?? '' ), $result['assets'] ?? array()));
    return 1 === preg_match('/\.' . preg_quote($match[1], '/') . '\{([^}]*)\}/', $css, $rule) ? $rule[1] : '';
};

foreach ( array( 'clear: both' => 'both', 'clear:left' => 'left' ) as $style => $value ) {
    $rule = $inlineCarriedClear($style);
    $assert(null !== $rule, "An empty element with inline `{$style}` survives as a block.");
    $assert(1 === preg_match('/(?:^|;)clear:' . $value . '\b/', (string) $rule), "The surviving element keeps its inline `{$style}` declaration.");
}
$assert(null === $inlineCarriedClear('clear:none'), 'An empty element with inline `clear:none` is still dropped.');

if ( 0 < $failures ) {
    exit(1);
}
fwrite(STDOUT, 'empty float clear tests: passed' . PHP_EOL);
