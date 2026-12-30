<?php
declare(strict_types=1);

/**
 * An accordion toggle icon sized by a spacing scale.
 *
 * A source chevron sized `calc(var(--spacing) * 4)` (the value Tailwind v4's
 * `w-4`/`h-4` utilities resolve to) has a definite 16px box. The icon carrier
 * accepted only literal px/em/rem sizes, so it dropped the source SVG and the
 * heading fell back to core's text `+` glyph: an icon the source never drew,
 * painted as one extra visible character per accordion row.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$item = static fn (string $n): string => '<div class="row"><h3 class="flex"><button type="button" class="trigger" aria-expanded="false" aria-controls="p' . $n . '">Question ' . $n . '?'
    . '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="mark" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>'
    . '</button></h3><div id="p' . $n . '" role="region" hidden></div></div>';
$transform = static function (string $size) use ($item): array {
    $html = '<style>:root{--spacing:.25rem}.trigger{display:flex;flex:1;justify-content:space-between;padding:20px 0}'
        . '.mark{width:' . $size . ';height:' . $size . ';flex-shrink:0}</style><main><section>' . $item('1') . $item('2') . '</section></main>';
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    preg_match_all('/<!-- wp:accordion-heading (\{.*?\}) -->/', (string) ( $result['serialized_blocks'] ?? '' ), $headings);
    $css = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ( $asset['kind'] ?? '' ) ) $css .= "\n" . (string) ( $asset['content'] ?? '' );
    }

    return array(
        'headings' => array_map(static fn (string $json): array => json_decode($json, true) ?? array(), $headings[1]),
        'css' => $css,
        'serialized' => (string) ( $result['serialized_blocks'] ?? '' ),
    );
};

$scaled = $transform('calc(var(--spacing) * 4)');
$assert(2 === count($scaled['headings']), 'the disclosure rows convert to core/accordion headings', $scaled['serialized']);
foreach ( $scaled['headings'] as $index => $heading ) {
    $assert(str_contains((string) ( $heading['metadata']['blocksEngineIcon'] ?? '' ), 'm6 9 6 6 6-6'), 'heading ' . $index . ': the spacing-scale sized source chevron is carried as the heading icon', $scaled['serialized']);
}
$assert(str_contains($scaled['css'], 'width:16px;height:16px'), 'the icon slot takes the resolved 16px source box', $scaled['css']);

// The same icon sized with a literal length produces the identical result.
$literal = $transform('16px');
$iconRules = static fn (string $css): array => preg_match_all('/[^}]*__toggle-icon\{[^}]*\}/', $css, $rules) ? $rules[0] : array();
$assert($scaled['headings'] === $literal['headings'] && array() !== $iconRules($scaled['css']) && $iconRules($scaled['css']) === $iconRules($literal['css']), 'a spacing-scale size and its literal length carry the same icon presentation', implode("\n", $iconRules($scaled['css'])));

// A size whose pixel value depends on layout still declines the carrier.
$percent = $transform('calc(var(--spacing) * 4 + 10%)');
$assert(array() === array_filter($percent['headings'], static fn (array $heading): bool => isset($heading['metadata']['blocksEngineIcon'])), 'a layout-dependent icon size is not carried', $percent['serialized']);

if ( $failures > 0 ) {
    fwrite(STDERR, "Accordion icon spacing-scale size: {$failures} failure(s), {$passes} pass(es)" . PHP_EOL);
    exit(1);
}

echo "Accordion icon spacing-scale size: {$passes} assertions passed" . PHP_EOL;
