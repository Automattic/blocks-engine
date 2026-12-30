<?php
declare(strict_types=1);

/**
 * The space between two `display:block` spans paints nothing on the page, but
 * the editor gives it an empty line of its own (#10433).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach ( array(
    'the space joins the line before it'  => array( '.line{display:block}', '/loaves <\/mark><mark/' ),
    'inline text keeps its space between' => array( '.line{color:red}', '/loaves<\/mark> <mark/' ),
    'a phone rule may make lines inline'  => array( '.line{display:block}@media(max-width:600px){.line{display:inline}}', '/loaves<\/mark> <mark/' ),
    'painted spaces stay where they are'  => array( '.line{display:block}h2{white-space:pre-wrap}', '/loaves<\/mark> <mark/' ),
) as $case => [ $css, $pattern ] ) {
    $html = '<style>' . $css . '</style><main><h1>Home</h1><h2><span class="line">Two loaves</span> <span class="line">for one</span></h2></main>';
    $markup = (string) ( ( new HtmlTransformer() )->transform($html, array( 'static_site' => true ))->toArray()['serialized_blocks'] ?? '' );
    if ( 1 !== preg_match($pattern, $markup) ) {
        throw new RuntimeException($case . ': ' . $markup);
    }
}
echo "Space between block lines passed.\n";
