<?php
declare(strict_types=1);

/**
 * A rating can show each choice as a picture and keep its text for assistive
 * technology only. The form reports both, so a provider's choice can draw the
 * picture and keep the text as its name.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $ok, string $message, mixed $detail = null) use (&$failures): void {
    if ( ! $ok ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . ' - ' . json_encode($detail) . PHP_EOL);
    }
};

$face = static fn (string $value, string $text, string $class, string $size): string => '<label for="r' . $value . '"><span class="' . $class . '">' . $text . '</span>'
    . '<input class="hidden" type="radio" id="r' . $value . '" name="rating" value="' . $value . '"><div class="face"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '"><path fill="#ffffff" d="M2 2h20v20z"/></svg></div></label>';
$html = '<main><form action="/rate" method="post"><fieldset><legend>How was it?</legend>'
    . $face('1', 'Bad', 'hidden', '33.86586414229694') . $face('2', 'Good', 'shown', '34')
    . '</fieldset><label for="n">Notes</label><textarea id="n" name="n"></textarea><button>Send</button></form></main>';
$css = '.hidden{position:absolute;width:1px;height:1px;margin:0;padding:0;overflow:hidden;clip:rect(1px,1px,1px,1px);clip-path:inset(50%);white-space:nowrap;border:0}.face{width:34px;height:34px}.shown{color:red}';
$form = (new HtmlTransformer())->transform($html, array( 'source' => 'fixture', 'static_css' => $css ))->toArray()['fallbacks'][0] ?? array();
$controls = $form['controls'] ?? array();
$rows = array_column($form['presentation_graph']['controls'] ?? array(), null, 'index');

$assert('33.8659px' === ($rows[0]['control_proxy']['glyph']['width'] ?? null), 'a picture sized by a fraction of a pixel is reported', $rows[0]['control_proxy'] ?? null);
$assert('34px' === ($rows[1]['control_proxy']['glyph']['width'] ?? null), 'a picture sized in whole pixels is reported', $rows[1]['control_proxy'] ?? null);
$assert('Bad' === ($controls[0]['label'] ?? null) && false === ($controls[0]['choice_text_visible'] ?? null), 'text kept for assistive technology is the name and is reported as not shown', $controls[0] ?? null);
$assert('Good' === ($controls[1]['label'] ?? null) && ! isset($controls[1]['choice_text_visible']), 'text the source shows is not reported as hidden', $controls[1] ?? null);
$assert(! isset($controls[2]['choice_text_visible']), 'a text field is no choice', $controls[2] ?? null);

if ( $failures > 0 ) exit(1);
echo "ok\n";
