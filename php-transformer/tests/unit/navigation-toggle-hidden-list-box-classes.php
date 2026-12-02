<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A header holds a link list wrapper and a separate menu toggle. In the
// middle and phone device documents the wrapper's class moves it off-screen
// (fixed, far left, transparent) and the toggle shows instead. The toggle's
// navigation renders Core's open button in the toggle's slot, so the
// wrapper's off-screen class must not ride along onto it: that would move
// the hamburger off-screen too.

$header = static function (string $kind, bool $toggle): string {
    $links = '<li class="item"><a class="link" href="/#one">One</a></li><li class="item"><a class="link" href="/#two">Two</a></li>'
        . '<li class="item"><a class="link" href="/page-b/">Three</a></li><li class="cta-item"><a class="btn" href="/#four">Four</a></li>';

    return '<div class="data-blocks-engine-capture-' . $kind . '-document" data-blocks-engine-capture-document-scope="">'
        . '<header class="site-header"><nav class="bar" aria-label="Main navigation"><a class="brand" href="/"><h3>Brand</h3></a>'
        . '<div class="end"><div class="links" style="min-width:0"><ul class="menu">' . $links . '</ul></div>'
        . ( $toggle
            ? '<div class="slot"><div class="toggle" role="button" tabindex="0" aria-label="Open menu"><svg width="20" height="20" viewBox="0 0 20 20"><path d="M1 3h18v2H1zm0 6h18v2H1zm0 6h18v2H1z" fill="currentColor"/></svg></div>'
                . '<div class="drawer"><div class="drawer-list">' . str_replace('<ul', '<div', $links) . '</div></div></div>'
            : '' )
        . '</div></nav></header><main><h1>Hello</h1><p>Body text.</p></main></div>';
};
$offScreen = '{display:inline-block!important;position:fixed;top:0;left:-9999px;opacity:0;pointer-events:none;white-space:nowrap}';
$css = '.bar{display:flex;align-items:center;justify-content:space-between}.end{display:flex;align-items:center}'
    . '.menu{display:flex;gap:16px;list-style:none;align-items:center}.toggle{display:flex;cursor:pointer;margin-left:16px}.drawer{display:none}'
    . '.data-blocks-engine-capture-middle-document,.data-blocks-engine-capture-mobile-document{display:none!important}'
    . '@media(max-width:767px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}'
    . ':where(.data-blocks-engine-capture-middle-document) .links' . $offScreen
    . ':where(.data-blocks-engine-capture-mobile-document) .links' . $offScreen;
$html = '<!doctype html><html><head><style>' . $css . '</style></head><body>'
    . $header('desktop', false) . $header('middle', true) . $header('mobile', true) . '</body></html>';

$result = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array( 'website/index.html' => $html ),
))->toArray();
$markup = (string) ( $result['serialized_blocks'] ?? '' );

$failures = array();
preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $matches);
$toggleNavigations = array();
foreach ( $matches[1] as $json ) {
    $attrs = json_decode($json, true);
    $classes = explode(' ', (string) ( $attrs['className'] ?? '' ));
    if ( in_array('blocks-engine-native-responsive-navigation', $classes, true) ) {
        $toggleNavigations[] = $classes;
    }
}
// One per toggle copy that keeps its document: the middle copy's own
// toggle, the phone copy's, or the phone toggle alone where the middle
// document is not kept apart.
if ( array() === $toggleNavigations ) {
    $failures[] = 'The menu toggle becomes a responsive core/navigation';
}
foreach ( $toggleNavigations as $classes ) {
    if ( in_array('links', $classes, true) ) {
        $failures[] = 'The toggle navigation does not take the off-screen list wrapper class: ' . implode(' ', $classes);
    }
    if ( ! in_array('menu', $classes, true) ) {
        $failures[] = 'The toggle navigation keeps the link list class: ' . implode(' ', $classes);
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo "Navigation toggle hidden list box classes passed\n";
