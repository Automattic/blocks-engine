<?php
declare(strict_types=1);

/**
 * An inline background shorthand whose image is a raster `data:` URL keeps
 * its image and colour on the inline geometry carrier. The `;` in
 * `data:image/png;base64,` sits inside url(), so it does not end the
 * declaration. The carrier used to drop the whole declaration, which lost the
 * box's background colour too.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = array();
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/5+hHgAHggJ/PchI7wAAAABJRU5ErkJggg==';
$carrierCss = static function (string $background): string {
    $result = ( new HtmlTransformer() )->transform(
        '<main><div class="popup" style="background: ' . $background . ';border: 1px solid rgb(204, 204, 204);width: 310px">'
        . '<h2>Subscribe</h2><p>Get the newsletter.</p></div></main>'
    )->toArray();
    preg_match('/popup[^"]*?(be-inline-geometry-[0-9a-f]+)|(be-inline-geometry-[0-9a-f]+)[^"]*popup/', (string) ($result['serialized_blocks'] ?? ''), $match);
    $carrier = ($match[1] ?? '') ?: ($match[2] ?? '');
    foreach ( $result['assets'] ?? array() as $asset ) {
        $content = (string) ($asset['content'] ?? '');
        if ( '' !== $carrier && 'css' === ($asset['kind'] ?? '') && 1 === preg_match('/\.' . $carrier . '\{([^}]*)\}/', $content, $rule) ) {
            return $rule[1];
        }
    }
    return '';
};

foreach ( array(
    'double-quoted' => '"' . $png . '"',
    'single-quoted' => "'" . $png . "'",
    'unquoted' => $png,
) as $label => $url ) {
    $css = $carrierCss('url(' . htmlspecialchars($url, ENT_QUOTES) . ') left top repeat-x rgb(255, 255, 255)');
    $assert(str_contains($css, 'background:url(' . $url . ') left top repeat-x'), $label . ' data URL background is carried, got: ' . $css);
    $assert(str_contains($css, 'rgb(255, 255, 255)'), $label . ' data URL background keeps its colour, got: ' . $css);
}

// Control: an ordinary URL in the same shorthand was already carried.
$css = $carrierCss('url(/tile.png) left top repeat-x rgb(255, 255, 255)');
$assert(str_contains($css, 'repeat-x') && str_contains($css, 'rgb(255, 255, 255)'), 'ordinary URL background is carried, got: ' . $css);

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", array_map(static fn (string $message): string => 'FAIL: ' . $message, $failures)) . "\n");
    exit(1);
}
echo "Inline background data URL carrier tests passed\n";
