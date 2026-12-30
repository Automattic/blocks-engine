<?php
declare(strict_types=1);

/**
 * A device-selected capture limits a stylesheet to one device by attribute, not
 * by media. A label, field or button caption size such a sheet changes through a
 * custom property stays a live reference, so the imported form follows the device
 * that is served.
 *
 * An option grid whose device swaps its classes instead follows the device too.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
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
$field = static fn (string $id): string => '<div id="' . $id . '-field"><label class="caption" for="' . $id . '">' . $id . '</label><div class="slot"><input id="' . $id . '" name="' . $id . '" type="text" class="box"></div></div>';
$html = '<!doctype html><html><head>'
    . $sheet('desktop mobile', '.caption{font:var(--caption-font,1em serif);line-height:1;letter-spacing:var(--tracking)}.box{font:var(--box-font);min-height:var(--box-height);padding:var(--box-inset);padding-inline-start:var(--box-start);color:var(--box-ink)}textarea,.slot{height:var(--box-height)}.action{font:var(--action-font);color:var(--action-ink)}.action-text{font:var(--action-text-font);letter-spacing:var(--tracking,2px)}')
    . $sheet('mobile', '#name-field{--caption-font:16px/1.4 serif;--tracking:1px;--box-font:15px serif;--box-height:45px;--box-inset:3px;--box-start:12px;--box-ink:#111}#city-field{--caption-font:13px serif}#note-field{--box-height:75px}.actions{--action-font:17px/1.3 serif;--action-text-font:18px/1.3 serif;--action-ink:#333}')
    . $sheet('desktop', '#name-field{--caption-font:14px/1.4 serif;--tracking:1px;--box-font:14px serif;--box-height:37px;--box-inset:3px;--box-start:10px;--box-ink:#222}#city-field{--caption-font:13px serif}#note-field{--box-height:86px}.actions{--action-font:20px/1.3 serif;--action-text-font:21px/1.3 serif;--action-ink:#444}')
    . '</head><body><main><form action="/contact" method="post">' . $field('name') . $field('city') . '<div id="note-field"><textarea name="note"></textarea></div><div class="actions"><button type="submit" class="action"><span class="action-text">Send</span></button><button type="submit" class="action">Save</button><input type="submit" class="action" value="Finish"></div></form></main></body></html>';
$form = (new HtmlTransformer())->transform($html, array( 'source' => 'fixture' ))->toArray()['fallbacks'][0] ?? array();
$graph = $form['presentation_graph'] ?? array();
$slots = array_values(array_filter($form['layout_graph']['nodes'] ?? array(), static fn (array $node): bool => in_array('slot', $node['source']['classes'] ?? array(), true)));
$rows = array_column($graph['controls'] ?? array(), null, 'index');
$labels = array_map(static fn (array $row): array => $row['label']['styles'] ?? array(), $rows);
$box = $rows[0]['control']['styles'] ?? array();

$assert('var(--caption-font,14px/1.4 serif)' === ($labels[0]['font'] ?? null), 'a label font the phone sheet changes follows the device, with the desktop value as fallback', $labels[0] ?? null);
$assert('1' === ($labels[0]['line_height'] ?? null) && '1px' === ($labels[0]['letter_spacing'] ?? null), 'values every device shares stay resolved', $labels[0] ?? null);
$assert('13px serif' === ($labels[1]['font'] ?? null), 'a label font every device shares stays resolved', $labels[1] ?? null);
$assert('var(--box-height,37px)' === ($box['min_height'] ?? null) && 'var(--box-start,10px)' === ($box['padding_inline_start'] ?? null) && 'var(--box-font,14px serif)' === ($box['font'] ?? null), 'a field box and font the phone sheet changes follow the device', $box);
$assert('3px' === ($box['padding'] ?? null) && '#222' === ($box['color'] ?? null), 'a shared field padding and the field colour stay resolved', $box);
$assert('var(--box-height,86px)' === ($rows[2]['control']['styles']['height'] ?? null), 'a textarea height the phone sheet changes follows the device', $rows[2]['control'] ?? null);
$assert('var(--box-height,37px)' === ($slots[0]['layout']['height'] ?? null) && 'var(--box-height,37px)' === ($slots[0]['presentation']['styles']['height'] ?? null), 'the box around a field follows the device with it', $slots[0] ?? null);
$buttons = array_map(static fn (int $index): array => $rows[$index]['control']['styles'] ?? array(), array( 3, 4, 5 ));
$assert('var(--action-text-font,21px/1.3 serif)' === ($buttons[0]['font'] ?? null), 'a caption font the phone sheet changes on the span inside a button follows the device', $buttons[0]);
$assert('var(--action-font,20px/1.3 serif)' === ($buttons[1]['font'] ?? null) && 'var(--action-font,20px/1.3 serif)' === ($buttons[2]['font'] ?? null), 'a caption font the phone sheet changes on the button itself follows the device', $buttons);
$assert('2px' === ($buttons[0]['letter_spacing'] ?? null) && '#444' === ($buttons[1]['color'] ?? null), 'a shared caption value and the caption colour stay resolved', $buttons);
try {
    FormPresentationGraphBuilder::assertValid($graph);
} catch (InvalidArgumentException $error) {
    $assert(false, 'the graph is valid', $error->getMessage());
}

// Both devices' rules name every class; only the gate and the box's own classes for a device pick its columns.
$rules = static fn (string $gate): string => $gate . ' .set{display:grid;row-gap:12px}' . $gate . ' .single{grid-template-columns:1fr}' . $gate . ' .triple{column-gap:15px;grid-template-columns:repeat(3,1fr)}';
$group = static fn (string $name, string $phone): string => '<fieldset><legend>' . $name . '</legend><div class="set triple ' . $name . '" data-blocks-engine-capture-device-class=\'{"desktop":"set triple","mobile":"' . $phone . '"}\'>'
    . implode('', array_map(static fn (string $value): string => '<label><input type="checkbox" name="' . $name . '[]" value="' . $value . '"><span>' . $value . '</span></label>', array( 'a', 'b', 'c' ))) . '</div></fieldset>';
$html = '<!doctype html><html><head><style>'
    . $rules(':where(html[data-blocks-engine-capture-selected-document="desktop"],html:not([data-blocks-engine-capture-selected-document]))')
    . $rules(':where(html[data-blocks-engine-capture-selected-document="mobile"])')
    . '</style></head><body><form action="/contact" method="post">' . $group('days', 'set single') . $group('times', 'triple set') . '<label>Name<input name="name"></label><button>Send</button></form></body></html>';
$result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
$grids = array();
foreach ( $result['fallbacks'][0]['layout_graph']['nodes'] ?? array() as $node ) {
    foreach ( array_intersect(array( 'days', 'times' ), $node['source']['classes']) as $name ) {
        $grids[$name] = $node['layout'];
    }
}
$css = implode('', array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
$columns = $grids['days']['columns'] ?? '';
preg_match('/^var\((--[a-z0-9-]+),repeat\(3,1fr\)\)$/D', $columns, $reference);
$assert(isset($reference[1]), 'option columns that the phone classes change follow the device, with the desktop columns as fallback', $columns);
preg_match_all('/([^{}]*)\{' . preg_quote($reference[1] ?? 'none', '/') . ':([^}]*)\}/', $css, $declared, PREG_SET_ORDER);
$assert(1 === count($declared) && '1fr' === $declared[0][2] && str_contains($declared[0][1], '.single:where(html[data-blocks-engine-capture-selected-document="mobile"] *)'), 'only the phone declares the referenced columns, on the box with its phone classes', $declared);
$assert('repeat(3,1fr)' === ($grids['times']['columns'] ?? null) && 'grid' === ($grids['days']['display'] ?? null) && '12px' === ($grids['days']['row_gap'] ?? null), 'columns and gaps every device shares stay resolved', $grids);

if ( 0 < $failures ) {
    exit(1);
}
fwrite(STDOUT, "Form device sizes passed.\n");
