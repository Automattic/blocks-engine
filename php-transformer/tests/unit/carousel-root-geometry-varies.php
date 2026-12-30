<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A slideshow's margin and height stay in the source stylesheets when they vary them.
 *
 * The generated root carries its margins inline. An inline desktop margin beats
 * the phone's own rule, and one that centres a wide box pulls a phone-sized
 * slideshow off the screen.
 */

$sheet = static fn (string $devices, string $css): string => '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
$base = '#quotes{position:relative;height:375px}#quotes .slide{position:absolute;inset:0}';
$wide = '#quotes{width:980px;margin:62px 0 33px calc(50% - 490px)}';
$phone = '#quotes{width:280px;margin:40px 0 10px 0}';
$selection = '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>';

/** @return array{style: string, css: string} The generated root's inline style and all delivered CSS. */
$compile = static function (string $head, string $inline = '') use ($base): array {
    $slides = '';
    foreach ( array( 'First', 'Second', 'Third' ) as $name ) {
        $slides .= '<div class="slide"><p>' . $name . ' guest quote.</p></div>';
    }
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Bakery</title><style>' . $base . '</style>' . $head
            . '</head><body><main><h1>Fresh today</h1><div id="quotes" class="slideshow carousel"' . ('' === $inline ? '' : ' style="' . $inline . '"') . '>'
            . '<button aria-label="Previous slide">Previous</button><div class="slides">' . $slides . '</div><button aria-label="Next slide">Next</button></div></main></body></html>'),
    ))->toArray();
    if ( 1 !== preg_match('/<div class="blocks-engine-authored-carousel [^>]*? style="([^"]*)"/', (string) $result['serialized_blocks'], $root) ) {
        fwrite(STDERR, "FAIL: the fixture must compile to an authored carousel.\n" . $result['serialized_blocks'] . "\n");
        exit(1);
    }
    return array('style' => $root[1], 'css' => implode("\n", array_column($result['assets'], 'content')));
};

$cases = array(
    'device stylesheets' => array( $sheet('mobile', $phone) . $sheet('desktop tablet', $wide) . $selection, '', false ),
    'one device adds one side' => array( $sheet('mobile desktop tablet', '#quotes{margin:62px 0 33px 0}') . $sheet('mobile', '#quotes{margin-bottom:10px}') . $selection, '', false ),
    'media query' => array( '<style>' . $wide . '@media(max-width:600px){' . $phone . '}</style>', '', false ),
    'intermediate media query' => array( '<style>' . $wide . '@media(min-width:601px) and (max-width:900px){' . $phone . '}</style>', '', false ),
    'one margin everywhere' => array( '<style>' . $wide . '</style>', '', true ),
    'devices agree' => array( $sheet('mobile', $wide) . $sheet('desktop tablet', $wide) . $selection, '', true ),
    'inline margin' => array( $sheet('mobile', $phone) . $sheet('desktop tablet', $wide) . $selection, 'margin:62px 0 33px 0', true ),
);
$failures = 0;
foreach ( $cases as $label => [ $head, $inline, $stated ] ) {
    $compiled = $compile($head, $inline);
    if ( $stated !== (1 === preg_match('/(?:^|;)margin/', $compiled['style'])) ) {
        fwrite(STDERR, "FAIL: {$label}: the root must " . ($stated ? '' : 'not ') . "state its margin inline. Got: {$compiled['style']}\n");
        ++$failures;
    }
    // Without the inline value, the source's own rules have to arrive.
    if ( ! $stated && ! str_contains($compiled['css'], '10px') ) {
        fwrite(STDERR, "FAIL: {$label}: the phone margin must stay in the delivered stylesheets.\n");
        ++$failures;
    }
}

// The stage height works the same way: the desktop's pixels would crop a taller
// phone slide, so a stage that fills its root follows the root's own rules.
$fill = '<style>#quotes .slides{position:absolute;width:100%;height:100%}</style>';
foreach ( array(
    'device heights' => array( $sheet('mobile', '#quotes{height:814px}') . $sheet('desktop tablet', '#quotes{height:375px}') . $selection, false ),
    'media height' => array( '<style>@media(max-width:600px){#quotes{height:814px}}</style>', false ),
    'one height' => array( '', true ),
) as $label => [ $head, $stated ] ) {
    $style = $compile($fill . $head)['style'];
    if ( $stated !== str_contains($style, '--blocks-engine-carousel-height:375px') || ! str_contains($style, '--blocks-engine-carousel-transition:') ) {
        fwrite(STDERR, "FAIL: {$label}: the root must " . ($stated ? '' : 'not ') . "state its stage height inline. Got: {$style}\n");
        ++$failures;
    }
}
if ( 0 < $failures ) {
    exit(1);
}

echo "carousel-root-geometry-varies: ok\n";
