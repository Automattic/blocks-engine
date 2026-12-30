<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A gallery tile paints its photo through an inline `background` shorthand
// that carries the size after the slash. The tile's height comes from the
// stylesheet, so the photo must be sized by the tile (cover), not by its own
// intrinsic ratio.
$tile = static fn (string $style): string => '<li class="col"><div class="tile" style="' . $style . '"><meta itemprop="image" content="/media/tile.jpg"></div></li>';
$css = 'body{margin:0}.row{display:flex;flex-wrap:wrap;list-style:none;margin:0;padding:0}.col{width:350px;margin:0 20px}.tile{max-width:360px;height:360px}';
$cases = array(
    'shorthand cover' => array( 'background: url(&quot;/media/tile.jpg&quot;) center center / cover no-repeat;', '', 'cover', 'center center' ),
    'shorthand contain' => array( 'background: url(/media/tile.jpg) right top/contain no-repeat', '', 'contain', 'right top' ),
    'inline shorthand overrides stylesheet size' => array( 'background: url(/media/tile.jpg) center / cover', '.tile{background-size:contain}', 'cover', 'center' ),
    'later inline longhand overrides shorthand' => array( 'background: url(/media/tile.jpg) center / cover; background-size: contain', '', 'contain', 'center' ),
);

$fixtures = array();
foreach ( $cases as $name => [ $style, $extraCss, $scale, $position ] ) {
    $source = '<!doctype html><html><head><style>' . $css . $extraCss . '</style></head><body><main><ul class="row">' . $tile($style) . '</ul></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'website/index.html',
        'files' => array( 'website/index.html' => $source, 'website/media/tile.jpg' => "\xFF\xD8\xFF\xE0tile" ),
    ))->toArray();
    $markup = (string) $result['serialized_blocks'];
    $styles = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    if ( ! preg_match('/<div\b[^>]*class="([^"]*\btile\b[^"]*)"[^>]*>(?:\s|<!--.*?-->)*<figure\b[^>]*class="([^"]*)"/', $markup, $owner)
        || ! str_contains($owner[1], 'blocks-engine-background-image-host')
        || ! str_contains($owner[2], 'blocks-engine-background-image-' . $scale) ) {
        throw new RuntimeException($name . ': the tile must own a ' . $scale . '-scaled background image: ' . $markup);
    }
    if ( ! str_contains($styles, '{object-position:' . $position . '}') ) {
        throw new RuntimeException($name . ': the image must keep the shorthand position ' . $position . ': ' . $styles);
    }
    $fixtures[$name] = array( 'source' => $source, 'native' => '<style>' . $styles . '</style>' . $markup );
}

if ( in_array('--browser', $argv, true) ) {
    echo json_encode($fixtures['shorthand cover']);
} else {
    echo "Background shorthand size contract passed.\n";
}
