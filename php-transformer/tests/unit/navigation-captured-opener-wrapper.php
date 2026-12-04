<?php
declare(strict_types=1);

/**
 * A captured hamburger whose dialog nests the site menu must keep its opener
 * when the capture's disclosure runtime is stripped (inert script policy). The
 * navigation inside the dialog takes Core's overlay and the source glyph; the
 * enclosing nav must not claim the panel and drop the opener as chrome.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$path = 'M180 161.155H20v-16.988h160zm0-52.661H20V91.506h160zm0-52.662H20V38.844h160z';
$item = static fn (string $href, string $label): string => '<li><div><div><a href="' . $href . '"><span><span>' . $label . '</span></span></a></div></div></li>';
$panel = 'data-blocks-engine-capture-dialog-1a2b3c4d5e';
$header = '<header><a href="/">Example</a><nav aria-label="Site"><div class="hamburger-open-wrapper">'
    . '<button type="button" aria-label="Menu" aria-haspopup="dialog" aria-controls="' . $panel . '" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="' . $panel . '">'
    . '<div><div><svg viewBox="0 0 200 200" width="200" height="200"><path d="' . $path . '"/></svg></div></div></button>'
    . '<div id="' . $panel . '" role="dialog" aria-modal="true" hidden data-blocks-engine-capture-dialog-panel="' . $panel . '" aria-label="Site">'
    . '<div role="dialog" aria-modal="true" aria-label="Site" popover="manual" style="display: block !important; visibility: visible !important;"><div>'
    . '<header><div><div></div></div><div><button type="button" aria-label="Close Menu" data-blocks-engine-capture-dialog-close="' . $panel . '"><svg viewBox="0 0 200 200"><path d="M10 10L190 190"/></svg></button></div></header>'
    . '<main><div><nav aria-label="Site"><ul>' . $item('/', 'Home') . $item('/info/', 'Info') . $item('/contact/', 'Contact') . '</ul>'
    . '<div><div aria-hidden="true"><span><svg viewBox="0 0 6 12"><path d="M0 6L5.2 0 6 .7 1.3 6 6 11.3 5.2 12z"/></svg></span></div></div></nav></div>'
    . '<div><div><div></div></div></div></main>'
    . '</div><div></div></div></div></div></nav></header>';
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $header . '<main><h1>' . $title . '</h1></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $page('Home'), 'info/index.html' => $page('Info')),
))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
$markup = $headers[0]['canonical_block_markup'] ?? '';
$opener = null;
preg_match_all('~<!-- wp:navigation (\{.*?\}) (?:/)?-->~s', $markup, $navigations);
foreach ($navigations[1] as $json) {
    $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (in_array($attrs['overlayMenu'] ?? 'mobile', array('mobile', 'always'), true) && isset($attrs['metadata']['blocksEngineNavigationOpener'])) {
        $opener = $attrs['metadata']['blocksEngineNavigationOpener'];
    }
}
if (1 !== count($headers)
    || null === $opener
    || ! str_contains(json_encode($opener, JSON_UNESCAPED_SLASHES) ?: '', $path)
    || str_contains($markup, 'visibility: visible !important')
    || str_contains($markup, 'visibility:visible!important')) {
    throw new RuntimeException('The shared header must keep the captured opener as the native navigation toggle: ' . $markup);
}

echo "Captured navigation opener wrapper passed\n";
