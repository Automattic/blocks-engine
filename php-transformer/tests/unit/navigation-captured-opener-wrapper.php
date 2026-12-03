<?php
declare(strict_types=1);

/**
 * A captured hamburger can share an outer navigation landmark with the dialog
 * it opens, whose menu-named inner sheet holds a close control and the menu.
 * The landmark is a slot, not an inline menu: the opener's native navigation
 * must keep the source icon in that slot.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$path = 'M2 3h16v2H2zM2 9h16v2H2zM2 15h16v2H2z';
$item = static fn (string $href, string $label): string => '<li><div><div><a href="' . $href . '"><span><span>' . $label . '</span></span></a></div></div></li>';
$header = '<header><a href="/">Example</a><nav><div>'
    . '<button type="button" aria-label="Menu" aria-haspopup="dialog" aria-controls="menu-panel" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="menu-panel">'
    . '<div><div><svg width="20" height="20" viewBox="0 0 20 20"><path d="' . $path . '"/></svg></div></div></button>'
    . '<div id="menu-panel" role="dialog" hidden data-blocks-engine-capture-dialog-panel="menu-panel"><div class="hamburger-menu" role="dialog" popover="manual"><div>'
    . '<header><div><button type="button" aria-label="Close Menu" data-blocks-engine-capture-dialog-close="menu-panel"></button></div></header>'
    . '<main><div><nav aria-label="Site"><ul>' . $item('/', 'Home') . $item('/info/', 'Info') . '</ul></nav></div></main>'
    . '</div></div></div></div></nav></header>';
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $header . '<main><h1>' . $title . '</h1></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $page('Home'), 'info/index.html' => $page('Info')),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
$markup = $headers[0]['canonical_block_markup'] ?? '';
if (1 !== count($headers)
    || 1 !== preg_match('~<!-- wp:navigation (\{.*?\})\s*(?:/)?-->~s', $markup, $match)
    || ! in_array(json_decode($match[1], true)['overlayMenu'] ?? null, array('mobile', 'always'), true)
    || ! str_contains($match[1], 'blocksEngineNavigationOpener')
    || ! str_contains($match[1], $path)) {
    throw new RuntimeException('The shared header must retain the source SVG on its native navigation opener: ' . $markup);
}

echo "Captured navigation opener wrapper passed\n";
