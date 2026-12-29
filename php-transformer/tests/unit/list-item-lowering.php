<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$native = (new HtmlTransformer())->transform('<ul><li>Plain <strong>copy</strong><ul><li>Nested</li></ul></li></ul>')->toArray();
if ('core/list' !== ($native['blocks'][0]['blockName'] ?? null)) throw new RuntimeException('RichText lists must remain native core/list output.');
if (2 !== substr_count((string) ($native['serialized_blocks'] ?? ''), '<!-- wp:list-item')) throw new RuntimeException('Direct nested lists must remain native list-item children.');
if (str_contains((string) ($native['serialized_blocks'] ?? ''), '<!-- wp:html')) throw new RuntimeException('Representable RichText lists must not use HTML fallback.');

$source = '<ul class="cards"><li><div><h3>Card title</h3><p>Card copy</p><img src="card.jpg" alt=""></div></li></ul>';
$first = (new HtmlTransformer())->transform($source)->toArray();
$second = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) ($first['serialized_blocks'] ?? '');

if ('core/group' !== ($first['blocks'][0]['blockName'] ?? null) || 'ul' !== ($first['blocks'][0]['attrs']['tagName'] ?? null) || 'li' !== ($first['blocks'][0]['innerBlocks'][0]['attrs']['tagName'] ?? null)) throw new RuntimeException('Structural lists must lower to semantic native Group collections.');
if (str_contains($markup, '<!-- wp:list-item') || str_contains($markup, '<!-- wp:html') || array() !== ($first['fallbacks'] ?? array())) throw new RuntimeException('Structural lists must avoid invalid RichText and HTML fallback.');
if (!str_contains($markup, '<ul class="wp-block-group cards') || !preg_match('/<li class="wp-block-group(?:\s|")/', $markup) || !str_contains($markup, '>Card title</h3>') || !str_contains($markup, '>Card copy</p>') || !str_contains($markup, '<img src="card.jpg" alt=""')) throw new RuntimeException('Structural list decomposition must preserve semantic list wrappers and editable content blocks.');
if ('pass' !== ($first['source_reports']['wp_block_validity']['status'] ?? null)) throw new RuntimeException('Structural list decomposition must remain Gutenberg-valid.');
if (($first['serialized_blocks'] ?? null) !== ($second['serialized_blocks'] ?? null) || ($first['fallbacks'] ?? null) !== ($second['fallbacks'] ?? null)) throw new RuntimeException('Structural list lowering and diagnostics must be deterministic.');

$styled = (new HtmlTransformer())->transform('<style>.stage-output span{display:block;font-size:.62rem}.stage-output strong{display:block}</style><ol><li><div class="stage-output"><span>Feeds back</span><strong>Findings</strong></div></li></ol>')->toArray();
$styledMarkup = (string) ($styled['serialized_blocks'] ?? '');
$styledCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $styled['assets'] ?? array()));
if (!str_contains($styledMarkup, 'tagName":"ol"') || !str_contains($styledMarkup, 'tagName":"li"') || !str_contains($styledMarkup, 'blocks-engine-inline-layout-carrier') || !str_contains($styledCss, '.stage-output :where(p.blocks-engine-inline-layout-carrier)')) throw new RuntimeException('Structural native Groups must project author selectors through native carriers.');
if (str_contains($styledMarkup, '<!-- wp:html')) throw new RuntimeException('Projected structural lists must stay fully native.');

// A row the author lays out lowers to a paragraph that is only an inline layout
// carrier around it. It renders no box, so the item holds the text itself. An item that
// lays out its own children, or that holds a link or its own paragraph, keeps
// its blocks.
$iconItem = '<li><span class="entry"><svg viewBox="0 0 24 24" width="24" height="24"><path d="M0 0h24v24z"/></svg> <span class="label">Copy</span></span></li>';
foreach (array(
    'icon and label' => array('', $iconItem . $iconItem, true),
    'flex items' => array('li{display:flex}', $iconItem . $iconItem, false),
    'one item with a paragraph' => array('', $iconItem . '<li><p class="note">Copy</p><p>More</p></li>', false),
    'icon links' => array('', str_replace(array('<span class="entry">', '</span></li>'), array('<a class="entry" href="/copy">', '</a></li>'), $iconItem . $iconItem), false),
) as $case => [$css, $items, $isList]) {
    $iconList = (new HtmlTransformer())->transform('<style>.entry{display:block;position:relative;padding:0 16px}.label{display:block}' . $css . '</style><ul class="share">' . $items . '</ul>')->toArray();
    $iconMarkup = (string) $iconList['serialized_blocks'];
    if ($isList !== ('core/list' === $iconList['blocks'][0]['blockName']) || $isList === str_contains($iconMarkup, '"tagName":"li"') || !str_contains($iconMarkup, 'class="label') || !str_contains($iconMarkup, '<img ')) throw new RuntimeException("Boxless item text ({$case}): {$iconMarkup}");
    if ('pass' !== $iconList['source_reports']['wp_block_validity']['status']) throw new RuntimeException("Boxless item text must stay Gutenberg-valid ({$case}).");
}

