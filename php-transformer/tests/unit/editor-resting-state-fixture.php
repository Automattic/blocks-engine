<?php
declare(strict_types=1);

// Compiles a page holding a hidden runtime element, a closed dialog and a
// linked image, and a captured page whose share panel rests hidden in place
// beside its trigger, and prints the editor script the theme bootstrap
// enqueues together with the saved block attributes the editor hands to it.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = '<!doctype html><html><head><title>Home</title><link rel="stylesheet" href="/site.css"></head><body><header>'
    . '<a class="brand" href="/"><img src="/logo.png" alt="Logo" width="150" height="150"></a></header><main><h1>Home</h1>'
    . '<ul class="contact"><li><a href="mailto:a@example.com">a@example.com</a></li><li hidden><a id="phone" href="#">Phone soon</a></li></ul>'
    . '<dialog class="cart" aria-labelledby="cart-title"><h2 id="cart-title">Cart</h2><p>Empty.</p></dialog></main></body></html>';
$css = '.brand{display:flex}.brand img{height:58px;width:auto;border-radius:50%}.contact li{display:flex}.cart[open]{display:flex}@media (max-width:600px){.brand img{height:50px}}';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'site.css' => $css, 'logo.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='))))->toArray()['source_reports']['wordpress_site_plan'];

$bootstrap = (string) (array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '');
$script = '';
if (preg_match_all("/add_action\\( 'enqueue_block_editor_assets', static function \\(\\): void \\{ wp_add_inline_script\\( 'wp-block-editor', ('(?:[^'\\\\]|\\\\.)*'), 'after' \\); \\} \\);/s", $bootstrap, $found)) {
    foreach ($found[1] as $literal) if (str_contains($literal, 'editor.BlockListBlock')) $script = (string) eval('return ' . $literal . ';');
}
// The editor sources core/image link attributes from the saved anchor.
$savedBlocks = static function (array $plan): array {
    $markup = implode("\n", array_column($plan['pages'], 'canonical_block_markup')) . implode("\n", array_column($plan['template_parts'] ?? array(), 'canonical_block_markup'));
    $blocks = array();
    preg_match_all('/<!--\s*wp:([a-z0-9-]+(?:\/[a-z0-9-]+)?)\s+(\{.*?\})\s*\/?-->(?:(<figure\b.*?)<!-- \/wp:image -->)?/s', $markup, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        $attributes = json_decode($match[2], true);
        if ('image' === $match[1] && preg_match('/<a\b([^>]*)>/', $match[3] ?? '', $anchor)) {
            foreach (array('href' => 'href', 'class' => 'linkClass') as $name => $key) {
                if (preg_match('/\s' . $name . '="([^"]*)"/', $anchor[1], $value)) $attributes[$key] = html_entity_decode($value[1]);
            }
        }
        $blocks[] = array('name' => str_contains($match[1], '/') ? $match[1] : 'core/' . $match[1], 'attributes' => $attributes);
    }
    return $blocks;
};

// A share panel captured closed (`hidden`) beside the button that opens it:
// the panel is adopted in place as the trigger's dropdown.
$opened = '<dialog aria-labelledby="share-title" id="share-dialog" open="" style="display: block !important; visibility: visible !important;"><h2 id="share-title">Prepare a share</h2><p>Copy the text below.</p></dialog>';
$resting = '<dialog aria-labelledby="share-title" id="share-dialog"><h2 id="share-title">Prepare a share</h2><p>Copy the text below.</p></dialog>';
$existing = htmlspecialchars((string) json_encode(array(
    'resting' => array('html' => $resting, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog', 'hidden' => true),
    'opened' => array('html' => $resting, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog', 'hidden' => true),
), JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$panelState = htmlspecialchars((string) json_encode(array('html' => $opened, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog'), JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$shareHtml = '<!doctype html><html lang="en"><head><title>Post</title></head><body><main><h1>Post</h1><section class="share"><h2>Share this post</h2>'
    . '<button aria-haspopup="dialog" id="share-open" type="button" data-blocks-engine-capture-dialog-panel-state="' . $panelState . '" data-blocks-engine-capture-dialog-trigger="data-blocks-engine-capture-dialog-0" aria-controls="data-blocks-engine-capture-dialog-0" aria-expanded="false">Share</button>'
    . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="data-blocks-engine-capture-dialog-0" data-blocks-engine-capture-dialog-panel="data-blocks-engine-capture-dialog-0" data-blocks-engine-capture-existing-panel="' . $existing . '">' . $resting . '</div>'
    . '</section></main></body></html>';
$shareState = array('selector' => '#share-open', 'kind' => 'dialog', 'initial' => 'closed', 'status' => 'captured',
    'states' => array(
        array('id' => 'closed', 'html' => '<button aria-haspopup="dialog" id="share-open" type="button">Share</button>'),
        array('id' => 'open', 'html' => $opened, 'evidence' => array('status' => 'captured', 'trigger' => array('selector' => '#share-open', 'tag' => 'button', 'id' => 'share-open', 'ariaHaspopup' => 'dialog', 'label' => 'Share', 'dataBindings' => array()), 'dialog' => array('selector' => '#share-dialog', 'tag' => 'dialog', 'id' => 'share-dialog', 'role' => 'dialog', 'ariaModal' => false, 'presentation' => 'modal', 'html' => $opened, 'htmlBytes' => strlen($opened), 'htmlTruncated' => false))),
    ),
    'transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '#share-open', 'action' => 'click'))),
);
$sharePlan = (new ArtifactCompiler())->compile(array('files' => array(
    array('path' => 'website/index.html', 'content' => $shareHtml),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => array($shareState)))), JSON_UNESCAPED_SLASHES)),
)))->toArray()['source_reports']['wordpress_site_plan'];

$blocks = array_merge($savedBlocks($plan), $savedBlocks($sharePlan));
echo json_encode(array('script' => $script, 'blocks' => $blocks));
