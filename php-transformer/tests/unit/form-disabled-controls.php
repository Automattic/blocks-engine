<?php
declare(strict_types=1);

/** A form's metadata reports which controls and choices the source disables, and which option is only a prompt. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = '<main><form method="post"><label for="n">Name</label><input id="n" name="n">'
    . '<fieldset disabled><legend>Pickup <input name="in_legend" aria-label="Day"></legend>'
    . '<label><input type="radio" name="p" value="1"> Monday</label><label><input type="radio" name="p" value="2"> Tuesday</label></fieldset>'
    . '<label for="a">Size</label><select id="a" name="a"><option value="s">Small</option><option disabled>Medium</option><optgroup label="Tall" disabled><option value="l">Large</option></optgroup></select>'
    . '<label for="b">Topic</label><select id="b" name="b"><option value="" disabled>Pick one</option><option>Sales</option></select>'
    . '<label for="c">Color</label><select id="c" name="c"><option disabled selected>Choose</option><option>Red</option></select>'
    . '<button type="submit">Send</button></form></main>';
$result = ( new HtmlTransformer() )->transform($html)->toArray();
$form = current(array_filter($result['fallbacks'], static fn (array $finding): bool => 'html_form_fallback' === ($finding['diagnostic_code'] ?? null)));
$actual = array();
foreach ( $form['controls'] ?? array() as $control ) {
    if ( ! isset($control['name']) ) {
        continue;
    }
    $actual[] = $control['name'] . ( empty($control['disabled']) ? '' : ' off' );
    foreach ( $control['options'] ?? array() as $option ) {
        $actual[] = '- ' . $option['label'] . ( empty($option['disabled']) ? '' : ' off' ) . ( empty($option['placeholder']) ? '' : ' prompt' );
    }
}
$expected = array(
    'n', 'in_legend', 'p off', 'p off',
    'a', '- Small', '- Medium off', '- Large off',
    'b', '- Pick one off prompt', '- Sales',
    'c', '- Choose off prompt', '- Red',
);
if ( $expected !== $actual ) {
    fwrite(STDERR, 'FAIL: ' . json_encode($actual) . PHP_EOL);
    exit(1);
}
echo "form disabled controls: passed\n";
