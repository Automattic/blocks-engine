<?php
/** Slides a one-at-a-time slideshow starts hidden can be reached in the block. */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$slide = static fn (string $attributes, string $quote): string => '<div ' . $attributes . '><p>' . $quote . '</p></div>';

// Slides => [CSS, position of the shown slide, `hidden` blocks left, display each waiting slide gets from CSS].
$cases = array(
    'hidden attribute' => array($slide('', 'One') . $slide('hidden', 'Two') . $slide('hidden', 'Three'), '', 0, 0, ''),
    'second is shown'  => array($slide('hidden', 'One') . $slide('', 'Two') . $slide('hidden', 'Three'), '', 1, 0, ''),
    'hidden by a rule' => array($slide('class="slide on"', 'One') . $slide('class="slide"', 'Two') . $slide('class="slide"', 'Three'), '.slide{display:none}.slide.on{display:flex}', 0, 0, 'display:flex'),
    'hidden content'   => array($slide('', 'One') . $slide('hidden', 'Two</p><p hidden>Note') . $slide('hidden', 'Three'), '', 0, 1, ''),
);

$failures = 0;
foreach ( $cases as $name => [ $slides, $css, $initial, $hidden, $display ] ) {
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><section class="slideshow"><div class="slides">' . $slides
        . '</div><button aria-label="Previous">&larr;</button><button aria-label="Next">&rarr;</button></section></body></html>';
    $out    = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $blocks = $out['serialized_blocks'];
    $styles = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $out['assets']));
    preg_match('/"initialSlide":(\d+)/', $blocks, $start);
    // The rule that shows a waiting slide is written for that slide alone.
    preg_match('/be-inline-geometry-[a-f0-9]+/', $blocks, $geometry);
    $shows = '' === $display || ( isset($geometry[0]) && 1 === preg_match('/\.' . $geometry[0] . '[^{]*\{[^}]*' . preg_quote($display, '/') . '/', $styles) );
    if ( ! str_contains($blocks, '"presentation":"slideshow"') || $initial !== (int) ($start[1] ?? -1) || $hidden !== substr_count($blocks, '"hidden":""') || ! $shows ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $name . "\n" . $blocks . "\n");
    }
}

echo 'Carousel waiting slides: ' . $failures . " failure(s)\n";
exit($failures > 0 ? 1 : 0);
