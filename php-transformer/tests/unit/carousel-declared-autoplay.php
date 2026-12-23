<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if (!$condition) $failures[] = $message;
};
$find = static function (array $blocks) use (&$find): ?array {
    foreach ($blocks as $block) {
        if (str_ends_with($block['blockName'] ?? '', '/authored-carousel')) return $block;
        $found = $find($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};
// A slider that pages by moving its slides, with icon-font arrows drawn on an
// empty child of each control.
$carousel = static function (string $settings, string $css = '.icon-left:before{content:"\e600"}.icon-right:before{content:"\e601"}') use ($find): array {
    $slides = '';
    foreach (array(1, 2, 3) as $n) {
        $slides .= '<div class="w-slide" role="group" aria-label="' . $n . ' of 3" aria-hidden="true" style="transition: all, transform 500ms; transform: translateX(-1200px); opacity: 1"><img src="/' . $n . '.jpg" alt="Slide ' . $n . '"></div>';
    }
    $html = '<!doctype html><html><head><style>.w-slide{display:inline-block;width:100%}' . $css . '</style></head><body><main>'
        . '<div class="slider w-slider" role="region" aria-label="carousel" ' . $settings . '><div class="w-slider-mask">' . $slides . '</div>'
        . '<div class="arrow-left" role="button" tabindex="0" aria-label="previous slide"><div class="icon-left"></div></div>'
        . '<div class="arrow-right" role="button" tabindex="0" aria-label="next slide"><div class="icon-right"></div></div></div></main></body></html>';
    return $find((new HtmlTransformer())->transform($html, array())->toArray()['blocks']) ?? array();
};

$declared = $carousel('data-autoplay="true" data-delay="4000" data-autoplay-limit="0"');
$assert('track' === ($declared['attrs']['presentation'] ?? null), 'the slider stays a track');
$assert(4000 === ($declared['attrs']['autoplayInterval'] ?? null), 'a track carries the declared autoplay delay');
$markup = json_encode($declared['innerContent'] ?? array(), JSON_UNESCAPED_SLASHES);
$assert(str_contains($markup, 'autoplayInterval&quot;:4000') && str_contains($markup, 'playing&quot;:true'), 'the saved runtime context starts playing');

foreach (array(
    'autoplay switched off'      => 'data-autoplay="false" data-delay="4000"',
    'a delay without autoplay'   => 'data-delay="4000"',
    'autoplay without a delay'   => 'data-autoplay="true"',
    'an unreadable delay'        => 'data-autoplay="true" data-delay="soon"',
    'autoplay that stops itself' => 'data-autoplay="true" data-delay="4000" data-autoplay-limit="3"',
) as $label => $settings) {
    $held = $carousel($settings);
    $assert(array() !== $held && 0 === ($held['attrs']['autoplayInterval'] ?? 0), $label . ' stays held');
}

$assert(str_contains($declared['attrs']['previousControlVisual'] ?? '', 'icon-left'), 'the previous control keeps the element that draws its glyph');
$assert(str_contains($declared['attrs']['nextControlVisual'] ?? '', 'icon-right'), 'the next control keeps the element that draws its glyph');
$plain = $carousel('', '');
$assert('' === ($plain['attrs']['previousControlVisual'] ?? ''), 'an empty child that paints nothing is not artwork');

if ($failures) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "Carousel declared autoplay tests passed\n";
