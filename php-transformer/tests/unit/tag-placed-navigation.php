<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Core sets `position:relative` on its menu by class, which outweighs a rule
// written for the bare tag. That rule is restated at Core's own weight, so a
// later class rule still wins.
$cases = array(
    'nav' => array('nav{position:absolute;left:50%}', '', 1),
    'header nav, on phones' => array('@media(max-width:600px){header nav{position:fixed;bottom:0}}', '', 1),
    'already relative' => array('nav{position:relative}', '', 0),
    'a class rule outweighs Core by itself' => array('.main{position:absolute}', ' class="main"', 0),
);
foreach ( $cases as $name => [ $css, $attributes, $expected ] ) {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>header{display:flex}' . $css . '</style></head><body><header><b>Shop</b><nav' . $attributes . '><a href="#a">One</a><a href="#b">Two</a></nav></header><main><p>Text</p></main></body></html>')->toArray();
    $styles = implode('', array_column($result['assets'], 'content'));
    $restated = preg_match_all('/(?<!editor-styles-wrapper ):where\([^{}]*\)\.wp-block-navigation\{position:(?:absolute|fixed)\}/', $styles);
    if ( $expected !== $restated ) {
        throw new RuntimeException("$name: restated $restated times.\n$styles");
    }
}

echo "Menu placed by its tag passed\n";
