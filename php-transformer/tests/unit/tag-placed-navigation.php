<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

// Core sets `position:relative` by class. Tag-marked menus need their author
// positions restated above that baseline without changing the author cascade.
$cases = array(
    'nav' => array('nav{position:absolute;left:50%}', '', true),
    'header nav, on phones' => array('@media(max-width:600px){header nav{position:fixed;bottom:0}}', '', true),
    'already relative' => array('nav{position:relative}', '', false),
    'a class rule outweighs Core by itself' => array('.main{position:absolute}', ' class="main"', false),
);
foreach ( $cases as $name => [ $css, $attributes, $expected ] ) {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>header{display:flex}' . $css . '</style></head><body><header><b>Shop</b><nav' . $attributes . '><a href="#a">One</a><a href="#b">Two</a></nav></header><main><p>Text</p></main></body></html>')->toArray();
    $styles = implode('', array_column($result['assets'], 'content'));
    $restated = 1 === preg_match('/\.wp-block-navigation\{position:(?:absolute|fixed)\}/', $styles);
    if ( $expected !== $restated ) {
        throw new RuntimeException("$name: the menu's place is wrong.\n$styles");
    }
}

$responsive = 'header{gap:40px}nav{position:fixed;bottom:0;left:0;display:flex;gap:16px}@media(max-width:600px){nav{position:relative}}';
$classReset = 'header{position:relative;justify-content:space-between}.menu{position:static;transform:none}nav{position:absolute;left:50%;transform:translateX(-50%)}';
$failures = array();
foreach ( array(
    array($responsive, '', '', 390, array('position' => 'relative')),
    array($responsive, '', '', 1440, array('position' => 'fixed')),
    array($classReset, ' class="menu"', '<a href="#call">Call</a>', 390, array('position' => 'static', 'transform' => 'none')),
    array($classReset, ' class="menu"', '<a href="#call">Call</a>', 1440, array('position' => 'static', 'transform' => 'none')),
) as [$css, $attributes, $after, $width, $expected] ) {
    $result = ( new HtmlTransformer() )->transform('<!doctype html><style>header{display:flex}' . $css . '</style><header><b>Shop</b><nav' . $attributes . '><a href="#one">One</a> <a href="#two">Two</a></nav>' . $after . '</header><main><h1>Shop</h1></main>')->toArray();
    $active = '.wp-block-navigation{position:relative}';
    ( new CssStylesheetTransformer() )->visitStyleRules(implode("\n", array_column($result['assets'], 'content')), static function (string $selector, string $body, array $conditions) use (&$active, $width): void {
        foreach ( $conditions as $condition ) {
            if ( ! str_starts_with($condition, '@media') || ! CssCascade::mediaConditionApplies(substr($condition, 6), $width) ) return;
        }
        $active .= $selector . '{' . $body . '}';
    });
    $dom = new DOMDocument();
    $dom->loadHTML(StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($result['serialized_blocks']), LIBXML_NOERROR);
    $menu = $dom->getElementsByTagName('nav')->item(0);
    if ( ! $menu instanceof DOMElement ) throw new RuntimeException('Expected a lowered navigation block.');
    $actual = ( new StaticCssCascade($dom, $active) )->resolve($menu, array_keys($expected), array());
    if ( $expected !== $actual ) {
        $failures[] = "$width px: expected " . json_encode($expected) . ', got ' . json_encode($actual);
    }
}
if ( array() !== $failures ) throw new RuntimeException(implode("\n", $failures));

echo "Menu placed by its tag passed\n";