$inlineFlow = (new HtmlTransformer())->transform('<ol><li><span>1</span><div><strong>Observe</strong><p>Copy</p></div></li></ol>')->toArray();
$inlineFlowMarkup = (string) ($inlineFlow['serialized_blocks'] ?? '');
if (!str_contains($inlineFlowMarkup, '<p class="blocks-engine-synthetic-paragraph"><strong>Observe</strong></p>')) throw new RuntimeException('Standalone inline content in a structural item must use a margin-neutral synthetic paragraph.');
if ('pass' !== ($inlineFlow['source_reports']['wp_block_validity']['status'] ?? null)) throw new RuntimeException('Structural item inline carriers must remain Gutenberg-valid.');

$repeater = (new HtmlTransformer())->transform('<style>.fluid-columns-repeater{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1rem}@media(max-width:600px){.fluid-columns-repeater{grid-template-columns:repeat(2,minmax(0,1fr))}}</style><fluid-columns-repeater class="fluid-columns-repeater" role="list" horizontal-gap="0" vertical-gap="10" justify-content="space-between" container-id="cards" items="8" direction="ltr"><div id="card-one" data-testid="card" role="listitem"><a href="/one"><img src="one.jpg" alt="One"><h3>One</h3></a></div><repeater-card role="listitem"><a href="/two"><img src="two.jpg" alt="Two"><h3>Two</h3></a></repeater-card><repeater-card role="listitem"><a href="/three"><img src="three.jpg" alt="Three"><h3>Three</h3></a></repeater-card><repeater-card role="listitem"><a href="/four"><img src="four.jpg" alt="Four"><h3>Four</h3></a></repeater-card><repeater-card role="listitem"><a href="/five"><img src="five.jpg" alt="Five"><h3>Five</h3></a></repeater-card><repeater-card role="listitem"><a href="/six"><img src="six.jpg" alt="Six"><h3>Six</h3></a></repeater-card><repeater-card role="listitem"><a href="/seven"><img src="seven.jpg" alt="Seven"><h3>Seven</h3></a></repeater-card><repeater-card role="listitem"><a href="/eight"><img src="eight.jpg" alt="Eight"><h3>Eight</h3></a></repeater-card></fluid-columns-repeater>')->toArray();
$repeaterMarkup = (string) ($repeater['serialized_blocks'] ?? '');
$repeaterCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $repeater['assets'] ?? array()));
if ('core/group' !== ($repeater['blocks'][0]['blockName'] ?? null) || 'ul' !== ($repeater['blocks'][0]['attrs']['tagName'] ?? null) || 8 !== count($repeater['blocks'][0]['innerBlocks'] ?? array()) || 'li' !== ($repeater['blocks'][0]['innerBlocks'][7]['attrs']['tagName'] ?? null)) throw new RuntimeException('Safe custom repeaters must lower eight ordered list items to editable semantic Groups.');
if (!str_contains($repeaterMarkup, 'one.jpg') || !str_contains($repeaterMarkup, 'eight.jpg') || strpos($repeaterMarkup, '>One</h3>') > strpos($repeaterMarkup, '>Eight</h3>') || !str_contains($repeaterMarkup, 'href="/one"') || !str_contains($repeaterCss, 'grid-template-columns')) throw new RuntimeException('Custom repeater lowering must preserve card content, links, images, ordering, and responsive CSS.');
$repeaterFallbackTags = array_column($repeater['fallbacks'] ?? array(), 'tag');
if (in_array('fluid-columns-repeater', $repeaterFallbackTags, true) || in_array('repeater-card', $repeaterFallbackTags, true) || 'pass' !== ($repeater['source_reports']['wp_block_validity']['status'] ?? null)) throw new RuntimeException('Custom repeater Groups must be reorderable/editable Gutenberg-valid blocks without custom-element fallbacks.');

