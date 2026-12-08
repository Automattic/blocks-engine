<?php
declare(strict_types=1);

// A `<label for>` beside a control that lowers to a core block (a captured
// textarea, select or text input) is core RichText, not a generated label
// block. The paragraph keeps the label's own box and DOM position, and the
// theme publishes it as the source `<label for>` again, so the control keeps
// its accessible name and author CSS keeps two sibling boxes (#7882).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RenderMetadataPolicy;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RuntimeAttributesRuntime;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$state = static fn (string $json): string => htmlspecialchars($json, ENT_QUOTES);
$blocksOf = static function (array $blocks) use (&$blocksOf): array {
    $all = array();
    foreach ($blocks as $block) {
        $all[] = $block;
        array_push($all, ...$blocksOf($block['innerBlocks'] ?? array()));
    }
    return $all;
};
$transform = static fn (string $html): array => (new HtmlTransformer())->transform($html)->toArray();

$textarea = $transform('<!doctype html><html><head><style>.share textarea{width:100%;padding:12px}</style></head><body><main><section class="share">'
    . '<label for="share-text">Text to copy</label>'
    . '<textarea id="share-text" readonly rows="4" data-blocks-engine-capture-native-control-state="' . $state('{"version":1,"kind":"textarea","rendered":false,"value":"Hello","defaultValue":"Hello"}') . '">Hello</textarea>'
    . '</section></main></body></html>');
$markup = $textarea['serialized_blocks'];
$blocks = $blocksOf($textarea['blocks']);
$assert(!str_contains($markup, 'authored-label') && array() === array_filter($textarea['source_reports']['generated_blocks'], static fn (array $d): bool => 'authored-label' === $d['name']), 'A sibling label of a core textarea is no generated block: ' . $markup);
$labels = array_values(array_filter($blocks, static fn (array $b): bool => 'core/paragraph' === $b['blockName'] && isset($b['attrs']['metadata'][RenderMetadataVocabulary::LABEL_FOR])));
$assert(1 === count($labels) && 'share-text' === $labels[0]['attrs']['metadata'][RenderMetadataVocabulary::LABEL_FOR] && 'Text to copy' === $labels[0]['attrs']['content'], 'The label is an editable core paragraph that records its association: ' . $markup);
$assert(1 === preg_match('/blocksEngineLabelFor[^>]*-->\s*<p\b[^>]*>Text to copy<\/p>.*<!-- wp:preformatted/s', $markup), 'The label stays a sibling ahead of its control: ' . $markup);

// Captured selects and text inputs lower to core/list and core/search the same way.
foreach (array(
    'select' => '<label for="kind">Format</label><select id="kind" data-blocks-engine-capture-native-control-state="' . $state('{"version":1,"kind":"select","options":[{"selected":true,"defaultSelected":true},{"selected":false,"defaultSelected":false}]}') . '"><option>All</option><option>Video</option></select>',
    'input' => '<label for="url">Link</label><input id="url" readonly data-blocks-engine-capture-native-control-state="' . $state('{"version":1,"kind":"input","rendered":false,"type":"text","value":"","defaultValue":"","checked":false,"defaultChecked":false,"indeterminate":false}') . '">',
) as $case => $controls) {
    $result = $transform('<!doctype html><html><body><main><div class="field">' . $controls . '</div></main></body></html>');
    $assert(!str_contains($result['serialized_blocks'], 'authored-label') && str_contains($result['serialized_blocks'], '"blocksEngineLabelFor":"'), 'A sibling label of a core ' . $case . ' is a core paragraph: ' . $result['serialized_blocks']);
}

// A label for a control that keeps its generated block keeps the authored label.
$authored = $transform('<!doctype html><html><head><style>textarea{height:90px}</style></head><body><main><label for="note">Note</label><textarea id="note"></textarea></main></body></html>');
$assert(str_contains($authored['serialized_blocks'], 'authored-label') && !str_contains($authored['serialized_blocks'], 'blocksEngineLabelFor'), 'Labels of generated controls are unchanged: ' . $authored['serialized_blocks']);

// A theme whose pages hold such a label ships the renderer that publishes it.
$functions = static fn (string $markup): string => ThemeBootstrap::functionsPhp(array(), pages: array(array('source_path' => 'share.html', 'post_type' => 'page', 'route' => array('path' => '/share'), 'reconciliation_identity' => 'share', 'canonical_block_markup' => $markup, 'metadata' => array())));
$assert(str_contains($functions($markup), "'" . RenderMetadataVocabulary::LABEL_FOR . "'"), 'The theme bootstrap ships the label renderer');
$assert(!str_contains($functions('<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->'), "'" . RenderMetadataVocabulary::LABEL_FOR . "'"), 'Themes without labels do not ship it');

// The published paragraph is the source label, attributes and all.
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['siblingLabelRenderFilter'] = $callback; }
function safecss_filter_attr(string $value): string { return $value; }
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
eval(RenderMetadataPolicy::source() . RuntimeAttributesRuntime::source());
$render = static fn (string $content, array $block): string => $GLOBALS['siblingLabelRenderFilter']($content, $block);
$published = $render('<p class="hint blocks-engine-synthetic-paragraph" id="caption">Text to <strong>copy</strong></p>', $labels[0]);
$assert('<label for="share-text" class="hint blocks-engine-synthetic-paragraph" id="caption">Text to <strong>copy</strong></label>' === $published, 'The theme publishes the paragraph as the associated label: ' . $published);
$hostile = $labels[0];
$hostile['attrs']['metadata'][RenderMetadataVocabulary::LABEL_FOR] = '"><script>';
$assert(str_starts_with($render('<p>Text</p>', $hostile), '<label for="&quot;&gt;&lt;script&gt;">'), 'The association is escaped as an attribute value');
$plain = array('blockName' => 'core/paragraph', 'attrs' => array());
$assert('<p>Text</p>' === $render('<p>Text</p>', $plain), 'Other paragraphs are untouched');

echo "Sibling label native control core: passed\n";
