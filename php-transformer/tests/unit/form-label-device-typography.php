<?php
declare(strict_types=1);

/**
 * A device-selected capture limits a stylesheet to one device by attribute, not
 * by media. A label size such a sheet changes through a custom property stays a
 * live reference, so the imported label follows the device that is served.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$failures = 0;
$assert = static function (bool $ok, string $message, mixed $detail = null) use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ' - ' . json_encode($detail) . PHP_EOL);
    }
};

$sheet = static fn (string $devices, string $css): string => '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
$field = static fn (string $id): string => '<div id="' . $id . '-field"><label class="caption" for="' . $id . '">' . $id . '</label><input id="' . $id . '" name="' . $id . '" type="text"></div>';
$html = '<!doctype html><html><head>'
    . $sheet('desktop mobile', '.caption{font:var(--caption-font,1em serif);line-height:1;letter-spacing:var(--tracking)}')
    . $sheet('mobile', '#name-field{--caption-font:16px/1.4 serif;--tracking:1px}#city-field{--caption-font:13px serif}')
    . $sheet('desktop', '#name-field{--caption-font:14px/1.4 serif;--tracking:1px}#city-field{--caption-font:13px serif}')
    . '</head><body><main><form action="/contact" method="post">' . $field('name') . $field('city') . '<button type="submit">Send</button></form></main></body></html>';
$graph = (new HtmlTransformer())->transform($html, array( 'source' => 'fixture' ))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$labels = array_map(static fn (array $row): array => $row['label']['styles'] ?? array(), array_column($graph['controls'] ?? array(), null, 'index'));

$assert('var(--caption-font,14px/1.4 serif)' === ($labels[0]['font'] ?? null), 'a label font the phone sheet changes follows the device, with the desktop value as fallback', $labels[0] ?? null);
$assert('1' === ($labels[0]['line_height'] ?? null) && '1px' === ($labels[0]['letter_spacing'] ?? null), 'values every device shares stay resolved', $labels[0] ?? null);
$assert('13px serif' === ($labels[1]['font'] ?? null), 'a label font every device shares stays resolved', $labels[1] ?? null);
try {
    FormPresentationGraphBuilder::assertValid($graph);
} catch (InvalidArgumentException $error) {
    $assert(false, 'the graph is valid', $error->getMessage());
}

if ( 0 < $failures ) {
    exit(1);
}
fwrite(STDOUT, "Form label device typography passed.\n");
