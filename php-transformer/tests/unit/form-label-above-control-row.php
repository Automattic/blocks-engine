<?php
declare(strict_types=1);

/**
 * A label that precedes its input's row (`<label/><div class="row"><input/>
 * <button/></div>`) renders inside the field, so inside the row. The label
 * then carries the row's top margin, and the row's other items keep the
 * input's line instead of stretching over the label.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message, mixed $detail = null) use (&$failures): void {
    if ( $condition ) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ' - ' . json_encode($detail) . PHP_EOL);
};

$css = '*{box-sizing:border-box}body{font-size:16px;line-height:24px}.mt{margin-top:8px}.row{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px}'
    . '.label{font-size:14px;line-height:20px}.go{width:44px;height:44px}input{padding:8px 12px}';
$controls = static function (string $extra, string $form) use ($css): array {
    $result = ( new HtmlTransformer() )->transform('<style>' . $css . $extra . '</style><form>' . $form . '</form>')->toArray();
    $styles = array();
    foreach ( $result['fallbacks'][0]['presentation_graph']['controls'] ?? array() as $row ) {
        $styles[$row['index']] = array( 'label' => $row['label']['styles'] ?? array(), 'control' => $row['control']['styles'] ?? array() );
    }
    return $styles;
};
$label = '<label class="label" for="e">Email address</label>';
$row = '<div class="mt row"><input id="e" type="email" required><button class="go" type="submit" aria-label="Go">Go</button></div>';

$styles = $controls('', $label . $row);
$assert('8px' === ($styles[0]['label']['margin_block_end'] ?? null), 'the row margin sits below the label', $styles);
$assert('-8px' === ($styles[0]['label']['margin_block_start'] ?? null), 'the row margin above the label is cancelled', $styles);
$assert('2px' === ($styles[0]['label']['padding_top'] ?? null) && '2px' === ($styles[0]['label']['padding_bottom'] ?? null), 'an inline label keeps its line box', $styles);
$assert('end' === ($styles[1]['control']['align_self'] ?? null), 'a sized sibling stays on the input line', $styles);
$assert('44px' === ($styles[0]['control']['min_height'] ?? null), 'the input keeps the row height it stretched to', $styles);

$styles = $controls('.row{display:flex}', $label . $row);
$assert('8px' === ($styles[0]['label']['margin_block_end'] ?? null) && 'end' === ($styles[1]['control']['align_self'] ?? null), 'a flex row behaves the same', $styles);

$styles = $controls('.label{line-height:calc(1.25 / .875)}', $label . $row);
$assert('2px' === ($styles[0]['label']['padding_top'] ?? null), 'a unitless calc() ratio resolves as a line height', $styles);

$styles = $controls('.go{height:auto}', $label . $row);
$assert('8px' === ($styles[0]['label']['margin_block_end'] ?? null) && ! isset($styles[1]['control']['align_self']), 'an unsized sibling keeps stretching', $styles);

$untouched = static fn (array $styles): bool => ! isset($styles[0]['label']['margin_block_start']) && ! isset($styles[1]['control']['align_self']);
foreach ( array(
    'a column row' => array( '.row{display:flex;flex-direction:column}', $label . $row ),
    'a centred row' => array( '.row{align-items:center}', $label . $row ),
    'a responsive row' => array( '@media (min-width:600px){.row{display:block}}', $label . $row ),
    'a label inside the row' => array( '', '<div class="mt row">' . $label . '<input id="e" type="email"><button class="go" type="submit">Go</button></div>' ),
    'a label separated from the row' => array( '', $label . '<p>Weekly.</p>' . $row ),
    'a row that starts with the button' => array( '', $label . '<div class="mt row"><button class="go" type="submit">Go</button><input id="e" type="email"></div>' ),
) as $case => [$extra, $form] ) {
    $styles = $controls($extra, $form);
    $assert($untouched($styles), $case . ' is left alone', $styles);
}

if ( 0 !== $failures ) {
    exit(1);
}
fwrite(STDOUT, "Form label above control row passed.\n");
