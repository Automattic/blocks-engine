<?php
declare(strict_types=1);

/**
 * A text host whose only content is a span in another font keeps that font on
 * the span when the capture measured lines taller than the line height: the
 * host's own font sets a strut on every line, and its baseline sits elsewhere
 * than the span's. Moving the font onto the host would drop that height.
 * Lines measured at the line height carry no such height, so the host still
 * takes the font as its own typography.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$observation = static fn (string $display, float $height, string $family, string $size, string $lineHeight, string $padding = '0px'): array => array(
    'border_box'  => array( 'x' => 0, 'y' => 0, 'width' => 600, 'height' => $height ),
    'used_styles' => array(
        'display' => $display, 'font-family' => $family, 'font-size' => $size, 'line-height' => $lineHeight, 'visibility' => 'visible',
        'padding-top' => $padding, 'padding-bottom' => '0px', 'border-top' => '0px none rgb(0, 0, 0)', 'border-bottom' => '0px none rgb(0, 0, 0)',
    ),
);

/** @return string The saved blocks of `$tag` holding one span, laid out as observed. */
$convert = static function (string $tag, string $spanStyle, array $host, array $span, string $content = 'Some words in another font') use ($observation): string {
    $item = '<' . $tag . ' data-blocks-engine-node-id="n2"><span style="' . $spanStyle . '" data-blocks-engine-node-id="n3">' . $content . '</span></' . $tag . '>';
    $spanBox = $observation(...$span);
    if ( str_starts_with($content, '<br') ) {
        $spanBox['border_box']['width'] = 0;
        $spanBox['used_styles'] += array(
            'background-color' => 'rgba(0, 0, 0, 0)', 'background-image' => 'none', 'box-shadow' => 'none', 'transform' => 'none', 'filter' => 'none',
            'mask-image' => 'none', 'clip-path' => 'none', 'backdrop-filter' => 'none', 'border-left' => '0px none rgb(0, 0, 0)', 'border-right' => '0px none rgb(0, 0, 0)',
            'outline' => 'rgb(0, 0, 0) none 0px', 'opacity' => '1', 'overflow-x' => 'visible', 'overflow-y' => 'visible',
        );
    }
    $tree = array(
        'schema'      => BoxTree::SCHEMA,
        'source_path' => 'index.html',
        'viewports'   => array( 'desktop' => array( 'width' => 1440, 'height' => 900 ) ),
        'nodes'       => array(
            'n2' => array( 'children' => array( 'n3' ), 'viewports' => array( 'desktop' => $observation(...$host) ) ),
            'n3' => array( 'children' => array( 'n4' ), 'viewports' => array( 'desktop' => $spanBox ) ),
            'n4' => array( 'children' => array(), 'viewports' => array( 'desktop' => $spanBox ) ),
        ),
    );
    $html = '<!doctype html><html><head><style>body{font:20px/30px Georgia,serif}</style></head><body>' . ( 'li' === $tag ? '<ul>' . $item . '</ul>' : $item ) . '</body></html>';
    return (string) (new HtmlTransformer())->transform($html, array( 'box_tree' => $tree ))->toArray()['serialized_blocks'];
};

$family = 'font-family:Helvetica,sans-serif';
$size   = 'font-size:12px';
$cases  = array(
    // name => array( tag, span style, host, span, whether the span keeps its font )
    'two 31px list lines'      => array( 'li', $family, array( 'list-item', 62, 'Georgia, serif', '20px', '30px' ), array( 'inline', 54, 'Helvetica, sans-serif', '20px', '30px' ), true ),
    'one 31px paragraph line'  => array( 'p', $family, array( 'block', 31, 'Georgia, serif', '20px', '30px' ), array( 'inline', 23, 'Helvetica, sans-serif', '20px', '30px' ), true ),
    'a smaller size, 18px line' => array( 'p', $size, array( 'block', 18, 'Georgia, serif', '18px', '16px' ), array( 'inline', 14, 'Georgia, serif', '12px', '16px' ), true ),
    'padding is not a line'    => array( 'li', $family, array( 'list-item', 61, 'Georgia, serif', '20px', '30px', '1px' ), array( 'inline', 54, 'Helvetica, sans-serif', '20px', '30px' ), false ),
    'lines at the line height' => array( 'li', $family, array( 'list-item', 60, 'Georgia, serif', '20px', '30px' ), array( 'inline', 54, 'Helvetica, sans-serif', '20px', '30px' ), false ),
    'another line height'      => array( 'p', $family, array( 'block', 31, 'Georgia, serif', '20px', '30px' ), array( 'inline', 23, 'Helvetica, sans-serif', '20px', '31px' ), false ),
    'a normal line height'     => array( 'li', $family, array( 'list-item', 31, 'Georgia, serif', '20px', 'normal' ), array( 'inline', 23, 'Helvetica, sans-serif', '20px', 'normal' ), false ),
);

$failures = array();
foreach ( $cases as $name => $case ) {
    $markup = $convert($case[0], $case[1], $case[2], $case[3]);
    $inline = 1 === preg_match('/<(?:mark|span)\b[^>]*style="[^"]*font-(?:family|size):[^"]*"[^>]*>Some words/', $markup);
    if ( $case[4] !== $inline ) {
        $failures[] = $name . ( $case[4] ? ': the span keeps its own font: ' : ': the host takes the font: ' ) . $markup;
    }
}
// A line that holds only a break has no width, but its height is the same.
foreach ( array( 31 => true, 30 => false ) as $height => $keeps ) {
    $markup = $convert('p', $family, array( 'block', $height, 'Georgia, serif', '20px', '30px' ), array( 'inline', 23, 'Helvetica, sans-serif', '20px', '30px' ), '<br data-blocks-engine-node-id="n4">');
    if ( $keeps !== (1 === preg_match('/<(?:mark|span)\b[^>]*style="[^"]*font-family:/', $markup)) ) {
        $failures[] = $height . 'px blank line: ' . $markup;
    }
}
if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "PASS: host strut line height\n";
