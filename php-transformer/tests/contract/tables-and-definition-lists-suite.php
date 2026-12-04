<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\TableClassificationPolicy;

$tableElement = static function (string $html): DOMElement {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $table = $document->getElementsByTagName('table')->item(0);
    if ( ! $table instanceof DOMElement ) {
        throw new RuntimeException('Fixture did not contain a table.');
    }

    return $table;
};
$tablePolicy = new TableClassificationPolicy();
$simpleDataTableClassification = $tablePolicy->classify($tableElement('<table><thead><tr><th>Name</th><th>Role</th></tr></thead><tbody><tr><td>Ada</td><td>Engineer</td></tr></tbody></table>'));
$assert(TableClassificationPolicy::DATA === ($simpleDataTableClassification['classification'] ?? null), 'table classifier identifies simple header tables as data tables');
$assert(true === ($simpleDataTableClassification['representable'] ?? null), 'table classifier marks simple data tables representable');
$assert(array(2, 2) === ($simpleDataTableClassification['signals']['column_counts'] ?? null), 'table classifier exposes direct-row column counts');
$layoutTableClassification = $tablePolicy->classify($tableElement('<table><tr><td>Legacy layout copy</td></tr></table>'));
$assert(TableClassificationPolicy::LAYOUT_SIMPLE === ($layoutTableClassification['classification'] ?? null), 'table classifier identifies rectangular tables without data semantics as simple layout tables');
$nestedTableClassification = $tablePolicy->classify($tableElement('<table><tr><td>Outer<table><tr><td>Inner</td></tr></table></td></tr></table>'));
$assert(TableClassificationPolicy::COMPLEX_NESTED === ($nestedTableClassification['classification'] ?? null), 'table classifier identifies descendant tables as complex nested');
$assert(false === ($nestedTableClassification['representable'] ?? null), 'table classifier marks descendant tables not representable as native tables');
$assert(array(1) === ($nestedTableClassification['signals']['column_counts'] ?? null), 'table classifier scopes row signals to the current table before nested fallback');
$spanningTableClassification = $tablePolicy->classify($tableElement('<table><tr><td colspan="2">Merged</td></tr><tr><td>A</td><td>B</td></tr></table>'));
$assert(true === ($spanningTableClassification['representable'] ?? null), 'table classifier marks colspan tables representable as native tables');
$assert(true === ($spanningTableClassification['signals']['has_colspan'] ?? null), 'table classifier exposes colspan signal');

