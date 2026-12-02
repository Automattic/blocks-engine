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
