<?php
declare(strict_types=1);

/**
 * Link tabs imported as core/tabs keep the look their source gives each
 * trigger at every width: conditional declarations stay under their condition,
 * paint keyed to a trigger's position stays on that position, only what
 * selection changes sits on the selected button, icons stay in the labels, and
 * a grid row that aligns nothing stretches its buttons.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$tabs = '';
$panels = '';
foreach ( array( 'One', 'Two', 'Three', 'Four' ) as $index => $label ) {
    $selected = 0 === $index;
    $tabs .= '<a href="#p' . $index . '" role="tab" aria-controls="p' . $index . '" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" class="pick' . ( $selected ? ' on' : '' ) . '">'
        . '<svg width="16" height="16" viewBox="0 0 16 16"><path d="M0 0h16v16H0z"/></svg>' . $label . '</a>';
    $panels .= '<section id="p' . $index . '" role="tabpanel"' . ( $selected ? '' : ' hidden' ) . '><p>' . $label . ' body</p></section>';
}
$result = ( new HtmlTransformer() )->transform('<!doctype html><html><head><style>'
    . '.row{display:grid;grid-template-columns:repeat(2,1fr);gap:8px}'
    . '.pick{display:flex;align-items:center;justify-content:center;gap:8px;padding:10px 6px;font-size:15px;border:1px solid #ccc;border-radius:9px;background:#eef}'
    . '.pick:nth-child(odd){background:#fee}'
    . '.pick.on{border:2px solid #06c}'
    . '@media(min-width:900px){.pick{justify-content:flex-start;padding:12px 16px}}'
    . '@media(max-width:700px){.pick{flex-direction:column;font-size:13px}}'
    . '</style></head><body><div class="w"><div class="row" role="tablist">' . $tabs . '</div><div>' . $panels . '</div></div></body></html>')->toArray();
$serialized = (string) ( $result['serialized_blocks'] ?? '' );
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));

$failures = array();
if ( 1 !== preg_match('/<!-- wp:tab-list \{"className":"row (blocks-engine-tab-list-[a-f0-9]+)"/', $serialized, $match) ) {
    $failures[] = 'tab list must carry a tab trigger class';
} else {
    $list = '.wp-block-tab-list.' . $match[1];
    $rules = array(
        'a row that aligns nothing stretches its buttons' => $list . '{align-items:normal}',
        'the wide look stays under its query' => '@media(min-width:900px){' . $list . ' button{justify-content:flex-start;padding:12px 16px}}',
        'the narrow look stays under its query' => '@media(max-width:700px){' . $list . ' button{font-size:13px;flex-direction:column}}',
        'positional paint stays on its positions' => $list . ' button:where(:nth-child(1),:nth-child(3)){background:#fee}',
        'only the difference selection makes is on the selected button' => $list . ' button[aria-selected="true"]{border:2px solid #06c}',
        'an editable label lays its icon out as the button does' => $list . ' button>[contenteditable]{display:inherit;',
    );
    foreach ( $rules as $reason => $rule ) {
        if ( ! str_contains($css, $rule) ) {
            $failures[] = "{$reason}: missing {$rule}";
        }
    }
}
if ( 4 !== preg_match_all('/<button type="button" role="tab"><img [^>]*>(?:One|Two|Three|Four)<\/button>/', $serialized) ) {
    $failures[] = 'every tab label must keep its icon';
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'tabs-responsive-source-look FAILED: ' . implode('; ', $failures) . PHP_EOL);
    exit(1);
}
echo "tabs-responsive-source-look: passed\n";
