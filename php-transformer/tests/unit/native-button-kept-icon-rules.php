<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * A menu button keeps its icon box as authored markup inside the label. The
 * button's own classes move to the block, so a rule sizing the icon through
 * the button has to follow the control that is emitted in its place.
 */
$css = '.box{display:flex;align-items:center}.icon{flex-shrink:0;height:50px}.icon>span,.icon svg{width:inherit;height:inherit;display:flex}'
    . '.wrap .root .icon{width:40px;height:40px;display:initial}.wrap .root .label{display:none}'
    . '@media (max-width:1000px){.wrap .root .icon{width:50px;height:50px}}';
$html = '<style>' . $css . '</style><div class="wrap"><button type="button" class="root" aria-label="Menu" aria-haspopup="dialog" aria-controls="panel" data-blocks-engine-capture-dialog-trigger="panel">'
    . '<span class="box"><span class="label">Menu</span><span class="icon" aria-hidden="true"><span><svg viewBox="0 0 40 30"><path d="M40 3H0V0h40z"/></svg></span></span></span></button>'
    . '<dialog id="panel" data-blocks-engine-capture-dialog-panel="panel"><p>Call today</p></dialog></div><p>After</p>';
$result = (new HtmlTransformer())->transform($html, array())->toArray();
$styles = implode("\n", array_column($result['assets'], 'content'));

$failures = array();
if ( ! str_contains($result['serialized_blocks'], '<span class="icon"') ) {
    $failures[] = 'the icon box stays authored markup in the label: ' . $result['serialized_blocks'];
}
foreach ( array('40px', '50px') as $width ) {
    if ( 1 !== preg_match('/wp-block-button__link\)[^{},]* \.icon[^{}]*\{[^{}]*width:' . $width . '/', $styles) ) {
        $failures[] = "the {$width} icon size reaches the icon through the emitted button: {$styles}";
    }
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "native button kept icon rules: ok\n";
