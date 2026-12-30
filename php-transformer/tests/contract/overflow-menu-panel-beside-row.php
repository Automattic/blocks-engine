<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// A builder menu that ran out of room: its script hides the last items, shows
// a "More" control, and lists the hidden items in a panel beside the row.
$link = static fn (string $href, string $label): string => '<a href="' . $href . '" class="link"><div class="pad"><p class="text">' . $label . '</p></div></a>';
$menu = static function (string $panelItems, string $binding, string $hidden, string $extra = '') use ($link): string {
    $row = '';
    foreach (array('/' => 'Home', '/shop' => 'Shop') as $href => $label) $row .= '<li class="item" style="visibility:inherit;width:80px" aria-hidden="false">' . $link($href, $label) . '</li>';
    foreach (array('/contact' => 'Contact', '/forum' => 'Forum') as $href => $label) $row .= '<li class="item ' . $hidden . '" aria-hidden="true">' . $link($href, $label) . '</li>';
    return '<style>.site-menu nav{position:absolute}.row{white-space:nowrap}.item,.more{display:inline-block}.gone{position:absolute;visibility:hidden;height:0}.panel{position:absolute;visibility:hidden}.text{padding:0 10px}</style>'
        . '<header><site-menu id="menu" class="site-menu"><nav aria-label="Site"><ul class="row">' . $row
        . '<li class="more" aria-hidden="false"><div role="button" tabindex="0" aria-haspopup="menu" class="link"' . $binding . '><div class="pad"><p class="text">More</p></div></div></li></ul>'
        . '<div class="panel" id="drop"><ul class="list">' . $panelItems . '</ul>' . $extra . '</div></nav></site-menu></header><main><h1>Home</h1><p>Text.</p></main>';
};
$items = '<li class="drop">' . $link('/contact', 'Contact') . '</li><li class="drop">' . $link('/forum', 'Forum') . '</li>';
$convert = static fn (string $html): string => (new HtmlTransformer())->transform($html)->serializedBlocks;

$bound = ' aria-controls="drop" aria-expanded="false"';
foreach (array('a filled panel' => $menu($items, $bound, 'gone'), 'a panel the script has not filled' => $menu('', '', 'gone')) as $case => $html) {
    $markup = $convert($html);
    $assert(1 === substr_count($markup, '<!-- wp:navigation '), "The menu must lower to one native navigation with {$case}: {$markup}");
    $assert(! str_contains($markup, '\u003csite-menu'), "The host must not be frozen as raw HTML with {$case}.");
    preg_match('/<!-- wp:navigation .*?<!-- wp:navigation-submenu (.*?)<!-- \/wp:navigation-submenu -->/s', $markup, $match);
    $submenu = $match[1] ?? '';
    $assert(str_contains($markup, 'blocks-engine-label-toggle-submenus'), "The More label draws no arrow of its own, so core must not add one with {$case}.");
    $assert(str_contains($submenu, 'More'), "The More item must be a native submenu with {$case}.");
    foreach (array('/contact', '/forum') as $href) {
        $assert(str_contains($submenu, '"url":"' . $href . '"'), "{$href} must be in the More submenu with {$case}.");
        $assert(1 === substr_count($markup, '"url":"' . $href . '"'), "{$href} must appear once with {$case}.");
    }
}

// The host and its landmark stay core Groups, also inside a header the capture
// tags as one device variant, and the landmark keeps its accessible name.
$tagged = str_replace(
    array('<header>', '<site-menu id="menu"', '<nav aria-label="Site"'),
    array('<header data-blocks-engine-capture-device-hide="mobile">', '<site-menu data-blocks-engine-capture-device-hide="mobile" data-count="4" dir="ltr" id="menu"', '<nav data-blocks-engine-capture-device-hide="mobile" aria-label="Site"'),
    $menu($items, $bound, 'gone')
);
foreach (array('plain' => $menu($items, $bound, 'gone'), 'device-tagged' => $tagged) as $case => $html) {
    $markup = $convert($html);
    $assert(1 === preg_match('/<!-- wp:group \{"anchor":"menu"/', $markup), "The {$case} host must be a core Group: {$markup}");
    $assert(1 === preg_match('/<!-- wp:group (?=[^>]*"tagName":"nav")(?=[^>]*"ariaLabel":"Site")/', $markup), "The {$case} landmark must be a named core Group: {$markup}");
}
// A Group would lose a dialog's role, so that wrapper keeps its layout shell.
$dialog = '<header data-blocks-engine-capture-device-hide="mobile"><p>Brand</p><div id="sheet" class="sheet" role="dialog" aria-modal="true" data-blocks-engine-capture-device-hide="mobile"><nav aria-label="Sheet"><a href="/a">A</a><a href="/b">B</a></nav></div></header><main><p>Text.</p></main>';
$assert(1 === preg_match('/layout-shell [^>]*"role":"dialog"/', $convert($dialog)), 'A nested dialog must keep its role.');

// A panel that lists something else, or holds more than links, is not the overflow.
$other = '<li class="drop">' . $link('/other', 'Other') . '</li>';
foreach (array($menu($other, $bound, 'gone'), $menu($items, $bound, 'gone', '<p>Call us today</p>'), $menu($items, $bound, 'kept')) as $html) {
    $assert(! str_contains($convert($html), '<!-- wp:navigation-submenu '), 'An unproven panel must not become the submenu of the last item.');
}
echo "Overflow menu panel contract passed.\n";
