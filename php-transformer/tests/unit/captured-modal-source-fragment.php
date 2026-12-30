<?php
declare(strict_types=1);

/**
 * A captured modal keeps its source id, so links to it keep their target, and
 * it opens when the address names it.
 *
 * The converted modal took a generated id. Same-page links to it named nothing
 * and a link from another page (`/#request-dialog`) led nowhere. A panel that
 * rests in the page flow stays an ordinary scroll target.
 *
 * captured-modal-source-fragment-browser.mjs runs the written fixture.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/fixtures/render-core-dialogs.php';
require dirname(__DIR__) . '/fixtures/captured-components.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CapturedDialogBlockContract;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL ' . $message . ('' === $detail ? '' : "\n" . $detail) . "\n");
};

$inner = '<button class="close" type="button" aria-label="Close request">×</button><h2 id="request-title">Request</h2><p>Tell us more.</p>';
$dialog = static fn (string $attributes = ''): string => '<dialog id="request-dialog" aria-labelledby="request-title"' . $attributes . '>' . $inner . '</dialog>';
$key = 'data-blocks-engine-capture-dialog-1';
$trigger = ' data-blocks-engine-capture-dialog-trigger="' . $key . '" aria-controls="' . $key . '" aria-expanded="false" aria-haspopup="dialog" data-blocks-engine-capture-dialog-panel-state="'
    . htmlspecialchars((string) json_encode(array('html' => $dialog(' open=""'), 'style' => null, 'class' => 'data-blocks-engine-capture-dialog'))) . '"';
$panel = static function (bool $hidden) use ($dialog, $key): string {
    $state = array('html' => $dialog($hidden ? '' : ' open=""'), 'style' => null, 'class' => 'data-blocks-engine-capture-dialog', 'hidden' => $hidden);
    return '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true"' . ($hidden ? ' hidden=""' : '') . ' id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '" data-blocks-engine-capture-existing-panel="'
        . htmlspecialchars((string) json_encode(array('resting' => $state, 'opened' => $state))) . '">' . $dialog($hidden ? '' : ' open=""') . '</div>';
};
$page = static fn (string $trigger, string $panel, string $extra = ''): string => '<!DOCTYPE html><html><head><title>Example</title><style>nav{display:flex;gap:20px}main{min-height:2600px}</style></head><body>'
    . '<header><nav><a href="#work">Work</a><a href="/about/">About</a><a class="cta" href="#request-dialog"' . $trigger . '>Request a call</a></nav></header>'
    . '<main><section id="work"><h1>Work</h1><button id="open-request" type="button"' . $trigger . '>Contact us</button></section>' . $panel . $extra . '</main>'
    . '<footer><ul><li><a class="form" href="#request-dialog"' . $trigger . '>Request form</a></li></ul></footer></body></html>';
$state = array('status' => 'captured',
    'trigger' => array('selector' => '#open-request', 'tag' => 'button', 'id' => 'open-request', 'label' => 'Contact us', 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('selector' => '#request-dialog', 'tag' => 'dialog', 'id' => 'request-dialog', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $dialog(' open=""'), 'htmlBytes' => strlen($dialog(' open=""')), 'htmlTruncated' => false));
$compile = static fn (string $html): string => (string) ((new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
    array('path' => 'website/index.html', 'content' => $html),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURE_RECEIPT_SCHEMA, 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => CaptureEvidence::CAPTURED_INTERACTIONS_SCHEMA, 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))))),
)))->toArray()['serialized_blocks'] ?? '');
// Core's own markup for a navigation link: the block anchor is the item's id.
$render = static fn (string $blocks): string => render_core_dialogs(preg_replace('/<!-- \/?wp:navigation(?: \{.*?\})? -->/', '', preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $match): string {
    $attrs = json_decode($match[1], true);
    return '<li' . (isset($attrs['anchor']) ? ' id="' . htmlspecialchars($attrs['anchor']) . '"' : '') . ' class="wp-block-navigation-item wp-block-navigation-link"><a class="wp-block-navigation-item__content" href="' . htmlspecialchars($attrs['url']) . '"><span>' . $attrs['label'] . '</span></a></li>';
}, $blocks) ?? '') ?? '');
$shell = static function (string $blocks): array {
    $find = static function (array $list) use (&$find): array {
        foreach ($list as $block) {
            $found = $block['attrs']['metadata']['blocksEngineDialog']['attributes'] ?? $find($block['innerBlocks'] ?? array());
            if (array() !== $found) return $found;
        }
        return array();
    };
    return $find((new Runtime())->parseBlocks($blocks));
};

$wired = $compile($page($trigger, $panel(true)));
$attributes = $shell($wired);
$triggers = explode(' ', $attributes['data-blocks-engine-triggers'] ?? '');
$assert(3 === count($triggers), 'the navigation link, button and footer link share one modal', json_encode($attributes));
$assert(1 === preg_match('/<!-- wp:navigation-link \{"anchor":"' . preg_quote($triggers[0], '/') . '"/', $wired), 'the navigation link carries its trigger id', $wired);
$assert('request-dialog' === ($attributes['id'] ?? '') && 'request-dialog' === ($attributes['data-blocks-engine-dialog-fragment'] ?? ''), 'the modal keeps its source id and names it as its fragment', json_encode($attributes));
$assert(1 === substr_count($render($wired), ' id="request-dialog"'), 'one element holds the modal id');

// Another element that stays in the page holds the id: it is not duplicated.
$held = $shell($compile($page($trigger, $panel(true), '<section id="request-dialog"><h2>Requests</h2></section>')));
$assert('request-dialog' !== ($held['id'] ?? '') && 'request-dialog' === ($held['data-blocks-engine-dialog-fragment'] ?? ''), 'an id the page still holds is mapped, not duplicated', json_encode($held));

// A panel that rests in the page is a scroll target, not a fragment to open.
$inline = $compile($page($trigger, $panel(false)));
$assert(!str_contains($inline, 'data-blocks-engine-dialog-fragment'), 'a panel resting in the page does not open for its fragment', $inline);

// Only the button is a recorded trigger and the export kept no source dialog.
$reported = $compile($page('', ''));
$attributes = $shell($reported);
$assert('request-dialog' === ($attributes['id'] ?? '') && 'request-dialog' === ($attributes['data-blocks-engine-dialog-fragment'] ?? ''), 'a modal projected from the interaction report keeps its source id', json_encode($attributes));

$definition = (new CapturedDialogBlockContract())->definition('custom/captured-dialog');
file_put_contents(sys_get_temp_dir() . '/captured-modal-source-fragment.json', json_encode(array(
    'wired' => $render($wired), 'reported' => $render($reported),
    'css' => $definition['assets']['style.css'] . 'main{min-height:2600px}#request-dialog{width:400px;max-height:300px;padding:30px}', 'script' => $definition['view_js'],
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

if (0 < $failures) exit(1);
echo "Captured modal source fragment contract passed\n";
