<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// WordPress lays out every photo of a Gallery itself, so photos the author
// hides would all show in one.
foreach ( array(
    'hidden by the photo rule'   => array( '.slides img{display:none}.slides img.shown{display:block}', false ),
    'hidden by position in line' => array( '.slides img:nth-child(n+2){display:none}', false ),
    'hidden on phones only'      => array( '@media(max-width:600px){.slides img:nth-child(n+2){display:none}}', true ),
    'all shown'                  => array( '.slides img{margin:4px}', true ),
) as $case => list( $css, $isGallery ) ) {
    $markup = ( new HtmlTransformer() )->transform('<html><head><style>' . $css . '</style></head><body><main><h1>Bags</h1><div class="slides"><img class="shown" src="a.png" width="400" height="300" alt="A"><img src="b.png" width="400" height="300" alt="B"><img src="c.png" width="400" height="300" alt="C"></div></main></body></html>')->toArray()['serialized_blocks'];
    if ( $isGallery !== str_contains($markup, '<!-- wp:gallery') || 3 !== substr_count($markup, '<img') ) {
        throw new RuntimeException($case . ': ' . $markup);
    }
}

echo "Hidden photos are not a gallery passed\n";
