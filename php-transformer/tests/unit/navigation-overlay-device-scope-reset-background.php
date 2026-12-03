<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A page captured as desktop and phone documents. The phone document has a
// hamburger that opens a full-screen menu sheet. Its stylesheet is scoped to
// the phone document (`[data-blocks-engine-capture-device-document="mobile"]`)
// and starts with a common reset that clears backgrounds on div, ul, nav, ...
// with `background:0 0`.
//
// The scope's "mobile" is not a menu panel name, and `0 0` is a background
// position, not a paint. Neither may become the open menu's background:
// `background:0 0!important` on every list navigation overlay made the open
// menu transparent, with its links drawn over the page content.

$m = ':where([data-blocks-engine-capture-device-document="mobile"])';
$d = ':where([data-blocks-engine-capture-device-document="desktop"])';
$doc = static function (string $kind, bool $phone): string {
    $items = '<li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/news/">News</a></li>'
        . '<li><ul><li><a href="/give/#monthly">Monthly</a></li><li><a href="/give/#once">Once</a></li></ul></li>'
        . '<li><a href="/contact/">Contact</a></li>';
    $desktopItems = '<li class="item"><a href="/">Home</a></li><li class="item"><a href="/about/">About</a></li><li class="item"><a href="/news/">News</a></li>'
        . '<li class="item has-sub"><a href="/give/">Give</a><ul class="sub"><li><a href="/give/#monthly">Monthly</a></li><li><a href="/give/#once">Once</a></li></ul></li>'
        . '<li class="item"><a href="/contact/">Contact</a></li>';
    $nav = $phone
        ? '<nav class="tiny" aria-label="Site"><div class="overlay"><div class="overlay-content"><div class="sheet"></div></div></div>'
            . '<ul aria-hidden="true" style="display:none">' . $items . '</ul>'
            . '<button type="button" aria-haspopup="true" aria-label="Open menu" class="burger"><svg class="lines" viewBox="0 0 17 17"><line x2="100%" y1="2" y2="2"></line><line x2="100%" y1="8" y2="8"></line><line x2="100%" y1="14" y2="14"></line></svg></button></nav>'
        : '<nav class="main" aria-label="Site"><ul class="menu">' . $desktopItems . '</ul></nav>';

    return '<div class="data-blocks-engine-capture-' . $kind . '-document" data-blocks-engine-capture-device-document="' . $kind . '" data-blocks-engine-capture-document-scope="">'
        . '<header class="site-header"><div class="bar"><a class="brand" href="/">Brand</a>' . $nav . '</div></header>'
        . '<main><section class="hero"><h1>Example Page</h1><p>Body text.</p></section></main></div>';
};
$css = '.data-blocks-engine-capture-mobile-document{display:none!important}'
    . '@media(max-width:767px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}'
    . 'body{margin:0}ul{list-style:none;margin:0;padding:0}'
    . $m . ' div,' . $m . ' ul,' . $m . ' li,' . $m . ' nav,' . $m . ' a,' . $m . ' button{background:0 0;border:0;margin:0;padding:0}'
    . '.site-header{background:#1d3b4f;color:#fff}.bar{display:flex;align-items:center;justify-content:space-between;height:60px;padding:0 16px}'
    . $d . ' .menu{display:flex;gap:24px}' . $d . ' .sub{display:none}'
    . '.hero{background:#2c6e8f;color:#fff;min-height:600px}'
    . $m . ' .tiny{position:relative;width:50px;height:50px;z-index:2}'
    . $m . ' .tiny .burger{width:100%;height:100%;background-color:#1d3b4f}' . $m . ' .tiny .lines{width:20px;height:17px;stroke:#fff}'
    . $m . ' .tiny .overlay{position:fixed;pointer-events:none;transform:translate(100%)}'
    . $m . ' .tiny .sheet{background-color:#2a1d3b;opacity:0;width:100%;height:100%}';
$body = $doc('desktop', false) . $doc('mobile', true);
$cases = array(
    'device-scoped reset' => array( '', array() ),
    'capture scope alone is not a panel name' => array(
        $m . ' nav{background:#abc}.data-blocks-engine-capture-mobile-document nav{background:#def}',
        array(),
    ),
    'a position-only reset does not replace real panel paint' => array(
        $m . ' nav .overlay{background:#abc}' . $m . ' nav .overlay{background:0 0}',
        array( '#abc!important' ),
    ),
);
$failures = array();
foreach ( $cases as $label => [$extraCss, $expectedBackgrounds] ) {
    $html = '<!doctype html><html lang="en"><head><style>' . $css . $extraCss . '</style></head><body>'
        . $body . '</body></html>';
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'website/index.html',
        'files' => array( 'website/index.html' => $html ),
    ))->toArray();
    $markup = (string) ( $result['serialized_blocks'] ?? '' );
    if ( ! str_contains($markup, 'blocks-engine-native-responsive-navigation') || ! str_contains($markup, 'blocks-engine-list-navigation') ) {
        $failures[] = $label . ': The phone menu becomes a responsive list navigation';
    }

    $backgrounds = array();
    array_walk_recursive($result, static function ($value) use (&$backgrounds): void {
        if ( is_string($value) && str_contains($value, 'is-menu-open') ) {
            preg_match_all('/\.wp-block-navigation\.blocks-engine-list-navigation \.wp-block-navigation__responsive-container\.is-menu-open\{background:([^}]*)\}/', $value, $matches);
            $backgrounds = array_merge($backgrounds, $matches[1]);
        }
    });
    if ( $expectedBackgrounds !== array_values(array_unique($backgrounds)) ) {
        $failures[] = $label . ': Unexpected list navigation overlay backgrounds: [' . implode(', ', array_unique($backgrounds)) . ']';
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo "Navigation overlay device scope reset background passed\n";
