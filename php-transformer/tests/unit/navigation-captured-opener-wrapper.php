<?php
declare(strict_types=1);

/**
 * A captured hamburger whose dialog is retained as raw markup (it owns its
 * close control) must keep its opener beside it. Dropping the opener as
 * navigation chrome leaves the header without its menu button.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$path = 'M180 161.155H20v-16.988h160zm0-52.661H20V91.506h160zm0-52.662H20V38.844h160z';
$item = static fn (string $label): string => '<li><div><div><a><span><span>' . $label . '</span></span></a></div></div><span></span></li>';
$glyph = static fn (string $d): string => '<span><svg viewBox="0 0 6 12"><path d="' . $d . '"/></svg></span>';
$panel = 'data-blocks-engine-capture-dialog-1a2b3c4d5e';
$header = '<header><a href="/">Example</a><nav aria-label="Site"><div>'
    . '<button type="button" aria-label="Menu" aria-controls="' . $panel . '" data-blocks-engine-capture-dialog-trigger="' . $panel . '">'
    . '<div><div><svg viewBox="0 0 200 200" width="200" height="200"><path d="' . $path . '"/></svg></div></div></button>'
    . '<div id="' . $panel . '" role="dialog" hidden data-blocks-engine-capture-dialog-panel="' . $panel . '">'
    . '<div class="hamburger-menu _dialog_1azfb_1"><div>'
    . '<header><div><div id="menu-head"><div></div><div></div></div></div><div><button type="button" aria-label="Close Menu" data-blocks-engine-capture-dialog-close="' . $panel . '"><div><div><svg viewBox="0 0 200 200"><path d="M10 10L190 190"/></svg></div></div></button></div></header>'
    . '<main><div id="menu-content"><nav><ul>' . $item('Home') . $item('About') . $item('Projects') . '</ul>'
    . '<div><div>' . $glyph('M0 6L5.2 0 6 .7 1.3 6 6 11.3 5.2 12z') . '</div><div>' . $glyph('M6 6L.8 0 0 .7 4.7 6 0 11.3l.8.7z') . '</div></div></nav></div>'
    . '<div><div id="menu-foot"><div></div><div></div></div></div></main>'
    . '</div><div></div></div></div></div></nav></header>';
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $header . '<main><h1>' . $title . '</h1></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $page('Home'), 'info/index.html' => $page('Info')),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
$markup = $headers[0]['canonical_block_markup'] ?? '';
$opener = strpos($markup, 'data-blocks-engine-capture-dialog-trigger="' . $panel . '"');
$dialog = strpos($markup, 'data-blocks-engine-capture-dialog-panel="' . $panel . '"');
if (1 !== count($headers)
    || false === $opener
    || false === $dialog
    || $opener > $dialog
    || ! str_contains($markup, $path)
    || ! str_contains($markup, 'data-blocks-engine-capture-dialog-close="' . $panel . '"')) {
    throw new RuntimeException('The shared header must keep the captured opener beside its retained dialog: ' . $markup);
}

echo "Captured navigation opener wrapper passed\n";
