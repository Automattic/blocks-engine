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

// Stacked slides: the figure owns the positioned box, so both rules move to it.
// The `img` rule keeps its lower weight there and still loses.
$css = implode('', array_column(( new HtmlTransformer() )->transform('<html><head><style>.slides img{position:absolute;opacity:0}.slides .shown{opacity:1}</style></head><body><main><h1>Shop</h1><div class="slides"><img src="a.png" width="400" height="300" alt="A"><img class="shown" src="b.png" width="400" height="300" alt="B"></div></main></body></html>')->toArray()['assets'], 'content'));
if ( 1 !== preg_match('/([^{}]*)\{[^{}]*opacity:0[;}]/', $css, $hidden) || str_contains((string) preg_replace('/:where\([^()]*\)/', '', $hidden[1]), '.wp-block-image') ) {
    throw new RuntimeException('The rule that hides the slides gained weight: ' . ( $hidden[1] ?? 'no rule' ));
}

// A linked photo gets the `img` rule replayed on it, with no weight added for the block.
$css = implode('', array_column(( new HtmlTransformer() )->transform('<html><head><style>.pic img{opacity:.2}.pic .main{opacity:.9}</style></head><body><main><h1>Shop</h1><div class="pic"><a href="/x/"><img class="main" src="a.png" width="400" height="300" alt="A"></a></div></main></body></html>')->toArray()['assets'], 'content'));
if ( 1 !== preg_match('/([^{}]*)a\s*>\s*img\{opacity:\.2[;}]/', $css, $replayed) || str_contains((string) preg_replace('/:where\([^()]*\)/', '', $replayed[1]), '.wp-block-image') ) {
    throw new RuntimeException('The rule replayed on the linked photo gained weight: ' . ( $replayed[1] ?? 'no rule' ));
}

echo "Image rule and class rule meet passed\n";
