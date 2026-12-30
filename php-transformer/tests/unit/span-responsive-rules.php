<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A size or colour that a media query changes is left to the stylesheet, so
// the rule for `span` must still reach the text and no inline value may beat it.
$failures = 0;
$mark = '<mark class="blocks-engine-subject blocks-engine-subject-tag-span" style="%s" role="none">75</mark>';
foreach ( array(
    'size changes in a heading'  => array( 'h2 span', 'font-size:14px;color:#c00', 'font-size:12px', '<h2>Tea <span>75</span></h2>', sprintf($mark, 'color:#c00;background-color:transparent') ),
    'size changes in a list'     => array( 'li span', 'font-size:14px;color:#c00', 'font-size:12px', '<ul><li>Tea <span>75</span></li></ul>', sprintf($mark, 'color:#c00;background-color:transparent') ),
    'colour changes'             => array( 'h2 span', 'font-size:14px;color:#c00', 'color:#00c', '<h2>Tea <span>75</span></h2>', sprintf($mark, 'font-size:14px;background-color:transparent') ),
    'size changes in a link'     => array( 'a span', 'font-size:14px;color:#c00', 'font-size:12px', '<p><a href="/x/">Tea <span>75</span></a></p>', sprintf($mark, 'color:#c00;background-color:transparent') ),
    'everything changes'         => array( 'span', 'font-size:14px', 'font-size:12px', '<h2>Tea <span>75</span></h2>', '<span>75</span>' ),
) as $label => list($selector, $base, $narrow, $html, $expected) ) {
    $css = "{$selector}{{$base}}@media (max-width:600px){{$selector}{{$narrow}}}";
    $markup = (string) ( (new HtmlTransformer())->transform("<style>{$css}</style><main><h1>Shop</h1>{$html}</main>")->toArray()['serialized_blocks'] ?? '' );
    if ( ! str_contains($markup, $expected) ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$label}: {$markup}\n");
    }
}
if ( $failures > 0 ) {
    exit(1);
}
echo "Span responsive rules passed.\n";
