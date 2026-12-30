<?php
declare(strict_types=1);

/**
 * `.hero > img` no longer matches once the photo sits in its Image block's
 * figure, so its size and look must reach the photo there (#10425).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$leaf = static fn (string $before, string $inner): string => '/' . $before . ' :where\(figure\)[^{},]*\.wp-block-image > ' . $inner . '\{';
foreach ( array(
    'a child photo keeps a clamp() height' => array( '.hero > img{width:100%;height:clamp(200px,20vw,300px)}', '', $leaf('\.hero >', 'img') . 'width:100%;height:clamp\(200px,20vw,300px\)/' ),
    'a phone rule reaches it too'          => array( '.hero > img{height:300px}@media(max-width:600px){.hero > img{height:200px;border-radius:9px}}', '', '/@media\(max-width:600px\)\{.*' . substr($leaf('\.hero >', 'img'), 1) . 'height:200px;border-radius:9px/s' ),
    'a photo after a heading'              => array( '.hero h2 + img{width:50%;height:clamp(200px,20vw,300px)}', '', $leaf('\.hero h2 \+', 'img') . 'width:50%/' ),
    'a photo in a link'                    => array( '.hero > a > img{width:40%;height:clamp(200px,20vw,300px)}', '/more/', $leaf('\.hero >', 'a[^ {},]* > img') . 'width:40%/' ),
) as $case => [ $css, $href, $pattern ] ) {
    $photo = '<img src="https://example.com/red.jpg" alt="Red" width="800" height="600">';
    $html = '<!doctype html><html><head><style>img{display:block;max-width:100%;height:auto}' . $css . '</style></head><body><main><h1>Home</h1><div class="hero"><h2>Red</h2>'
        . ( '' === $href ? $photo : '<a href="' . $href . '">' . $photo . '</a>' ) . '</div><p>After.</p></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $result['assets']));
    if ( 1 !== preg_match($pattern, $styles) ) {
        throw new RuntimeException($case . ': no rule reaches the photo in its figure.');
    }
}
echo "Photos named by their place passed.\n";
