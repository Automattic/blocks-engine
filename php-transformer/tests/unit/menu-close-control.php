<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A slide-out menu's close button sits beside the menu and names it by id. When
// Core's overlay closes that menu, or the button is never painted and no script
// drives it, the button has no job left and must not stay behind as raw HTML.

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$css = '<style>.off{display:none!important}.close{position:fixed;top:0;right:0}.drawer{position:fixed;top:0;left:100%;width:100%}'
    . '@media(min-width:768px){.on-md{display:block!important}.narrow{display:none!important}}</style>';
$links = '<ul><li><a href="/a/">Alpha</a></li><li><a href="/b/">Beta</a></li><li><a href="/c/">Gamma</a></li></ul>';
$menu = '<nav id="drawer" class="drawer narrow">' . $links . '</nav>';
$close = static fn (string $class, string $target, string $label = 'Close'): string => '<button type="button" class="close ' . $class . '" data-action="close" data-target="' . $target
    . '" aria-label="' . $label . '"><svg class="icon"><use xlink:href="#icon-x"></use></svg></button>';
$transform = static fn (string $body): array => ( new HtmlTransformer() )->transform($css . '<header><a href="/">Brand</a>' . $body . '</header><main><h1>Title</h1><p>Text.</p></main>')->toArray();
$keeps = static fn (array $result): bool => str_contains((string) $result['serialized_blocks'], 'data-action="close"');

foreach ( array( 'drawer', '#drawer' ) as $target ) {
    $result = $transform($close('off', $target) . $menu);
    $markup = (string) $result['serialized_blocks'];
    $assert(! str_contains($markup, '<!-- wp:html') && ! $keeps($result), 'a never-painted menu close button leaves no raw HTML: ' . $markup);
    $assert(1 === substr_count($markup, '<!-- wp:navigation ') && 3 === substr_count($markup, '<!-- wp:navigation-link '), 'the menu keeps its navigation and links');
    $assert(! str_contains((string) json_encode($result['fallbacks'] ?? array()), 'data-action'), 'the dropped button is not reported as a kept static control');
}

// A device copy suffixes the menu's id; the button still names the authored one.
$copy = str_replace('id="drawer"', 'id="drawer--data-blocks-engine-capture-mobile"', $menu);
$assert(! $keeps($transform($close('off', 'drawer') . $copy)), 'the button of a device copy is dropped without the original menu');
$assert(! $keeps($transform($close('off', 'drawer') . $menu . $close('off', 'drawer') . $copy)), 'the buttons of both copies are dropped');

// Core's overlay replaces the menu, so even a painted close button is surplus.
$toggle = '<button type="button" class="menu-toggle" aria-controls="drawer" aria-expanded="false" aria-label="Menu"><span></span></button>';
$collapsing = '<style>.menu-toggle{display:none}@media(max-width:767px){.menu-toggle{display:block}#drawer{display:none}}</style>' . $toggle . $close('', 'drawer') . '<nav id="drawer">' . $links . '</nav>';
$result = $transform($collapsing);
$assert(str_contains((string) $result['serialized_blocks'], '"overlayMenu":"mobile"'), 'the collapsing menu uses Core\'s overlay: ' . $result['serialized_blocks']);
$assert(! $keeps($result), 'Core\'s overlay brings the close button: ' . $result['serialized_blocks']);

$kept = array(
    'a dialog'                       => $close('off', 'box') . '<div id="box" role="dialog"><p>Offer</p></div>' . $menu,
    'a navigation dialog'            => $close('off', 'box') . '<nav id="box" role="dialog">' . $links . '</nav>',
    'a side cart holding links'      => $close('off', 'cart') . '<aside id="cart"><h2>Cart</h2><p>Empty</p><nav>' . $links . '</nav></aside>',
    'a banner'                       => $close('off', 'notice') . '<div id="notice"><p>We use cookies.</p></div>' . $menu,
    'a banner and the menu'          => $close('off', 'drawer notice') . '<div id="notice"><p>We use cookies.</p></div>' . $menu,
    'no named target'                => $close('off', '') . $menu,
    'a menu, painted at some width'  => $close('off on-md', 'drawer') . $menu,
    'a menu, but named otherwise'    => $close('off', 'drawer', 'Search') . $menu,
);
foreach ( $kept as $name => $body ) {
    $assert($keeps($transform($body)), 'a close button is kept for ' . $name);
}

$wired = static fn (string $script): string => (string) ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files'      => array(
        'index.html' => '<html><head>' . $css . '</head><body><header>' . $close('off', 'drawer') . $menu . '</header><main><h1>Title</h1></main><script src="menu.js"></script></body></html>',
        'menu.js'    => $script,
    ),
))->toArray()['serialized_blocks'];
$assert(! str_contains($wired('console.log("ready")'), 'Close'), 'an unrelated script does not keep the button');
$markup = $wired('document.querySelector(".close").addEventListener("click",function(){document.getElementById("drawer").classList.remove("open")})');
$assert(str_contains($markup, 'Close') && ! str_contains($markup, '<!-- wp:html'), 'a button a source script drives stays as a block: ' . $markup);

fwrite(STDOUT, "Menu close control tests passed\n");
