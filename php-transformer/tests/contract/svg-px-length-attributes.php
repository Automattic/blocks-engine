<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// An SVG `width`/`height` attribute is a CSS length, so `40px` is as valid as
// `40`. The materialized image must keep that rendered size rather than
// falling back to the (smaller) viewBox size.
$icon = '<svg viewBox="0 0 24 24" fill="currentColor" width="40px" height="40px" class="icon"><path d="M4 8h16V6H4z"></path><path d="M4 13h16v-2H4z"></path><path d="M4 18h16v-2H4z"></path></svg>';
$css = '*{box-sizing:border-box}.icon{display:inline-block;vertical-align:top;padding:6px}.bar{display:flex;justify-content:space-between}.logo{margin:0}';
$sources = array(
    'rich-text icon in a link' => '<!doctype html><html><head><style>' . $css . '</style></head><body><header class="bar"><h3 class="logo">Acme</h3><span><a href="#" aria-label="Open menu">' . $icon . '</a></span></header><main><p>Body.</p></main></body></html>',
    'standalone icon' => '<!doctype html><html><head><style>' . $css . '</style></head><body><main><div>' . $icon . '</div><p>Body.</p></main></body></html>',
);

foreach ( $sources as $label => $source ) {
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $source ) ))->toArray();
    $markup = (string) $result['serialized_blocks'];
    if ( ! preg_match('/<img\b[^>]*inline-svg-[a-f0-9]{16}\.svg[^>]*>/', $markup, $image) ) {
        throw new RuntimeException($label . ': the SVG must materialize as an image.');
    }
    if ( str_contains($image[0], 'width:24px') || str_contains($image[0], 'height:24px') || str_contains($image[0], 'width="24"') ) {
        throw new RuntimeException($label . ': a px-suffixed SVG size must not fall back to the viewBox size: ' . $image[0]);
    }
    if ( ! preg_match('/width(?::|=")40(?:px)?/', $image[0]) || ! preg_match('/height(?::|=")40(?:px)?/', $image[0]) ) {
        throw new RuntimeException($label . ': the image must keep the 40px source size: ' . $image[0]);
    }
}

// Any other CSS length keeps its unit too, so a `1em` icon follows the font
// size of its text. One authored axis leaves the other to the viewBox ratio.
// CSS that states only a limit or a conditioned size leaves the attribute as
// the resting size. Rows: SVG attributes, extra CSS, expected image sizes.
$lengths = array(
    'font-relative' => array( 'width="1em" height="1em"', '', array( 'width:1em', 'height:1em' ) ),
    'absolute unit' => array( 'width="12pt" height="12pt"', '', array( 'width:12pt', 'height:12pt' ) ),
    'width only' => array( 'width="1em"', '', array( 'width:1em' ) ),
    'height only' => array( 'height="40"', '', array( 'height:40px' ) ),
    'CSS limit' => array( 'width="1em" height="1em"', '.glyph{max-width:100%}', array( 'width:1em', 'height:1em' ) ),
    'CSS width' => array( 'width="1em" height="1em"', '.glyph{width:2em}', array( 'width:2em', 'height:1em' ) ),
    'conditioned size' => array( 'width="1em" height="1em"', '@media (max-width:600px){.glyph{width:32px;height:32px}}', array( 'width:1em', 'height:1em' ) ),
);
foreach ( $lengths as $label => [ $attributes, $extraCss, $expected ] ) {
    $svg = '<svg class="glyph" viewBox="0 0 24 24" fill="currentColor" ' . $attributes . '><path d="M15 19V5l-9 7z"/></svg>';
    $result = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<style>.back{display:inline-block;margin-bottom:40px}.glyph{display:inline-block;vertical-align:middle}' . $extraCss . '</style>'
            . '<main><a class="back" href="/blog">' . $svg . '<span>All posts</span></a><h3>Title</h3></main>',
    ) ))->toArray();
    if ( ! preg_match('/<img\b[^>]*class="[^"]*(be-inline-geometry-[a-f0-9]+)[^"]*"[^>]*>/', (string) $result['serialized_blocks'], $image) ) {
        throw new RuntimeException($label . ': the SVG must materialize as an image with a geometry carrier.');
    }
    $css = implode("\n", array_column($result['assets'], 'content'));
    $resting = preg_match('/style="([^"]*)"/', $image[0], $style) ? $style[1] : '';
    $resting .= preg_match('/(?:^|\})\s*\.' . $image[1] . '\{([^}]*)\}/m', $css, $rule) ? ';' . $rule[1] : '';
    $sizes = array_values(array_filter(explode(';', $resting), static fn (string $declaration): bool => 1 === preg_match('/^(?:width|height):/', $declaration)));
    if ( $expected !== $sizes ) {
        throw new RuntimeException($label . ': expected ' . implode(';', $expected) . ', got ' . implode(';', $sizes));
    }
}

echo "OK: SVG width/height length attributes keep their rendered size\n";
