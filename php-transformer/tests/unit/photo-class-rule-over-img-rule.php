<?php
declare(strict_types=1);

/**
 * `.slides img{opacity:0}` hides every slide and `.slides .shown{opacity:1}`
 * shows one. The class sits on the photo's figure after import, so both rules
 * must meet on one element, at their authored weights (#10517).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\NativeImageLeafPresentation;

$ours = ':where(.blocks-engine-synthetic-image-figure)';
$leaf = ':not(.be-c-0):not(.be-c-0):where(.blocks-engine-synthetic-image-figure > img,.blocks-engine-synthetic-image-figure > a > img)';
$paintedOnPhoto = static fn (string $paint, string $figure = '.slides .shown'): string => $figure . '.wp-block-image' . $ours . '{' . strtok($paint, ':') . ':unset}'
    . ':where(' . $figure . '.wp-block-image > img)' . $leaf . ',:where(' . $figure . '.wp-block-image > a > img)' . $leaf . '{' . $paint . '}';
foreach ( array(
    '.slides .shown.wp-block-image > img'                => '.slides .shown.wp-block-image',
    '.slides .shown.wp-block-image > a > img:hover'      => '.slides .shown.wp-block-image:hover',
    '#item .shown.wp-block-image > a:not(be-t-0) > img'  => '#item .shown.wp-block-image:has(> a:not(be-t-0))',
    '.slides a > img'                                    => null,
) as $leaf => $figure ) {
    if ( $figure !== NativeImageLeafPresentation::figureSelector($leaf) ) {
        throw new RuntimeException('figure of ' . $leaf . ': ' . NativeImageLeafPresentation::figureSelector($leaf));
    }
}
foreach ( array(
    'the shown slide of a gallery'    => array( '.slides img{opacity:0}.slides .shown{opacity:1}', $paintedOnPhoto('opacity:1'), true ),
    'a slide hidden by visibility'    => array( '.slides img{visibility:hidden}.slides .shown{visibility:visible}', $paintedOnPhoto('visibility:visible'), true ),
    'a slide shown from a breakpoint' => array( '.slides img{opacity:0}@media(min-width:600px){.slides .shown{opacity:.5}}', $paintedOnPhoto('opacity:.5'), true ),
    'a child rule keeps its weight'   => array( '.slides > img{opacity:0}.slides > .shown{opacity:1}', '> img):not(be-t-0):not(.be-c-0){opacity:0}', true ),
    'positioned slides'               => array( '.slides{position:relative;height:300px}.slides img{position:absolute;opacity:0}.slides .shown{opacity:1}', '.slides :where(figure):not(be-t-0):where(.wp-block-image){position:absolute;opacity:0}', true ),
    'a slide hidden on hover'         => array( '.slides img{opacity:.6}.slides .shown:hover{opacity:0}', '.slides .shown.wp-block-image:hover' . $ours . '{opacity:unset}', true ),
    'an inline value on any photo'    => array( '.slides img{opacity:1}.slides .shown{opacity:0}', ':unset', false, ' style="opacity:.5"' ),
    'a wrapper that is the figure'    => array( '.slides img{opacity:0}.shown{opacity:0}picture{opacity:1}', ':unset', false ),
    'a photo that fades in'           => array( '@keyframes reveal{to{opacity:1}}.slides img{opacity:1}.slides .shown{opacity:0;animation:reveal 1s forwards}', ':unset', false ),
    'a photo that fades in, inline'   => array( '@keyframes reveal{to{opacity:1}}.slides img{opacity:1}.slides .shown{opacity:0}', ':unset', false, ' style="animation:reveal 1s forwards"' ),
    'a photo that fades in, prefixed' => array( '@keyframes reveal{to{opacity:1}}.slides img{opacity:1}.slides .shown{opacity:0;-webkit-animation-name:reveal;-webkit-animation-duration:1s}', ':unset', false ),
    'a rule of a photo elsewhere'     => array( '.slides img{opacity:0}.shown{opacity:0}.shown.big{opacity:1}', '.shown.big.wp-block-image' . $ours . '{opacity:unset}', true ),
    'paint no img rule states'        => array( '.slides img{width:300px}.slides .shown{opacity:.5}', ':unset', false ),
) as $case => $spec ) {
    [ $css, $expected, $present, $style ] = $spec + array( 3 => '' );
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><h1>Bag shop</h1><div class="slides">'
        . '<img class="shown"' . $style . ' src="https://example.com/brown.png" width="400" height="300" alt="Brown bag"><img src="https://example.com/blue.png" width="400" height="300" alt="Blue bag"></div><p>Next</p><picture><img src="https://example.com/art.png" width="400" height="300" alt="Art"></picture><img class="shown big" src="https://example.com/big.png" width="400" height="300" alt="Big bag"></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $result['assets']));
    if ( $present !== str_contains($styles, $expected) ) {
        throw new RuntimeException($case . ': ' . ( $present ? 'missing ' : 'unexpected ' ) . $expected . "\n" . $styles);
    }
}
echo "Photo class rules over img rules passed.\n";
