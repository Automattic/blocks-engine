<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A centred Bootstrap 3 navbar: the toggle targets the collapse wrapper, so
// the wrapper and the menu list become one core/navigation rooted at the
// wrapper. Before that conversion, toggle analysis probes the list on its own
// as a navigation candidate. A probe's block is discarded, so a probe must
// not install engine markers for the list: when a type rule (`ul{…}`) gives
// the list a host identity, the probe's semantic marker claimed the list's
// rule `.navbar .navbar-nav{display:inline-block;float:none}` for a class no
// emitted block carries. The menu then floated left instead of centring.

$html = '<!doctype html><html><head><meta charset="utf-8"><title>Example Shop</title><style>'
    . 'body{margin:0}ul{margin-top:0;margin-bottom:10px}.container{width:1170px;margin:0 auto}.col{text-align:center}'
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

// Every engine class a projected rule names must be on an emitted block.
preg_match_all('/\bblocks-engine-(?:semantic|navigation-list-box)-[0-9a-f]+-\d+\b/', $css, $classes);
foreach ( array_unique($classes[0]) as $class ) {
    if ( ! str_contains($markup, $class) ) {
        $fail('a rule targets ' . $class . ', which no emitted block carries');
    }
}

// The list's own rule still reaches the navigation.
preg_match_all('/([^{}]+)\{[^{}]*display:inline-block;float:none/', $css, $rules);
if ( ! in_array('.navbar .navbar-nav', array_map('trim', $rules[1]), true) ) {
    $fail('the list rule does not reach the navigation: ' . json_encode($rules[1]));
}

echo "Navigation probes leave the list's rules to the emitted navigation passed\n";
