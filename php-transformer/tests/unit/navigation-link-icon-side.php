<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Core saves only a menu link's words, so its icon is drawn beside them: on the
// side the source has it, in the link's own colour, clear of the author's marks.
$icon = '<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor"><path d="M2 8h12"/></svg>';
$cases = array(
    'icon after the words' => array( '', 'Visit ' . $icon, '__content::after', 'background-color:currentColor' ),
    'icon after a span' => array( '', '<span>Visit</span>' . $icon, '__content::after', 'background-color:currentColor' ),
    'icon before the words' => array( '', $icon . ' Visit', '__content::before', 'background-color:currentColor' ),
    'its own colours' => array( '', 'Visit ' . str_replace('fill="none"', 'fill="#c00"', $icon), '__content::after', 'background-image:url(' ),
    'the link already has a mark there' => array( '.cta::after{content:"";background:red}', 'Visit ' . $icon, '__label::after', 'background-color:currentColor' ),
);
foreach ( $cases as $name => [ $css, $link, $place, $paint ] ) {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>nav{display:flex}' . $css . '</style></head><body><header><nav><a href="#a">Menu</a><a class="cta" href="#b">' . $link . '</a></nav></header><main><p>Text</p></main></body></html>')->toArray();
    $styles = implode('', array_column($result['assets'], 'content'));
    if ( 1 !== preg_match('/-icon-[a-f0-9]{12}[^{}]*' . $place . '\{[^{}]*' . preg_quote($paint, '/') . '/', $styles) ) {
        throw new RuntimeException("$name:\n$styles");
    }
}

echo "Menu link icon side passed\n";
