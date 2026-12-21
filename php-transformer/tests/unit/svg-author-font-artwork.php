<?php
declare(strict_types=1);

/**
 * An inline SVG whose `<text>` uses a family that only exists through an author
 * `@font-face` cannot become an image (the image document cannot load the
 * font). When that is the only reason, core/image holds it and the front end
 * renders the source SVG inline (InlineSvgImageRuntime); markup that runtime
 * does not render keeps the SVG artwork block instead of core/html.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$transform = static function (string $svg): array {
    $out = ( new HtmlTransformer() )->transform(
        '<!doctype html><html><head><style>'
        . '@font-face{font-family:"Brand Serif";src:url(data:font/woff2;base64,AAAA) format("woff2")}'
        . '.logo{width:50px;height:50px;background:#333}'
        . '</style></head><body><main><h1>Logo</h1><div class="logo">' . $svg . '</div><p>Texto.</p></main></body></html>'
    )->toArray();
    $found = array();
    $walk = static function (array $blocks) use (&$walk, &$found): void {
        foreach ( $blocks as $block ) {
            $name = (string) ( $block['blockName'] ?? '' );
            if ( 'core/html' === $name || str_ends_with($name, '/svg-artwork') || 'core/image' === $name ) {
                $found[] = $block;
            }
            $walk($block['innerBlocks'] ?? array());
        }
    };
    $walk($out['blocks'] ?? array());

    return array( 'blocks' => $found, 'serialized' => (string) ( $out['serialized_blocks'] ?? '' ) );
};

// 1. Reduced footer logo: author web font is the only blocker. Core's image
// holds it; the front end renders the source SVG inline, in the page document
// that loads the font (InlineSvgImageRuntime).
$logo = $transform('<svg viewBox="0 0 50 50" xmlns="http://www.w3.org/2000/svg" role="presentation" aria-hidden="true"><text x="5" y="30" font-size="18" fill="#fff" font-family="Brand Serif">VE</text></svg>');
$block = $logo['blocks'][0] ?? array();
$inline = $block['attrs']['metadata']['blocksEngineInlineSvg'] ?? array();
$svg = (string) ( $inline['svg'] ?? '' );
$assert(1 === count($logo['blocks']) && 'core/image' === ( $block['blockName'] ?? '' ), '1: the web-font SVG becomes core/image', $logo['serialized']);
$assert(! str_contains($logo['serialized'], '<!-- wp:html') && ! str_contains($logo['serialized'], '/svg-artwork'), '2: no core/html or SVG artwork companion is emitted', $logo['serialized']);
$assert(( $inline['src'] ?? null ) === ( $block['attrs']['url'] ?? '' ) && str_contains((string) ( $inline['src'] ?? '' ), 'materialized-svg'), '3: the image keeps the source SVG for in-page rendering', $logo['serialized']);
$assert(str_contains($svg, 'font-family="Brand Serif"') && str_contains($svg, '>VE</text>'), '4: the text keeps the author font and its content', $svg);

// 1b. Reduced named logo (role="img") with shapes and web-font text, from a
// newsletter band: core/image, alt from the accessible name.
$named = $transform('<svg class="mark" viewBox="0 0 330 148" fill="none" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Brand logo"><ellipse cx="127" cy="72" rx="21" ry="23" stroke="#ffffff" stroke-width="13"></ellipse><line x1="268" y1="84" x2="268" y2="104" stroke="#ffffff" stroke-width="3.2"></line><text x="157" y="138" text-anchor="middle" fill="#ffffff" font-family="Brand Serif, sans-serif" font-weight="700" font-size="43">VE</text></svg>');
$namedBlock = $named['blocks'][0] ?? array();
$assert(1 === count($named['blocks']) && 'core/image' === ( $namedBlock['blockName'] ?? '' ) && 'Brand logo' === ( $namedBlock['attrs']['alt'] ?? '' ), '4b: a named web-font logo becomes core/image with its accessible name', $named['serialized']);
$assert(str_contains((string) ( $namedBlock['attrs']['metadata']['blocksEngineInlineSvg']['svg'] ?? '' ), '<ellipse'), '4c: the in-page SVG keeps its shapes', $named['serialized']);

// 1c. An element the in-page runtime does not render keeps the SVG artwork.
$pattern = $transform('<svg viewBox="0 0 50 50" xmlns="http://www.w3.org/2000/svg"><defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs><rect width="50" height="50" fill="url(#g)"/><text x="5" y="30" font-family="Brand Serif">VE</text></svg>');
$assert(str_ends_with((string) ( $pattern['blocks'][0]['blockName'] ?? '' ), '/svg-artwork'), '4d: a gradient web-font SVG keeps the SVG artwork block', $pattern['serialized']);

// 2. A second blocker (an external reference) still keeps the honest floor.
$external = $transform('<svg viewBox="0 0 50 50" xmlns="http://www.w3.org/2000/svg"><use href="external.svg#mark"/><text x="5" y="30" font-family="Brand Serif">VE</text></svg>');
$assert(! str_ends_with((string) ( $external['blocks'][0]['blockName'] ?? '' ), '/svg-artwork'), '5: an external reference is not admitted by the web-font exception', $external['serialized']);

// 3. Without the author font the SVG stays a native image.
$system = $transform('<svg viewBox="0 0 50 50" xmlns="http://www.w3.org/2000/svg"><text x="5" y="30" font-size="18" fill="#fff" font-family="Georgia">VE</text></svg>');
$assert('core/image' === ( $system['blocks'][0]['blockName'] ?? '' ), '6: a system-font SVG still becomes core/image', $system['serialized']);

if ( $failures > 0 ) {
    fwrite(STDERR, PHP_EOL . "svg author font artwork: {$passes} passed, {$failures} FAILED" . PHP_EOL);
    exit(1);
}
fwrite(STDOUT, "svg author font artwork: {$passes} passed" . PHP_EOL);
