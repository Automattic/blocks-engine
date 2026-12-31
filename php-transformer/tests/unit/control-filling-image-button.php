<?php
declare(strict_types=1);

/**
 * Issue #6496: a gallery tile is a native <button> around a photo that fills
 * the control plus a caption positioned over it. The image is the control's
 * content, not an icon beside a label, so it must stay an editable core/image
 * inside the button instead of collapsing into core/button alt text.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = <<<'HTML'
<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Tiles</title>
<style>
img{display:block;width:100%;object-fit:cover}
.grid{display:grid;grid-template-columns:1fr 1fr;grid-template-rows:205px;gap:16px}
.tile{padding:0;border:0;position:relative;overflow:hidden;background:#dfd8c9}
.tile img{height:100%}
.overlay{position:absolute;inset:auto 0 0;padding:20px;color:#fff;background:linear-gradient(transparent,#0009)}
</style></head><body><main><h1>Photos</h1><div class="grid">
<button type="button" class="tile" aria-label="Enlarge photograph: Dome"><img src="dome.jpg" alt="A white building with a golden dome"><span class="overlay">Dome</span></button>
<button type="button" class="tile" aria-label="Enlarge photograph: Street"><img src="street.jpg" alt="A street with trees"><span class="overlay">Street</span></button>
</div></main></body></html>
HTML;

$markup = (string) ( new HtmlTransformer() )->transform($html)->toArray()['serialized_blocks'];
$fail = static function (string $message) use ($markup): never {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL . $markup . PHP_EOL);
    exit(1);
};

if ( str_contains($markup, '<!-- wp:button ') ) {
    $fail('a photo tile must not lower to core/button');
}
foreach ( array( 'dome.jpg' => 'A white building with a golden dome', 'street.jpg' => 'A street with trees' ) as $src => $alt ) {
    if ( 1 !== preg_match('#<!-- wp:image [^>]*-->\s*<figure[^>]*><img src="' . preg_quote($src, '#') . '" alt="' . preg_quote($alt, '#') . '"#', $markup) ) {
        $fail('tile image ' . $src . ' must survive as a core/image with its alt');
    }
}
foreach ( array( 'Dome', 'Street' ) as $caption ) {
    if ( 1 !== substr_count($markup, '>' . $caption . '<') ) {
        $fail('caption ' . $caption . ' must appear exactly once');
    }
}
// The tile is the native-control core/group the photo-button path publishes
// as its source <button>, accessible name included (#7952).
if ( 2 !== preg_match_all('/"blocksEngineControlBox":\{"type":"button","class":"tile","aria-label":"Enlarge photograph: [^"]+"\},"blocksEngineControlTagName":"button"/', $markup) || str_contains($markup, '/layout-shell') ) {
    $fail('each tile must keep its native button and accessible name');
}

// #10516: a photo in a plain wrapper fills the control too; an icon's holder does not.
$holders = array( '.holder{display:block}' => true, '.holder{display:block;width:240px}' => true, '.holder{display:block;width:24px}' => false );
foreach ( $holders as $css => $kept ) {
    $markup = (string) ( new HtmlTransformer() )->transform('<style>img{width:100%;height:auto}' . $css . '</style><main><h1>Shop</h1><button type="button"><span class="holder"><img src="bag.png" width="400" height="300" alt="Leather bag"></span><span>The Marlow</span></button></main>')->toArray()['serialized_blocks'];
    if ( $kept !== str_contains($markup, 'src="bag.png"') ) $fail(( $kept ? 'the photo must survive in ' : 'the icon stays a label part in ' ) . $css);
}

// #10722: a wrapper that hides a picture, such as a loading spinner, is kept.
$convert = static fn (string $button, string $css = ''): string => (string) ( new HtmlTransformer() )->transform('<style>img{width:100%;height:auto}' . $css . '</style><main><h1>Shop</h1><button>' . $button . '</button></main>')->toArray()['serialized_blocks'];
$hidden = '/<!-- wp:group \{"metadata":\{"blocksEngineRuntimeAttributes":\{"hidden":""\}\}\} --><div class="wp-block-group"><!-- wp:image [^>]*--><figure[^>]*><img src="spinner\.png"/';
foreach ( array( '%sSave', 'Save%s', '<span><img src="bag.png" alt=""></span>%s', '%s' ) as $label ) {
    $markup = $convert(sprintf($label, '<span hidden><img src="spinner.png" alt="Loading"></span>'));
    if ( 1 !== preg_match($hidden, $markup) || 1 !== substr_count($markup, '"blocksEngineControlTagName":"button"') ) $fail('the spinner stays hidden in one button: ' . $label);
}
$markup = $convert('<span class="spin"><img src="spinner.png" alt=""></span>Save', '.spin{display:none}.loading .spin{display:inline-block}');
if ( str_contains($markup, 'display:none') || ! str_contains($markup, '<!-- wp:group {"className":"spin') ) $fail('a class can still show the spinner');
$markup = $convert('<span hidden="until-found"><img src="spinner.png" alt=""></span>Save');
if ( str_contains($markup, '"hidden"') ) $fail('an inline box shows its picture with until-found');
foreach ( array( 'span{display:inline-flex}' => false, '[hidden]{display:none!important}' => true ) as $css => $hides ) {
    $markup = (string) ( new HtmlTransformer() )->transform("<style>$css</style><main><h1>Shop</h1><div><span hidden><img src=\"spinner.png\" alt=\"\"></span></div></main>")->toArray()['serialized_blocks'];
    if ( $hides !== str_contains($markup, '"hidden":""') ) $fail('outside a button, an author display decides whether `hidden` hides: ' . $css);
}

// #10746: layout belongs on the kept control, not on a core/button label.
$flex = 'display:flex;gap:8px;align-items:center';
$failures = array();
foreach ( array(
    'flex holder' => array($flex, '.icon{flex:0 0 24px}', ' class="icon"', '', 'Add to bag'),
    'grid track' => array('display:grid;grid-template-columns:24px auto', '', '', '', 'Add to bag'),
    'icon only' => array('display:grid;place-items:center;width:40px;height:40px;padding:8px', '', '', '', '', ' aria-label="Add to bag"'),
    'named icon' => array($flex, '.icon{flex:0 0 24px}', ' class="icon"', 'Bag', 'Add to bag'),
) as $case => $fixture ) {
    [$layout, $css, $holder, $alt, $label] = $fixture;
    $result = ( new HtmlTransformer() )->transform('<style>img{width:100%;height:auto}button{' . $layout . '}' . $css . '</style><main><h1>Shop</h1><button' . ($fixture[5] ?? '') . '><span' . $holder . '><img src="bag.png" alt="' . $alt . '"></span>' . $label . '</button></main>')->toArray();
    $markup = $result['serialized_blocks'];
    if ( ! str_contains($markup, '"blocksEngineControlTagName":"button"') || ! str_contains($markup, '<img src="bag.png" alt="' . $alt . '"') || str_contains($markup, '<!-- wp:button ') ) $fail($case . ': keep the native control and its editable icon');
    if ( '' === $label && ! str_contains($markup, '"aria-label":"Add to bag"') ) $fail($case . ': keep the accessible name');
    $sheet = implode('', array_column($result['assets'], 'content'));
    if ( ! str_contains($markup, 'class="wp-block-group blocks-engine-kept-button') || ! str_contains($sheet, ':is(button,:where(.editor-styles-wrapper .blocks-engine-kept-button)){' . $layout . '}') || ! str_contains($sheet, 'width:fit-content;box-sizing:border-box') ) $failures[] = $case;
}
if ( array() !== $failures ) $fail('button layout must match both the published button and the editor group: ' . implode(', ', $failures));

echo "Control-filling image button passed\n";
