<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$source = file_get_contents(dirname(__DIR__) . '/fixtures/empty-css-sized-paint.html');
$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};

// CSS block boxes on phrasing tags must use the existing empty group path,
// including boxes sized by a ratio rather than an explicit height.
foreach ( array( 'aspect-ratio:3/2', 'height:80px' ) as $geometry ) {
    $result = ( new HtmlTransformer() )->transform(str_replace('aspect-ratio:3/2', $geometry, $source))->toArray();
    $swatches = $result['blocks'][0]['innerBlocks'] ?? array();
    $assert(3 === count($swatches), 'all swatches survive');
    foreach ( array( '#C9B79C', '#4A3B2A', '#A9792B' ) as $index => $color ) {
        $children = $swatches[$index]['innerBlocks'] ?? array();
        $chip = $children[0] ?? array();
        $assert(2 === count($children), 'each swatch retains paint and label');
        $assert('core/group' === ($chip['blockName'] ?? ''), 'CSS-sized paint is a native group');
        $assert(str_contains($chip['attrs']['className'] ?? '', 'blocks-engine-empty-visual-group'), 'existing empty visual classification is reused');
        $assert($color === ($chip['attrs']['style']['color']['background'] ?? ''), 'paint uses editable native background support');
        $assert('8px' === ($chip['attrs']['style']['border']['radius'] ?? ''), 'radius survives');
        $assert('1px' === ($chip['attrs']['style']['border']['width'] ?? ''), 'border survives');
    }
    $assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'groups remain editor-valid');
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
    $assert(! str_contains($css, 'background:#C9B79C !important'), 'paint carrier does not override native recolouring');
    $assert(str_contains($css, $geometry), 'source geometry remains stylesheet-owned');
}

// Only an explicit zero alpha is transparent: opaque black serialized as
// rgb(0, 0, 0) (Wix's colorUnderlay, painted through an ancestor custom
// property) keeps its absolutely positioned underlay.
foreach ( array( 'rgb(0, 0, 0)' => true, 'rgba(0, 0, 0, 0)' => false, 'rgb(0 0 0 / 0)' => false ) as $color => $survives ) {
    $markup = (string) (( new HtmlTransformer() )->transform(
        '<style>#col{--c:' . $color . ';position:relative} .underlay{background-color:var(--c)} .layers{position:absolute;inset:0} .layers .fill{width:100%;height:100%;position:absolute;top:0}</style>'
        . '<div id="col"><div class="layers"><div class="underlay fill"></div></div><div><h2>Title</h2><p>Text here.</p></div></div>'
    )->toArray()['serialized_blocks'] ?? '');
    $assert($survives === str_contains($markup, 'underlay fill'), $color . ' underlay ' . ($survives ? 'survives' : 'drops'));
}

// A gradient paints when any one of its stops does. Wix section backgrounds
// paint a pastel glow through an ancestor `--bg-gradient` whose radial stops
// fade to `rgba(r,g,b,0)`: that fade-out stop must not make the whole
// gradient read as transparent and drop the underlay. A gradient whose every
// stop is transparent still paints nothing.
$glow = 'radial-gradient(circle at 4% 7%, rgba(0,158,160,0.25) 0%, 11.55%, rgba(0,158,160,0) 35%), radial-gradient(circle at 93% 10%, rgba(250,170,99,0.25) 0%, rgba(250,170,99,0) 35%)';
foreach ( array( $glow => true, 'linear-gradient(to right, transparent, #0000)' => false, 'radial-gradient(circle, rgba(0,0,0,0) 0%, rgba(0,0,0,0) 50%)' => false ) as $gradient => $survives ) {
    $result = ( new HtmlTransformer() )->transform(
        '<style>#sec{--bg-gradient:' . $gradient . ';--bg-overlay-color:rgba(0,0,0,0);position:relative} .underlay{background-color:var(--bg-overlay-color);background-image:var(--bg-gradient)} .layers{position:absolute;inset:0;overflow:hidden} .layers .fill{width:100%;height:100%;position:absolute;top:0}</style>'
        . '<section id="sec"><div class="layers"><div class="underlay fill"></div></div><div><h2>Upcoming Events</h2><p>Text here.</p></div></section>'
    )->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $assert($survives === str_contains($markup, 'underlay fill'), $gradient . ' underlay ' . ($survives ? 'survives' : 'drops'));
    if ( $survives ) {
        $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
        $assert(str_contains($css, '--bg-gradient:' . $gradient), 'the section keeps the gradient it paints through its underlay');
        $assert(str_contains($css, 'background-image:var(--bg-gradient)'), 'the underlay keeps painting the inherited gradient');
        $assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'the underlay group stays editor-valid');
    }
}

echo "Empty CSS-sized paint passed.\n";
