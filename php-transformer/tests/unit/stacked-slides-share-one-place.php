<?php

declare(strict_types=1);

/**
 * Slides that all fill one place are a slideshow, even when the source
 * exposes several of them at once, and the stage keeps the source's box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$gallery = static function (callable $place, string $css = ''): string {
    $slides = '';
    foreach ( array( 'a', 'b', 'c', 'd' ) as $index => $name ) {
        $slides .= '<div data-hook="group-view" aria-hidden="' . (3 === $index ? 'true' : 'false') . '"><div><div style="' . $place($index) . '">'
            . '<div class="' . (1 === $index ? 'shown' : 'faded') . '"><div style="margin-top:135px"><img class="gallery-item" src="' . $name . '.jpg" alt="' . $name . '"></div></div></div></div></div>';
    }
    $html = '<html><head><style>div{margin:0}#frame{position:relative;margin-left:10%}@media (max-width:1900px){#frame{margin-left:15%}}.faded{opacity:0}' . $css . '</style></head><body><main><section>'
        . '<div id="frame" class="stage"><div class="gallery-scroll"><div class="gallery-scroll-inner">' . $slides . '</div></div><button aria-label="Next Item" class="next">Next</button></div></section></main></body></html>';
    $markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
    preg_match('/<!-- wp:[a-z0-9-]+\/authored-carousel (\{.*?\}) -->/', $markup, $match);

    return $markup . "\n" . ($match[1] ?? '');
};
$check = static function (bool $condition, string $message, string $markup): void {
    if ( ! $condition ) {
        fwrite(STDERR, "FAIL: {$message}\n{$markup}\n");
        exit(1);
    }
};

$stacked = $gallery(static fn (int $index): string => 'position:absolute;inset:0px auto auto 0px;width:100%');
$check(str_contains($stacked, '"presentation":"slideshow"'), 'Slides in one place are a slideshow.', $stacked);
$check(str_contains($stacked, '"initialSlide":1'), 'The slideshow opens on the slide the source shows.', $stacked);
$check(1 === preg_match('/<figure[^>]*style="[^"]*margin-top:135px/', $stacked), 'A slide keeps the margin that places its image.', $stacked);
$check(1 === preg_match('/<div [^>]*id="frame"[^>]*>/', $stacked, $frame) && ! str_contains($frame[0], 'margin'), 'A frame the source moves by width is left to the source rules.', $frame[0] ?? $stacked);

$filled = $gallery(static fn (int $index): string => 'position:absolute;inset:0px auto auto 0px;width:100%', 'main,section,.stage,.gallery-scroll{height:100%;overflow:hidden}');
$check(str_contains($filled, 'authored-carousel--positioned-stage'), 'A stage that fills its root keeps the root height although its slides are out of flow.', $filled);
$check(4 === preg_match_all('/<img[^>]*style="[^"]*height:auto/', $filled), 'An image placed inside a filling stage keeps its own height instead of filling it.', $filled);
$check(! str_contains($stacked, 'authored-carousel--positioned-stage'), 'A stage without a height of its own does not fill the root.', $stacked);

foreach ( array( 'side by side' => 'position:absolute;top:0;left:%dpx;width:380px', 'below each other' => 'position:absolute;left:0;top:%dpx;width:100%%' ) as $name => $style ) {
    $apart = $gallery(static fn (int $index): string => sprintf($style, 400 * $index));
    $check(str_contains($apart, '"presentation":"track"'), "Slides {$name} stay a track.", $apart);
}

echo "Stacked slides share one place passed.\n";
