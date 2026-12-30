<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A class such as `mega-menu-toggle` on a menu's list item says how its submenu
// opens. The item is still a menu entry: dropping it as a toggle control loses
// its link and submenu, and moves every later link up by one row.

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

/** @return list<string> Depth-prefixed items of the only menu, in order. */
$items = static function (string $submenu, string $itemClass = 'nav-item dropdown mega-menu-toggle') use ($assert): array {
    $html = '<header><nav id="drawer" class="navbar slide-menu"><ul class="navbar-nav">'
        . '<li class="nav-item"><a class="nav-link" href="/about/">About</a></li>'
        . '<li class="' . $itemClass . '"><a class="nav-link dropdown-toggle" href="/services/">Services</a>' . $submenu . '</li>'
        . '<li class="nav-item"><a class="nav-link" href="/clients/">Clients</a></li>'
        . '</ul></nav></header>';
    $markup = ( new HtmlTransformer() )->transform($html)->toArray()['serialized_blocks'];
    $assert(1 === substr_count($markup, '<!-- wp:navigation '), 'the menu compiles to one core/navigation: ' . $markup);

    $found = array();
    $depth = 0;
    preg_match_all('#<!-- (/?)wp:navigation-(link|submenu) ?(\{.*?\})? ?(/?)-->#s', $markup, $matches, PREG_SET_ORDER);
    foreach ( $matches as $match ) {
        if ( '/' === $match[1] ) {
            --$depth;
            continue;
        }
        $attributes = json_decode($match[3], true);
        $label = (string) ( $attributes['label'] ?? '' );
        $label = str_contains($label, '<img') ? '[image]' : trim(strip_tags($label));
        $found[] = str_repeat('- ', $depth) . $label . ' ' . ( $attributes['url'] ?? '' );
        $depth += 'submenu' === $match[2] && '/' !== $match[4] ? 1 : 0;
    }

    return $found;
};

$expect = static function (array $submenu): array {
    return array( 'About /about/', 'Services /services/', ...$submenu, 'Clients /clients/' );
};
$check = static function (array $actual, array $expected, string $message) use ($assert): void {
    $assert($expected === $actual, $message . "\nexpected " . json_encode($expected) . "\nactual   " . json_encode($actual));
};

$list = '<ul class="menu-list"><li><a href="/one/">One</a></li><li><a href="/two/">Two</a></li></ul>';
$check($items($list), $expect(array( '- One /one/', '- Two /two/' )), 'a toggle-named item keeps its link, submenu and place');
$check($items($list, 'nav-item dropdown'), $items($list), 'the toggle name does not change the menu');

$columns = '<ul class="menu-list"><li><a href="/one/">One</a></li>'
    . '<div class="col"><li><a href="/two/">Two</a></li><li><a href="/three/">Three</a></li></div></ul>';
$check($items($columns), $expect(array( '- One /one/', '- Two /two/', '- Three /three/' )), 'links grouped in a submenu column join the submenu in order');

$card = static fn (string $slug, string $title): string => '<div class="card"><a href="/' . $slug . '/"><img src="/' . $slug . '.jpg" alt="' . $title . ' photo"></a>'
    . '<div class="card-body"><a href="/' . $slug . '/">' . $title . '</a><a class="btn" href="/' . $slug . '/">Read more</a></div></div>';
$cards = '<ul class="menu-list"><li><a href="/one/">One</a></li><div class="col">' . $card('two', 'Two') . $card('three', 'Three') . '</div></ul>';
$check($items($cards), $expect(array(
    '- One /one/',
    '- [image] /two/', '- Two /two/', '- Read more /two/',
    '- [image] /three/', '- Three /three/', '- Read more /three/',
)), 'submenu cards keep their picture and links, and a card is not a nested submenu');

// A toggle control that is not a menu entry is still left out of the menu.
$control = $items('<button class="submenu-toggle" type="button" aria-label="Open submenu"></button>' . $list);
$check($control, $expect(array( '- One /one/', '- Two /two/' )), 'a real toggle control adds no menu item');

// Nor is one written as a wordless link beside the page link. Core's submenu
// arrow stands in for it, unless the source shows no arrow in the row.
$panel = '<div class="panel">' . $list . '</div>';
$arrow = '<a href="#" class="arrow" data-toggle="dropdown"><i class="caret"></i></a>';
foreach ( array( $arrow, str_replace('#', '#panel', $arrow), str_replace('<a ', '<a title="Open" ', $arrow) ) as $link ) {
    $check($items($link . $panel, 'dropdown'), $expect(array( '- One /one/', '- Two /two/' )), 'a wordless toggle link adds no menu item: ' . $link);
}
$hidesIcon = static fn (string $css): bool => str_contains(
    ( new HtmlTransformer() )->transform('<style>' . $css . '</style><header><nav class="navbar"><ul><li><a href="/about/">About</a></li><li><a href="/services/">Services</a>' . $arrow . $panel . '</li></ul></nav></header>')->toArray()['serialized_blocks'],
    '"showSubmenuIcon":false'
);
$assert(! $hidesIcon('.arrow{color:red}'), 'the toggle link keeps the submenu arrow');
$assert(! $hidesIcon('@media(max-width:900px){.arrow{display:none}}'), 'a toggle link hidden only on phones keeps the submenu arrow');
$assert($hidesIcon('.arrow{display:none}'), 'a toggle link that is never shown adds no arrow');

$result = ( new HtmlTransformer() )->transform('<style>.arrow{color:#fedcba}</style><header><nav class="navbar"><ul><li><a href="/about/">About</a></li><li><a href="/services/">Services</a>' . $arrow . $panel . '</li></ul></nav></header>')->toArray();
$assert(1 === preg_match('/wp:navigation-submenu [^>]*(blocks-engine-submenu-icon-[a-f0-9]+)/', $result['serialized_blocks'], $marker)
    && 1 === preg_match('/' . $marker[1] . '[^{}]*__submenu-icon\{color:#fedcba/', (string) json_encode($result, JSON_UNESCAPED_SLASHES)), 'the submenu arrow takes the toggle link colour');

// A second link with words, or one that leads to a page, is still content.
foreach ( array( '<a href="#">More</a>', '<a href="/other/"><i class="caret"></i></a>' ) as $second ) {
    $markup = ( new HtmlTransformer() )->transform('<header><nav class="navbar"><ul><li><a href="/about/">About</a></li><li><a href="/services/">Services</a>' . $second . $panel . '</li></ul></nav></header>')->toArray()['serialized_blocks'];
    $assert(! str_contains($markup, 'wp:navigation-submenu'), 'a second real link is not dropped as a toggle: ' . $second);
}

echo "Navigation toggle-named item contract passed\n";
