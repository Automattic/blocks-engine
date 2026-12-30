<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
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
$gap = $compile($cells('', '<div class="meta"> </div><div class="gap"></div>'));
$assert(! str_contains($gap, '<!-- wp:table') && str_contains($gap, '<div class="gap"></div>'), 'An empty in-flow block ends a line and keeps the table out of core/table.');
$assert(str_contains($gap, '<div class="meta"> </div>'), 'A table with any non-removable lossy element keeps even its renderless elements.');
$iconHook = $compile($cells('', '<div class="meta"> </div><i class="icon icon-check"></i>'));
$assert(str_contains($iconHook, '<!-- wp:html') && str_contains($iconHook, '<i class="icon icon-check"></i>') && str_contains($iconHook, '<div class="meta"> </div>'), 'A potential icon-font hook without captured styles keeps the original table intact.');
$lineBreak = $compile($cells('', '<div class="meta"> </div><span class="meta"><br></span>'));
$assert(str_contains($lineBreak, '<!-- wp:table') && 1 === preg_match('/<span class="meta(?: [^"]*)?"[^>]*><br><\/span>/', $lineBreak), 'A wrapper with a RichText line break survives even when a renderless sibling is dropped.');
$assert(! str_contains($lineBreak, '<div class="meta"> </div>') && array() === $codes($lineBreak), 'Only the renderless element is removed, and the table passes block validity.');
$painted = $compile($cells('.dot{display:block;width:8px;height:8px;background:#c00}', '<span class="dot"></span>'));
$assert(! str_contains($painted, '<!-- wp:table'), 'A table whose cell holds an empty painted box does not become core/table.');
$assert(str_contains($painted, '<span class="dot"></span>'), 'The painted box stays in the emitted markup.');

// Such a table keeps its own markup, so its cells answer to the source rules,
// not to paths into a Table block that was never saved (#10562).
$dotted = '<table class="t"><thead><tr><th>Size</th><th>Small</th></tr></thead><tbody><tr><th>Bath</th><td><span class="dot"></span>$60</td></tr></tbody></table>';
foreach ( array(
    'alone'                => array( $dotted, 0 ),
    'before a Table block' => array( $dotted . '<table class="t"><tr><th>Nails</th><td>$20</td></tr></table>', 1 ),
) as $case => [ $tables, $saved ] ) {
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => '<!doctype html><html><head><style>.t th,.t td{padding:10px}.dot{display:inline-block;width:12px;height:12px;background:#36c}</style></head><body><main>' . $tables . '</main></body></html>' ) ))->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $result['assets']));
    preg_match('/([^{}]*)\{padding:10px\}/', $styles, $rule);
    preg_match_all('/blocks-engine-table-[a-f0-9]+-\d+/', $rule[1] ?? '', $markers);
    $assert(str_contains($rule[1] ?? '', '.t th') && str_contains($rule[1] ?? '', '.t td'), 'A Custom HTML table ' . $case . ' keeps its own cell selectors: ' . ( $rule[1] ?? '' ));
    $assert($saved === count(array_unique($markers[0])), 'Only saved Table blocks get cell paths, ' . $case . ': ' . ( $rule[1] ?? '' ));
}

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

$mixed = $compile($cells('', '<div class="meta"> </div><span><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><path d="M0 0h24v24z"></path></svg></span>'));
$assert(str_contains($mixed, '<!-- wp:table') && ! str_contains($mixed, '<div class="meta"> </div>'), 'An empty float is dropped even in a cell that also contains an SVG.');
$assert(1 === preg_match('/<span><img [^>]*><\/span>/', $mixed) && array() === $codes($mixed), 'The SVG in the cleaned cell still materializes and round-trips.');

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