$transparent = (new HtmlTransformer())->transform('<content-shell class="shell"><p>Editable wrapper content</p></content-shell>')->toArray();
if ('core/group' !== ($transparent['blocks'][0]['blockName'] ?? null) || 'core/paragraph' !== ($transparent['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) || array() !== ($transparent['fallbacks'] ?? array())) throw new RuntimeException('Static custom wrappers must be transparent when their contents are independently convertible.');

$runtimeCustom = (new HtmlTransformer())->transform('<runtime-repeater role="list" onclick="refreshCards()"><repeater-card role="listitem"><p>Unsafe runtime card</p></repeater-card></runtime-repeater>')->toArray();
if ('runtime-repeater' !== ($runtimeCustom['fallbacks'][0]['tag'] ?? null) || 'html_unsupported_element' !== ($runtimeCustom['fallbacks'][0]['diagnostic_code'] ?? null)) throw new RuntimeException('Runtime-owned custom elements must remain diagnosed fallbacks.');

$markedStructural = (new HtmlTransformer())->transform('<style>.quote span{color:#123}</style><div class="quote"><span><div><h3>Quote <em>heading</em></h3><p>Body <a href="/source">link</a></p><img src="quote.jpg" alt="Quote"></div></span></div>')->toArray();
$markedBlocks = $markedStructural['blocks'] ?? array();
$markedMarkup = (string) ($markedStructural['serialized_blocks'] ?? '');
$markedReport = $markedStructural['source_reports']['editability_report'] ?? array();
$markedOuter = $markedBlocks[0] ?? array();
$markedMiddle = $markedOuter['innerBlocks'][0] ?? array();
$markedInner = $markedMiddle['innerBlocks'][0] ?? array();
if ('core/group' !== ($markedOuter['blockName'] ?? null) || 'core/group' !== ($markedMiddle['blockName'] ?? null) || 'core/group' !== ($markedInner['blockName'] ?? null) || 'core/heading' !== ($markedInner['innerBlocks'][0]['blockName'] ?? null) || 'core/paragraph' !== ($markedInner['innerBlocks'][1]['blockName'] ?? null) || 'core/image' !== ($markedInner['innerBlocks'][2]['blockName'] ?? null) || 0 !== ($markedReport['metrics']['structural_rich_text_attribute_count'] ?? -1)) throw new RuntimeException('Selector-addressed containers retain native wrapper boundaries and editable children instead of RichText attributes.');
if (!str_contains($markedMarkup, '<em>heading</em>') || !str_contains($markedMarkup, '<a href="/source">link</a>') || 'pass' !== ((new BlockValidityValidator())->validateBlocks($markedBlocks)['status'] ?? '')) throw new RuntimeException('Structural lowering retains genuine inline formatting and Gutenberg block validity.');
$runtime = new Runtime();
$persisted = $runtime->parseBlocks($runtime->serializeBlocks($markedBlocks));
$editableChildren = &$persisted[0]['innerBlocks'][0]['innerBlocks'][0]['innerBlocks'];
$editableChildren[0]['innerHTML'] = '<h3 class="wp-block-heading">Edited <em>heading</em></h3>';
$editableChildren[0]['innerContent'] = array('<h3 class="wp-block-heading">Edited <em>heading</em></h3>');
$editableChildren[1]['innerHTML'] = '<p>Edited <a href="/updated">link</a></p>';
$editableChildren[1]['innerContent'] = array('<p>Edited <a href="/updated">link</a></p>');
unset($editableChildren);
$edited = $runtime->serializeBlocks($persisted);
if (!str_contains($edited, 'Edited <em>heading</em>') || !str_contains($edited, '<a href="/updated">link</a>') || 'pass' !== ((new BlockValidityValidator())->validateBlocks($runtime->parseBlocks($edited))['status'] ?? '')) throw new RuntimeException('Native structural children persist text and link edits through parse and serialize.');

$structuralQuote = (new HtmlTransformer())->transform('<style>.quote span{color:#123}</style><blockquote class="quote"><span><div><p>Quoted <strong>copy</strong> <a href="/quote">link</a></p></div></span></blockquote>')->toArray();
if (0 !== ($structuralQuote['source_reports']['editability_report']['metrics']['structural_rich_text_attribute_count'] ?? -1) || !str_contains((string) ($structuralQuote['serialized_blocks'] ?? ''), '<strong>copy</strong>') || !str_contains((string) ($structuralQuote['serialized_blocks'] ?? ''), '<a href="/quote">link</a>') || 'pass' !== ((new BlockValidityValidator())->validateBlocks($structuralQuote['blocks'] ?? array())['status'] ?? '')) throw new RuntimeException('Structural blockquotes lower nested layout to native children while retaining valid inline RichText formats.');

$standaloneStructuralInline = (new HtmlTransformer())->transform('<style>.meta p{color:#123}</style><span class="meta"><p>Blog</p></span>')->toArray();
if (0 !== ($standaloneStructuralInline['source_reports']['editability_report']['metrics']['structural_rich_text_attribute_count'] ?? -1) || !str_contains((string) ($standaloneStructuralInline['serialized_blocks'] ?? ''), '>Blog</p>') || str_contains((string) ($standaloneStructuralInline['serialized_blocks'] ?? ''), '<mark class="meta"><p>') || 'pass' !== ((new BlockValidityValidator())->validateBlocks($standaloneStructuralInline['blocks'] ?? array())['status'] ?? '')) throw new RuntimeException('Standalone inline wrappers with block descendants lower to native child blocks instead of structural RichText.');

$structuralCardFragment = (new HtmlTransformer())->transform('<ul class="cards"><li><a class="title" href="/story">Story title</a><span class="meta"><p>Blog</p></span></li></ul>')->toArray();
$structuralCardMarkup = (string) ($structuralCardFragment['serialized_blocks'] ?? '');
if (0 !== ($structuralCardFragment['source_reports']['editability_report']['metrics']['structural_rich_text_attribute_count'] ?? -1) || !str_contains($structuralCardMarkup, '<a class="title" href="/story">Story title</a>') || !preg_match('#<div class="wp-block-group meta(?: [^"]*)?"><!-- wp:paragraph --><p>Blog</p>#', $structuralCardMarkup) || str_contains($structuralCardMarkup, '<!-- wp:html') || 'pass' !== ((new BlockValidityValidator())->validateBlocks($structuralCardFragment['blocks'] ?? array())['status'] ?? '')) throw new RuntimeException('Structured-card candidates with block descendants use native structural list lowering without losing links or storing structural RichText.');

$layoutSvg = (new HtmlTransformer())->transform('<style>.assistant{display:grid}</style><div class="assistant"><b><svg viewBox="0 0 10 10" aria-hidden="true"><path d="M0 0h10v10z"></path></svg> Assistant</b></div>')->toArray();
$layoutSvgMarkup = (string) ($layoutSvg['serialized_blocks'] ?? '');
if (0 !== ($layoutSvg['source_reports']['editability_report']['metrics']['structural_rich_text_attribute_count'] ?? -1) || str_contains($layoutSvgMarkup, '<svg') || !str_contains($layoutSvgMarkup, 'materialized-svg') || !str_contains($layoutSvgMarkup, 'Assistant') || 'pass' !== ((new BlockValidityValidator())->validateBlocks($layoutSvg['blocks'] ?? array())['status'] ?? '')) throw new RuntimeException('Author-owned layout text leaves materialize nested SVG as native RichText image objects instead of storing structural SVG in editable content.');

$archive = (new HtmlTransformer())->transform(
    '<style>.index{display:grid;gap:1.5rem}.row{display:flex}.row-inner{display:flex;width:100%;align-items:flex-start}'
    . '.date{width:6rem;flex-shrink:0}.body{flex:1 1 0%}.title{margin:0}.dek{margin-top:.25rem;margin-bottom:.25rem}</style>'
    . '<ul class="index"><li class="row"><div class="row-inner"><span class="date">Jun 4</span>'
    . '<div class="body"><h3 class="title"><a href="/one">One</a></h3>'
    . '<div class="dek">Excerpt one</div><a href="/one">Read more</a></div></div></li>'
    . '<li class="row"><div class="row-inner"><span class="date">Jan 26</span>'
    . '<div class="body"><h3 class="title"><a href="/two">Two</a></h3>'
    . '<div class="dek">Excerpt two</div><a href="/two">Read more</a></div></div></li></ul>'
)->toArray();
$archiveMarkup = (string) ($archive['serialized_blocks'] ?? '');
if (str_contains($archiveMarkup, '<!-- wp:list') || !str_contains($archiveMarkup, 'tagName":"ul"') || !str_contains($archiveMarkup, 'tagName":"li"')) throw new RuntimeException('A dated archive index with block descendants stays on the structural list path.');
if (!str_contains($archiveMarkup, 'index blocks-engine-css-owned-layout blocks-engine-css-owned-grid')) throw new RuntimeException('A dated archive index keeps CSS-owned grid so gap, not core flow, sets row rhythm.');
if (!str_contains($archiveMarkup, 'row-inner blocks-engine-css-owned-layout blocks-engine-css-owned-flow') || !str_contains($archiveMarkup, 'body blocks-engine-css-owned-layout blocks-engine-css-owned-flow')) throw new RuntimeException('Structural-list inner flex rows and stacked flex items neutralize WordPress flow so source child margins own vertical rhythm.');
if (!str_contains($archiveMarkup, '<p class="dek blocks-engine-lowered-paragraph">Excerpt one</p>') || str_contains($archiveMarkup, 'wp-block-group dek')) throw new RuntimeException('A margin-styled excerpt div becomes a paragraph carrying its classes, not a group wrapping a classless paragraph.');
if (str_contains($archiveMarkup, '<!-- wp:html') || 'pass' !== ($archive['source_reports']['wp_block_validity']['status'] ?? null)) throw new RuntimeException('A dated archive index remains Gutenberg-valid without HTML fallback.');

$stackedCopy = (new HtmlTransformer())->transform(
    '<style>.split{display:grid;grid-template-columns:1fr 1fr;gap:2rem}.copy h2{margin:0}</style>'
    . '<div class="split"><div class="copy"><p class="eyebrow">Label</p><h2>Title</h2><p>Body copy that keeps default paragraph margins.</p></div><div class="aside"><p>Aside</p></div></div>'
)->toArray();
$stackedCopyMarkup = (string) ($stackedCopy['serialized_blocks'] ?? '');
if (!str_contains($stackedCopyMarkup, 'copy blocks-engine-css-owned-layout') || str_contains($stackedCopyMarkup, 'copy blocks-engine-css-owned-layout blocks-engine-css-owned-flow')) throw new RuntimeException('A stacked no-gap wrapper outside a structural list must not neutralize core flow; source paragraph margins remain the rhythm.');

$boldSvgLabel = (new HtmlTransformer())->transform('<style>.bot b{color:#176247}</style><main><section class="ai-grid"><div class="chat"><div><b>Farmer</b><p>Question</p></div><div class="bot"><b><svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path d="M12 2v20"></path></svg> Krishishala AI</b><p>Response</p></div></div></section></main>')->toArray();
$boldSvgLabelMarkup = (string) ($boldSvgLabel['serialized_blocks'] ?? '');
$boldSvgLabelCss = implode("\n", array_map(static fn (array $asset): string => 'author-css' === ($asset['source'] ?? null) ? (string) ($asset['content'] ?? '') : '', $boldSvgLabel['assets'] ?? array()));
if (0 !== ($boldSvgLabel['source_reports']['editability_report']['metrics']['structural_rich_text_attribute_count'] ?? -1) || !str_contains($boldSvgLabelMarkup, '<b><mark style="color:#176247;background-color:transparent" role="none"><img src="assets/materialized-svg/') || !str_contains($boldSvgLabelMarkup, 'Krishishala AI</mark></b></p>') || !str_contains($boldSvgLabelCss, '.bot :where(p.blocks-engine-inline-layout-carrier) > b{color:#176247}') || str_contains($boldSvgLabelMarkup, '<svg') || str_contains($boldSvgLabelMarkup, '<!-- wp:html') || 1 !== count(array_filter($boldSvgLabel['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? null))) || 'pass' !== ((new BlockValidityValidator())->validateBlocks($boldSvgLabel['blocks'] ?? array())['status'] ?? '')) throw new RuntimeException('Bold inline SVG labels materialize their passive artwork as native RichText images while preserving formatted source text and its author color rule.');

fwrite(STDOUT, "list item lowering contract passed\n");
