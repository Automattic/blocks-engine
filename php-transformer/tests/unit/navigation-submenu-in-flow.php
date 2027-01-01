<?php
declare(strict_types=1);

// A submenu that opens inside its menu, behind its own arrow, does so after
// import, and starts open on the pages it names when the source's does.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $rules, string $ownPage = '', string $arrow = '%s'): array {
    $page = static function (string $served) use ($rules, $ownPage, $arrow): string {
        $below = in_array($served, array('three', 'four'), true);
        $item = static fn (string $name, string $classes = '', string $toggle = '', string $sub = ''): string => '<li class="k7' . $classes . ($served === $name ? ' p2' : '') . '"' . ($served === $name ? ' aria-current="page"' : '') . '><div class="q3"><a href="/' . $name . '.html">' . ucfirst($name) . '</a>' . $toggle . '</div>' . $sub . '</li>';
        return '<!doctype html><html><head><title>' . $served . '</title><style>.k7{display:block}.q3{display:flex}.s1{display:none;list-style:none;margin:0;padding:0 0 0 8px}.k7.z9>.s1{display:block}.k7.z9>.q3 svg{transform:rotate(180deg)}.k7.p2>.q3>a{color:#665}' . $rules . '</style></head><body><header><nav><ul class="menu">'
            . $item('index') . $item('two', ( $below ? ' p2 z9' : ( 'two' === $served ? $ownPage : '' ) ), '<button aria-expanded="' . ( $below ? 'true' : 'false' ) . '" aria-label="Two">' . sprintf($arrow, '<svg width="10" height="5" viewBox="0 0 10 5"><path d="M0 0L5 5L10 0Z"/></svg>') . '</button>', '<ul class="s1">' . $item('three') . $item('four') . '</ul>')
            . $item('five') . '</ul></nav></header><main><h1>' . $served . '</h1></main></body></html>';
    };
    $files = array();
    foreach (array('index', 'two', 'three', 'four', 'five') as $name) $files[] = array('path' => $name . '.html', 'kind' => 'html', 'content' => $page($name));
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
    return array(1 === preg_match('/<!-- wp:navigation-submenu \{"className":"([^"]*)"/', $result['serialized_blocks'], $match) ? explode(' ', $match[1]) : array(), implode("\n", array_column($result['assets'], 'content')), (string) json_encode($result, JSON_UNESCAPED_SLASHES));
};
$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};

[$classes, $css, $site] = $compile('');
$check(in_array('blocks-engine-navigation-in-flow-submenu', $classes, true), 'the submenu opens inside the menu: ' . implode(' ', $classes));
$check(1 === preg_match('/in-flow-submenu-[a-f0-9]+:not\(\.is-menu-open \*\)>\.wp-block-navigation-submenu__toggle\[aria-expanded="true"\]~\.wp-block-navigation__submenu-container\{position:static!important;[^}]*padding:0 0 0 8px!important;/', $css), "open, it has the source list's place and padding");
$check(1 === preg_match('/in-flow-submenu-[a-f0-9]+:not\(\.is-menu-open \*\)>\.wp-block-navigation-submenu__toggle:not\(\[aria-expanded="true"\]\)~\.wp-block-navigation__submenu-container\{display:none!important\}/', $css), "it is closed until core's toggle opens it");
$check(1 === preg_match('/\[aria-expanded="true"\]>svg\{transform:rotate\(180deg\)\}/', $css), "the arrow turns as the source's does");
$check(in_array('blocks-engine-navigation-in-flow-section-below', $classes, true), "it starts open on the pages it names, not on the parent's own");
$check(str_contains($site, "['submenuOpenedBy']['click'] = true"), "the theme opens it through core's own state");
$check(in_array('blocks-engine-navigation-in-flow-section', $compile('', ' z9')[0], true), "a parent open on its own page too starts open there");
$check(!in_array('blocks-engine-navigation-in-flow-submenu', $compile('.s1{position:absolute}')[0], true), 'a flyout stays a flyout');
$check(!in_array('blocks-engine-navigation-in-flow-submenu', $compile('@media (min-width:800px){.s1{position:absolute}}')[0], true), 'so does one that is a flyout in the wide menu only');
$check(!in_array('blocks-engine-navigation-in-flow-submenu', $compile('.menu{display:flex}')[0], true), 'a submenu of a row of items is no part of the row');

// In a row of its own cells, the source's drawing stands on the line of the box that turns.
$cells = '.menu .q3{display:grid;grid-template-columns:1fr 50px}.q3 button{grid-column:2;display:flex;flex-direction:column;justify-content:center;font-size:12px}.t4{width:10px;padding:0}';
$turned = '.k7.z9>.q3 svg{transform:none}.k7.z9>.q3 .t4{transform:rotate(180deg)}';
$opened = static fn (string $rules, string $arrow): string => 1 === preg_match('/\[aria-expanded="true"\]>svg\{transform:([^}]*)\}/', $compile($cells . $rules, '', $arrow)[1], $match) ? $match[1] : '';
$line = '<div class="t4">%s</div>';
$check('rotate(180deg) translateY(1.7px)' === $opened($turned, $line), "a turned line moves the arrow that stands on it: " . $opened($turned, $line));
$check('rotate(180deg)' === $opened($turned . '.t4{padding-top:4px}', $line), 'one in a box with room of its own stays in place');
$check('rotate(180deg)' === $opened('', $line), 'an arrow that turns itself stays in place: ' . $opened('', $line));
$check('rotate(180deg)' === $opened($turned . '.t4 svg{display:block}', $line), 'an arrow that stands on no line does too: ' . $opened($turned . '.t4 svg{display:block}', $line));

if ($failures) exit(1);
echo "Navigation submenu in flow passed\n";
