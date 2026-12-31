<?php
declare(strict_types=1);

/**
 * An SVG that fills its box becomes an image that fills the same box. Its file
 * keeps preserveAspectRatio, so the image shows what the inline SVG shows only
 * when nothing fits the file into the box a second time.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    ''                                        => 'contain',
    ' preserveAspectRatio="xMidYMid meet"'    => 'contain',
    ' preserveAspectRatio="none"'             => 'fill',
    ' preserveAspectRatio="xMidYMid slice"'   => 'fill',
    ' preserveAspectRatio="xMinYMid meet"'    => 'fill',
);
$styles = array(
    'at every width' => '.band svg{width:100%;height:100%;position:absolute;inset:0}',
    'on a phone'     => '@media(max-width:600px){.band svg{width:100%;height:100%}}',
);
$failures = array();
foreach ( $styles as $when => $style ) {
    foreach ( $cases as $attribute => $expected ) {
        $result = ( new HtmlTransformer() )->transform(
            '<style>.card{position:relative;width:420px;height:70px}.band{position:absolute;inset:0;width:420px;height:70px}' . $style . '</style>'
            . '<main><div class="card"><div class="band"><svg' . $attribute . ' viewBox="0 0 160 60"><path d="M0 0h160v60H0z" fill="#edc"/></svg></div><h2>Title</h2></div></main>'
        )->toArray();
        $css = implode("\n", array_map(static fn (array $asset): string => 'css' === ( $asset['kind'] ?? '' ) ? (string) ( $asset['content'] ?? '' ) : '', $result['assets'] ?? array()));
        preg_match_all('/be-inline-geometry-[a-f0-9]+[^{}]*>img[^{}]*\{[^{}]*[;{]object-fit:([a-z-]+)/', $css, $fits);
        if ( array( $expected ) !== array_values(array_unique($fits[1])) ) {
            $failures[] = "$when,$attribute: expected object-fit $expected, got " . ( implode(', ', $fits[1]) ?: 'none' );
        }
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Filling SVG image keeps its aspect ratio rule: passed\n";
