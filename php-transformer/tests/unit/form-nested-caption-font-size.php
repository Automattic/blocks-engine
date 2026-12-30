<?php
declare(strict_types=1);

/**
 * A caption's text can sit in an element sized in `em` inside one sized in
 * pixels. The presentation graph reports one size for the whole caption, so
 * the relative size has to scale the one around it.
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

$html = '<main><form action="/contact" method="post">'
    . '<label for="a"><p class="sized"><span class="same">Same</span></p></label><input id="a" name="a">'
    . '<label for="b"><p class="sized"><span class="half">Half</span></p></label><input id="b" name="b">'
    . '<label for="c" class="own"><span class="half">Own</span></label><input id="c" name="c">'
    . '<label for="d"><span class="same">Unsized</span></label><input id="d" name="d">'
    . '<label for="e"><p class="sized"><span class="fixed">Fixed</span></p></label><input id="e" name="e">'
    . '<button><div><p class="sized"><span class="same">Send</span></p></div></button></form></main>';
$css = '.sized{font-size:17.5px}.same{font-size:1em}.half{font-size:50%}.own{font-size:2rem}.fixed{font-size:12px}'
    . '@media (max-width:600px){.sized{font-size:10px}}';
$graph = (new HtmlTransformer())->transform($html, array( 'source' => 'fixture', 'static_css' => $css ))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$rows = array_column($graph['controls'] ?? array(), null, 'index');
$size = static fn (int $index, string $role = 'label'): ?string => $rows[$index][$role]['styles']['font_size'] ?? null;
$phone = array();
foreach ( $graph['variants'] ?? array() as $variant ) $phone[$variant['index']] = $variant['style_patch']['font_size'] ?? null;

$assert('17.5px' === $size(0), 'text at 1em keeps the size of the element around it', $size(0));
$assert('8.75px' === $size(1), 'text at half size scales the element around it', $size(1));
$assert('1rem' === $size(2), 'a size on the label itself is scaled too', $size(2));
$assert('1em' === $size(3), 'a relative size with nothing sized around it stays relative', $size(3));
$assert('12px' === $size(4), 'a fixed size ignores the element around it', $size(4));
$assert('17.5px' === $size(5, 'control'), 'a button reports the size its caption is drawn at', $size(5, 'control'));
$assert('10px' === ($phone[0] ?? null) && '5px' === ($phone[1] ?? null), 'a media query on the outer element scales the same way', $phone);

if ( $failures > 0 ) exit(1);
echo "ok\n";
