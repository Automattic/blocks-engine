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

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$box = 'padding:12px 24px;border-radius:60px';
$cases = array(
    'any class' => array( 'button', ".button{background:#ffcf52;$box}", array( '|' => 'background:#ffcf52;border-radius:60px' ) ),
    'state class' => array( 'active', ".active{background:#ffcf52;$box}", array( '|' => 'background:#ffcf52;border-radius:60px' ) ),
    'gradient and shadow' => array( 'button', ".button{background:linear-gradient(#ffcf52,#f80);box-shadow:0 1px #000;$box}", array( '|' => 'background:linear-gradient(#ffcf52,#f80);border-radius:60px;box-shadow:0 1px #000' ) ),
    'a corner of its own' => array( 'button', ".button{background:#ffcf52;$box;border-top-left-radius:0}", array( '|' => 'background:#ffcf52;border-radius:60px;border-top-left-radius:0' ) ),
    'hover and phones' => array( 'button', ".button{background:#ffcf52;$box}a:hover{background:#111}@media (max-width:600px){.button{background:#0a0}}", array( '|' => 'background:#ffcf52;border-radius:60px', '(max-width:600px)|' => 'background:#0a0', '|:hover' => 'background:#111' ) ),
    'phones only' => array( 'button', "@media (max-width:600px){.button{background:#0a0;$box}}", array( '(max-width:600px)|' => 'background:#0a0;border-radius:60px;padding:12px 24px' ) ),
    'hover on phones only' => array( 'button', ".button{background:#ffcf52;$box}@media (max-width:600px){a:hover{background:#111}}", array( '|' => 'background:#ffcf52;border-radius:60px', '(max-width:600px)|:hover' => 'background:#111' ) ),
    'focus from the keyboard' => array( 'button', ".button{background:#ffcf52;$box}a:focus-visible{background:#111}", array( '|' => 'background:#ffcf52;border-radius:60px', '|:focus-visible' => 'background:#111' ) ),
    'phones restore the resting fill on hover' => array( 'button', ".button{background:#ffcf52;$box}a:hover{background:#111}@media (max-width:600px){a:hover{background:#ffcf52}}", array( '|' => 'background:#ffcf52;border-radius:60px', '|:hover' => 'background:#111', '(max-width:600px)|:hover' => 'background:#ffcf52' ) ),
    'important on phones' => array( 'button', '.button{background:#ffcf52!important;padding:10px!important}a{background:#00f!important}@media (max-width:600px){.button{padding:4px!important}}', array( '|' => 'background:#ffcf52!important', '(max-width:600px)|' => 'padding:4px!important' ) ),
    'hover in a layer' => array( 'button', ".button{background:#ffcf52;$box}a:hover{background:#111}@layer theme{a:hover{background:#0a0}}", array( '|' => 'background:#ffcf52;border-radius:60px', '|:hover' => 'background:#111' ) ),
    'hover that loses' => array( 'button', "a:hover{background:#111}nav .button{background:#ffcf52;$box}", array( '|' => 'background:#ffcf52;border-radius:60px' ) ),
    'a stronger longhand' => array( 'button', ".button{background:#ffcf52;$box}a[aria-current]{background-color:#0a0}", array( '|' => 'background:#ffcf52;background-color:#0a0;border-radius:60px' ) ),
    'a longhand stronger than the phone rule' => array( 'button', ".button{background:#ffcf52;$box}a[aria-current]{background-color:#00f}@media (max-width:600px){.button{background:#0a0}}", array( '|' => 'background:#ffcf52;background-color:#00f;border-radius:60px', '(max-width:600px)|' => 'background:#0a0;background-color:#00f' ) ),
    'layers in their declared order' => array( 'button', "@layer b,a;.button{{$box}}@layer a{a:hover{background:#111}}@layer b{.button{background:#ffcf52}a:hover{background:#0a0}}", array( '|' => 'background:#ffcf52;border-radius:60px', '|:hover' => 'background:#111' ) ),
    'important padding on every side' => array( 'button', '.button{background:#ffcf52;padding:12px 24px!important}', array( '|' => 'background:#ffcf52' ), 'padding-top:0!important;padding-right:0!important;padding-bottom:0!important;padding-left:0!important' ),
    'important padding' => array( 'button', '.button{background:#ffcf52;padding-left:24px!important}', array( '|' => 'background:#ffcf52' ), 'padding-left:0!important' ),
    // These rules reach the link by themselves.
    'no class of its own' => array( '', 'a[aria-current]{background:red;border-radius:20px;border-top-left-radius:0}a:hover{background:blue}', array() ),
);
foreach ( $cases as $name => $case ) {
    list($class, $style, $expected) = $case;
    $html = '<!doctype html><html><head><style>nav{display:flex;gap:30px}' . $style . '</style></head><body>'
        . '<header><nav><a href="#visit">Visit</a><a' . ( '' === $class ? '' : ' class="' . $class . '"' ) . ' href="donate.html" aria-current="page">Donate</a></nav></header><main><p>Text</p></main></body></html>';
    $css = implode("\n", array_column(( new HtmlTransformer() )->transform($html)->toArray()['assets'], 'content'));
    preg_match_all('/(?:@media ([^{]*)\{)?[^{}]*>\.wp-block-navigation-item__content\[aria-current="page"\](:[\w-]+)?\{([^}]*(?:background|border-radius|padding)[^}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $paint = array();
    foreach ( $rules as $rule ) $paint[ $rule[1] . '|' . $rule[2] ] = $rule[3];
    if ( $expected !== $paint ) {
        throw new RuntimeException("$name: the current link paints " . json_encode($expected) . ', got ' . json_encode($paint));
    }
    preg_match_all('/:has\(>\.wp-block-navigation-item__content\[aria-current="page"\]\)\{([^}]*)\}/', $css, $item);
    $reset = implode(';', $item[1]);
    if ( array() !== $expected && ( ! str_contains($reset, 'background:none') || ! preg_match('/' . ( $case[3] ?? 'padding(?:-left)?:0' ) . '/', $reset) ) ) {
        throw new RuntimeException("$name: its item drops the fill and padding, got $reset");
    }
}

// Every page of a site loads these rules, and each page has a current link.
// A button is painted there, not whichever link is current; a state class is
// on every page's own.
foreach ( array( 'button' => array( 3 ), 'active' => array( 1, 2, 3 ) ) as $class => $expected ) {
    $files = array();
    foreach ( array( 'index', 'about', 'donate' ) as $page ) {
        $links = '';
        foreach ( array( 'index', 'about', 'donate' ) as $target ) {
            $wears = 'button' === $class ? 'donate' === $target : $page === $target;
            $links .= '<a href="' . $target . '.html"' . ( $wears ? ' class="' . $class . '"' : '' ) . ( $page === $target ? ' aria-current="page"' : '' ) . '>' . $target . '</a>';
        }
        $files[ $page . '.html' ] = '<!doctype html><html><head><title>' . $page . "</title><style>nav{display:flex}nav .$class{background:#ffcf52;$box}</style></head><body><header><nav>$links</nav></header><main><h1>$page</h1></main></body></html>";
    }
    $css = implode("\n", array_column(( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray()['assets'], 'content'));
    preg_match_all('/navigation-item(?::nth-child\((\d+)\))?>\.wp-block-navigation-item__content\[aria-current="page"\]\{[^}]*background:#ffcf52/', $css, $rules);
    $positions = array_values(array_unique(array_map('intval', $rules[1])));
    sort($positions);
    if ( $expected !== $positions ) {
        throw new RuntimeException("$class: the fill belongs to links " . json_encode($expected) . ', got ' . json_encode($positions));
    }
}

// Selectors keep the spacing they are written with, so rules spread over
// several lines must read the same, for this link and for a menu button.
$spaced = "\n.button {\n  background: #ffcf52;\n  $box;\n}\na:hover {\n  background: #111;\n}\n.toggle {\n  border: 2px solid #111;\n  font: 600 17px/1.2 serif;\n}\n@media (min-width: 700px) {\n  .toggle {\n    display: none;\n  }\n}\n";
$css = static function (string $style): string {
    $html = '<!doctype html><html><head><style>nav{display:flex}@media (max-width:699px){#menu{display:none}}' . $style . '</style></head><body><header><button class="toggle" aria-expanded="false" aria-controls="menu">Menu</button>'
        . '<nav id="menu"><a href="#visit">Visit</a><a class="button" href="donate.html" aria-current="page">Donate</a></nav></header><main><p>Text</p></main></body></html>';
    $css = implode("\n", array_column(( new HtmlTransformer() )->transform($html)->toArray()['assets'], 'content'));
    preg_match_all('/(?:responsive-container-open|\[aria-current="page"\](?::hover)?)\{[^}]*\}/', $css, $rules);
    return preg_replace('/\s+/', '', implode("\n", $rules[0]));
};
$rules = $css($spaced);
if ( ! str_contains($rules, 'border:2pxsolid#111') || ! str_contains($rules, 'background:#ffcf52') || $css(preg_replace('/\s*([{};:])\s*/', '$1', $spaced)) !== $rules ) {
    throw new RuntimeException('Rules read the same however they are spaced, got ' . $rules);
}
echo "Navigation current direct link fill passed\n";