$simpleDataTableResult = ( new HtmlTransformer() )->transform('<table><thead><tr><th>Name</th><th>Role</th></tr></thead><tbody><tr><td>Ada</td><td>Engineer</td></tr></tbody></table>')->toArray();
$assert('core/table' === ($simpleDataTableResult['blocks'][0]['blockName'] ?? null), 'simple data table converts to native core/table');
$assert(str_contains((string) ($simpleDataTableResult['serialized_blocks'] ?? ''), '<!-- wp:table'), 'simple data table serializes native table markup');
$assert(false === ($simpleDataTableResult['blocks'][0]['attrs']['hasFixedLayout'] ?? null) && str_contains((string) ($simpleDataTableResult['serialized_blocks'] ?? ''), '<table>') && ! str_contains((string) ($simpleDataTableResult['serialized_blocks'] ?? ''), 'has-fixed-layout'), 'source-auto tables retain native automatic column sizing');
$fixedSourceTableResult = ( new HtmlTransformer() )->transform('<style>table{table-layout:fixed}</style><table><tbody><tr><td>Fixed</td><td>Columns</td></tr></tbody></table>')->toArray();
$assert(true === ($fixedSourceTableResult['blocks'][0]['attrs']['hasFixedLayout'] ?? null) && str_contains((string) ($fixedSourceTableResult['serialized_blocks'] ?? ''), '<table class="has-fixed-layout">'), 'explicit source fixed table layout retains native fixed layout');
$styledTableResult = ( new HtmlTransformer() )->transform('<style>.services-table td.feature{width:40%;color:#123}.services-table tbody tr:last-child td:first-child{padding:12px}.services-table td.feature:hover{color:#456}.team-table th.role{font-weight:700}.multi-body tbody:nth-child(2) td{background:#eee}</style><table class="services-table"><tbody><tr><td>Label</td><td class="feature">Value</td></tr><tr><td>Last</td><td>Row</td></tr></tbody></table><table class="team-table"><thead><tr><th>Name</th><th class="role">Role</th></tr></thead></table><table class="multi-body"><tbody><tr><td>First</td></tr></tbody><tbody><tr><td>Second</td></tr></tbody></table>')->toArray();
$styledTableMarkup = (string) ($styledTableResult['serialized_blocks'] ?? '');
$styledTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $styledTableResult['assets'] ?? array()));
$assert(3 === count(array_filter($styledTableResult['blocks'] ?? array(), static fn (array $block): bool => 'core/table' === ($block['blockName'] ?? ''))), 'class-addressed native tables remain core/table blocks');
$assert(3 === count(array_filter($styledTableResult['blocks'] ?? array(), static fn (array $block): bool => str_contains((string) ($block['attrs']['className'] ?? ''), 'blocks-engine-table-'))) && ! str_contains($styledTableMarkup, '<td class=') && ! str_contains($styledTableMarkup, '<th class='), 'native table wrappers carry isolated projection markers without unsupported cell classes');
$assert(str_contains($styledTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(2)') && str_contains($styledTableCss, '>table>thead>tr:nth-child(1)>th:nth-child(2)'), 'cell-owned author selectors project to exact native table structure');
$assert(str_contains($styledTableCss, ':hover{color:#456}') && 1 === preg_match('/>table>tbody>tr:nth-child\(2\)>td:nth-child\(1\)(?::not\([^)]*\))*\{padding:12px\}/', $styledTableCss), 'projected table selectors retain pseudo-state and lift ancestor-scoped cell rules onto the same structural baseline');
$assert(str_contains($styledTableCss, '>table>tbody>tr:nth-child(2)>td:nth-child(1)') && str_contains($styledTableCss, '{background:#eee}'), 'section-position selectors retain the matched source rows when native table bodies merge');
$assert(3 === count(array_unique(array_map(static fn (array $block): string => (string) ($block['attrs']['className'] ?? ''), $styledTableResult['blocks'] ?? array()))), 'table projection markers isolate same-shaped native tables');
$assert('pass' === ($styledTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'structurally projected native tables remain editor-valid');
$inlineWidthTableResult = ( new HtmlTransformer() )->transform('<table class="layout-table"><tbody><tr><td style="width:27.5%">Left</td><td style="width:45%;color:red;vertical-align:top;font-size:10px">Center</td><td style="width:27.5%">Right</td></tr></tbody></table>')->toArray();
$inlineWidthTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $inlineWidthTableResult['assets'] ?? array()));
$assert('core/table' === ($inlineWidthTableResult['blocks'][0]['blockName'] ?? null), 'layout tables with authored cell widths remain editable native tables');
$assert(str_contains($inlineWidthTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(1){width:27.5%!important}') && str_contains($inlineWidthTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(2){width:45%!important'), 'native table geometry CSS preserves authored cell proportions');
$assert(str_contains($inlineWidthTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(2){width:45%!important;color:red!important;font-size:10px!important;vertical-align:top!important}'), 'native table cells keep the rest of their inline presentation (#4037)');
$assert('pass' === ($inlineWidthTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'inline-width native tables remain editor-valid');
$paddedTableResult = ( new HtmlTransformer() )->transform('<table><tbody><tr><td style="width:50%;padding:0 15px"><div style="text-align:center"><img src="centered.jpg" alt="Centered" style="width:auto;max-width:100%"></div></td><td style="width:50%;padding:0 15px">Copy</td></tr></tbody></table>')->toArray();
$paddedTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $paddedTableResult['assets'] ?? array()));
$assert('core/group' === ($paddedTableResult['blocks'][0]['blockName'] ?? null) && 'core/columns' === ($paddedTableResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) && str_contains($paddedTableCss, 'width:50% !important') && str_contains((string) ($paddedTableResult['serialized_blocks'] ?? ''), 'padding-right:15px'), 'image-and-copy layout tables lower to native columns with a shared table sizing owner while preserving authored cell geometry');
$assert('pass' === ($paddedTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'padded native image columns remain editor-valid');
$legacyMediaTableResult = ( new HtmlTransformer() )->transform('<table class="portfolio-row"><tbody><tr><td style="width:50%;text-align:right"><img src="dsc-9062.jpg" alt="Portrait" style="width:466"></td><td style="width:50%"><h2>Portfolio</h2><p>Selected work.</p></td></tr></tbody></table>')->toArray();
$legacyMediaTableMarkup = (string) ($legacyMediaTableResult['serialized_blocks'] ?? '');
$legacyMediaTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $legacyMediaTableResult['assets'] ?? array()));
$legacyMediaTableColumns = $legacyMediaTableResult['blocks'][0]['innerBlocks'][0]['innerBlocks'] ?? array();
$assert('core/group' === ($legacyMediaTableResult['blocks'][0]['blockName'] ?? null) && 'core/columns' === ($legacyMediaTableResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) && 2 === count($legacyMediaTableColumns) && 'core/column' === ($legacyMediaTableColumns[0]['blockName'] ?? null) && 'core/image' === ($legacyMediaTableColumns[0]['innerBlocks'][0]['blockName'] ?? null) && 'core/column' === ($legacyMediaTableColumns[1]['blockName'] ?? null) && 'core/heading' === ($legacyMediaTableColumns[1]['innerBlocks'][0]['blockName'] ?? null) && 'core/paragraph' === ($legacyMediaTableColumns[1]['innerBlocks'][1]['blockName'] ?? null) && str_contains($legacyMediaTableMarkup, '<!-- wp:columns'), 'legacy image table layouts retain a real core/columns row rather than folding it into a layout-shell wrapper');
$assert(! str_contains($legacyMediaTableMarkup, '<!-- wp:table') && ! str_contains($legacyMediaTableMarkup, '<!-- wp:html') && str_contains($legacyMediaTableMarkup, 'width:466px') && str_contains($legacyMediaTableCss, 'text-align:right') && str_contains($legacyMediaTableCss, 'width:466px !important'), 'legacy image table lowering removes opaque table HTML while preserving aligned valid image geometry');
$assert('pass' === ($legacyMediaTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'legacy image table columns remain Gutenberg-valid');
$multiRowMediaTableResult = ( new HtmlTransformer() )->transform('<table><tbody><tr><td><img src="one.jpg" alt="One"></td><td><h2>One</h2></td></tr><tr><td><img src="two.jpg" alt="Two"></td><td><p>Two</p></td></tr></tbody></table>')->toArray();
$assert('core/group' === ($multiRowMediaTableResult['blocks'][0]['blockName'] ?? null) && 2 === count($multiRowMediaTableResult['blocks'][0]['innerBlocks'] ?? array()) && array() === ($multiRowMediaTableResult['fallbacks'] ?? array()) && 'pass' === ($multiRowMediaTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'repeated legacy image rows retain their row topology as native Columns without fallbacks');
$maxWidthImageResult = ( new HtmlTransformer() )->transform('<img src="centered.jpg" alt="Centered" style="width:auto;max-width:100%">')->toArray();
$maxWidthImageMarkup = (string) ($maxWidthImageResult['serialized_blocks'] ?? '');
$maxWidthImageCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $maxWidthImageResult['assets'] ?? array()));
$assert(! str_contains($maxWidthImageMarkup, 'style="max-width:100%"'), 'native image save markup omits unsupported max-width block support');
$assert(str_contains($maxWidthImageCss, 'max-width:100%'), 'native image max-width remains in its generated geometry carrier');
$assert('pass' === ($maxWidthImageResult['source_reports']['wp_block_validity']['status'] ?? ''), 'max-width native image remains editor-valid');
$nestedTableResult = ( new HtmlTransformer() )->transform('<table><tr><td>Outer<table><tr><td>Inner</td></tr></table></td></tr></table>')->toArray();
$assert('core/columns' === ($nestedTableResult['blocks'][0]['blockName'] ?? null), 'nested single-row layout table lowers to responsive columns');
$assert(! str_contains((string) ($nestedTableResult['serialized_blocks'] ?? ''), '<!-- wp:html') && str_contains((string) ($nestedTableResult['serialized_blocks'] ?? ''), 'Outer') && str_contains((string) ($nestedTableResult['serialized_blocks'] ?? ''), 'Inner'), 'nested layout table lowering preserves content without an HTML fallback');
$nestedLayoutTableSource = '<table class="layout"><tbody><tr><td style="width:30%"><a href="/quote"><img src="quote.jpg" alt="Quote"></a></td><td style="width:70%"><table><tbody><tr><td style="width:20%"><img src="mark.jpg" alt="Mark"></td><td style="width:80%"><p>Layout copy</p></td></tr></tbody></table></td></tr></tbody></table>';
$nestedLayoutTableResult = ( new HtmlTransformer() )->transform($nestedLayoutTableSource)->toArray();
$nestedLayoutTableMarkup = (string) ($nestedLayoutTableResult['serialized_blocks'] ?? '');
$nestedLayoutTableLinkedMedia = $nestedLayoutTableResult['blocks'][0]['innerBlocks'][0]['innerBlocks'][0] ?? array();
$assert(TableClassificationPolicy::COMPLEX_NESTED === ($tablePolicy->classify($tableElement($nestedLayoutTableSource))['classification'] ?? null) && $tablePolicy->isNestedLayoutTable($tableElement($nestedLayoutTableSource)), 'nested single-row headerless tables are recognized as layout columns');
$assert('core/columns' === ($nestedLayoutTableResult['blocks'][0]['blockName'] ?? null) && 2 === count($nestedLayoutTableResult['blocks'][0]['innerBlocks'] ?? array()) && 'core/columns' === ($nestedLayoutTableResult['blocks'][0]['innerBlocks'][1]['innerBlocks'][0]['blockName'] ?? null), 'nested layout tables lower to responsive native column blocks');
$assert('30%' === ($nestedLayoutTableResult['blocks'][0]['innerBlocks'][0]['attrs']['width'] ?? null) && '70%' === ($nestedLayoutTableResult['blocks'][0]['innerBlocks'][1]['attrs']['width'] ?? null) && str_contains((string) ($nestedLayoutTableResult['serialized_blocks'] ?? ''), 'flex-basis:30%') && str_contains((string) ($nestedLayoutTableResult['serialized_blocks'] ?? ''), 'flex-basis:70%'), 'layout table cell percentages become rendered core/column widths');

$percentLayoutTable = ( new HtmlTransformer() )->transform('<table class="wsite-multicol-table"><tr><td style="width:18.5%">Left</td><td style="width:63%">Center</td><td style="width:18.5%">Right</td></tr></table>')->toArray();
$percentLayoutTableBlock = $percentLayoutTable['blocks'][0] ?? array();
$assert('core/columns' === ($percentLayoutTableBlock['blockName'] ?? null) && 3 === count($percentLayoutTableBlock['innerBlocks'] ?? array()), 'percent-width layout tables become core/columns');
$assert('18.5%' === ($percentLayoutTableBlock['innerBlocks'][0]['attrs']['width'] ?? null) && '63%' === ($percentLayoutTableBlock['innerBlocks'][1]['attrs']['width'] ?? null) && '18.5%' === ($percentLayoutTableBlock['innerBlocks'][2]['attrs']['width'] ?? null), 'percent-width layout tables preserve cell percentages as column widths');
$percentLayoutTableCss = implode("\n", array_column($percentLayoutTable['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($percentLayoutTable['serialized_blocks'] ?? ''), 'blocks-engine-layout-table-table') && str_contains($percentLayoutTableCss, '{display:table;margin:0}') && str_contains($percentLayoutTableCss, '{display:table-cell;box-sizing:content-box;word-break:normal;overflow-wrap:normal}'), 'auto layout-table columns retain native table tracks and content-box cell sizing');
$assert('core/table' === (( new HtmlTransformer() )->transform('<table><tr><td>A</td><td>B</td></tr></table>')->toArray()['blocks'][0]['blockName'] ?? null), 'headerless tables without cell percentages remain data tables');
$assert(! str_contains($nestedLayoutTableMarkup, '<!-- wp:html') && 'core/image' === ($nestedLayoutTableLinkedMedia['blockName'] ?? null) && '/quote' === ($nestedLayoutTableLinkedMedia['attrs']['href'] ?? null) && str_contains($nestedLayoutTableMarkup, 'src="mark.jpg"') && str_contains($nestedLayoutTableMarkup, 'Layout copy'), 'nested layout table lowering preserves native linked images and content order without HTML fallback');
$assert('pass' === ($nestedLayoutTableResult['source_reports']['wp_block_validity']['status'] ?? null), 'nested layout table columns remain Gutenberg-valid');
$nestedDataTableResult = ( new HtmlTransformer() )->transform('<table><tr><td><table><thead><tr><th>Name</th></tr></thead><tbody><tr><td>Ada</td></tr></tbody></table></td></tr></table>')->toArray();
$assert('core/html' === ($nestedDataTableResult['blocks'][0]['blockName'] ?? null), 'nested data tables retain conservative HTML fallback');
$metadataTableSource = '<table><tbody><tr><td colspan="2"><b>report.pdf</b></td></tr>'
    . '<tr style="display: none;"><td>File Size: </td><td>1013 kb</td></tr>'
    . '<tr style="display: none;"><td>File Type: </td><td>pdf</td></tr></tbody></table>';
$metadataTableResult = ( new HtmlTransformer() )->transform($metadataTableSource)->toArray();
$metadataTableMarkup = (string) ($metadataTableResult['serialized_blocks'] ?? '');
$metadataTableCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $metadataTableResult['assets'] ?? array()));
$assert($tablePolicy->isMetadataLayoutTable($tableElement($metadataTableSource)), 'a caption table whose only visible row spans the full width is not tabular data');
$assert(! str_contains($metadataTableMarkup, '<!-- wp:html') && ! str_contains($metadataTableMarkup, '<!-- wp:table') && str_contains($metadataTableMarkup, 'report.pdf'), 'a caption table lowers to native blocks instead of preserved table HTML');
$assert(1 === preg_match('/\.([a-z0-9-]*be-inline-geometry-[a-f0-9]+)\{[^}]*display:none[^}]*\}/i', $metadataTableCss), 'metadata rows the source hid stay hidden after lowering');
$assert('pass' === ($metadataTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'a lowered caption table stays editor-valid');
// A page header laid out as a table: every row is one cell that spans the
// declared grid, so no cell ever shares a row with another. The colspan is the
// only thing that made it a "spanning" table; the cell count per row is one.
$stackedHeaderTableSource = '<table class="header"><tbody><tr><td colspan="4"><h1>Site Name</h1><p>Tagline here<span>|</span></p></td></tr>'
    . '<tr><td colspan="4"><div><a href="/blog/">blog</a> <a href="/video/">video</a></div></td></tr></tbody></table>';
$stackedHeaderTableResult = ( new HtmlTransformer() )->transform($stackedHeaderTableSource)->toArray();
$stackedHeaderTableMarkup = (string) ($stackedHeaderTableResult['serialized_blocks'] ?? '');
$assert($tablePolicy->isMetadataLayoutTable($tableElement($stackedHeaderTableSource)), 'a table whose every row is one cell spanning the declared grid is not tabular data');
$assert(! str_contains($stackedHeaderTableMarkup, '<!-- wp:html') && ! str_contains($stackedHeaderTableMarkup, '<!-- wp:table') && str_contains($stackedHeaderTableMarkup, '<!-- wp:heading') && str_contains($stackedHeaderTableMarkup, 'Tagline here') && str_contains($stackedHeaderTableMarkup, 'href="/video/"'), 'a stacked single-cell header table lowers to native blocks in source order');
$assert('pass' === ($stackedHeaderTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'a lowered stacked header table stays editor-valid');
$assert(! $tablePolicy->isMetadataLayoutTable($tableElement('<table><tr><td>One</td></tr><tr><td>Two</td></tr></table>')), 'a one-column table without colspan is left to data-table classification');
$assert('core/table' === (( new HtmlTransformer() )->transform('<table><tr><td>One</td></tr><tr><td>Two</td></tr></table>')->toArray()['blocks'][0]['blockName'] ?? null), 'a one-column table without colspan still becomes core/table');

$metadataDefinitionList = ( new HtmlTransformer() )->transform(
    '<style>.facts{display:grid;grid-template-columns:8rem 1fr;gap:8px 18px}</style><dl class="facts"><dt>Office</dt><dd>North Hall</dd><dt>Hours</dt><dd>Weekdays</dd></dl>'
)->toArray();
$metadataDefinitionListMarkup = (string) ($metadataDefinitionList['serialized_blocks'] ?? '');
$metadataDefinitionListBlock = $metadataDefinitionList['blocks'][0] ?? array();
$assert('custom/description-list' === ($metadataDefinitionListBlock['blockName'] ?? null), 'direct definition lists use the semantic companion block');
$assert(str_contains($metadataDefinitionListMarkup, '<dl class="facts"><dt>Office</dt><dd>North Hall</dd>'), 'definition-list markup retains source dl, dt, and dd semantics');
$assert('pass' === ($metadataDefinitionList['source_reports']['wp_block_validity']['status'] ?? ''), 'description-list block emits editor-valid static markup');

$repeatedMetadataRows = ( new HtmlTransformer() )->transform(
    '<style>.record{display:grid;grid-template-columns:7rem 1fr;gap:6px 12px}</style><section><div class="record"><strong>Role</strong><span>Coordinator</span></div><div class="record"><strong>Location</strong><span>Remote</span></div></section>'
)->toArray();
$repeatedMetadataMarkup = (string) ($repeatedMetadataRows['serialized_blocks'] ?? '');
$assert(str_contains($repeatedMetadataMarkup, 'record') && ! str_contains($repeatedMetadataMarkup, 'is-layout-grid'), 'repeated visually labelled rows preserve their stylesheet-owned grids');
$assert(! str_contains($repeatedMetadataMarkup, '<strong>Role</strong> Coordinator'), 'repeated metadata rows do not flatten labels and values into prose');

$ordinaryDefinitionList = ( new HtmlTransformer() )->transform('<dl><dt>First topic</dt><dd>A full explanatory paragraph.</dd><dt>Second topic</dt><dd>Another explanatory paragraph.</dd></dl>')->toArray();
$assert('custom/description-list' === ($ordinaryDefinitionList['blocks'][0]['blockName'] ?? null), 'ordinary direct definition lists retain semantic markup');
$ordinaryProseRows = ( new HtmlTransformer() )->transform('<section><div style="display:grid;grid-template-columns:1fr 1fr"><p>First paragraph.</p><p>Second paragraph.</p></div><div style="display:grid;grid-template-columns:1fr 1fr"><p>Third paragraph.</p><p>Fourth paragraph.</p></div></section>')->toArray();
$assert(0 === substr_count((string) ($ordinaryProseRows['serialized_blocks'] ?? ''), 'margin-top:0;margin-bottom:0'), 'ordinary grid prose is not misclassified as metadata rows');
$horizontalFlexDefinitionList = ( new HtmlTransformer() )->transform('<style>.terms{display:flex;flex-direction:row;gap:1rem}</style><dl class="terms"><dt>One</dt><dd>First</dd><dt>Two</dt><dd>Second</dd></dl>')->toArray();
$assert('custom/description-list' === ($horizontalFlexDefinitionList['blocks'][0]['blockName'] ?? null), 'direct flex definition lists retain semantic markup');
$wrappingFlexDefinitionList = ( new HtmlTransformer() )->transform('<style>.terms{display:flex;flex-wrap:wrap;column-gap:18px;row-gap:8px}</style><dl class="terms"><dt>One</dt><dd>First</dd><dt>Two</dt><dd>Second</dd></dl>')->toArray();
$wrappingFlexMarkup = (string) ($wrappingFlexDefinitionList['serialized_blocks'] ?? '');
$assert('custom/description-list' === ($wrappingFlexDefinitionList['blocks'][0]['blockName'] ?? null), 'wrapping direct definition lists retain semantic markup');
$assert(str_contains($wrappingFlexMarkup, '<dl class="terms">') && ! str_contains($wrappingFlexMarkup, 'is-layout-flex'), 'wrapping definition lists preserve stylesheet classes without Gutenberg layout classes');

$legacyFrontPageSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html'    => '<main><h1>Home</h1></main>',
            'about-us.html' => '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd"><HTML><HEAD><META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=windows-1252"><TITLE>About Us</TITLE></HEAD><BODY BGCOLOR="#FFFFFF" TEXT="#003366"><CENTER><TABLE BORDER="0" WIDTH="600"><TR><TD><CENTER><FONT FACE="Times New Roman" SIZE="6"><B>About Hank\'s Tool Rental</B></FONT></CENTER><FONT FACE="Arial" SIZE="2">Family owned since 1987.<BR>We answer the phone.</FONT></TD></TR></TABLE></CENTER></BODY></HTML>',
        ),
    )
)->toArray();
$legacyPlanPage = null;
foreach ( $legacyFrontPageSite['source_reports']['wordpress_site_plan']['pages'] ?? array() as $planPage ) {
    if ( 'about-us.html' === ($planPage['source_path'] ?? '') ) {
        $legacyPlanPage = $planPage;
    }
}
$legacyBlockMarkup = (string) ($legacyPlanPage['canonical_block_markup'] ?? '');
$assert('' !== trim($legacyBlockMarkup), 'legacy HTML 4 FrontPage-era documents produce non-empty materialization block markup');
$assert(str_contains($legacyBlockMarkup, 'About Hank&#039;s Tool Rental'), 'legacy HTML 4 FrontPage-era table/font/center content is preserved');
$assert(str_contains($legacyBlockMarkup, '"contentSize":"600px","justifyContent":"center"') && str_contains($legacyBlockMarkup, '"padding":{"top":"3px","right":"3px","bottom":"3px","left":"3px"}') && ! str_contains($legacyBlockMarkup, '<!-- wp:table') && ! str_contains($legacyBlockMarkup, '<!-- wp:html'), 'legacy HTML 4 centered layout tables lower to a centered constrained group sized to the table box, with cell spacing and padding inset on the inner box');

$legacyInline = ( new HtmlTransformer() )->transform('<CENTER><FONT FACE="Arial" SIZE="2">Visible legacy inline copy</FONT></CENTER>')->toArray();
$assert(str_contains((string) ($legacyInline['serialized_blocks'] ?? ''), 'Visible legacy inline copy'), 'center/font-only legacy fragments preserve visible text');
$assert(str_contains((string) ($legacyInline['serialized_blocks'] ?? ''), '<!-- wp:paragraph'), 'center/font-only legacy fragments convert to semantic paragraph blocks');

fwrite(STDOUT, "tables-and-definition-lists contract passed.\n");
