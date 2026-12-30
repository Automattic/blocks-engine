<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// `.slides img{opacity:0}` stays on the photo, and the photo's class moves to
// the figure around it. The rule that shows one slide must still win on the photo.
foreach ( array( 'opacity' => array( '0', '1' ), 'visibility' => array( 'hidden', 'visible' ), 'filter' => array( 'blur(9px)', 'none' ) ) as $property => [ $rest, $shown ] ) {
    $result = ( new HtmlTransformer() )->transform("<html><head><style>.slides img{{$property}:$rest}.slides .shown{{$property}:$shown}</style></head><body><main><h1>Shop</h1><div class=\"slides\"><img class=\"shown\" src=\"a.png\" width=\"400\" height=\"300\" alt=\"A\"><img src=\"b.png\" width=\"400\" height=\"300\" alt=\"B\"></div></main></body></html>")->toArray();
    $document = new DOMDocument();
    $document->loadHTML('<body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR);
    preg_match_all('/([^{}]*)\{[^{}]*' . $property . ':' . preg_quote($shown, '/') . '/', implode('', array_column($result['assets'], 'content')), $rules);
    foreach ( $document->getElementsByTagName('img') as $index => $image ) {
        $selectors = CssStylesheetTransformer::splitSelectorList(implode(',', $rules[1])) ?? array();
        $reached = array_filter($selectors, static fn (string $selector): bool => CssSelectorMatcher::matches($image, CssSelectorMatcher::parse(trim($selector)))['matches']);
        if ( ( 0 === $index ) !== ( array() !== $reached ) ) {
            throw new RuntimeException("$property: photo $index " . ( 0 === $index ? 'is not shown.' : 'is shown.' ));
        }
    }
}

echo "Image rule and class rule meet passed\n";
