<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/** @return array{string, string} The serialized blocks and every generated stylesheet. */
$convert = static function (string $body, string $css = ''): array {
    $result = (new HtmlTransformer())->transform('<html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>')->toArray();

    return array( $result['serialized_blocks'], implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets'] ?? array())) );
};
$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$outline = 'rgba(0, 0, 0, 0.5) -1px -1px 0px, rgba(0, 0, 0, 0.5) 1px 1px 0px';
$carried = static function (string $tag, string $value, array $converted) use ($assert): void {
    [$blocks, $css] = $converted;
    $assert(1 === preg_match('/<' . $tag . '\b[^>]*class="[^"]*?(be-inline-geometry-[0-9a-f]+)[^"]*"[^>]*>word</', $blocks, $match), 'The run has a class for its shadow: ' . $blocks);
    $assert(str_contains($css, '.' . $match[1] . '{text-shadow:' . $value . ' !important}') || str_contains($css, '.' . $match[1] . '{text-shadow:' . $value . '!important}'), 'The class paints the shadow: ' . $css);
    $assert(! str_contains($blocks, 'text-shadow'), 'WordPress strips an inline shadow, so none is stored: ' . $blocks);
};

$carried('mark', $outline, $convert('<p>One <span style="text-shadow:' . $outline . '">word</span> here</p>'));
$carried('mark', $outline, $convert('<h1 class="title"><span style="color:#fff"><span style="text-shadow:' . $outline . ';">word</span></span></h1>', '.title{text-shadow:0 0 0 transparent}'));
$carried('mark', '1px 1px 0 #000', $convert('<p>One <strong style="text-shadow:1px 1px 0 #000">word</strong> here</p>'));
$carried('mark', 'none', $convert('<p class="lit">One <span style="text-shadow:none">word</span> here</p>', '.lit{text-shadow:1px 1px 0 #000}'));
$carried('a', '1px 1px 0 #000', $convert('<p>One <a href="/x" style="text-shadow:1px 1px 0 #000">word</a> here</p>'));

[$blocks, $css] = $convert('<p>One <span style="text-shadow:none">word</span> here</p>');
$assert(str_contains($blocks, '<p>One word here</p>'), 'A shadow that restates the inherited value adds no markup: ' . $blocks);
[$blocks] = $convert('<p class="lit">One <span style="text-shadow:1px 1px 0 #000">word</span> here</p>', '.lit{text-shadow:1px 1px 0 #000}');
$assert(! str_contains($blocks, 'be-inline-geometry'), 'So does one equal to its parent\'s: ' . $blocks);

echo "rich-text-inline-text-shadow: ok\n";
