<?php
declare(strict_types=1);

/**
 * Core positions every block in the editor canvas. A wrapper that holds only
 * absolute layers then contains them, at its own empty height, where the page
 * lets a positioned element around it do so.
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

$style = '<style>.site{position:relative}.layer{position:absolute;inset:0;background:#eee}.anchored{position:relative}</style>';
$marked = static fn (string $blocks, string $class): bool => 1 === preg_match('/class="[^"]*\b' . $class . '\b[^"]*\bblocks-engine-layer-wrapper\b/', $blocks);

[$blocks, $css] = $compile($style . '<div class="site"><div class="outer"><div class="inner"><div class="layer"></div></div></div><p>Text</p></div>');
$assert($marked($blocks, 'outer') || $marked($blocks, 'inner'), 'an unpositioned wrapper of an absolute layer is marked', $blocks);
$assert(1 === preg_match('/\.editor-styles-wrapper [^{}]*\.blocks-engine-layer-wrapper[^{}]*\{position:static\}/', $css), 'the canvas leaves the wrapper unpositioned', $css);
$assert(1 === preg_match('/\.editor-styles-wrapper \.wp-block-template-part[^{}]*:has\(>\.blocks-engine-layer-wrapper\)[^{}]*\{position:static\}/', $css), 'the canvas leaves a template part of such wrappers unpositioned', $css);

[$blocks] = $compile($style . '<div class="site"><div class="anchored"><div class="layer"></div></div><p>Text</p></div>');
$assert(!str_contains($blocks, 'blocks-engine-layer-wrapper'), 'a positioned wrapper contains its layers on the page too', $blocks);
[$blocks] = $compile($style . '<div class="site"><div class="mixed"><div class="layer"></div><p>Text</p></div></div>');
$assert(!str_contains($blocks, 'blocks-engine-layer-wrapper'), 'a wrapper with content in flow keeps the position its outline needs', $blocks);
[$blocks] = $compile($style . '<div class="loose"><div class="layer"></div></div><p>Text</p>');
$assert(!str_contains($blocks, 'blocks-engine-layer-wrapper'), 'layers no element contains are left alone', $blocks);

if ( 0 < $failures ) {
    fwrite(STDERR, $failures . ' failed, ' . $passes . ' passed' . PHP_EOL);
    exit(1);
}
echo 'OK: ' . $passes . ' passed' . PHP_EOL;
