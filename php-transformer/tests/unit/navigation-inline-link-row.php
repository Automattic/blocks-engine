<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Bare inline links share their menu's line: vertical padding paints over it
// and the spaces between them show. Core's flex items make room for the padding
// and drop the spaces, so such a row must not become one.
$inline = 'blocks-engine-navigation-inline-links';
$space = 'blocks-engine-navigation-space-after';
$cases = array(
    'inline links' => array( 'nav a{padding:10px}', ' ', true, 2 ),
    'inline links that touch' => array( 'nav a{padding:10px}', '', true, 0 ),
    'inline blocks' => array( 'nav a{display:inline-block}', "\n", true, 2 ),
    'links that stack on phones' => array( '@media(max-width:600px){nav a{display:block}}', ' ', true, 2 ),
    'a flex row' => array( 'nav{display:flex;gap:9px}', ' ', false, 0 ),
    'a flex row on wide screens' => array( '@media(min-width:900px){nav{display:flex}}', ' ', false, 0 ),
    'stacked links' => array( 'nav a{display:block}', ' ', false, 0 ),
    'floated links' => array( 'nav a{float:left}', ' ', false, 0 ),
    'preserved spaces' => array( 'nav{white-space:pre}', ' ', false, 0 ),
);
$failures = array();
foreach ( $cases as $name => [ $css, $between, $isRow, $spaces ] ) {
    $links = implode($between, array( '<a href="/shop">Shop</a>', '<a href="/fitment">Fitment</a>', '<a href="/contact">Contact</a>' ));
    $result = ( new HtmlTransformer() )->transform('<style>' . $css . '</style><header><nav>' . $links . '</nav></header><main><h1>Home</h1></main>', array())->toArray();
    $markup = (string) $result['serialized_blocks'];
    $styles = implode("\n", array_column($result['assets'], 'content'));
    if ( 3 !== substr_count($markup, '<!-- wp:navigation-link ') ) {
        $failures[] = "{$name}: the links are not a native menu";
    }
    if ( $isRow !== str_contains($markup, $inline) || $isRow !== str_contains($styles, '.' . $inline . ' :where(') ) {
        $failures[] = "{$name}: " . ( $isRow ? 'must stay in one line' : 'must keep its own layout' );
    }
    if ( $spaces !== substr_count($markup, $space) ) {
        $failures[] = "{$name}: expected {$spaces} spaces between links";
    }
}
// Core makes each link a block; what the author states has to outrank that.
$result = ( new HtmlTransformer() )->transform('<style>nav a{display:inline-block}@media(max-width:600px){nav a{display:block}}</style><header><nav><a href="/shop">Shop</a> <a href="/fitment">Fitment</a></nav></header><main><h1>Home</h1></main>', array())->toArray();
$rule = '\.wp-block-navigation\.[\w-]+ \.wp-block-navigation-item__content\{display:';
if ( 1 !== preg_match('/' . $rule . 'inline-block\}.*@media\s*\(max-width:600px\)\{' . $rule . 'block\}/s', implode("\n", array_column($result['assets'], 'content'))) ) {
    $failures[] = 'authored link displays: must be restated on the rendered links, in order';
}
if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "Navigation inline link row passed\n";
