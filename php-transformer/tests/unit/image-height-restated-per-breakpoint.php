<?php
/**
 * A builder's `img{height:100%}` restated in every breakpoint is one height.
 *
 * core/image saves `height:auto` beside a lone width, so an image that keeps
 * its inline `width:100%` must carry that height too, or it falls back to the
 * file's ratio. A height a breakpoint really changes stays in the stylesheet.
 */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach ( array(
    'restated' => array( '.b img{height:100%}@media (min-width:320px) and (max-width:750px){.b img{height:100%}}', true ),
    'changed' => array( '.b img{height:100%}@media (min-width:320px) and (max-width:750px){.b img{height:50%}}', false ),
) as $case => list( $css, $carried ) ) {
    $markup = (string) ( new HtmlTransformer() )->transform('<style>.b{position:relative;height:300px}' . $css . '</style><main><div class="b"><img src="a.jpg" alt="Site" style="object-fit:cover;width:100%"></div><p>After</p></main>')->toArray()['serialized_blocks'];
    if ( $carried !== str_contains($markup, 'width:100%;height:100%') ) {
        fwrite(STDERR, "{$case}: the image must " . ( $carried ? '' : 'not ' ) . "carry height:100%\n{$markup}\n");
        exit(1);
    }
}
echo "Image height restated per breakpoint passed\n";
