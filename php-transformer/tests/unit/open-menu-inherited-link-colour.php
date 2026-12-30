<?php
declare(strict_types=1);

/**
 * Core paints an opened menu's text black unless the block states a colour.
 * Links that inherit theirs carry it on the menu, so they stay readable on
 * the source's panel (#10422), also beside a link with its own (#10609)
 * and where the header's open class sets the colour (#10608).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$overlay = static function (string $css): array {
    $html = '<style>body{background:#0d2b29;color:#eef4f1}' . $css . 'header{position:relative;display:flex}nav{display:flex;gap:24px}.menu-button{display:none}'
        . '@media(max-width:700px){.menu-button{display:block}nav{display:none;position:absolute;inset:100% 0 auto;flex-direction:column;background:#0d2b29}nav.is-open{display:flex}}</style>'
        . '<header><b>Shop</b><button class="menu-button" aria-expanded="false" aria-controls="site-nav">Menu</button>'
        . '<nav id="site-nav"><a href="#how">How</a><a href="#plans">Plans</a></nav></header><main><h1>Hello</h1></main>';
    // The header takes the open class when a rule for it opens the menu.
    if ( str_contains($css, 'header.is-open nav') ) $html = str_replace('nav.is-open{display:flex}', '', $html);
    $markup = (string) ( ( new HtmlTransformer() )->transform($html, array( 'static_site' => true ))->toArray()['serialized_blocks'] ?? '' );

    return 1 === preg_match('/<!-- wp:navigation (\{.*?\}) -->/s', $markup, $match) ? (array) json_decode($match[1], true) : array();
};

foreach ( array(
    'links that inherit'              => array( 'a{color:inherit}', '#eef4f1' ),
    'links that inherit from a nearer element' => array( 'a{color:inherit}header{color:#ffd03b}', '#ffd03b' ),
    'links that inherit from the opened header' => array( 'a{color:inherit}header{color:#111}header.is-open nav{display:flex}header.is-open{color:#ffd03b}', '#ffd03b' ),
    'links with the browser colour'   => array( '', null ),
    'one link with its own'           => array( 'a{color:inherit}a[href="#how"]{color:#ffd03b}', '#eef4f1' ),
    'every link with its own'         => array( 'a{color:#ffd03b}', '#eef4f1' ),
    'every link with its own, surroundings unreadable on the panel' => array( 'header{color:#111}a{color:#ffd03b}', null ),
) as $case => [ $css, $expected ] ) {
    $attrs = $overlay($css);
    if ( '#0d2b29' !== ( $attrs['customOverlayBackgroundColor'] ?? null ) || $expected !== ( $attrs['customOverlayTextColor'] ?? null ) ) {
        throw new RuntimeException($case . ': ' . json_encode($attrs));
    }
}
echo "Open menu inherited link colour passed.\n";
