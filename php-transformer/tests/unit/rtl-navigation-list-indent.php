<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Browsers indent a list at its start, and Core clears only the left side of
// the list it adds to a menu. A right-to-left menu clears the right side too.
$cases = array(
    'dir on the page' => array('<html dir="rtl">', '', true),
    'direction in CSS' => array('<html>', 'body{direction:rtl}', true),
    'left-to-right menu in a right-to-left page' => array('<html dir="rtl">', 'nav{direction:ltr}', false),
    'left to right' => array('<html>', '', false),
);
foreach ( $cases as $name => [ $html, $css, $clears ] ) {
    $result = ( new HtmlTransformer() )->transform($html . '<head><style>nav{display:flex}' . $css . '</style></head><body><header><nav><a href="#a">One</a><a href="#b">Two</a></nav></header><main><p>Text</p></main></body></html>')->toArray();
    $support = implode('', array_column($result['assets'], 'content'));
    if ( ! str_contains($result['serialized_blocks'], '<!-- wp:navigation ') || $clears !== str_contains($support, '.wp-block-navigation__container){padding-right:0}') ) {
        throw new RuntimeException("$name: the menu list's right side is wrong.\n$support");
    }
}

echo "Right-to-left navigation list indent passed\n";
