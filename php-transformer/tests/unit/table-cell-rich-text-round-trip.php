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

// A calendar grid whose day cell links an image: the link has no text, but
// its RichText value holds the image object, so the cell round-trips.
$grid = $compile('<table aria-label="December 2026"><thead><tr><th>Mon</th><th>Tue</th></tr></thead><tbody><tr><td>1</td><td><a href="/events/opening/"><img src="/media/opening.jpg" alt="Opening night"></a></td></tr></tbody></table>');
$assert(str_contains($grid, '<!-- wp:table') && ! str_contains($grid, '<!-- wp:html'), 'A data grid whose cell links an image stays core/table.');
$assert(str_contains($grid, '<thead><tr><th>Mon</th><th>Tue</th></tr></thead>'), 'The grid keeps its header row.');
$assert(str_contains($grid, '<td><a href="/events/opening/"><img src="/media/opening.jpg" alt="Opening night"></a></td>'), 'The linked image stays in its cell.');
$assert(array() === $codes($grid), 'The grid passes block validity.');

// A comparison table whose cells mark features with an inline SVG icon: the
// icon becomes the image object RichText keeps, so the table stays native.
$plans = $compile('<table><thead><tr><th>Feature</th><th>Basic</th></tr></thead><tbody><tr><td>Export</td><td><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 6 9 17l-5-5"></path></svg></td></tr></tbody></table>');
$assert(str_contains($plans, '<!-- wp:table') && ! str_contains($plans, '<!-- wp:html'), 'A data table whose cell holds an inline SVG icon stays core/table.');
$assert(1 === preg_match('/<td>Export<\/td><td><img [^>]*src="[^"]+"[^>]*><\/td>/', $plans), 'The icon stays in its cell as an image object.');
$assert(! str_contains($plans, '<svg'), 'No raw SVG is left in the RichText cell.');
$assert(array() === $codes($plans), 'The icon table passes block validity.');

$table = static fn (string $cell): string => '<!-- wp:table --><figure class="wp-block-table"><table><tbody><tr><td>a</td><td>b</td></tr><tr><td colspan="2">' . $cell . '</td></tr></tbody></table></figure><!-- /wp:table -->';
$assert(in_array('table_cell_rich_text_loss', $codes($table('<hr>')), true), 'The validator flags a bare rule in a table cell.');
$assert(in_array('table_cell_rich_text_loss', $codes($table('<p><span></span></p>')), true), 'The validator flags textless wrappers in a table cell.');
$assert(array() === $codes($table('<hr class="rule">')), 'An attributed void element round-trips as a RichText object.');
$assert(array() === $codes($table('a<br>b <em>c</em>')), 'Text, line breaks and inline formats round-trip.');
$assert(array() === $codes($table('<div class="bg"><a href="/e/"><img src="/m.jpg" alt=""></a></div>')), 'Textless wrappers around an attributed void element round-trip.');
$assert(in_array('table_cell_rich_text_loss', $codes($table('<a href="/e/"><img></a>')), true), 'A wrapper around a bare void element, which RichText drops, is still flagged.');

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n" . $ruled . "\n");
    exit(1);
}
echo "Table cell RichText round trip passed\n";
