<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A Bootstrap 3 navbar: a toggle targets the collapse wrapper around the menu
// list, so the wrapper and the list become one core/navigation. Core renders
// the block's classes on the `<nav>` root and on its inner
// `ul.wp-block-navigation__container`. The wrapper's rules
// (`.navbar-collapse.collapse{display:block!important}`) must style the root
// only: on the container they beat the list's own `display:inline-block`, so
// the list stops containing its floated items and is no longer centred.
// For the same reason the engine's flex row for a responsive navigation's
// container must not replace the list's own display either.

$html = '<!doctype html><html><head><meta charset="utf-8"><title>Example Shop</title><style>'
    . 'body{margin:0}.container{width:1170px;margin:0 auto}.col{text-align:center}'
    . '.nav{margin:0;padding:0;list-style:none}.nav>li{position:relative;display:block}.nav>li>a{display:block;padding:10px 8px}'
    . '.collapse{display:none}.navbar-toggle{display:block}'
    . '@media (min-width:768px){.navbar-toggle{display:none}.navbar-nav{float:left}.navbar-nav>li{float:left}'
    . '.navbar-collapse.collapse{display:block!important}'
    . '.navbar .navbar-nav{display:inline-block;float:none;vertical-align:top}'
    . '.navbar .navbar-collapse{text-align:center}}'
    . '</style></head><body><header><div class="container"><div class="col"><nav class="navbar">'
    . '<div class="navbar-header"><button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target=".navbar-collapse"><span class="sr-only">Menu</span>=</button></div>'
    . '<div class="navbar-collapse collapse"><ul class="nav navbar-nav">'
    . '<li class="active"><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/services/">Services</a></li><li><a href="/contact/">Contact</a></li>'
    . '</ul></div></nav></div></div></header><main><h1>Welcome</h1></main></body></html>';

$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) ($result['serialized_blocks'] ?? '');
$css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

$fail = static function (string $message): never {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    exit(1);
};

// Precondition: the wrapper and the list are one navigation block.
if ( 1 !== preg_match('/<!-- wp:navigation \{"className":"[^"]*\bnavbar-collapse collapse\b[^"]*\bnavbar-nav\b/', $markup) ) {
    $fail('the collapse wrapper and the menu list are not one core/navigation');
}

// Selectors of the rules that declare $declaration.
$selectors = static function (string $declaration) use ($css): array {
    preg_match_all('/([^{}]+)\{[^{}]*' . preg_quote($declaration, '/') . '/', $css, $matches);
    return array_map('trim', $matches[1]);
};

foreach ( array( 'display:block!important', 'display:none', 'text-align:center' ) as $declaration ) {
    foreach ( $selectors($declaration) as $selector ) {
        if ( str_contains($selector, 'collapse') && ! str_contains($selector, ':not(.wp-block-navigation__container)') ) {
            $fail('wrapper rule reaches the list container: ' . $selector . '{' . $declaration . '}');
        }
    }
}

// The list's own rule still reaches the container.
if ( ! in_array('.navbar .navbar-nav', $selectors('display:inline-block'), true) ) {
    $fail('the list rule changed: ' . json_encode($selectors('display:inline-block')));
}

// The engine's flex row skips the container of a wrapper-rooted navigation.
if ( 1 !== preg_match('/<!-- wp:navigation \{"className":"[^"]*\bblocks-engine-list-wrapper-navigation\b/', $markup) ) {
    $fail('the wrapper-rooted navigation has no list-wrapper marker');
}
foreach ( $selectors('display:flex}') as $selector ) {
    if ( str_ends_with($selector, '.wp-block-navigation__container') && str_contains($selector, 'blocks-engine-native-responsive-navigation')
        && ! str_contains($selector, ':not(.blocks-engine-list-wrapper-navigation)') ) {
        $fail('the engine flex row reaches the list container: ' . $selector);
    }
}

echo "Merged collapse wrapper rules stay on the navigation root passed\n";
