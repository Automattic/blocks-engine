<?php
declare(strict_types=1);

/**
 * A winning shorthand resets weaker longhands on the same element. A theme's
 * `.button{border-style:solid;border-width:1px}` must not survive a more
 * specific `.stepper .button{border:none}`, and a weaker
 * `padding-inline-start:15px` must not survive an important
 * `padding-inline:min(5%,15px)`: consumers restate every fact on one rule, so
 * a surviving loser paints a box the source never shows (a submit button whose
 * caption wraps inside its narrow grid cell).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$facts = static function (string $css, string $prefix): array {
    $graph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="stepper"><button class="button" type="button">-</button><input type="number" name="quantity"><button class="button" type="button">+</button></div><div class="row"><button class="button submit" type="submit"><span>Submit</span></button></div></form>', array('static_css' => $css))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
    // The stepper's first button carries the border cases; the submit button, last, the box cases.
    $controls = $graph['controls'] ?? array();
    $control = 'border' === $prefix ? ($controls[0] ?? array()) : (end($controls) ?: array());
    return array_filter($control['control']['styles'] ?? array(), static fn (string $key): bool => str_starts_with($key, $prefix) && 'border_radius' !== $key, ARRAY_FILTER_USE_KEY);
};

$cases = array(
    'stronger shorthand resets weaker longhands' => array('.button { border-style:solid; border-width:1px; border-color:#f37321 } .stepper .button { border:none }', 'border', array('border' => 'none')),
    'stronger longhand survives a weaker shorthand' => array('.button { border:none } .stepper .button { border-style:solid }', 'border', array('border' => 'none', 'border_style' => 'solid')),
    'same-rule longhand after the shorthand wins' => array('.button { border:none; border-color:#f37321 }', 'border', array('border' => 'none', 'border_color' => '#f37321')),
    'stronger border-width resets weaker side widths' => array('.button { border-top-width:3px } .stepper .button { border-width:0 }', 'border', array('border_width' => '0')),
    'side shorthand after border:none keeps its line' => array('.button { border:none; border-bottom:1px solid rgba(0,0,0,.26) }', 'border', array('border' => 'none', 'border_bottom_width' => '1px', 'border_bottom_style' => 'solid', 'border_bottom_color' => 'rgba(0,0,0,.26)')),
    'side shorthand states its omitted parts' => array('.button { border:1px solid red } .stepper .button { border-top:none }', 'border', array('border' => '1px solid red', 'border_top_width' => 'medium', 'border_top_style' => 'none', 'border_top_color' => 'currentcolor')),
    'stronger border resets a weaker side shorthand' => array('.button { border-bottom:1px solid red } .stepper .button { border:none }', 'border', array('border' => 'none')),
    'side shorthand hidden in a variable is left out' => array('.button { --line:1px solid red; border-bottom:var(--line) }', 'border', array()),
    'important padding-inline resets weaker inline sides' => array('.submit { padding:8px 16px; padding-inline:min(5%,15px)!important } .row .submit { padding-inline-start:15px; padding-inline-end:15px; padding-block:11px }', 'padding', array('padding' => '8px 16px', 'padding_block' => '11px', 'padding_inline' => 'min(5%,15px)')),
    'stronger inline side survives a weaker padding-inline' => array('.submit { padding-inline:4px } .row .submit { padding-inline-end:15px }', 'padding', array('padding_inline' => '4px', 'padding_inline_end' => '15px')),
    'stronger padding-block resets weaker block sides' => array('.submit { padding-block-start:3px } .row .submit { padding-block:11px }', 'padding', array('padding_block' => '11px')),
    'stronger padding resets weaker logical sides' => array('.submit { padding-inline-start:15px; padding-block:2px } .row .submit { padding:6px }', 'padding', array('padding' => '6px')),
    'stronger margin-inline resets weaker inline sides' => array('.submit { margin-inline-start:9px } .row .submit { margin-inline:0 }', 'margin', array('margin_inline' => '0')),
);
$failures = 0;
foreach ($cases as $name => list($css, $prefix, $expected)) {
    $actual = $facts($css, $prefix);
    ksort($actual); ksort($expected);
    if ($actual !== $expected) {
        ++$failures;
        fwrite(STDERR, "FAIL {$name}: " . json_encode($actual) . PHP_EOL);
    }
}
if ($failures) exit(1);
echo "Shorthands reset weaker longhands.\n";
