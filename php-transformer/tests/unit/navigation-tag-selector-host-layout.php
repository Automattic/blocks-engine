<?php
declare(strict_types=1);

/**
 * A listless `<nav>` styled through its tag lays its links out as it does when
 * styled through a class. Core's `body .is-layout-flex` ties with
 * `.site-header nav`, so the menu needs its display restated on the native
 * root, and Core repeats the root's classes on its inner list, so a grid would
 * otherwise squeeze that list into its first track.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) throw new RuntimeException($message);
};
$compile = static function (string $css, string $nav = '<nav aria-label="Main">', string $after = ''): string {
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><title>Example</title><link rel="stylesheet" href="/style.css"></head><body><header id="top" class="site-header"><a class="logo" href="/">Example Shop</a>'
                . $nav . '<a href="#one">Services</a><a href="#two">Work</a><a href="#three">About</a></nav></header><main><h1 id="one">Example</h1><p>Copy.</p></main>' . $after . '</body></html>',
            'style.css' => $css,
        ),
    ))->toArray();
    $out = '';
    foreach ( $result['source_reports']['compiled_site']['assets'] ?? array() as $asset ) {
        if ( 'css' === ($asset['kind'] ?? '') ) $out .= $asset['content'];
    }
    // The marker's hash is the engine's own.
    return (string) preg_replace('/blocks-engine-source-(nav)-[a-f0-9]{12}-\d+/', 'source-$1', $out);
};

$row = '{display:flex;flex-wrap:wrap;align-items:center;justify-content:flex-end;gap:4px 20px}';
$grid = '{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));width:100%}';
$host = '.wp-block-navigation.wp-block-navigation';
$list = '.wp-block-navigation__container';

foreach ( array(
    '.site-header nav' => '.site-header :where(.source-nav):not(be-t-0)',
    '#top nav' => '#top :where(.source-nav):not(be-t-0)',
    'nav.menu' => ':where(.source-nav):not(be-t-0).menu',
) as $selector => $projected ) {
    $css = $compile($selector . $row . '@media(max-width:450px){' . $selector . $grid . '}', 'nav.menu' === $selector ? '<nav class="menu">' : '<nav>');
    [$wide, $narrow] = explode('@media', $css, 2) + array('', '');
    $assert(str_contains($wide, $projected . $host . '{display:flex;align-items:center}'), $selector . ' restates its row over Core\'s layout class: ' . $css);
    $assert(str_contains($narrow, $projected . $host . '{display:grid}'), $selector . ' restates its narrow grid over Core\'s layout class: ' . $css);
    // Only the narrow rule makes a grid, so the row keeps its own alignment.
    $assert(! str_contains($wide, $host . ':not(' . $list . '){'), $selector . ' leaves the row\'s root alone.');
    $assert(str_contains($narrow, $projected . $host . ':not(' . $list . '){grid-template:100%/100%}'), $selector . ' lays the source tracks out once, on the list: ' . $css);
    $assert(1 === preg_match('/>\.wp-block-navigation-item__content\{flex-grow:1;align-self:stretch\}/', $narrow), $selector . ' links fill their tracks.');
    $assert(! str_contains($css, $host . $list . '{'), $selector . ' repeats a 100% width harmlessly.');
}

// A partial width applies to the root, not again to the list inside it.
$css = $compile('.site-header nav{display:flex;width:60%;margin-inline:auto}');
$assert(str_contains($css, $host . $list . '{width:auto;margin-inline:0}'), 'The list does not repeat the menu\'s width: ' . $css);

// The tracks may come from another rule than the display.
$css = $compile('#top nav{display:grid}.site-header nav{grid-template-columns:1fr 2fr 1fr}');
$assert(str_contains($css, '.site-header :where(.source-nav):not(be-t-0)' . $host . ':not(' . $list . '){grid-template:100%/100%}'), 'Every rule that sets tracks is reset on the root: ' . $css);

// A child or id selector never reaches Core's list: its items join the root's grid.
foreach ( array( '.site-header>nav' => '<nav>', 'nav#menu' => '<nav id="menu">' ) as $selector => $nav ) {
    $css = $compile($selector . $grid, $nav);
    $assert(str_contains($css, $host . ' ' . $list . '{display:contents}') && ! str_contains($css, 'grid-template:100%'), $selector . ' keeps the source tracks on the root: ' . $css);
}

// Another menu shares the tag's marker, not the header menu's grid.
$css = $compile(
    '.site-header nav' . $grid . '.site-footer nav{display:flex;justify-content:center}',
    '<nav aria-label="Main">',
    '<footer class="site-footer"><nav aria-label="Legal"><a href="/a">Privacy</a><a href="/b">Terms</a><a href="/c">Cookies</a></nav></footer>'
);
preg_match_all('/([^{}]*)\{grid-template:100%\/100%\}/', $css, $resets);
$assert(1 === count($resets[1]) && str_starts_with(trim($resets[1][0]), '.site-header '), 'Only the header menu drops its root tracks: ' . $css);

// A list inside the nav is its own menu; its wrapper keeps the authored rules.
$css = $compile('.site-header nav' . $grid, '<nav aria-label="Main"><ul><li><a href="#x">X</a></li><li><a href="#y">Y</a></li></ul>');
$assert(! str_contains($css, 'grid-template:100%'), 'A nav around a list is not a direct host: ' . $css);

echo "navigation-tag-selector-host-layout: ok\n";
