<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Core's figure stands around a photo, which takes the source's transform. The
// mask or clip that cuts the photo has to be on the same element.
$cases = array(
    'mask' => array( '.lead{position:absolute;transform:translateY(-50%);mask-image:linear-gradient(red,blue)}', 'mask-image' ),
    'clip in another rule' => array( '.lead{position:absolute;transform:translateY(-50%)}.fade{clip-path:circle(40%)}', 'clip-path' ),
);
foreach ( $cases as $name => [ $css, $property ] ) {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>' . $css . '</style></head><body><main><div><img class="lead fade" src="a.jpg" width="400" height="300" alt="Radio"><p>Text</p></div></main></body></html>')->toArray();
    $styles = implode('', array_column($result['assets'], 'content'));
    foreach ( array( 'transform:translateY', $property ) as $declaration ) {
        preg_match_all('/([^{}]*)\{[^{}]*' . $declaration . '[^{}]*\}/', $styles, $rules);
        foreach ( $rules[1] as $selector ) {
            if ( ! str_contains($selector, '> img') && ! str_contains($selector, ':not(:where(.blocks-engine-synthetic-image-figure))') ) {
                throw new RuntimeException("$name: $declaration must be on the photo, not its figure.\n$styles");
            }
        }
    }
}

echo "Masked photo transform passed\n";
