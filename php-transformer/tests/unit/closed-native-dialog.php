<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CapturedDialogRuntime;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$html = file_get_contents(__DIR__ . '/../fixtures/closed-native-dialog.html');
$result = (new HtmlTransformer())->transform($html)->toArray();
$assert(array() === $result['fallbacks'], 'Closed native dialog must not report a fallback');
$find = static function (array $blocks) use (&$find): ?array {
    foreach ($blocks as $block) {
        if (isset($block['attrs']['metadata']['blocksEngineDialog'])) return $block;
        $found = $find($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};
$panel = $find($result['blocks']);
$assert(null !== $panel && 'core/group' === $panel['blockName'], 'Dialog must use the existing editable Group shell');
$assert(array('core/paragraph') === array_column($panel['innerBlocks'], 'blockName'), 'Dialog children must remain native editable blocks');
$assert(str_contains($panel['innerBlocks'][0]['innerHTML'], 'Hi'), 'Dialog must retain its paragraph');
$assert(!str_contains($result['serialized_blocks'], 'wp:html'), 'Dialog must not use raw HTML fallback');

// Exercise the same public artifact entry point used by imports, without any
// capture receipt or interaction evidence.
$artifact = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(array('path' => 'index.html', 'content' => $html)),
))->toArray();
$json = json_encode($artifact, JSON_THROW_ON_ERROR);
$assert(!str_contains($json, 'html_unsupported_element') && !str_contains($json, 'unsupported_html_fallback'), 'Reduced page must compile without an unsupported import defect');
$markup = implode('', array_column($artifact['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup'));
$assert(str_contains($markup, 'blocksEngineDialog') && str_contains($markup, 'Hi'), 'Artifact compilation must retain the dialog shell and content');

// Execute the generated frontend Group filter: the editor Group becomes a
// native closed dialog, not a visible div. The browser hides it without open.
$filters = array();
function add_filter(string $name, callable $callback, int $priority, int $args): void
{
    global $filters;
    $filters[$name] = $callback;
}
function add_action(string $name, callable $callback): void {}
function esc_attr(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function __(string $text): string { return 'Close' === $text ? 'Fermer' : $text; }
function safecss_filter_attr(string $value): string { return $value; }
eval(\Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy::source() . CapturedDialogRuntime::bootstrap());
$rendered = $filters['render_block_core/group']('<div class="wp-block-group"><p>Hi</p></div>', $panel);
$assert('<dialog><p>Hi</p></dialog>' === $rendered, 'Frontend must preserve the native closed dialog and its hidden default');

// A panel captured without its own close control gets one named in the site's
// language, not an English word on the page.
$panel['attrs']['metadata']['blocksEngineDialog']['addCloseButton'] = true;
$rendered = $filters['render_block_core/group']('<div class="wp-block-group"><p>Hi</p></div>', $panel);
$assert(1 === preg_match('~<button[^>]* aria-label="Fermer">&times;</button><p>Hi</p>~', $rendered), 'the added close control follows the site language: ' . $rendered);

// A panel that is a List holds its own bindings, as one that is a Group does.
$menu = array('attrs' => array('metadata' => array('blocksEngineDialog' => array('adopt' => true, 'self' => true, 'attributes' => array('id' => 'share', 'data-blocks-engine-triggers' => 'open-share')))));
$rendered = $filters['render_block_core/list']('<ul id="share" class="wp-block-list"><li>Copy</li></ul>', $menu);
$assert('<ul id="share" class="wp-block-list" data-blocks-engine-triggers="open-share"><li>Copy</li></ul>' === $rendered, 'a list panel is bound to its trigger: ' . $rendered);

// Core's `:where(.wp-site-blocks) > *` margins replace the user agent's
// `margin:auto`, which centers an open dialog. Every authored margin still wins.
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
$core = '<style>:where(.wp-site-blocks) > *{margin-block-start:24px;margin-block-end:0}:where(.wp-site-blocks) > :last-child{margin-block-end:0}</style>';
foreach (array('' => 'center', '*{margin:0}' => 'top', 'dialog{margin:0}' => 'top', '.note{margin-block:30px auto}' => 'offset') as $author => $expected) {
    $author .= 'dialog{width:300px;height:100px;padding:0;border:0}';
    $compiled = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $author . '</style></head><body><main><h1>Shop</h1></main><dialog class="note"><p>Hi</p></dialog></body></html>')->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) $asset['content'] : '', $compiled['assets']));
    $assert(str_contains($styles, 'dialog:not([data-blocks-engine-presentation],[data-blocks-engine-placement]){margin-block:revert}'), 'A native dialog must keep its user agent margins: ' . $styles);
    if ('' === $chrome) continue;
    $temporary = tempnam(sys_get_temp_dir(), 'native-dialog-');
    $file = $temporary . '.html';
    try {
        $shell = $filters['render_block_core/group']('<div class="wp-block-group"><p>Hi</p></div>', $find($compiled['blocks']));
        file_put_contents($file, '<!doctype html><style>' . $styles . '</style>' . $core . '<div class="wp-site-blocks"><main>Shop</main>' . $shell . '</div>'
            . '<script>const d=document.querySelector("dialog");d.showModal();const r=d.getBoundingClientRect();document.body.dataset.gaps=JSON.stringify([r.top,innerHeight-r.bottom])</script>');
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --window-size=1000,800 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    } finally {
        @unlink($file);
        @unlink($temporary);
    }
    $assert(1 === preg_match('/data-gaps="\[([\d.]+),([\d.]+)\]"/', $output, $gaps), 'Chrome must measure the open dialog');
    [$top, $bottom] = array((float) $gaps[1], (float) $gaps[2]);
    $actual = abs($top - $bottom) <= 1 ? 'center' : (0.0 === $top ? 'top' : (30.0 === $top ? 'offset' : 'other'));
    $assert($expected === $actual, "An open dialog with `{$author}` must rest at {$expected}, not {$top}px from the top and {$bottom}px from the bottom");
}

echo "OK: closed native dialog\n";
