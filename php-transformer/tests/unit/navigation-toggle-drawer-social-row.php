<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A header's link list moves off-screen below 768px and a menu toggle shows
// beside a hidden drawer. The drawer repeats the links and ends with a row of
// social icon links. That row becomes core/social-links, not a second menu,
// so the list still owns the toggle and becomes a responsive core/navigation
// whose open button replaces the toggle.

$links = '<li class="nav-item"><a class="nav-link" href="/#one">One</a></li><li class="nav-item"><a class="nav-link" href="/#two">Two</a></li>'
    . '<li class="nav-item"><a class="nav-link" href="/page-b/">Three</a></li>';
$social = '<div class="social"><a href="https://www.instagram.com/example/" target="_blank"><svg width="20" height="20" viewBox="0 0 20 20"><circle cx="10" cy="10" r="8"/></svg></a>'
    . '<a href="https://www.facebook.com/example" target="_blank"><svg width="20" height="20" viewBox="0 0 20 20"><rect x="2" y="2" width="16" height="16"/></svg></a></div>';
$css = '.bar{display:flex;align-items:center;justify-content:space-between}.end{display:flex;align-items:center}.menu{display:flex;gap:16px;list-style:none}'
    . '.toggle{display:none;cursor:pointer}.drawer{display:none}@media(max-width:767px){.links{position:fixed;left:-9999px;opacity:0}.toggle{display:flex}}';
$html = '<!doctype html><html><head><title>Home</title><style>' . $css . '</style></head><body>'
    . '<header class="site-header"><nav class="shell" aria-label="Main navigation"><div class="bar"><a class="brand" href="/"><h3>Brand</h3></a>'
    . '<div class="end"><div class="links"><ul class="menu">' . $links . '</ul></div>'
    . '<div class="slot"><div class="toggle" role="button" tabindex="0" aria-label="Open menu"><svg width="20" height="20" viewBox="0 0 20 20"><path d="M1 3h18v2H1zm0 6h18v2H1zm0 6h18v2H1z" fill="currentColor"/></svg></div>'
    . '<div class="drawer"><div class="drawer-list">' . $links . '<hr>' . $social . '</div></div></div>'
    . '</div></div></nav></header><main><h1>Home</h1><p>Text.</p></main></body></html>';

$markup = (string) ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['serialized_blocks'];

$failures = array();
preg_match_all('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $matches);
$responsive = 0;
foreach ( $matches[1] as $json ) {
    $attrs = json_decode($json, true);
    $classes = explode(' ', (string) ( $attrs['className'] ?? '' ));
    if ( 'mobile' === ( $attrs['overlayMenu'] ?? '' ) && in_array('blocks-engine-native-responsive-navigation', $classes, true) ) {
        ++$responsive;
    }
}
if ( 1 !== $responsive ) {
    $failures[] = 'The list becomes one responsive core/navigation that owns the toggle, got ' . $responsive . ' of ' . count($matches[1]) . ' navigations.';
}
if ( ! str_contains($markup, '<!-- wp:social-links') ) {
    $failures[] = 'The drawer\'s social icon row stays core/social-links.';
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo "Navigation toggle drawer social row passed\n";
