<?php
declare(strict_types=1);

/**
 * Preserve a captured modal's SVG opener and its own dialog chrome when the
 * popover contains navigation but is not itself just a menu list.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$path = 'M2 3h16v2H2zM2 9h16v2H2zM2 15h16v2H2z';
$item = static fn (string $href, string $label): string => '<li><div><div><a href="' . $href . '"><span><span>' . $label . '</span></span></a></div></div></li>';
$header = '<header><a href="/">Example</a><nav><div>'
    . '<button type="button" aria-label="Menu" aria-haspopup="dialog" aria-controls="menu-panel" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="menu-panel">'
    . '<div><div><svg width="20" height="20" viewBox="0 0 20 20"><path d="' . $path . '"/></svg></div></div></button>'
    . '<div id="menu-panel" role="dialog" hidden data-blocks-engine-capture-dialog-panel="menu-panel"><div class="hamburger-menu" role="dialog" aria-label="Browse" popover="manual"><div>'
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
$dialog = array();
$opener = array();
preg_match_all('~<!-- wp:group (\{.*?\}) -->~s', $markup, $groups);
foreach ($groups[1] as $json) {
    $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    $dialog = $attrs['metadata']['blocksEngineDialog'] ?? $dialog;
    $control = $attrs['metadata']['blocksEngineControlBox'] ?? array();
    if ('Menu' === ($control['aria-label'] ?? '') && 'button' === ($attrs['metadata']['blocksEngineControlTagName'] ?? '')) {
        $opener = $control;
    }
}
if (1 !== count($headers)
    || 'dialog' !== ($dialog['tagName'] ?? '')
    || 'Browse' !== ($dialog['attributes']['aria-label'] ?? '')
    || 'button' !== ($opener['type'] ?? '')
    || ($opener['aria-controls'] ?? null) !== ($dialog['attributes']['id'] ?? '')
    || ($opener['id'] ?? null) !== ($dialog['attributes']['data-blocks-engine-triggers'] ?? '')
    || ! str_contains($markup, 'blocksEngineInlineSvg')
    || ! str_contains($markup, $path)
    || ! str_contains($markup, 'Close Menu')
    || ! str_contains($markup, '<!-- wp:navigation ')
    || str_contains($markup, '<!-- wp:html ')) {
    throw new RuntimeException('The shared header must preserve the opener and the editable native dialog it controls: ' . $markup);
}

echo "Captured navigation opener wrapper passed\n";
