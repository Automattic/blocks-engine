<?php
declare(strict_types=1);

/**
 * Each button in its own `<div>` or `<p>` starts its own line. One Buttons
 * row put them side by side, touching (#10432).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach ( array(
    'divs stack'                 => array( 'div', '', '/<!-- wp:buttons \{[^>]*"orientation":"vertical"/' ),
    'centered divs stay centred' => array( 'div', 'section{text-align:center}', '/"justifyContent":"center"/' ),
    'paragraphs stay paragraphs' => array( 'p', '', '/<p><a [^>]*>Book now<\/a><\/p>.*<p><a [^>]*>See prices<\/a><\/p>/s' ),
    'a flex row stays a row'     => array( 'div', 'section{display:flex;gap:10px}', '/<!-- wp:buttons (?![^>]*vertical)/' ),
) as $case => [ $tag, $css, $pattern ] ) {
    $html = '<style>.b{display:inline-block;padding:12px 20px;background:#234;color:#fff}' . $css . '</style><main><h1>Home</h1><section>'
        . "<$tag><a class=\"b\" href=\"#1\">Book now</a></$tag><$tag><a class=\"b\" href=\"#2\">See prices</a></$tag></section></main>";
    $markup = (string) ( ( new HtmlTransformer() )->transform($html, array( 'static_site' => true ))->toArray()['serialized_blocks'] ?? '' );
    if ( 1 !== preg_match($pattern, $markup) ) {
        throw new RuntimeException($case . ': ' . $markup);
    }
}
echo "Buttons in their own blocks passed.\n";
