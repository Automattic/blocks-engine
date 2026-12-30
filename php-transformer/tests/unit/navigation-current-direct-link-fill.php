<?php
declare(strict_types=1);

/**
 * A current link directly in `<nav>` keeps the box its page draws (#10495).
 *
 * What only the current link wears is route state, so its class stays on
 * Core's item. Core clears a fill there, and the padding is added to the
 * link's own: the link has to carry the box, and the item has to drop it.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    'any class' => array( 'button', 'background:#ffcf52', 'background-color:#ffcf52', 'background-color:transparent' ),
    'state class' => array( 'active', 'background:#ffcf52', 'background-color:#ffcf52', 'background-color:transparent' ),
    'gradient' => array( 'button', 'background:linear-gradient(#ffcf52,#f80)', 'background:linear-gradient(#ffcf52,#f80)', 'background:none' ),
);
foreach ( $cases as $name => list($class, $fill, $carried, $cleared) ) {
    $html = '<!doctype html><html><head><style>nav{display:flex;gap:30px}.' . $class . '{' . $fill . ';padding:12px 24px;border-radius:60px}</style></head><body>'
        . '<header><nav><a href="#visit">Visit</a><a class="' . $class . '" href="donate.html" aria-current="page">Donate</a></nav></header><main><p>Text</p></main></body></html>';
    $css = implode('', array_column(( new HtmlTransformer() )->transform($html)->toArray()['assets'], 'content'));
    preg_match('/>\.wp-block-navigation-item__content\[aria-current="page"\]\{([^}]*)\}/', $css, $link);
    preg_match('/:has\(>\.wp-block-navigation-item__content\[aria-current="page"\]\)\{([^}]*)\}/', $css, $item);
    foreach ( array( $carried, 'padding-left:24px', 'border-radius:60px' ) as $declaration ) {
        if ( ! in_array($declaration, explode(';', $link[1] ?? ''), true) ) {
            throw new RuntimeException("$name: the current link carries $declaration, got: " . ( $link[1] ?? 'no rule' ));
        }
    }
    foreach ( array( $cleared, 'padding-left:0' ) as $declaration ) {
        if ( ! in_array($declaration, explode(';', $item[1] ?? ''), true) ) {
            throw new RuntimeException("$name: its item states $declaration, got: " . ( $item[1] ?? 'no rule' ));
        }
    }
}
echo "Navigation current direct link fill passed\n";
