<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CapturedDialogRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;

// A captured dialog has two snapshots of its content: at rest and opened.
// When they differ only in evidence that shows nothing, they are one
// content: it is kept once, directly in the one Group that is the dialog. The
// surviving copy needs the evidence of both, since the native control state is
// recorded at rest and the close binding when opened.
$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n{$context}\n");
};
$json = static fn (array $value): string => htmlspecialchars((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$controlState = ' data-blocks-engine-capture-native-control-state="' . $json(array('version' => 1, 'kind' => 'textarea', 'rendered' => false, 'value' => 'Hello', 'defaultValue' => 'Hello')) . '"';
$binding = ' data-blocks-engine-capture-dialog-close="cap-note"';
$compile = static function (string $resting, string $opened) use ($json): array {
    $resting = '<dialog id="note-dialog" aria-labelledby="note-title">' . $resting . '</dialog>';
    $opened = '<dialog id="note-dialog" aria-labelledby="note-title" open="" style="display: block !important; visibility: visible !important;">' . $opened . '</dialog>';
    $html = '<html lang="en"><head><style>.copy{padding:20px}'
        . '.captured-dialog-closed-content > .note-panel,.captured-dialog-open-content > .note-panel{position:relative}'
        . '</style></head><body><main><section class="copy"><h2>Contact</h2>'
        . '<button aria-haspopup="dialog" id="note-open" type="button" data-blocks-engine-capture-dialog-panel-state="' . $json(array('html' => $opened, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog')) . '" data-blocks-engine-capture-disclosure-label="Write" data-blocks-engine-capture-dialog-trigger="cap-note" aria-controls="cap-note" aria-expanded="false">Write</button>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="cap-note" data-blocks-engine-capture-dialog-panel="cap-note" data-blocks-engine-capture-existing-panel="' . $json(array('resting' => array('html' => $resting, 'style' => null, 'class' => null, 'hidden' => true))) . '">' . $resting . '</div>'
        . '</section></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => '#note-open', 'tag' => 'button', 'id' => 'note-open', 'label' => 'Write', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
        'dialog' => array('selector' => '#note-dialog', 'tag' => 'dialog', 'id' => 'note-dialog', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $opened, 'htmlBytes' => strlen($opened), 'htmlTruncated' => false),
    );
    $markup = (string) ((new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))), JSON_UNESCAPED_SLASHES)),
    )))->toArray()['serialized_blocks'] ?? '');
    $find = static function (array $blocks) use (&$find): ?array {
        foreach ($blocks as $block) {
            if (isset($block['attrs']['metadata']['blocksEngineDialog'])) return $block;
            if (null !== ($found = $find($block['innerBlocks'] ?? array()))) return $found;
        }
        return null;
    };

    return array($markup, $find((new Runtime())->parseBlocks($markup)));
};
$content = static fn (string $close, string $textarea, string $title = 'Write to us'): string => '<button type="button" class="later"' . $close . '>Not now</button><h3 id="note-title">' . $title . '</h3><p>We reply within a day.</p><textarea name="note" aria-label="Note"' . $textarea . '>Hello</textarea>';

[$markup, $dialog] = $compile($content(' data-blocks-engine-node-id="n7"', $controlState), $content($binding, ''));
$assert(1 === substr_count($markup, 'We reply within a day.') && !str_contains($markup, 'captured-dialog-'), 'content that opening does not change is kept once, without a state wrapper', $markup);
$assert('dialog' === ($dialog['attrs']['metadata']['blocksEngineDialog']['tagName'] ?? null) && 'core/heading' === ($dialog['innerBlocks'][1]['blockName'] ?? null), 'the one Group is the native dialog and holds the content directly', $markup);
$assert(str_contains($markup, 'blocksEngineTextarea') && !str_contains($markup, '/authored-textarea'), 'the one copy keeps the control state recorded at rest', $markup);
$assert(str_contains($markup, 'data-blocks-engine-capture-dialog-close'), 'the one copy keeps the close binding recorded when opened', $markup);

// Real differences keep both observed states editable: changed text, a
// changed author attribute, a control state on which the snapshots disagree,
// and evidence of a visible state that only one of them has.
$otherState = str_replace('Hello', 'Changed', $controlState);
foreach (array(
    'text' => array($content('', ''), $content('', '', 'Thank you')),
    'author attribute' => array($content('', ''), $content('', ' class="is-active"')),
    'control state' => array($content('', $controlState), $content('', $otherState)),
    'visible state' => array($content('', ''), $content('', ' data-blocks-engine-capture-collection-visibility="hidden"')),
) as $difference => [$resting, $opened]) {
    [$markup] = $compile($resting, $opened);
    $assert(1 === substr_count($markup, '{"className":"captured-dialog-closed-content"}') && 1 === substr_count($markup, '{"className":"captured-dialog-open-content"}'), "a different {$difference} keeps both states", $markup);
}

// At the depth budget, two divs still paint each distinct snapshot, but
// the synthetic state envelope need not be a separate block.
$snapshot = static function (string $title): string {
    $layers = '';
    for ($level = 1; $level <= 17; ++$level) {
        $layers .= '<section class="note-layer-' . $level . '"><p>Layer ' . $level . '</p>';
    }
    return '<div class="note-panel blocks-engine-source-div-panel-1"><h3 id="note-title">' . $title . '</h3>' . $layers . '<p>Paper or email.</p>' . str_repeat('</section>', 17) . '</div>';
};
[$markup, $dialog] = $compile($snapshot('Write a note'), $snapshot('Send a note'));
$dialogFilters = array();
function add_filter(string $name, callable $callback, int $priority, int $args): void
{
    global $dialogFilters;
    $dialogFilters[$name] = $callback;
}
function add_action(string $name, callable $callback): void {}
function esc_attr(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
eval(RenderMetadataPolicy::source() . CapturedDialogRuntime::bootstrap());
foreach (array('Write a note', 'Send a note') as $i => $title) {
    $group = $dialog['innerBlocks'][$i] ?? array();
    $state = 0 === $i ? 'closed' : 'open';
    $stateClass = 'captured-dialog-' . $state . '-content';
    $wrapper = $group['attrs']['metadata'][RenderMetadataVocabulary::DIALOG_STATE_WRAPPER]['class'] ?? '';
    $assert('core/group' === ($group['blockName'] ?? null)
        && str_contains($wrapper, $stateClass)
        && 'core/heading' === ($group['innerBlocks'][0]['blockName'] ?? null)
        && str_contains($group['innerBlocks'][0]['innerHTML'] ?? '', $title), 'Each deep snapshot remains an editable Group with its state envelope in metadata.');
    $content = '<div class="wp-block-group note-panel"><h3>' . $title . '</h3></div>';
    $rendered = $dialogFilters['render_block_core/group']($content, $group);
    $assert('<div class="' . esc_attr($wrapper) . '">' . $content . '</div>' === $rendered && str_contains($rendered, $stateClass), 'The front end restores the state envelope without changing the snapshot markup.', $rendered);
}

if (0 !== $failures) exit(1);
echo "captured-dialog-single-state-copy: ok\n";
