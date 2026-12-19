<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A Bootstrap 3 style centred menu: the list is an inline-block box that its
// column's text-align centres, and its items float left inside that box.
// core/navigation renders the list's box on its root, so the root has to stay
// inline-level (inline-flex); a block-level flex row fills the column and
// starts the items at its left edge.

$page = static fn (string $css): string => '<!doctype html><html><head><meta charset="utf-8"><title>Example Shop</title>'
    . '<style>body{margin:0}.container{width:1170px;margin:0 auto}.col{text-align:center}'
    . '.nav{margin:0;padding:0;list-style:none}.nav>li{position:relative;display:block}.nav>li>a{display:block;padding:10px 8px}'
    . $css . '</style></head>'
    . '<body><header><div class="container"><div class="col"><nav class="navbar"><div class="navbar-collapse"><ul class="nav navbar-nav">'
    . '<li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/services/">Services</a></li><li><a href="/contact/">Contact</a></li>'
    . '</ul></div></nav></div></div></header><main><h1>Welcome</h1></main></body></html>';

// Display declarations the projected list-box rules give the navigation root.
$rootDisplays = static function (array $result): array {
    $css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    preg_match_all('/[^{}]*navigation-list-box[^{}]*\{[^{}]*?display:([a-z-]+)/', $css, $matches);
    return $matches[1];
};

foreach ( array(
    'inline-block list of floats' => array( '.navbar-nav{display:inline-block}.navbar-nav>li{float:left}', array( 'inline-flex' ) ),
    'media inline-block list of floats' => array( '@media (min-width:768px){.navbar-nav{float:left}.navbar-nav>li{float:left}.navbar .navbar-nav{display:inline-block;float:none;vertical-align:top}}', array( 'inline-flex' ) ),
    // A block list fills its column; its root stays a block-level row.
    'block list of floats' => array( '.navbar-nav{display:block}.navbar-nav>li{float:left}', array( 'flex' ) ),
) as $variant => [$css, $expected] ) {
    $displays = $rootDisplays((new HtmlTransformer())->transform($page($css))->toArray());
    if ( $expected !== $displays ) {
        fwrite(STDERR, 'FAIL: ' . $variant . ' root display: ' . json_encode($displays) . PHP_EOL);
        exit(1);
    }
}

echo "Inline navigation list box display passed\n";
