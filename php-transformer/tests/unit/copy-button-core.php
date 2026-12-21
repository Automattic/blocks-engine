<?php
declare(strict_types=1);

// A text-label copy control is an editable core/button, not a generated
// copy-to-clipboard block. The copy payload rides block metadata and the
// theme publishes the same front-end copy contract the generated block saved:
// the native button copies the payload and announces "Copied" in a polite
// live region. The companion browser check is copy-button-core-browser.mjs.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CopyToClipboardScript;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CopyToClipboardRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$blocksOf = static function (array $blocks) use (&$blocksOf): array {
    $all = array();
    foreach ($blocks as $block) {
        $all[] = $block;
        array_push($all, ...$blocksOf($block['innerBlocks'] ?? array()));
    }
    return $all;
};
$state = static fn (string $json): string => htmlspecialchars($json, ENT_QUOTES);
$payload = "A title\nhttps://example.test/post/";
$html = '<!doctype html><html><head><style>.actions{display:flex;gap:8px}</style></head><body><main><section class="share">'
    . '<h2>Prepare a post</h2><label for="share-text">Text and link to copy</label>'
    . '<textarea id="share-text" readonly rows="3" data-blocks-engine-capture-native-control-state="' . $state((string) json_encode(array('version' => 1, 'kind' => 'textarea', 'rendered' => false, 'value' => $payload, 'defaultValue' => $payload))) . '">' . $payload . '</textarea>'
    . '<div class="actions"><button id="share-copy" type="button">Copy the text and link</button><button hidden id="share-native" type="button">Share with device</button><a class="button" href="https://social.example/">Open</a></div>'
    . '</section></main></body></html>';

$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) $result['serialized_blocks'];
$generated = array_column($result['source_reports']['generated_blocks'] ?? array(), 'name');
$assert(!str_contains($markup, '<!-- wp:custom/') && !in_array('copy-to-clipboard', $generated, true), 'A text-label copy control is no generated block: ' . $markup);
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? null), 'The core copy button is editor-valid');

$copies = array_values(array_filter($blocksOf($result['blocks']), static fn (array $block): bool => 'core/button' === $block['blockName'] && isset($block['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD])));
$assert(1 === count($copies), 'The copy control is one core/button carrying the copy contract: ' . $markup);
$copy = $copies[0];
$assert('Copy the text and link' === trim(strip_tags((string) ($copy['attrs']['text'] ?? $copy['innerHTML'] ?? ''))), 'The label is the core button RichText: ' . $markup);
$assert(array('text' => $payload, 'announcement' => 'Copied') === $copy['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD], 'The metadata keeps the resolved payload and the feedback text');
$assert(2 === substr_count($markup, '<!-- wp:button ') && 1 === substr_count($markup, RenderMetadataVocabulary::COPY_TO_CLIPBOARD), 'The copy button lowers like its sibling button, and only it carries the copy contract: ' . $markup);

// A theme whose pages hold a copy button ships its renderer and view script.
$functions = static fn (string $markup): string => ThemeBootstrap::functionsPhp(array(), pages: array(array('source_path' => 'share.html', 'post_type' => 'page', 'route' => array('path' => '/share'), 'reconciliation_identity' => 'share', 'canonical_block_markup' => $markup, 'metadata' => array())));
$shipped = $functions($markup);
$assert(str_contains($shipped, "'" . RenderMetadataVocabulary::COPY_TO_CLIPBOARD . "'") && str_contains($shipped, 'blocks-engine-copy-to-clipboard'), 'The theme bootstrap ships the copy renderer and view script');
$assert(!str_contains($functions('<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->'), 'blocks-engine-copy-to-clipboard'), 'Themes without copy buttons do not ship it');

// The published button carries the generated block's front-end contract.
$GLOBALS['copyButtonFilters'] = array();
function add_filter(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['copyButtonFilters'][$hook] = $callback; }
function add_action(string $hook, callable $callback, int $priority = 10, int $arguments = 1): void {}
eval(CopyToClipboardRuntime::bootstrap());
$render = $GLOBALS['copyButtonFilters']['render_block_core/button'] ?? null;
$assert(is_callable($render), 'The runtime filters core/button rendering');
// The saved markup is what core renders; read it from the serialized block.
$saved = (string) $copy['innerHTML'];
$published = $render($saved, $copy);
$expectedButton = '<button type="button" class="wp-block-button__link wp-element-button"';
$assert(str_contains($published, 'data-blocks-engine-copy="true"') && str_contains($published, 'data-blocks-engine-copy-text="' . htmlspecialchars($payload, ENT_QUOTES) . '"') && str_contains($published, 'data-blocks-engine-copy-announcement="Copied"'), 'The published button carries the copy payload and feedback: ' . $published);
$assert(1 === preg_match('/<button\b[^>]*class="wp-block-button__link[^"]*"[^>]*data-blocks-engine-copy="true"[^>]*aria-label="Copy the text and link"[^>]*>Copy the text and link<span class="blocks-engine-copy-to-clipboard__status" aria-live="polite"><\/span><\/button>\s*<\/div>\s*$/', $published), 'The native control owns the copy contract, a stable accessible name and the live region: ' . $published);
$assert(str_starts_with(trim($saved), '<div') && str_contains($saved, $expectedButton), 'Core saves its own button shape');
$edited = $copy;
$edited['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD]['text'] = '"><script>alert(1)</script>';
$assert(!str_contains($render($saved, $edited), '<script>'), 'The payload is escaped as an attribute value');
$edited['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD]['text'] = 'Tom &amp; Jerry';
$assert(str_contains($render($saved, $edited), 'data-blocks-engine-copy-text="Tom &amp;amp; Jerry"'), 'A payload holding an entity copies verbatim');
$assert($saved === $render($saved, array('blockName' => 'core/button', 'attrs' => array())), 'Other buttons are untouched');
$assert($saved === $render($saved, array('blockName' => 'core/button', 'attrs' => array('metadata' => array(RenderMetadataVocabulary::COPY_TO_CLIPBOARD => array('text' => array()))))), 'Malformed metadata leaves the button untouched');

// An authored accessible name survives the core lowering and names the control.
$named = ( new HtmlTransformer() )->transform('<main><button type="button" data-clipboard-text="npm i" aria-label="Copy the install command">Copy</button></main>')->toArray();
$namedCopy = array_values(array_filter($blocksOf($named['blocks']), static fn (array $block): bool => 'core/button' === $block['blockName']))[0] ?? array();
$assert('Copy the install command' === ($namedCopy['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD]['label'] ?? null), 'The authored accessible name rides with the copy contract');
$assert(str_contains($render((string) $namedCopy['innerHTML'], $namedCopy), 'aria-label="Copy the install command"'), 'The published control keeps its authored accessible name');
$assert(str_contains(CopyToClipboardScript::viewScript(), 'data-blocks-engine-copy-text') && str_contains(CopyToClipboardScript::viewScript(), 'blocks-engine-copy-to-clipboard__status'), 'The view script reads the published contract');

// Fixture for copy-button-core-browser.mjs.
$artifacts = getenv('COPY_BUTTON_CORE_ARTIFACT_DIR') ?: sys_get_temp_dir();
file_put_contents($artifacts . '/copy-button-core.json', json_encode(array(
    'html' => '<!doctype html><html><head><meta charset="utf-8"><style>' . CopyToClipboardScript::STATUS_CSS . '</style></head><body>' . $published . '<script>' . CopyToClipboardScript::viewScript() . '</script></body></html>',
    'payload' => $payload,
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

echo "Copy button core: passed\n";
