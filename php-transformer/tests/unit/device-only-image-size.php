<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A photo only phones show keeps its phone size.
 *
 * One captured document can hold a phone copy and a wide-screen copy of the
 * same markup. A wide-screen rule can match the phone copy too, although no
 * device paints it there, so the block must not state that rule's value.
 */

$sheet = static fn (string $devices, string $css): string => '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
$copy = static fn (string $marker, string $id): string => '<div data-blocks-engine-capture-device-' . $marker . '><div id="' . $id . '" class="frame"><img id="img_' . $id . '" class="fill" src="/bread.jpg" alt="' . $id . '" width="280" height="256"></div><p>Open daily</p></div>';
$markup = (string) ((new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Bakery</title><style>.fill{width:100%;height:100%;object-fit:cover}</style>'
        . $sheet('mobile', '[id^="photo_"]{width:280px;height:256px;margin:0 0 10px 0}')
        . $sheet('desktop tablet', '[id^="photo_"]{width:134px;height:134px;margin:0 0 34px 0}')
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
        . '</head><body><main><h1>Fresh today</h1>' . $copy('hide="mobile"', 'photo_wide') . $copy('only="mobile"', 'photo_phone') . '</main></body></html>'),
))->toArray()['serialized_blocks'] ?? '');

foreach ( array( 'photo_wide' => true, 'photo_phone' => false ) as $id => $stated ) {
    preg_match_all('/<!-- wp:(?:image|group) (\{[^>]*"anchor":"(?:img_)?' . $id . '".*?\}) -->/', $markup, $found);
    $blocks = implode("\n", $found[1]);
    if ( '' === $blocks || $stated !== str_contains($blocks, '34px') ) {
        fwrite(STDERR, "FAIL: {$id} must " . ($stated ? '' : 'not ') . "state the wide-screen size. Got: {$blocks}\n");
        exit(1);
    }
}

echo "device-only-image-size: ok\n";
