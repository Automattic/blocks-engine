<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A captured dialog whose content changes on opening keeps both observed
// states editable: the resting copy from the panel snapshot and the opened
// copy from the trigger's panel state.
// Only the resting copy carries the capture's native control state; the opened
// snapshot is serialized from the live page without it. The same control (one
// id in one panel) must lower to the same core block in both copies, so the
// opened copy's prepared caption is an editable core/preformatted, not the
// generated authored-textarea block.
$stateAttribute = static fn (array $state): string => htmlspecialchars((string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$caption = "Share this story\nhttps://example.test/story/";
$textareaState = $stateAttribute(array('version' => 1, 'kind' => 'textarea', 'rendered' => false, 'value' => $caption, 'defaultValue' => $caption));
$content = static fn (string $textareaAttributes, string $title): string => '<h2 id="share-title">' . $title . '</h2>'
    . '<label for="share-text">Text to copy</label>'
    . '<textarea id="share-text" readonly="" rows="4"' . $textareaAttributes . '>' . $caption . '</textarea>'
    . '<button id="share-close" type="button">Close</button>';
$resting = '<dialog aria-labelledby="share-title" id="share-dialog">' . $content(' data-blocks-engine-capture-native-control-state="' . $textareaState . '"', 'Prepare a post') . '</dialog>';
$opened = '<dialog aria-labelledby="share-title" id="share-dialog" open="" style="display: block !important; visibility: visible !important;">' . $content('', 'Your post is ready') . '</dialog>';
$existing = htmlspecialchars((string) json_encode(array('resting' => array('html' => $resting, 'style' => null, 'class' => null, 'hidden' => true)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$panelState = htmlspecialchars((string) json_encode(array('html' => $opened, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$html = '<html lang="en"><head><style>.share textarea{box-sizing:border-box;width:100%;padding:12px}</style></head><body><main><section class="share"><h2>Share</h2>'
    . '<button aria-haspopup="dialog" id="share-open" type="button" data-blocks-engine-capture-dialog-panel-state="' . $panelState . '" data-blocks-engine-capture-disclosure-label="Share" data-blocks-engine-capture-dialog-trigger="cap-share" aria-controls="cap-share" aria-expanded="false">Share</button>'
    . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="cap-share" data-blocks-engine-capture-dialog-panel="cap-share" data-blocks-engine-capture-existing-panel="' . $existing . '">' . $resting . '</div>'
    . '<button type="button" class="data-blocks-engine-capture-generated-close" hidden="" data-blocks-engine-capture-dialog-close="cap-share" aria-label="Close Share">Close</button>'
    . '</section></main></body></html>';
$state = array(
    'status' => 'captured',
    'trigger' => array('selector' => '#share-open', 'tag' => 'button', 'id' => 'share-open', 'label' => 'Share', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
    'dialog' => array('selector' => '#share-dialog', 'tag' => 'dialog', 'id' => 'share-dialog', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $opened, 'htmlBytes' => strlen($opened), 'htmlTruncated' => false),
);
$files = array(
    array('path' => 'website/index.html', 'content' => $html),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))), JSON_UNESCAPED_SLASHES)),
);
$blocks = (string) ((new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['serialized_blocks'] ?? '');

$copies = array();
foreach (array('closed', 'open') as $copy) {
    $start = strpos($blocks, '<!-- wp:group {"className":"captured-dialog-' . $copy . '-content"}');
    if (false === $start) throw new RuntimeException("The $copy dialog state is not kept as an editable copy: " . $blocks);
    $copies[$copy] = $start;
}
$closed = substr($blocks, $copies['closed'], $copies['open'] - $copies['closed']);
$open = substr($blocks, $copies['open']);
foreach (array('closed' => $closed, 'open' => $open) as $copy => $markup) {
    if (str_contains($markup, '/authored-textarea')) {
        throw new RuntimeException("The $copy copy lowers the captured textarea to the generated authored-textarea block: " . $markup);
    }
    if (1 !== preg_match('/<!-- wp:preformatted \{"metadata":\{"blocksEngineTextarea":\{"id":"share-text"/', $markup)) {
        throw new RuntimeException("The $copy copy does not keep the captured textarea as an editable core/preformatted: " . $markup);
    }
}
echo "captured-dialog-opened-native-control-state: ok\n";
