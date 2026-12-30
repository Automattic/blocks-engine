<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A heading or paragraph that holds only a picture becomes an image block whose
// figure takes over its rules. Its own flex or grid box must stay a box.
foreach ( array( 'h2', 'p' ) as $tag ) {
    foreach ( array( 'display:flex;justify-content:center', 'display:grid;place-items:center' ) as $layout ) {
        $markup = ( new HtmlTransformer() )->transform("<html><head><style>$tag{{$layout}}</style></head><body><main><$tag><img src=\"a.jpg\" width=\"200\" height=\"60\" alt=\"FAQs\"></$tag><div>Text</div></main></body></html>")->toArray()['serialized_blocks'];
        if ( ! str_contains($markup, 'wp:image') || str_contains($markup, 'synthetic-flex-image-figure') ) {
            throw new RuntimeException("$tag{{$layout}}:\n$markup");
        }
    }
}

// The picture of a plain flex row has no box of its own to keep.
$markup = ( new HtmlTransformer() )->transform('<html><head><style>.row{display:flex}</style></head><body><main><div class="row"><img src="a.jpg" width="200" height="60" alt="FAQs"><p>Text</p></div></main></body></html>')->toArray()['serialized_blocks'];
if ( ! str_contains($markup, 'synthetic-flex-image-figure') ) {
    throw new RuntimeException($markup);
}

echo "Picture heading layout passed\n";
