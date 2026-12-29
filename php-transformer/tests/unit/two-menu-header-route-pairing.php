<?php
declare(strict_types=1);

/**
 * A header holds a phone menu and a desktop menu with the same links, and one
 * route lacks the phone menu. Each menu still pairs with its own copy on the
 * other routes, so the class its items carry is not read as current state and
 * its row height reaches every item, not only the current one.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$menu = static function (string $id, string $item, string $route): string {
    $items = '';
    foreach (array( 'Home' => '/index.html', 'About' => '/about/index.html', 'Contact' => '/contact/index.html' ) as $label => $href) {
        $current = $route === $href;
        $items .= '<li class="' . $item . ($current ? ' picked" aria-current="page' : '') . '"><div class="row"><span class="wrap"><a class="label" href="' . $href . '">' . $label . '</a></span></div></li>';
    }
    return '<nav id="' . $id . '" class="' . $id . '" aria-label="Site"><ul>' . $items . '</ul></nav>';
};
$page = static fn (string $route, bool $phone): string => '<!doctype html><html><head><style>'
    . '.phone-item .row{height:56px;display:grid}.phone-item.picked>.row{background-color:rgb(9,9,9)}'
    . '.desktop-item .row{height:31px;display:grid}.desktop-item.picked>.row{background-color:rgb(8,8,8)}'
    . '</style></head><body><header>' . ($phone ? $menu('phone-menu', 'phone-item', $route) : '') . $menu('desktop-menu', 'desktop-item', $route) . '</header><main><h1>Title</h1><p>' . $route . '</p></main></body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        'website/index.html' => $page('/index.html', true),
        'website/about/index.html' => $page('/about/index.html', true),
        'website/contact/index.html' => $page('/contact/index.html', false),
    ),
))->toArray();

$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets']));
foreach (array( '56px' => 'phone', '31px' => 'desktop' ) as $height => $name) {
    preg_match_all('/([^{}]*wp-block-navigation-item[^{}]*)\{[^}]*height:\s*' . $height . '/', $css, $rules);
    if (array() === $rules[1]) throw new RuntimeException("The $name menu keeps its row height.");
    foreach ($rules[1] as $selector) if (str_contains($selector, 'aria-current')) throw new RuntimeException("The $name row height reaches every item: $selector");
}
foreach (array( '9,9,9', '8,8,8' ) as $paint) {
    if (1 !== preg_match('/[^{}]*aria-current="page"[^{}]*\{[^}]*rgb\(' . $paint . '\)/', $css)) throw new RuntimeException("The current item keeps its own paint: $paint");
}

echo "two-menu-header-route-pairing: passed\n";
