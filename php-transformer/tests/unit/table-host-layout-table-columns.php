<?php
declare(strict_types=1);

/**
 * A table that holds another table in a cell cannot be core/table, whose cells
 * are RichText. Without header cells or row groups it is layout: its cells
 * lower to columns and the nested table converts on its own, so a nested data
 * table stays core/table. A caption on the outer table stays as content on
 * the side it renders, with its own class. An outer table with header cells,
 * or a one-cell wrapper around a data table, keeps today's core/html.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$compile = static fn (string $body): string => (string) ((new HtmlTransformer())->transform(
    '<!doctype html><html><head><style>.hidden{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}.side{width:12px}</style></head><body><main>' . $body . '</main></body></html>',
    array()
)->toArray()['serialized_blocks'] ?? '');
$notices = '<table class="notices"><caption><span class="hidden">Notices</span></caption><thead><tr><th scope="col">Title</th><th scope="col">Date</th></tr></thead>'
    . '<tbody><tr><td><a href="/first/">First post</a></td><td>Jan 2</td></tr><tr><td><a href="/second/">Second post</a></td><td>Jan 1</td></tr></tbody></table>';

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$framed = $compile('<table class="body" cellspacing="0" cellpadding="0"><caption><span class="hidden">Notice list</span></caption><tbody><tr>'
    . '<td class="side" nowrap></td><td class="content"><div class="list">' . $notices . '</div></td><td class="side" nowrap></td></tr></tbody></table>');
$assert(! str_contains($framed, '<!-- wp:html'), 'A captioned layout table holding a data table is not core/html.');
$assert(3 === substr_count($framed, '<!-- wp:column '), 'Each cell of the layout table becomes a column.');
$assert(1 === substr_count($framed, '<!-- wp:table '), 'The nested data table becomes core/table.');
$assert(str_contains($framed, 'Notice list'), 'The outer caption text is kept.');

$classed = $compile('<table class="body"><caption class="hidden">Notice list</caption><tbody><tr><td class="side"></td><td>' . $notices . '</td></tr></tbody></table>');
$assert(1 === preg_match('/<div class="wp-block-group hidden"><!-- wp:paragraph[^>]*--><p[^>]*>Notice list<\/p>/', $classed), 'A caption that carries its own hidden class keeps it.');
$assert(strpos($classed, 'Notice list') < strpos($classed, '<!-- wp:columns'), 'A top caption stays above the columns.');
$bottom = $compile('<style>.body{caption-side:block-end}</style><table class="body"><caption>Notice list</caption><tbody><tr><td class="side"></td><td>' . $notices . '</td></tr></tbody></table>');
$assert(strpos($bottom, 'Notice list') > strpos($bottom, '<!-- /wp:columns'), 'A bottom caption stays below the columns.');

$headed = $compile('<table><thead><tr><th>Region</th><th>Note</th></tr></thead><tbody><tr><td>' . $notices . '</td><td>Side</td></tr></tbody></table>');
$assert(str_contains($headed, '<!-- wp:html'), 'An outer table with header cells keeps core/html.');

$wrapped = $compile('<table><tbody><tr><td>' . $notices . '</td></tr></tbody></table>');
$assert(str_contains($wrapped, '<!-- wp:html'), 'A one-cell wrapper around a data table keeps core/html.');

if ( $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "Table host layout table columns passed\n";
