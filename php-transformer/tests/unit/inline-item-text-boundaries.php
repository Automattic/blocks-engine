<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Adjacent inline contacts have no separator in the source. Independent
// paragraphs add innerText separators even when their display is inline.
foreach ( array( '.contact{display:inline}', '.contact{display:inline}@media(max-width:600px){.contact{display:block}}' ) as $css ) {
    $result = (new HtmlTransformer())->transform(
        '<style>' . $css . '</style><div><span class="contact">Address</span>'
        . '<span class="contact">Phone</span><a class="contact" href="mailto:a@b.test">Email</a></div>'
    )->toArray();
    $markup = $result['serialized_blocks'];
    if ( 1 !== substr_count($markup, '<!-- wp:paragraph ') ) {
        throw new RuntimeException('Inline items must share one paragraph: ' . $markup);
    }
    $text = strip_tags(preg_replace('/<!--.*?-->/s', '', $markup));
    if ( 'AddressPhoneEmail' !== $text ) {
        throw new RuntimeException('Inline adjacency changed: ' . $text);
    }
}

// Unspecified display and atomic items retain their independent carriers.
foreach ( array( '', '.contact{display:inline-block}' ) as $css ) {
    $result = (new HtmlTransformer())->transform(
        '<style>' . $css . '</style><div><span class="contact">Address</span><span class="contact">Phone</span></div>'
    )->toArray();
    if ( 2 !== substr_count($result['serialized_blocks'], '<!-- wp:paragraph ') ) {
        throw new RuntimeException('Unspecified or atomic items lost their independent carriers.');
    }
}
// A captured two-colour wordmark: classed spans with no authored display.
// When the capture observed every item as inline at every viewport, that is
// the evidence an unspecified display lacks, so the run stays one paragraph.
// Any non-inline observation keeps the per-item carriers.
$wordmark = '<!doctype html><html><head><style data-blocks-engine-node-id="n1">.one{color:#123}.two{color:#c90}</style></head>'
    . '<body><div class="word" data-blocks-engine-node-id="n2"><span class="one" data-blocks-engine-node-id="n3">North</span>'
    . '<span class="two" data-blocks-engine-node-id="n4">wind</span></div></body></html>';
foreach ( array( 'inline' => 1, 'block' => 2 ) as $observed => $paragraphs ) {
    $nodes = array();
    foreach ( array( 'n1' => 'none', 'n2' => 'block', 'n3' => $observed, 'n4' => $observed ) as $id => $display ) {
        $viewports = array();
        foreach ( array( 'mobile', 'desktop' ) as $viewport ) {
            $viewports[ $viewport ] = array(
                'border_box' => array( 'x' => 0, 'y' => 0, 'width' => 40, 'height' => 20 ),
                'used_styles' => array( 'display' => $display ),
            );
        }
        $nodes[ $id ] = array( 'children' => array(), 'viewports' => $viewports );
    }
    $tree = array(
        'schema' => BoxTree::SCHEMA,
        'source_path' => 'index.html',
        'viewports' => array( 'mobile' => array( 'width' => 390, 'height' => 844 ), 'desktop' => array( 'width' => 1440, 'height' => 900 ) ),
        'nodes' => $nodes,
    );
    $markup = (new HtmlTransformer())->transform($wordmark, array( 'box_tree' => $tree ))->toArray()['serialized_blocks'];
    if ( $paragraphs !== substr_count($markup, '<!-- wp:paragraph ') ) {
        throw new RuntimeException('Observed ' . $observed . ' items need ' . $paragraphs . ' paragraph(s): ' . $markup);
    }
    if ( 'inline' === $observed && 'Northwind' !== strip_tags(preg_replace('/<!--.*?-->/s', '', $markup)) ) {
        throw new RuntimeException('Observed inline items gained a separator: ' . $markup);
    }
}
echo "PASS: inline item text boundaries\n";
