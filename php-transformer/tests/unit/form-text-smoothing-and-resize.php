<?php
declare(strict_types=1);

/**
 * A provider field merges the nested elements of a source caption onto one
 * label, where an outer element's `all: initial` can win over the font
 * smoothing its text sets. The graph therefore reports the smoothing of the
 * element that paints the text, and whether a text area can be resized.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder;

$document = new DOMDocument();
$document->loadHTML(
    '<form method="post"><label for="note"><div class="reset"><p class="copy">Note</p></div></label><textarea id="note" name="note" style="resize: none"></textarea>'
    . '<label for="more">More</label><textarea id="more" name="more"></textarea>'
    . '<button type="submit"><div class="reset"><p class="copy">Send</p></div></button></form>',
    LIBXML_NOERROR | LIBXML_NOWARNING
);
$graph = (new FormPresentationGraphBuilder())->build(
    $document->getElementsByTagName('form')->item(0),
    array(),
    '.copy { color: #ffffff; -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; } .reset { all: initial; }'
);
FormPresentationGraphBuilder::assertValid($graph);
$controls = array_column($graph['controls'], null, 'index');
$smoothing = static fn (array $styles): array => array( $styles['_webkit_font_smoothing'] ?? null, $styles['_moz_osx_font_smoothing'] ?? null );
$antialiased = array( 'antialiased', 'grayscale' );

$checks = array(
    'a label reports the smoothing of its text' => $antialiased === $smoothing($controls[0]['label']['styles'] ?? array()),
    'a button reports the smoothing of its caption' => $antialiased === $smoothing($controls[2]['control']['styles'] ?? array()),
    'a text area reports that it cannot be resized' => 'none' === ($controls[0]['control']['styles']['resize'] ?? null),
    'a text area that says nothing reports nothing' => ! isset($controls[1]['control']['styles']['resize'], $controls[1]['label']['styles']['_webkit_font_smoothing']),
);
$failures = array_keys(array_filter($checks, static fn (bool $ok): bool => ! $ok));
foreach ( $failures as $failure ) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
echo count($checks) . ' checks, ' . count($failures) . " failures\n";
exit(array() === $failures ? 0 : 1);
