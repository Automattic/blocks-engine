<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';
require_once __DIR__ . '/../fixtures/render-core-dialogs.php';
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;

// The capture wraps a source `<dialog>` in its own full-screen modal envelope.
// The published dialog is that `<dialog>`, not the envelope: author rules for
// the element and its `::backdrop` size and paint it, in the top layer.
$failures = 0;
$assert = static function (bool $condition, string $message, string $context = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n" . substr($context, 0, 1500) . "\n");
};
$json = static fn (array $value): string => htmlspecialchars((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES);
$css = 'dialog{width:min(600px,calc(100% - 24px));background:#eee;color:#123}dialog::backdrop{background:#0009}.is-shown{opacity:1}#note-dialog{border:1px solid #765}.note{position:fixed}';
$render = static function (string $tag, string $openedText = 'We reply within a day.') use ($json, $css): array {
    $content = static fn (string $text, string $close = ''): string => '<button type="button" class="later"' . $close . '>Not now</button><h3 id="note-title">Write to us</h3><p>' . $text . '</p>';
    $resting = '<' . $tag . ' id="note-dialog" class="note" aria-labelledby="note-title">' . $content('We reply within a day.') . '</' . $tag . '>';
    $opened = '<' . $tag . ' id="note-dialog" class="note is-shown" aria-labelledby="note-title" open="" style="display: block !important; visibility: visible !important;">' . $content($openedText, ' data-blocks-engine-capture-dialog-close="cap-note"') . '</' . $tag . '>';
    $html = '<html lang="en"><head><style>' . $css . '</style><script data-blocks-engine-capture-disclosure-runtime="true">' . file_get_contents(__DIR__ . '/../fixtures/capture-disclosure-runtime.js') . '</script></head><body><main><section class="copy"><h2>Contact</h2>'
        . '<button aria-haspopup="dialog" id="note-open" type="button" data-blocks-engine-capture-dialog-panel-state="' . $json(array('html' => $opened, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog')) . '" data-blocks-engine-capture-disclosure-label="Write" data-blocks-engine-capture-dialog-trigger="cap-note" aria-controls="cap-note" aria-expanded="false">Write</button>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="cap-note" data-blocks-engine-capture-dialog-panel="cap-note" data-blocks-engine-capture-existing-panel="' . $json(array('resting' => array('html' => $resting, 'style' => null, 'class' => null, 'hidden' => true))) . '">' . $resting . '</div>'
        . '</section></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => '#note-open', 'tag' => 'button', 'id' => 'note-open', 'label' => 'Write', 'ariaHaspopup' => 'dialog', 'dataBindings' => array()),
        'dialog' => array('selector' => '#note-dialog', 'tag' => $tag, 'id' => 'note-dialog', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $opened, 'htmlBytes' => strlen($opened), 'htmlTruncated' => false),
    );
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))), JSON_UNESCAPED_SLASHES)),
    )))->toArray();
    $plan = $result['source_reports']['wordpress_site_plan'] ?? array();

    return array(
        render_core_dialogs(implode('', array_column($plan['pages'] ?? array(), 'canonical_block_markup'))),
        implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $plan['assets'] ?? array())),
    );
};

[$page, $styles] = $render('dialog');
preg_match('/<dialog [^>]*data-blocks-engine-triggers="note-open"[^>]*>/', $page, $match);
$opening = $match[0] ?? '';
$assert('' !== $opening && 1 === substr_count($page, '<dialog'), 'the source dialog is published as one native dialog', $page);
$assert(! str_contains($page, 'inset:0') && ! str_contains($page, 'background:#fff'), 'the capture envelope overlay does not paint the dialog', $page);
$assert(1 === preg_match('/class="[^"]*\bnote\b/', $opening) && str_contains($opening, 'aria-labelledby="note-title"'), 'it keeps the source dialog class and label', $opening);
$assert(str_contains($opening, 'is-shown'), 'a class the source dialog has only while open still paints it', $opening);
$assert(str_contains($styles, 'dialog::backdrop'), 'the author backdrop rule is kept', $styles);
$assert(! str_contains($opening, 'data-blocks-engine-placement'), 'a positioned native dialog keeps the box the browser gives a dialog', $opening);
$assert(1 === preg_match_all('/<button\b/', substr($page, (int) strpos($page, '<dialog'))) && ! str_contains($page, '>Close<'), 'no close button is added beside the one the source dialog closes with', $page);
$assert(1 === substr_count($page, 'We reply within a day.'), 'unchanged content is kept once', $page);
$assert(! str_contains($page, 'data-blocks-engine-capture-dialog-trigger'), 'a kept capture runtime does not also toggle the dialog', $page);

// Content that opening changes keeps both states; only the opened one shows.
[$page] = $render('dialog', 'Thank you.');
$assert(1 === substr_count($page, '<dialog') && str_contains($page, 'captured-dialog-closed-content') && str_contains($page, 'captured-dialog-open-content') && str_contains($page, 'Thank you.'), 'changed content keeps both states in the native dialog', $page);
$style = (new CapturedDialogBlockContract())->definition('custom/captured-dialog')['assets']['style.css'];
$assert(str_contains($style, 'dialog[data-blocks-engine-triggers] > .captured-dialog-closed-content{display:none!important}'), 'the resting copy never shows in a native dialog', $style);

// A panel that is no native dialog still opens as the capture's overlay.
[$page] = $render('div');
$assert(! str_contains($page, '<dialog') && str_contains($page, 'position:fixed;inset:0'), 'an ordinary full-screen panel keeps the full-screen overlay', $page);

if (0 !== $failures) exit(1);
echo "captured-native-dialog-surface: ok\n";
