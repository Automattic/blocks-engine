<?php
declare(strict_types=1);

/**
 * A headerless table whose cells hold block containers - `<div>` regions,
 * empty or not - is a layout grid. core/table cannot keep that markup as rich
 * text, so before this rule the whole table was preserved as core/html. It
 * lowers to native columns instead, one per cell, so an empty cell still
 * holds its track and a region with content keeps its id and class. A headerless table of plain text cells, and a
 * table with header cells, keep core/table.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert   = static function (bool $condition, string $label, string $detail = '') use (&$failures): void {
    if ( ! $condition ) {
        $failures[] = 'FAIL [' . $label . ']' . ('' !== $detail ? ': ' . $detail : '');
    }
};
$blocksNamed = static function (array $blocks, string $name) use (&$blocksNamed): array {
    $found = array();
    foreach ( $blocks as $block ) {
        if ( $name === ($block['blockName'] ?? '') ) {
            $found[] = $block;
        }
        $found = array_merge($found, $blocksNamed($block['innerBlocks'] ?? array(), $name));
    }
    return $found;
};

$html = <<<'HTML'
<div class="site-footer"><table border="0" cellpadding="0" cellspacing="0" class="region-columns columns-2"><tbody><tr>
<td class="first region-cell"><div class="region" id="region-left"><div class="widget"><p>Opening hours</p></div></div></td>
<td class="region-cell"><div class="region" id="region-right"></div></td>
</tr></tbody></table></div>
<table class="hours"><tbody><tr>
<td><div class="slot" id="slot-am"><p>Morning</p></div></td>
<td><div class="slot" id="slot-pm"><p>Evening</p></div></td>
</tr></tbody></table>
<table class="features"><tbody><tr>
<td>Delivery</td><td><i class="icon icon-check"></i></td>
</tr></tbody></table>
<table class="sizes"><tbody>
<tr><td>Small</td><td>Large</td></tr>
</tbody></table>
<table class="specs"><tbody>
<tr><th>Part</th><th>Note</th></tr>
<tr><td>Frame</td><td>Steel</td></tr>
</tbody></table>
HTML;

$result = ( new HtmlTransformer() )->transform($html)->toArray();
$blocks = $result['blocks'] ?? array();
$markup = (string) ($result['serialized_blocks'] ?? '');

$columns = $blocksNamed($blocks, 'core/column');
$tables  = $blocksNamed($blocks, 'core/table');
$htmlBlocks = $blocksNamed($blocks, 'core/html');
$assert(1 === count($htmlBlocks) && str_contains((string) ($htmlBlocks[0]['innerHTML'] ?? ''), 'features'), 'only the icon grid stays core/html, as before', (string) json_encode(array_map(static fn (array $block): string => substr((string) ($block['innerHTML'] ?? ''), 0, 80), $htmlBlocks)));
$assert(4 === count($columns), 'both region tables lower to one column per cell', (string) count($columns));
$assert(1 === preg_match('/<div id="slot-am" class="wp-block-group slot\b/', $markup), 'a text-only region keeps its id and class');
$assert(2 === count($tables), 'the plain-text and header tables stay core/table', (string) count($tables));
$assert(1 === preg_match('/<div id="region-left" class="wp-block-group region\b/', $markup), 'the left region keeps its id and class');
$assert(str_contains((string) ($columns[1]['attrs']['className'] ?? ''), 'region-cell'), 'the cell around the empty region keeps its column track and class', (string) json_encode($columns[1]['attrs'] ?? null));
$assert(1 === count($blocksNamed($columns[0]['innerBlocks'] ?? array(), 'core/paragraph')), 'the region text converts to a paragraph inside its column');
$assert(! preg_match('/<td[^>]*>\s*<div\b/', $markup), 'no div region is left inside a table cell');

// A fixed-layout table lowers to flex columns. Like the source table it
// must add no height of its own: Core's default Columns bottom margin is
// reset and `cellpadding="0"` replaces the UA 1px cell padding.
$fixed = ( new HtmlTransformer() )->transform(
    '<style>table.region-columns{table-layout:fixed;width:100%;margin-bottom:24px}</style>'
    . '<table border="0" cellpadding="0" cellspacing="0" class="region-columns"><tbody><tr>'
    . '<td class="region-cell"><div class="region" id="region-a"></div></td>'
    . '<td class="region-cell"><div class="region" id="region-b"></div></td>'
    . '</tr></tbody></table>'
)->toArray();
$fixedCss = implode("\n", array_map(
    static fn (array $asset): string => (string) ($asset['content'] ?? ''),
    array_values(array_filter(is_array($fixed['assets'] ?? null) ? $fixed['assets'] : array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')))
));
$fixedColumns = $blocksNamed($fixed['blocks'] ?? array(), 'core/column');
$assert(2 === count($fixedColumns), 'the fixed-layout region table lowers to columns', (string) count($fixedColumns));
$assert(str_contains($fixedCss, ':where(.wp-block-columns).blocks-engine-layout-table-columns{margin-bottom:0}'), 'flex layout-table columns reset the Core bottom margin with a single class', $fixedCss);
$assert(str_contains($fixedCss, '{margin-bottom:24px}'), 'an authored table margin is still projected', $fixedCss);
$paddingCarriers = array();
foreach ( $fixedColumns as $column ) {
    foreach ( preg_split('/\s+/', (string) ($column['attrs']['className'] ?? '')) ?: array() as $class ) {
        if ( '' !== $class && str_contains($fixedCss, '.' . $class . '{padding:0px}') ) {
            $paddingCarriers[] = $class;
        }
    }
}
$assert(2 === count($paddingCarriers), 'cellpadding="0" replaces the UA cell padding on every column', $fixedCss);

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "block cell layout table columns: ok\n";
