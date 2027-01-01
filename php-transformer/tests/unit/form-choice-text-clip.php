<?php
declare(strict_types=1);

/**
 * A choice can hold its text in an element that cuts off what the text draws
 * beyond it. The form reports that, so a provider's choice can do the same.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$choice = static fn (string $value, string $text): string => '<label><input type="checkbox" name="day" value="' . $value . '">' . $text . '</label>';
$html = '<main><form action="/visit" method="post"><fieldset><legend>Days</legend>'
    . $choice('1', '<div class="cut">Monday</div>') . $choice('2', '<div class="cut"><b>Tuesday</b></div>')
    . $choice('3', '<div class="open">Friday</div>') . $choice('4', '<div class="sometimes">Saturday</div>') . $choice('5', 'Sunday')
    . '</fieldset><label for="n"><span class="cut">Notes</span></label><textarea id="n" name="n"></textarea><button>Send</button></form></main>';
$css = 'label{display:flex}.cut{overflow:hidden;text-overflow:ellipsis}.open{overflow:visible}.sometimes{overflow:hidden}@media(min-width:900px){.sometimes{overflow:visible}}';
$controls = (new HtmlTransformer())->transform($html, array( 'source' => 'fixture', 'static_css' => $css ))->toArray()['fallbacks'][0]['controls'] ?? array();

$found = array_map(static fn (array $control): ?bool => $control['choice_text_clipped'] ?? null, $controls);
if ( array(true, true, null, null, null, null) !== array_slice($found, 0, 6) || array('Monday', 'Tuesday') !== array_slice(array_column($controls, 'label'), 0, 2) ) {
    fwrite(STDERR, 'FAIL: only text that is cut off at every width is reported, and only of a choice - ' . json_encode($controls) . PHP_EOL);
    exit(1);
}
echo "ok\n";
