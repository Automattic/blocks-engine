<?php
declare(strict_types=1);

/**
 * A cover image sits where the source background sat. The position may come
 * from the longhand or from the `background` shorthand, defaults to the top
 * left corner (core's image defaults to the centre), and may be an offset by
 * length, which a focal point cannot hold: a scoped rule carries that one.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$focus = static fn (float $x, float $y): array => array( 'x' => $x, 'y' => $y );
$cases = array(
    // name => array( css, focal point, position the scoped rule states )
    'length offset in the shorthand' => array( '.b{background:#234 url(a.jpg) 0% 400px/cover no-repeat}', null, '0% 400px' ),
    'length offset in the longhand'  => array( '.b{background-image:url(a.jpg);background-size:cover;background-position:10px 20px}', null, '10px 20px' ),
    'offsets from named edges'       => array( '.b{background:url(a.jpg) right 10px bottom 20px/cover}', null, 'right 10px bottom 20px' ),
    'percentages in the shorthand'   => array( '.b{background:url(a.jpg) 25% 75%/cover}', $focus(0.25, 0.75), null ),
    'no position'                    => array( '.b{background-image:url(a.jpg);background-size:cover}', $focus(0.0, 0.0), null ),
    'shorthand without a position'   => array( '.b{background:url(a.jpg) no-repeat;background-size:cover}', $focus(0.0, 0.0), null ),
    'centred'                        => array( '.b{background:url(a.jpg) center/cover}', null, null ),
);

$firstCover = static function (array $blocks) use (&$firstCover): array {
    foreach ( $blocks as $block ) {
        $cover = 'core/cover' === ($block['blockName'] ?? '') ? $block : $firstCover($block['innerBlocks'] ?? array());
        if ( array() !== $cover ) {
            return $cover;
        }
    }
    return array();
};

$failures = array();
foreach ( $cases as $name => [$css, $expectedFocus, $expectedRule] ) {
    $result = (new HtmlTransformer())->transform('<style>.b{min-height:400px;color:#fff}' . $css . '</style><main><div class="b"><h2>One</h2><p>Words here.</p></div></main>')->toArray();
    $cover  = $firstCover($result['blocks'] ?? array());
    $json   = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $rule   = preg_match('/\.blocks-engine-cover-position-[a-f0-9]+>\.wp-block-cover__image-background\{object-position:([^}]*)\}/', $json, $match) ? $match[1] : null;
    if ( 'core/cover' !== ($cover['blockName'] ?? '') ) {
        $failures[] = $name . ': imports as core/cover';
    } elseif ( $expectedFocus != ($cover['attrs']['focalPoint'] ?? null) || $expectedRule !== $rule ) {
        $failures[] = $name . ': focal point ' . json_encode($cover['attrs']['focalPoint'] ?? null) . ', rule ' . json_encode($rule);
    }
}

// An offset image leaves part of the box bare: the source's colour shows there.
$json = json_encode((new HtmlTransformer())->transform('<main><div style="min-height:400px;color:#fff;background:#293945 url(a.jpg) 0% 400px/cover no-repeat"><h2>One</h2><p>Words here.</p></div></main>')->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if ( 1 !== preg_match('/\.blocks-engine-cover-position-[a-f0-9]+\{background-color:#293945\}/', $json) ) {
    $failures[] = 'the colour behind an offset image is kept';
}

// A media rule that centres the image overrides an offset by length.
$json = json_encode((new HtmlTransformer())->transform('<style>.b{min-height:400px;color:#fff;background:url(a.jpg) 0 40px/cover}@media(max-width:600px){.b{background-position:center}}</style><main><div class="b"><h2>One</h2><p>Words here.</p></div></main>')->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
if ( 1 !== preg_match('/image-background\{object-position:0 40px\}.*@media\s*\(max-width:600px\)\{\.blocks-engine-cover-position-[a-f0-9]+>\.wp-block-cover__image-background\{object-position:50% 50%!important\}\}/s', $json) ) {
    $failures[] = 'a media rule centring the image keeps its override';
}

if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "PASS: cover image source position\n";
