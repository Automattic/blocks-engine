<?php
declare(strict_types=1);

/**
 * A page that ships one document for every device tags its phone menu button
 * as phone only. The native menu that replaces the button must stay phone only
 * too, or its open button shows beside the desktop menu.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$page = static fn (): string => '<style>.panel{display:none}.row{display:flex}</style>'
    . '<style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-only="mobile"]{display:none!important}</style>'
    . '<header><div class="toggle" role="button" tabindex="0" aria-label="Open menu" aria-haspopup="dialog" aria-expanded="false" aria-controls="p1" data-blocks-engine-capture-dialog-trigger="p1" data-blocks-engine-capture-device-only="mobile"><svg width="22" height="20" viewBox="0 0 22 20"><rect width="22" height="2"/><rect y="9" width="22" height="2"/><rect y="18" width="22" height="2"/></svg></div>'
    . '<div id="p1" class="panel" role="dialog" aria-modal="true" hidden data-blocks-engine-capture-device-only="mobile" data-blocks-engine-capture-dialog-panel="p1"><nav aria-label="Site"><ul><li><a href="/home">Home</a></li><li><a href="/about">About</a></li><li><a href="/contact">Contact</a></li></ul></nav></div>'
    . '<nav class="row"><a href="/shop">Shop</a><a href="/blog">Blog</a><a href="/news">News</a></nav></header><main><p>Text</p></main>';

$blocks = (string) ((new HtmlTransformer())->transform($page())->toArray()['serialized_blocks'] ?? '');
preg_match_all('/<!-- wp:navigation (\{.*?\}) -->/', $blocks, $matches);
$classes = array();
foreach ( $matches[1] as $json ) {
    $attrs = json_decode($json, true);
    $classes[ $attrs['overlayMenu'] ] = explode(' ', $attrs['className']);
}

$failures = array();
if ( ! in_array('blocks-engine-device-only-mobile', $classes['always'] ?? array(), true) ) {
    $failures[] = 'the menu behind a phone-only button must be phone only';
}
if ( ! isset($classes['never']) || in_array('blocks-engine-device-only-mobile', $classes['never'], true) ) {
    $failures[] = 'the desktop menu must stay visible on every device';
}

// The desktop header has its own button for the same links, in its own wrapper.
$toggle = static fn (string $id, string $limit): string => '<div class="slot" ' . $limit . '><button aria-label="Menu" aria-haspopup="dialog" data-blocks-engine-capture-dialog-trigger="' . $id . '"><svg width="22" height="20" viewBox="0 0 22 20"><rect width="22" height="2"/><rect y="9" width="22" height="2"/></svg></button>'
    . '<div id="' . $id . '" class="panel hamburger-menu" role="dialog" aria-modal="true" hidden data-blocks-engine-capture-dialog-panel="' . $id . '"><nav aria-label="Site"><ul><li><a href="/home">Home</a></li><li><a href="/about">About</a></li><li><a href="/contact">Contact</a></li></ul></nav></div></div>';
$pair = '<style>.panel{display:none}</style><style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-only="mobile"]{display:none!important}html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-hide~="mobile"]{display:none!important}</style>'
    . '<header>' . $toggle('p1', 'data-blocks-engine-capture-device-only="mobile"') . '<div class="logo"><p>Name</p></div>' . $toggle('p2', 'data-blocks-engine-capture-device-hide="mobile"') . '</header><main><p>Text</p></main>';
$blocks = (string) ((new HtmlTransformer())->transform($pair)->toArray()['serialized_blocks'] ?? '');
if ( 2 !== substr_count($blocks, '<!-- wp:navigation {') ) {
    $failures[] = 'a phone-only menu must not replace the button that opens the menu on desktop';
}
foreach ( $failures as $failure ) {
    fwrite(STDERR, 'FAIL: ' . $failure . PHP_EOL);
}
echo array() === $failures ? "navigation device-only opener: ok\n" : '';
exit(array() === $failures ? 0 : 1);
