<?php
declare(strict_types=1);

/**
 * A device-selected capture folds both device variants of a content box into
 * one document: one copy tagged device-only, its sibling device-hide. Such a
 * box is an ordinary group, so it lowers to core/group carrying the tag as a
 * device class, with the generated rule that hides it. A variant holding a
 * page landmark keeps its layout shell: shared chrome pairs those variants by
 * the shell the capture's visibility CSS selects. The site plan lowers the ones
 * left in place afterwards (device-variant-shell-in-page.php). A standalone
 * conversion pairs no shared chrome, so its landmark variants are groups at once.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$visibility = '<style data-blocks-engine-capture-device-visibility="">[data-blocks-engine-capture-device-document]{display:none!important}html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="mobile"]),html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>';
$compile = static function (string $body) use ($visibility): array {
    $html = '<!doctype html><html><head><title>T</title>' . $visibility . '<style>.card{padding:8px}</style></head><body><div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><main><h1>Title</h1>' . $body . '</main></div></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    return array((string) $result['serialized_blocks'], $css);
};

[$markup, $css] = $compile('<div id="v--data-blocks-engine-capture-mobile" class="card video" data-blocks-engine-capture-device-only="mobile"><p>Watch the film</p></div>'
    . '<div id="v" class="card video" data-blocks-engine-capture-device-hide="mobile"><p>Watch the film</p></div>');
$assert(1 === substr_count($markup, '<!-- wp:custom/layout-shell'), 'Only the captured document root is a layout shell. Got: ' . $markup);
$assert(1 === preg_match('/<!-- wp:group \{"anchor":"v\\\\u002d\\\\u002ddata-blocks-engine-capture-mobile","className":"[^"]*\bblocks-engine-device-only-mobile\b/', $markup), 'The phone copy is a group carrying its device class. Got: ' . $markup);
$assert(1 === preg_match('/<!-- wp:group \{"anchor":"v","className":"[^"]*\bblocks-engine-device-hide-mobile\b/', $markup), 'The other copy is a group carrying its device class. Got: ' . $markup);
foreach (array(
    'html[data-blocks-engine-capture-selected-document]:not([data-blocks-engine-capture-selected-document="mobile"]) .blocks-engine-device-only-mobile',
    'html:not([data-blocks-engine-capture-selected-document]) .blocks-engine-device-only-mobile',
    'html[data-blocks-engine-capture-selected-document="mobile"] .blocks-engine-device-hide-mobile',
) as $selector) {
    $assert(str_contains($css, $selector), 'Generated rule covers ' . $selector . '.');
}

[$landmark] = $compile('<div class="bar" data-blocks-engine-capture-device-only="mobile"><nav><a href="/a/">A</a></nav></div>'
    . '<div class="bar" data-blocks-engine-capture-device-hide="mobile"><nav><a href="/a/">A</a></nav></div>');
$assert(3 === substr_count($landmark, '<!-- wp:custom/layout-shell'), 'Device variants holding a landmark keep their shells. Got: ' . $landmark);

$standalone = (string) (new HtmlTransformer())->transform('<header class="bar" tabindex="-1" data-blocks-engine-capture-device-hide="mobile"><p>A</p><p>B</p></header>', array('source' => 'page'))->toArray()['serialized_blocks'];
$assert(!str_contains($standalone, 'layout-shell') && 1 === preg_match('/<!-- wp:group \{[^\n]*"tagName":"header"[^\n]*"mobile":false/', $standalone), 'A standalone header variant is a header group hidden on mobile. Got: ' . $standalone);

echo "Capture device variants lower to native groups.\n";
