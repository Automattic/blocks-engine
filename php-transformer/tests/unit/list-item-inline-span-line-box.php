<?php
declare(strict_types=1);

/**
 * A span that sits beside block siblings in a list item is an inline box on
 * the item's own line, and the item's font and line height set that line's
 * minimum height. It converts to one plain paragraph holding an inline mark,
 * as it does in any other block parent. A group around it would be a block in
 * the span's font, which makes the line shorter (or taller) than the source's
 * and puts neighbouring inline content on lines of its own.
 *
 * list-item-inline-span-line-box-browser.mjs measures the rendered boxes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$convert = static function (string $css, string $lead) use (&$failures): string {
    $result = (new HtmlTransformer())->transform(
        '<style>body{font-size:16px;line-height:1.65}' . $css . '</style>'
        . '<ol class="stages"><li>' . $lead . '<h3>Choose a route</h3><p>Mark every stop.</p></li></ol>'
    )->toArray();
    if ( 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '') ) {
        $failures[] = 'blocks are not editor-valid: ' . $css;
    }
    return (string) $result['serialized_blocks'];
};
// The list and its item are groups; a third one would wrap a span.
$groups = static fn (string $markup): int => substr_count($markup, '<!-- wp:group ');
$mark = static fn (string $text, string $style): string => '/<p class="blocks-engine-synthetic-paragraph"><mark\b[^>]*style="[^"]*' . preg_quote($style, '/') . '[^"]*"[^>]*>' . $text . '<\/mark><\/p>/';

$inline = array(
    'a smaller span by type'   => array( '.stages span{font-size:12px}', '<span>01</span>', 'font-size:12px' ),
    'a larger span by type'    => array( '.stages span{font-size:32px}', '<span>01</span>', 'font-size:32px' ),
    'a span by class'          => array( '.index{font-size:12px}', '<span class="index">01</span>', 'font-size:12px' ),
    'a span in a plain wrapper' => array( '.stages span{font-size:12px}', '<div><span>01</span></div>', 'font-size:12px' ),
);
foreach ( $inline as $name => list($css, $lead, $style) ) {
    $markup = $convert($css, $lead);
    if ( 1 !== preg_match($mark('01', $style), $markup) || str_contains($markup, '<div class="wp-block-group blocks-engine-semantic') ) {
        $failures[] = $name . ' is not a plain paragraph with an inline mark: ' . $markup;
    }
}
$pair = $convert('.stages span{font-size:12px}', '<span>01</span> <span>02</span>');
if ( 2 !== $groups($pair) || 1 !== preg_match('/01<\/mark><\/p><!-- \/wp:paragraph --> <!-- wp:paragraph /', $pair) ) {
    $failures[] = 'two spans on one line keep the space between them: ' . $pair;
}

// These are boxes of their own at some viewport, or lie in a link or beside
// loose text, so a block still carries the author's rules for them.
$own = array(
    'a block span'                => array( '.stages span{font-size:12px;display:block}', '<span>01</span>' ),
    'an inline-block span'        => array( '.stages span{font-size:12px;display:inline-block}', '<span>01</span>' ),
    'a block span at one width'   => array( '.stages span{font-size:12px}@media(min-width:760px){.stages span{display:block}}', '<span>01</span>' ),
    'an absolute span at one width' => array( '.stages li{position:relative}.stages span{font-size:12px}@media(min-width:760px){.stages span{position:absolute;top:0}}', '<span>01</span>' ),
    'a floated span'              => array( '.stages span{font-size:12px;float:right}', '<span>01</span>' ),
    'a grid item at one width'    => array( '.stages span{font-size:12px}@media(min-width:760px){.stages li{display:grid}}', '<span>01</span>' ),
    'an icon with a label'        => array( '.stages span{font-size:12px}', '<span><svg width="10" height="10"><rect width="10" height="10"/></svg> New</span>' ),
    'a span in a link'            => array( '.stages span{font-size:12px}', '<a href="/route/"><span>01</span></a>' ),
    'a span beside loose text'    => array( '.stages span{font-size:12px}', 'Stage <span>01</span>' ),
);
foreach ( $own as $name => list($css, $lead) ) {
    $markup = $convert($css, $lead);
    if ( ! str_contains($markup, 'blocks-engine-role-semantic') ) {
        $failures[] = $name . ' lost its own box: ' . $markup;
    }
}

// A semantic time leaf retains its tag and datetime. In a grid row its
// own line box must set the height; in normal flow it stays inline.
$time = '<time datetime="2030-01-01">Opening day</time>';
$typography = '*{margin:0;padding:0;box-sizing:border-box}.stages time{font:700 36px/1 serif;color:#444;white-space:nowrap}';
$gridTime = $convert($typography . '.stages li{display:grid;gap:8px}', $time);
$flowTime = $convert($typography, $time);
$carrier = 'blocks-engine-synthetic-blockified-item';
if ( 1 !== preg_match('/<p class="[^"]*' . $carrier . '[^"]*"[^>]*><time datetime="2030-01-01">/', $gridTime)
    || ! str_contains($flowTime, '<time datetime="2030-01-01">') || str_contains($flowTime, $carrier) ) {
    $failures[] = 'Only the grid item needs a blockified carrier for the kept time element.';
}

if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "PASS: list item inline span line box\n";
