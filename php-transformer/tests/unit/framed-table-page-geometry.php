<?php
declare(strict_types=1);

/**
 * A page framed by a layout table: a sidebar cell with labels in `<center>`
 * above linked images, and a content cell whose rows span an unused column.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $ok, string $message): void {
    if ( ! $ok ) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
};
$compile = static function (string $body, string $attributes = ''): array {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head></head><body' . $attributes . '>' . $body . '</body></html>', array())->toArray();
    return array( (string) $result['serialized_blocks'], implode("\n", array_column($result['assets'], 'content')) );
};
$frame = static fn (string $label, string $rows): string => '<table cellspacing="0" cellpadding="0" width="100%"><tbody><tr valign="top">'
    . '<td><table cellpadding="10" width="160" bgcolor="#000000"><tbody><tr><td align="center">' . $label . '<a href="/a"><img src="/a.gif" width="140" height="90" alt="A"></a></td></tr></tbody></table></td>'
    . '<td><table cellspacing="0" cellpadding="0" width="100%"><tbody>' . $rows . '</tbody></table></td></tr></tbody></table>';
$inner = '<table width="85%"><tbody><tr><td><h1>Physics</h1><p>Text</p></td></tr></tbody></table>';

[$blocks] = $compile($frame('<center><font color="#ffc"><a href="/a">Sense</a></font></center>', '<tr><td>' . $inner . '</td></tr><tr><td colspan="2">' . $inner . '</td></tr>'));
$assert(1 === preg_match('/<p class="[^"]*blocks-engine-source-box-paragraph[^"]*">(?:(?!<\/p>).)*Sense/s', $blocks), 'A label in <center> keeps its own line above the image.');
$assert(! str_contains($blocks, 'blocks-engine-layout-table-spanning-row'), 'A span over a column no row uses is an ordinary cell that sizes its column.');

[$blocks] = $compile($frame('<a href="/a">Sense</a>', '<tr><td>' . $inner . '</td><td>Side</td></tr><tr><td colspan="2">' . $inner . '</td></tr>'));
$assert(1 === preg_match('/<p class="(?![^"]*source-box)[^"]*">(?:(?!<\/p>).)*Sense/s', $blocks), 'A bare link beside the image shares its line.');
$assert(str_contains($blocks, 'blocks-engine-layout-table-spanning-row'), 'A last row across two used columns still spans the table.');

foreach ( array(
    ' marginwidth="0" marginheight="0"' => 'margin-top:0px;margin-right:0px;margin-bottom:0px;margin-left:0px',
    ' topmargin="4" leftmargin="12"' => 'margin-top:4px;margin-right:8px;margin-bottom:8px;margin-left:12px',
    '' => 'margin-top:8px;margin-right:8px;margin-bottom:8px;margin-left:8px',
) as $attributes => $margin ) {
    $assert(str_contains($compile('<p>Text</p>', $attributes)[1], 'body,body.editor-styles-wrapper{' . $margin . '}'), 'Page margin for <body' . $attributes . '>.');
}
echo "Framed table page geometry passed\n";
