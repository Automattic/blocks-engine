<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$compile = static function (string $css, string $mark): array {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>' . $css . '</style></head><body><main><h1>Hello ' . $mark . 'neighbor</mark></h1></main></body></html>')->toArray();
    preg_match('/<mark[^>]*>/', $result['serialized_blocks'], $tag);
    return array( $tag[0] ?? '', implode('', array_column($result['assets'], 'content')) );
};

// A rule for `mark` that says more than its inline style can hold still reaches it.
foreach ( array( 'mark{background:none}mark::after{content:"";border-top:6px solid red}', 'mark{opacity:.5}' ) as $css ) {
    list( $tag, $styles ) = $compile($css, '<mark>');
    if ( 1 !== preg_match('/blocks-engine-source-mark-[\w-]+/', $tag, $class) || ! str_contains($styles, $class[0]) ) {
        throw new RuntimeException($css . ' does not reach ' . $tag);
    }
}

// Browsers paint a highlight behind `<mark>`; it goes only when the author removes it.
foreach ( array( '<mark class="k">', '<mark style="color:red">', '<mark>' ) as $source ) {
    list( $tag ) = $compile('.x{color:red}', $source);
    if ( '' === $tag || str_contains($tag, 'background') ) {
        throw new RuntimeException($source . ' lost its highlight: ' . $tag);
    }
}

echo "Author mark keeps its look passed\n";
