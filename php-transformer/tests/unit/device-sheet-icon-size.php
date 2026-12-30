<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/**
 * A button icon keeps the size each captured device's own stylesheet gives it.
 *
 * The capture limits a sheet to a device by attribute. The icon becomes an
 * image that states its size in a class of its own, so the phone's size has to
 * be stated there too, for the phone only.
 */

$sheet = static fn (string $devices, string $css): string => '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all" media="not all">' . $css . '</style>';
/** Every rule of the icon image's own class. */
$rules = static function (string $phone, string $wide, string $shared) use ($sheet): string {
    $site = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'index.html',
        'files' => array('index.html' => '<!doctype html><html lang="en"><head><title>Bakery</title><style>.badge{display:block;width:40px;height:40px;background:#a50}.row{display:flex;height:100%;align-items:center;justify-content:center}' . $shared . '</style>'
            . $sheet('mobile', $phone) . $sheet('desktop tablet', $wide)
            . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
            . '</head><body><main><h1>Fresh today</h1><a class="badge" href="/visit"><span class="row"><span class="icon"><span><svg viewBox="0 0 16 16" width="16" height="16"><path d="M4 0h8v16H4z"/></svg></span></span></span></a><p>Open daily</p></main></body></html>'),
    ))->toArray();
    if ( 1 !== preg_match('/<img[^>]*(be-inline-geometry-[a-f0-9-]+)/', (string) ($site['serialized_blocks'] ?? ''), $class) ) {
        return '';
    }
    $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $site['assets'] ?? array()));
    preg_match_all('/(?:@media[^{}]*\{)?[^{}]*' . $class[1] . '[^{}]*\{[^{}]*\}/', $css, $matches);

    return implode("\n", $matches[0]);
};
$failures = 0;
$assert = static function (bool $condition, string $message, string $css) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}. Got: {$css}\n");
    }
};

$inherit = '.icon>span,.icon svg{display:flex;width:inherit;height:inherit}';
$size = static fn (int $pixels): string => '.icon{width:' . $pixels . 'px;height:' . $pixels . 'px}';
$phoneOnly = '[^{}]*data-blocks-engine-capture-selected-document="mobile"[^{}]*';

$conditioned = $rules($size(25) . '@media screen and (min-width:0px){' . $size(20) . '}', $size(25), $inherit);
$assert(str_contains($conditioned, 'width:25px;height:25px'), 'the icon keeps its wide-screen size', $conditioned);
foreach ( array( 'width', 'height' ) as $axis ) {
    $assert(1 === preg_match('/@media screen and \(min-width:\s*0px\)\{' . $phoneOnly . '\{' . $axis . ':20px\}/', $conditioned), "a phone takes the {$axis} its sheet states in a media query", $conditioned);
}
$assert(! preg_match('/="(?:desktop|tablet)"/', $conditioned), 'devices with the same size add no rule', $conditioned);

$plain = $rules($size(20), $size(25), $inherit);
$assert(1 === preg_match('/' . $phoneOnly . '\{height:20px\}/', $plain), 'a phone takes the size its sheet states without a query', $plain);

$own = $rules('.icon svg{width:20px;height:20px}', '.icon svg{width:25px;height:25px}', '');
$assert(1 === preg_match('/' . $phoneOnly . '\{height:20px\}/', $own), 'a phone takes a size stated for the icon itself', $own);

$same = $rules($size(25), $size(25), $inherit);
$assert('' !== $same && ! str_contains($same, 'selected-document'), 'sheets that agree add no device rule', $same);

if ( 0 < $failures ) {
    exit(1);
}
echo "device-sheet-icon-size: ok\n";
