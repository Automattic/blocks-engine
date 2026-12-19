<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

// core/table saves each cell as RichText, which drops a bare `<hr>`. A spanned
// cell has no deprecated save to fall back on, so the editor flags the table.
$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};
$codes = static fn (string $markup): array => array_column((new Runtime())->validateBlockSerialization($markup)['findings'] ?? array(), 'code');
$compile = static fn (string $html): string => (string) ((new HtmlTransformer())->transform($html, array())->toArray()['serialized_blocks'] ?? '');

$ruled = $compile('<table><tr><td>Menu</td><td>Home</td></tr><tr><td colspan="2"><hr></td></tr></table>');
$assert(! str_contains($ruled, '<!-- wp:table'), 'A table whose spanned cell holds a bare rule does not become core/table.');
$assert(1 === preg_match('/<td colspan="2"><hr><\/td>/', $ruled), 'The rule stays in the emitted markup.');
$assert(array() === $codes($ruled), 'The emitted blocks pass block validity.');

$text = $compile('<table><tr><td>Menu</td><td>Home</td></tr><tr><td colspan="2">Footer <b>note</b></td></tr></table>');
$assert(str_contains($text, '<!-- wp:table'), 'A spanned table of text cells stays core/table.');
$assert(array() === $codes($text), 'The text table passes block validity.');

// An empty element RichText would drop that renders nothing (an empty float)
// is dropped from the cell, as the flow conversion drops it, so the table
// stays native. One that paints a box keeps the table out of core/table.
$cells = static fn (string $css, string $empty): string => '<style>.meta{float:right}' . $css . '</style><table><thead><tr><th>Title</th><th>Date</th></tr></thead><tbody>'
    . '<tr><td><div class="item"><div class="meta"><span>(2)</span></div><a href="/a/">First</a></div></td><td>Jan 2</td></tr>'
    . '<tr><td><div class="item">' . $empty . '<a href="/b/">Second</a></div></td><td>Jan 1</td></tr></tbody></table>';
$renderless = $compile($cells('', '<div class="meta"> </div>'));
$assert(str_contains($renderless, '<!-- wp:table'), 'A table whose cell holds an empty, unpainted element stays core/table.');
$assert(! str_contains($renderless, '<div class="meta"> </div>') && 1 === preg_match('/<div class="item"> ?<a href="\/b\/">Second<\/a><\/div>/', $renderless), 'The empty element is dropped and the rest of the cell is kept.');
$assert(array() === $codes($renderless), 'The table without the empty element passes block validity.');
$anchored = $compile('<p><a href="#q2">Second question</a></p>' . $cells('', '<div class="meta"><a id="q2"></a></div>'));
$assert(! str_contains($anchored, '<!-- wp:table') && str_contains($anchored, '<a id="q2"></a>'), 'An empty link target in a cell keeps the table out of core/table and stays in the markup.');
$spaced = $compile('<table><tbody><tr><td>Foo<span class="sep"> </span>Bar</td><td>Baz</td></tr></tbody></table>');
$assert(str_contains($spaced, '<!-- wp:table') && str_contains($spaced, '<td>Foo Bar</td>'), 'A dropped element that held the only space between two words leaves the space.');
foreach ( array( 'br' => '<span class="meta"><br></span>', 'gap' => '<div class="gap"></div>' ) as $kept => $breaking ) {
    $broken = $compile($cells('', $breaking));
    $assert(! str_contains($broken, '<!-- wp:table') && 1 === preg_match('/<(?:br|div class="gap[^"]*")>/', $broken), 'An empty element that ends a line (' . $kept . ') keeps the table out of core/table.');
}
$painted = $compile($cells('.dot{display:block;width:8px;height:8px;background:#c00}', '<span class="dot"></span>'));
$assert(! str_contains($painted, '<!-- wp:table'), 'A table whose cell holds an empty painted box does not become core/table.');
$assert(str_contains($painted, '<span class="dot"></span>'), 'The painted box stays in the emitted markup.');

$table = static fn (string $cell): string => '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>a</td><td>b</td></tr><tr><td colspan="2">' . $cell . '</td></tr></tbody></table></figure><!-- /wp:table -->';
$assert(in_array('table_cell_rich_text_loss', $codes($table('<hr>')), true), 'The validator flags a bare rule in a table cell.');
$assert(in_array('table_cell_rich_text_loss', $codes($table('<p><span></span></p>')), true), 'The validator flags textless wrappers in a table cell.');
$assert(array() === $codes($table('<hr class="rule">')), 'An attributed void element round-trips as a RichText object.');
$assert(array() === $codes($table('a<br>b <em>c</em>')), 'Text, line breaks and inline formats round-trip.');

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n" . $ruled . "\n");
    exit(1);
}
echo "Table cell RichText round trip passed\n";
