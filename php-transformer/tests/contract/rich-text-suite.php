<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator;

$leadingFlowFormat = ( new HtmlTransformer() )->transform(
    '<main><div class="callout"><strong>Private beta</strong><p>Use your workspace token.</p></div><p>Ordinary <strong>inline prose</strong> remains together.</p></main>'
)->toArray();
$leadingFlowFormatMarkup = (string) ($leadingFlowFormat['serialized_blocks'] ?? '');
$assert(str_contains($leadingFlowFormatMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>Private beta</strong></p>'), 'a leading semantic format before a block uses a boxless valid carrier');
$assert(str_contains($leadingFlowFormatMarkup, '<p>Ordinary <strong>inline prose</strong> remains together.</p>'), 'ordinary inline prose remains one RichText flow');
$assert('pass' === ($leadingFlowFormat['source_reports']['wp_block_validity']['status'] ?? ''), 'leading semantic flow carriers remain editor-valid');

$loneStyledInline = ( new HtmlTransformer() )->transform(
    '<style>.label-row{padding:.5rem 1rem;border-bottom:1px solid #242424}.label{font-size:10px;line-height:15px;letter-spacing:1px;font-weight:500}</style>'
    . '<div class="card"><div class="label-row"><span class="label">01 / 05</span></div><p>Script vidéo 20 secondes</p></div>'
)->toArray();
$loneStyledInlineMarkup = (string) ($loneStyledInline['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<p class="label blocks-engine-synthetic-paragraph [^"]*">01 \/ 05<\/p>/', $loneStyledInlineMarkup) && ! str_contains($loneStyledInlineMarkup, 'blocks-engine-inline-layout-carrier'), 'a lone styled span in a padded flow wrapper is its own inline paragraph');
$assert(! str_contains($loneStyledInlineMarkup, '<p class="blocks-engine-synthetic-paragraph"><mark'), 'the span is not rewrapped as a synthetic paragraph host');
$assert('pass' === ($loneStyledInline['source_reports']['wp_block_validity']['status'] ?? ''), 'lone styled inline carriers remain editor-valid');

$addressableInline = (new HtmlTransformer())->transform(
    '<style>.facts{display:flex}.value {display:inline-block;font-weight:700}#status-value {min-width:12ch}</style>'
    . '<section class="facts"><span id="status-value" class="value">Current editable text</span><span id="status-label" style="visibility:visible">Label</span></section>'
)->toArray();
$addressableMarkup = (string) ($addressableInline['serialized_blocks'] ?? '');
$addressableCss = implode("\n", array_column($addressableInline['assets'] ?? array(), 'content'));
$assert(str_contains($addressableMarkup, '<p id="status-value" class="blocks-engine-inline-layout-carrier blocks-engine-addressable-inline-block value">Current editable text</p>'), 'simple standalone span identity moves onto a native paragraph anchor so RichText edits preserve it');
$assert(!str_contains($addressableMarkup, '<span id="status-value"') && str_contains($addressableMarkup, '<span id="status-label" style="visibility:visible">Label</span>'), 'addressable inline conversion keeps complex or styled spans on the existing preservation path');
$assert(str_contains($addressableCss, 'p.blocks-engine-addressable-inline-block){display:inline-block!important}') && 'pass' === ($addressableInline['source_reports']['wp_block_validity']['status'] ?? ''), 'addressable native paragraph retains inline sizing and editor-valid serialization');
$assert(str_contains($addressableCss, 'p.blocks-engine-inline-layout-carrier.value{display:inline-block;font-weight:700}') && str_contains($addressableCss, 'p.blocks-engine-inline-layout-carrier#status-value{min-width:12ch}'), 'source class and ID rules with whitespace still style the moved inline target after RichText edits');

$paddedTextWrapper = ( new HtmlTransformer() )->transform(
    '<style>.copy{padding:1rem;font-size:.875rem;line-height:1.625}</style><div class="copy">PLAN 1 (0-3s)</div>'
)->toArray();
$paddedTextWrapperMarkup = (string) ($paddedTextWrapper['serialized_blocks'] ?? '');
$assert(str_contains($paddedTextWrapperMarkup, '<p class="copy blocks-engine-lowered-paragraph">PLAN 1 (0-3s)</p>'), 'a childless padded text wrapper is one lowered paragraph that keeps its padded box');
$assert('pass' === ($paddedTextWrapper['source_reports']['wp_block_validity']['status'] ?? ''), 'padded text wrapper paragraphs remain editor-valid');

$rubyResult = ( new HtmlTransformer() )->transform(
    '<main><blockquote><ruby>翻訳<rt>ほんやく</rt></ruby> keeps pronunciation visible.</blockquote></main>'
)->toArray();
$rubyQuote = $rubyResult['blocks'][0] ?? array();
$assert(array() === ($rubyResult['fallbacks'] ?? array()), 'ruby phrasing content does not create unsupported fallbacks');
$assert('core/quote' === ($rubyQuote['blockName'] ?? ''), 'ruby phrasing content remains inside quote block');
$assert(str_contains((string) ($rubyResult['serialized_blocks'] ?? ''), '<ruby>翻訳<rt>ほんやく</rt></ruby>'), 'ruby markup is preserved in quote content');

$quoteMarginResult = ( new HtmlTransformer() )->transform(
    '<blockquote>Direct quote.</blockquote><blockquote><p style="margin-top:12px;margin-bottom:8px">Source paragraph.</p></blockquote>'
)->toArray();
$directQuote = $quoteMarginResult['blocks'][0] ?? array();
$sourceParagraphQuote = $quoteMarginResult['blocks'][1] ?? array();
$quoteMarginMarkup = (string) ($quoteMarginResult['serialized_blocks'] ?? '');
$quoteMarginCss = implode("\n", array_column(array_filter($quoteMarginResult['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert('core/quote' === ($directQuote['blockName'] ?? '') && 'blocks-engine-synthetic-paragraph' === ($directQuote['innerBlocks'][0]['attrs']['className'] ?? '') && str_contains($quoteMarginMarkup, '<blockquote class="wp-block-quote"><!-- wp:paragraph {"className":"blocks-engine-synthetic-paragraph"} --><p class="blocks-engine-synthetic-paragraph">Direct quote.</p>'), 'direct-text quotes use native core/quote with a scoped synthetic paragraph save shape');
$inlineQuote = ( new HtmlTransformer() )->transform('<blockquote><span>Inline quote.</span></blockquote>')->toArray();
$assert('blocks-engine-synthetic-paragraph' === ($inlineQuote['blocks'][0]['innerBlocks'][0]['attrs']['className'] ?? ''), 'inline-wrapped quote content keeps the synthesized paragraph margin-neutral');
$assert(str_contains($quoteMarginCss, ':root :where(.blocks-engine-synthetic-paragraph){margin-top:0;margin-bottom:0}') && ! str_contains($quoteMarginCss, 'blockquote p{margin-top:0') && ! str_contains($quoteMarginCss, 'blockquote p{margin:0'), 'direct-text quote margin neutralization is scoped to synthesized paragraphs without a broad quote override');
$assert('core/quote' === ($sourceParagraphQuote['blockName'] ?? '') && ! isset($sourceParagraphQuote['innerBlocks'][0]['attrs']['className']) && str_contains($quoteMarginMarkup, '<p style="margin-top:12px;margin-bottom:8px">Source paragraph.</p>'), 'source quote paragraphs preserve authored margins without the synthetic reset');
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($quoteMarginResult['blocks'] ?? array()) && 'pass' === ($quoteMarginResult['source_reports']['wp_block_validity']['status'] ?? ''), 'direct-text and source-paragraph quote variants retain canonical editor-valid save shapes');

$plaintextResult = ( new HtmlTransformer() )->transform(
    '<p>Before</p><PLAINTEXT>Plain legacy text with &lt;b&gt;literal tags&lt;/b&gt;</PLAINTEXT><p>After</p>'
)->toArray();
$plaintextBlocks = $plaintextResult['blocks'] ?? array();
$plaintextBlock = $plaintextBlocks[1] ?? array();
$plaintextInnerHtml = (string) ($plaintextBlock['innerHTML'] ?? '');
$assert(array() === ($plaintextResult['fallbacks'] ?? array()), 'plaintext content does not create unsupported fallbacks');
$assert('core/paragraph' === ($plaintextBlocks[0]['blockName'] ?? ''), 'plaintext preserves preceding sibling content');
$assert('core/preformatted' === ($plaintextBlock['blockName'] ?? ''), 'case-insensitive plaintext content converts to a preformatted block');
$assert('core/paragraph' === ($plaintextBlocks[2]['blockName'] ?? ''), 'plaintext preserves following sibling content');
$assert(str_contains($plaintextInnerHtml, '&lt;b&gt;literal tags&lt;/b&gt;'), 'plaintext literal tags are escaped once in preformatted content');
$assert(! str_contains($plaintextInnerHtml, '&amp;lt;b'), 'plaintext entity content is not double-escaped');
$assert(! str_contains($plaintextInnerHtml, '</body>') && ! str_contains($plaintextInnerHtml, '</main>'), 'plaintext content excludes synthetic parser wrappers');

$preAndCodeResult = ( new HtmlTransformer() )->transform(
    '<p>&lt;b&gt;ordinary text&lt;/b&gt;</p><pre>ordinary pre</pre><pre><code>ordinary code</code></pre>'
)->toArray();
$preAndCodeBlocks = $preAndCodeResult['blocks'] ?? array();
$assert('core/paragraph' === ($preAndCodeBlocks[0]['blockName'] ?? '') && str_contains((string) ($preAndCodeBlocks[0]['innerHTML'] ?? ''), '&lt;b&gt;ordinary text&lt;/b&gt;'), 'documents without plaintext preserve ordinary encoded content');
$assert('core/preformatted' === ($preAndCodeBlocks[1]['blockName'] ?? ''), 'ordinary pre content remains preformatted');
$assert('core/code' === ($preAndCodeBlocks[2]['blockName'] ?? ''), 'ordinary pre/code content remains code');

$syntaxCodeResult = ( new HtmlTransformer() )->transform(
    '<style>code{font-family:ui-monospace,monospace}.token.comment{color:#8ea0c8}.token.function{color:#7dd3fc}</style><pre><code><span class="token comment"># npm</span> <span class="token function">install</span></code></pre>'
)->toArray();
$syntaxCodeMarkup = (string) ($syntaxCodeResult['serialized_blocks'] ?? '');
$syntaxCodeCss = implode("\n", array_column($syntaxCodeResult['assets'] ?? array(), 'content'));
$assert(str_contains($syntaxCodeMarkup, '<span class="token comment"># npm</span>') && str_contains($syntaxCodeMarkup, '<span class="token function">install</span>'), 'core code preserves sanitized syntax-token markup');
$assert(str_contains($syntaxCodeCss, '.token.comment{color:#8ea0c8}') && str_contains($syntaxCodeCss, '.token.function{color:#7dd3fc}'), 'syntax-token selectors remain targeted at their preserved core code descendants');
$assert(1 === preg_match('/code:not\(\.be-c-[^)]+\)\{/', $syntaxCodeCss) && str_contains($syntaxCodeCss, ':where(.blocks-engine-source-code)>code{display:inline;overflow-wrap:normal;text-align:inherit;white-space:inherit;direction:inherit}'), 'native code keeps source inline preformatted geometry and authored code typography precedence');
$assert('pass' === ($syntaxCodeResult['source_reports']['wp_block_validity']['status'] ?? ''), 'syntax-token core code remains editor-valid');

$linkedLogoResult = ( new HtmlTransformer() )->transform(
    '<main><a class="site-logo" href="/">Mara Vale</a></main>'
)->toArray();
$linkedLogoBlock = $linkedLogoResult['blocks'][0] ?? array();
$linkedLogoSerialized = (string) ($linkedLogoResult['serialized_blocks'] ?? '');
$assert('core/paragraph' === ($linkedLogoBlock['blockName'] ?? ''), 'linked logo text converts to a paragraph block');
$assert(! array_key_exists('content', is_array($linkedLogoBlock['attrs'] ?? null) ? $linkedLogoBlock['attrs'] : array()), 'paragraph source content is not serialized as a block comment attribute');
$assert(str_contains($linkedLogoSerialized, '<p class="blocks-engine-synthetic-paragraph"><a class="site-logo" href="/">Mara Vale</a></p>'), 'linked logo paragraph keeps the link styling hooks on the saved link inside its marginless synthetic wrapper');
$assert(! str_contains($linkedLogoSerialized, '\\u003ca'), 'linked logo paragraph avoids raw anchor HTML in delimiter JSON');
$assert('pass' === ($linkedLogoResult['source_reports']['wp_block_validity']['status'] ?? ''), 'linked logo paragraph passes generated block validity checks');

$syntheticInlineParagraphs = ( new HtmlTransformer() )->transform(
    '<style>p{margin:0}.site-header{display:flex;align-items:center;padding:20px 32px}.brand{font-size:18px;font-weight:700}</style><header class="site-header"><a class="brand" href="/">Verified Artifact</a></header><footer><span>Portable input.</span></footer><p>Source paragraph.</p>'
)->toArray();
$syntheticInlineMarkup = (string) ($syntheticInlineParagraphs['serialized_blocks'] ?? '');
$syntheticInlineCss = implode("\n", array_column(array_filter($syntheticInlineParagraphs['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(2 <= substr_count($syntheticInlineMarkup, 'blocks-engine-synthetic-paragraph') && str_contains($syntheticInlineMarkup, 'Verified Artifact') && str_contains($syntheticInlineMarkup, '<p class="blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph"><span>Portable input.</span></p>') && ! str_contains($syntheticInlineMarkup, 'wp-block-blocks-engine-author-layout'), 'native anchors and standalone spans retain valid synthetic paragraph wrappers');
$lowerableClock = ( new HtmlTransformer() )->transform('<style>.footer{display:flex;flex-direction:column}</style><div class="footer"><div id="clock"><span>09</span>:<span>41</span> <span>AM</span></div><div>DATE</div></div>')->toArray();
$lowerableClockMarkup = (string) ($lowerableClock['serialized_blocks'] ?? '');
$assert(! preg_match('/<p[^>]*class="[^"]*blocks-engine-synthetic-paragraph(?![^"]*blocks-engine-source-box-paragraph)[^"]*"[^>]*id="clock"/', $lowerableClockMarkup) && ! preg_match('/<p id="clock" class="(?![^"]*blocks-engine-source-box-paragraph)[^"]*blocks-engine-synthetic-paragraph/', $lowerableClockMarkup), 'a block-level wrapper lowered to a paragraph keeps its own box instead of releasing its inline children into a flex parent');
$assert(str_contains($syntheticInlineCss, ':root :where(.blocks-engine-synthetic-paragraph){margin-top:0;margin-bottom:0}') && strpos($syntheticInlineCss, ':root :where(.blocks-engine-synthetic-paragraph)') < strpos($syntheticInlineCss, ':where(.blocks-engine-source-p-'), 'synthetic paragraph reset precedes projected author CSS so explicit source margins retain cascade precedence');
$assert(preg_match('/<p class="blocks-engine-source-p-[^"]+">Source paragraph\.<\/p>/', $syntheticInlineMarkup) === 1 && ! str_contains($syntheticInlineMarkup, 'blocks-engine-synthetic-paragraph blocks-engine-source-p-') && 'pass' === ($syntheticInlineParagraphs['source_reports']['wp_block_validity']['status'] ?? ''), 'source paragraphs retain source-p selector provenance without the synthetic inline wrapper reset');

$richTextMediaAnchor = ( new HtmlTransformer() )->transform(
    '<style>.row{display:flex}.logo > svg{width:24px;height:18px}</style><div class="row"><a class="logo" href="/"><svg viewBox="0 0 10 10" aria-hidden="true"><circle cx="5" cy="5" r="4"/></svg><span>Logo</span></a></div>'
)->toArray();
$richTextMediaMarkup = (string) ($richTextMediaAnchor['serialized_blocks'] ?? '');
$richTextMediaAssetCount = count(array_filter($richTextMediaAnchor['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? '')));
$assert(str_contains($richTextMediaMarkup, '<img src="assets/materialized-svg/') && ! str_contains($richTextMediaMarkup, '<svg') && ! str_contains($richTextMediaMarkup, 'wp-block-blocks-engine-author-layout') && 1 === $richTextMediaAssetCount, 'Passive SVG anchors retain resolved image sizing and a materialized asset without a companion block.');
$assert(array() === ($richTextMediaAnchor['source_reports']['conversion_report']['gutenberg_incompatibilities']['author_layout_topology'] ?? array()), 'SVG-to-image anchor materialization does not report an intentional media-tag normalization as a topology change.');
$structuredMediaAnchor = ( new HtmlTransformer() )->transform('<style>.row{display:flex}</style><div class="row"><a class="card" href="/"><span>Copy</span><div>Structured</div></a></div>')->toArray();
$assert(! str_contains((string) ($structuredMediaAnchor['serialized_blocks'] ?? ''), 'wp-block-blocks-engine-author-layout'), 'Block-structured anchors retain native blocks without a companion save shape.');

$responsiveDivParagraph = ( new HtmlTransformer() )->transform(
    '<style>div.paragraph{padding-bottom:20px}@media(max-width:600px){div.paragraph{padding-bottom:8px}}</style><main><div class="paragraph"><span>Responsive copy.</span></div></main>'
)->toArray();
$responsiveDivParagraphMarkup = (string) ($responsiveDivParagraph['serialized_blocks'] ?? '');
$responsiveDivParagraphCss = implode("\n", array_column(array_filter($responsiveDivParagraph['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(preg_match('/<p class="paragraph blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph (blocks-engine-source-div-[^"]+)"><span>Responsive copy\.<\/span><\/p>/', $responsiveDivParagraphMarkup, $responsiveDivParagraphMarker) === 1, 'div-backed native paragraphs retain source-div selector provenance');
$assert(str_contains($responsiveDivParagraphCss, ':where(.' . ($responsiveDivParagraphMarker[1] ?? '') . ')') && str_contains($responsiveDivParagraphCss, 'padding-bottom:20px') && str_contains($responsiveDivParagraphCss, 'padding-bottom:8px'), 'source div selectors preserve responsive paragraph spacing after the native tag changes');
$assert('pass' === ($responsiveDivParagraph['source_reports']['wp_block_validity']['status'] ?? ''), 'source-div paragraph selector projection preserves valid block markup');

$canonicalWrapperAttrsResult = ( new HtmlTransformer() )->transform(
    '<main><section class="menu-grid" style="display:grid;gap:2rem"><h2 class="section-title" style="color:red">Menu</h2><p class="card-desc" style="margin-bottom:1rem">Fresh daily.</p></section></main>'
)->toArray();
$canonicalWrapperAttrsSerialized = (string) ($canonicalWrapperAttrsResult['serialized_blocks'] ?? '');
$assert(str_contains($canonicalWrapperAttrsSerialized, '<section class="wp-block-group') && str_contains($canonicalWrapperAttrsSerialized, 'menu-grid') && str_contains($canonicalWrapperAttrsSerialized, 'blocks-engine-css-owned-layout'), 'CSS-owned wrappers preserve semantic tags and source classes through core/group');
$assert(! str_contains($canonicalWrapperAttrsSerialized, 'style="display:grid'), 'CSS-owned groups leave grid authority in the source stylesheet');
$assert(str_contains($canonicalWrapperAttrsSerialized, '<h2 class="wp-block-heading has-text-color section-title" style="color:red">Menu</h2>'), 'heading wrappers include canonical and support classes with supported color style');
$assert(str_contains($canonicalWrapperAttrsSerialized, '<p class="card-desc" style="margin-bottom:1rem">Fresh daily.</p>'), 'paragraph wrappers preserve runtime-addressable classes and supported margin style');

$paragraphGeneratedClassLeakResult = ( new HtmlTransformer() )->transform(
    '<main><p class="has-text-color has-text-color hero-tagline" style="color:red">Slow roasted daily.</p></main>'
)->toArray();
$paragraphGeneratedClassLeakBlock = $paragraphGeneratedClassLeakResult['blocks'][0] ?? array();
$paragraphGeneratedClassLeakSerialized = (string) ($paragraphGeneratedClassLeakResult['serialized_blocks'] ?? '');
$assert('hero-tagline' === ($paragraphGeneratedClassLeakBlock['attrs']['className'] ?? ''), 'paragraph className strips duplicate generated color classes while preserving custom classes');
$assert(str_contains($paragraphGeneratedClassLeakSerialized, '<p class="has-text-color hero-tagline" style="color:red">Slow roasted daily.</p>'), 'paragraph serialization emits generated has-text-color once before custom classes');
$assert(1 === substr_count($paragraphGeneratedClassLeakSerialized, 'has-text-color'), 'paragraph serialization emits has-text-color exactly once');
$assert('pass' === ($paragraphGeneratedClassLeakResult['source_reports']['wp_block_validity']['status'] ?? ''), 'paragraph with stripped generated className passes generated block validity checks');

$paragraphFactoryGeneratedClassLeakBlock = ( new BlockFactory() )->create('core/paragraph', array(
    'content'   => 'Slow roasted daily.',
    'className' => 'has-text-color has-text-color hero-tagline',
    'style'     => array('color' => array('text' => 'red')),
));
$assert('hero-tagline' === ($paragraphFactoryGeneratedClassLeakBlock['attrs']['className'] ?? ''), 'BlockFactory strips generated classes from direct paragraph className attrs');
$assert(str_contains((string) ($paragraphFactoryGeneratedClassLeakBlock['innerHTML'] ?? ''), '<p class="has-text-color hero-tagline" style="color:red">Slow roasted daily.</p>'), 'BlockFactory paragraph innerHTML emits a single generated color class');

$fixtureParagraphByContent = static function (array $blocks, string $content) use (&$fixtureParagraphByContent): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( 'core/paragraph' === ($block['blockName'] ?? '') && str_contains((string) ($block['attrs']['content'] ?? ''), $content) ) {
            return $block;
        }
        $match = $fixtureParagraphByContent(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array(), $content);
        if ( null !== $match ) {
            return $match;
        }
    }

    return null;
};

$fixtureRoot = dirname(__DIR__, 3) . '/fixtures/websites';
$fixtureResults = array();
foreach ( array(
    array( '10-nonprofit', 'css/style.css', 'Harbor Steps prepares coastal communities' ),
    array( '13-realistic-small-business', 'styles.css', 'Houseplants, handmade pots' ),
    array( '74-lumen-coffee', 'css/styles.css', 'We source single-origin lots' ),
) as [ $fixtureName, $stylesheetPath, $paragraphContent ] ) {
    $fixturePath = $fixtureRoot . '/' . $fixtureName;
    $fixtureResult = ( new HtmlTransformer() )->transform(
        (string) file_get_contents($fixturePath . '/index.html'),
        array( 'static_css' => (string) file_get_contents($fixturePath . '/' . $stylesheetPath) )
    )->toArray();
    $fixtureResults[ $fixtureName ] = $fixtureResult;
    $fixtureParagraph = $fixtureParagraphByContent($fixtureResult['blocks'] ?? array(), $paragraphContent);
    $fixtureMarkup = (string) ($fixtureParagraph['innerHTML'] ?? '');

    $assert(null !== $fixtureParagraph, $fixtureName . ' fixture serializes its hero paragraph through core/paragraph');
    $assert(! str_contains((string) ($fixtureParagraph['attrs']['className'] ?? ''), 'has-text-color'), $fixtureName . ' fixture keeps generated text color classes out of paragraph className');
    $assert(1 === substr_count($fixtureMarkup, 'has-text-color'), $fixtureName . ' fixture emits has-text-color exactly once in paragraph markup', $fixtureMarkup);
    $assert('pass' === ($fixtureResult['source_reports']['wp_block_validity']['status'] ?? ''), $fixtureName . ' fixture paragraph passes the serialized block validity path');
}

// Reuse the small-business transform above; its input is identical.
$smallBusinessResult = $fixtureResults['13-realistic-small-business'];
$smallBusinessInlineGeometryParagraph = $fixtureParagraphByContent($smallBusinessResult['blocks'] ?? array(), 'Birthdays, team outings');
$smallBusinessInlineGeometryAttrs = is_array($smallBusinessInlineGeometryParagraph['attrs'] ?? null) ? $smallBusinessInlineGeometryParagraph['attrs'] : array();
$smallBusinessInlineGeometryMarkup = (string) ($smallBusinessInlineGeometryParagraph['innerHTML'] ?? '');
$smallBusinessGeometryClass = (string) ($smallBusinessInlineGeometryAttrs['className'] ?? '');
$smallBusinessAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $smallBusinessResult['assets'] ?? array()));

$assert(null !== $smallBusinessInlineGeometryParagraph, '13-realistic-small-business fixture keeps the inline-width CTA copy as a paragraph');
$assert(str_contains($smallBusinessGeometryClass, 'be-inline-geometry-'), '13-realistic-small-business fixture preserves inline max-width with a generated geometry class', $smallBusinessGeometryClass);
$assert(! isset($smallBusinessInlineGeometryAttrs['style']['dimensions']['maxWidth']), 'paragraph comment attrs omit maxWidth that core save does not reproduce', json_encode($smallBusinessInlineGeometryAttrs));
$assert(str_contains($smallBusinessInlineGeometryMarkup, 'style="color:#3A5438;margin-top:1rem"'), 'paragraph markup retains native margin-top support beside its own colour of a two-colour class', $smallBusinessInlineGeometryMarkup);
$assert(! str_contains($smallBusinessInlineGeometryMarkup, 'max-width:380px'), 'paragraph markup omits max-width that core save does not reproduce', $smallBusinessInlineGeometryMarkup);
$assert(str_contains($smallBusinessAssets, '.' . preg_replace('/^.*\b(be-inline-geometry-[^\s]+).*$/', '$1', $smallBusinessGeometryClass) . '{max-width:380px !important}'), 'generated geometry stylesheet preserves paragraph max-width deterministically', $smallBusinessAssets);

$coffeeHtml = (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/websites/2-onepager-coffee/index.html');
$coffeeResult = ( new HtmlTransformer() )->transform($coffeeHtml, array())->toArray();
$coffeeSerialized = (string) ($coffeeResult['serialized_blocks'] ?? '');
$coffeeStylesheets = array_values(array_filter($coffeeResult['assets'] ?? array(), static fn (array $asset): bool => 'stylesheet' === ($asset['role'] ?? '') && 'text/css' === ($asset['mime_type'] ?? '')));
$coffeeStylesheetCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $coffeeStylesheets));
$coffeeRiskCount = 0;
if ( preg_match_all('/<!-- wp:(paragraph|heading|list-item)(?: (\{.*?\}))? -->(.*?)<!-- \/wp:\\1 -->/s', $coffeeSerialized, $coffeeBlocks, PREG_SET_ORDER) ) {
    foreach ( $coffeeBlocks as $coffeeBlock ) {
        $coffeeAttrs = json_decode($coffeeBlock[2] ?? '', true);
        if ( str_contains((string) ($coffeeAttrs['className'] ?? ''), 'blocks-engine-inline-layout-carrier') ) {
            continue;
        }
        if ( preg_match('/<span\b[^>]*(?:class|style)=|<a\b[^>]*style=|<svg\b/i', $coffeeBlock[3]) ) {
            ++$coffeeRiskCount;
        }
    }
}
$assert(0 === $coffeeRiskCount, '2-onepager-coffee emits no unsupported styled RichText nodes or SVG', (string) $coffeeRiskCount);
$assert('pass' === ($coffeeResult['source_reports']['wp_block_validity']['status'] ?? ''), '2-onepager-coffee generated block serialization remains valid after stylesheet materialization');
$assert(str_contains($coffeeStylesheetCss, '.about-section'), '2-onepager-coffee materializes source About-section CSS as class-owned theme CSS');
$assert(str_contains($coffeeStylesheetCss, '.about-title'), '2-onepager-coffee materializes Born from Fog & Flame heading paint/spacing CSS without group style attrs');
$assert(! preg_match('/<!-- wp:group [^>]*"blockGap"/s', $coffeeSerialized), '2-onepager-coffee keeps group spacing out of saved attrs that core/group does not serialize here');

$mathMlResult = ( new HtmlTransformer() )->transform('<main><math><mi>x</mi><mo>=</mo><mn>2</mn></math></main>')->toArray();
$mathMlBlock = $mathMlResult['blocks'][0] ?? array();
$assert('core/math' === ($mathMlBlock['blockName'] ?? ''), 'MathML converts to a core math block');
$assert(str_contains((string) ($mathMlBlock['attrs']['content'] ?? ''), '<math>'), 'MathML core math block preserves the expression markup');

$texClassResult = ( new HtmlTransformer() )->transform('<main><span class="katex">E = mc^2</span><p>\(a^2 + b^2 = c^2\)</p></main>')->toArray();
$texClassBlocks = $texClassResult['blocks'][0]['innerBlocks'] ?? array();
$assert('core/math' === ($texClassBlocks[0]['blockName'] ?? ''), 'math-like class wrapper converts to a core math block');
$assert('E = mc^2' === ($texClassBlocks[0]['attrs']['content'] ?? ''), 'math-like class wrapper preserves expression text');
$assert('core/math' === ($texClassBlocks[1]['blockName'] ?? ''), 'TeX-delimited text wrapper converts to a core math block');
$assert(str_contains((string) ($texClassBlocks[1]['attrs']['content'] ?? ''), 'a^2 + b^2 = c^2'), 'TeX-delimited math preserves expression content');

$figureQuoteTextSeams = ( new HtmlTransformer() )->transform(
    '<main><figure><blockquote>“<!-- -->Quote text.<!-- -->”</blockquote><figcaption>Pat Q.</figcaption></figure></main>'
)->toArray();
$figureQuoteTextSeamsSerialized = (string) ($figureQuoteTextSeams['serialized_blocks'] ?? '');
$assert(1 === substr_count($figureQuoteTextSeamsSerialized, '"className":"blocks-engine-synthetic-paragraph"') && str_contains($figureQuoteTextSeamsSerialized, '<p class="blocks-engine-synthetic-paragraph">“<mark style="background-color:transparent;color:inherit" role="none">Quote text.</mark>”</p>'), 'figure blockquote comment-separated text runs remain a single synthetic paragraph');

$quoteCitationFooter = ( new HtmlTransformer() )->transform(
    '<main><section><blockquote><p>Lovely dinner.</p><footer>Local Guide</footer></blockquote></section></main><footer>Restaurant footer</footer>'
)->toArray();
$quoteCitationParity = $quoteCitationFooter['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($quoteCitationParity['status'] ?? ''), 'blockquote citation footer is not counted as a page footer landmark');
$assert(1 === ($quoteCitationParity['landmarks']['source']['footer'] ?? null), 'semantic parity counts only the actual page footer landmark');

$decoratedFigureQuote = ( new HtmlTransformer() )->transform(
    '<style>.quote-card .mark{font-size:3rem}.quote-who{display:flex;gap:.8rem}.quote-avatar{width:44px;height:44px}</style><figure class="quote-card"><div class="mark" aria-hidden="true">&ldquo;</div><blockquote>Open publishing matters.</blockquote><figcaption class="quote-who"><span class="quote-avatar" aria-hidden="true">RM</span><span><b>Rosa Medina</b><span>Writer</span></span></figcaption></figure>'
)->toArray();
$decoratedFigureQuoteSerialized = (string) ($decoratedFigureQuote['serialized_blocks'] ?? '');
$assert(str_contains($decoratedFigureQuoteSerialized, '<p class="mark">“</p>'), 'figure quote preserves a styled decorative lead mark as native content');
$assert(str_contains($decoratedFigureQuoteSerialized, '<cite><span class="quote-who">'), 'figure quote preserves the figcaption layout class around native citation content');
$assert('pass' === ($decoratedFigureQuote['source_reports']['wp_block_validity']['status'] ?? ''), 'decorated figure quote remains block-valid');

foreach (array(
    array('<h2>Visit<br></h2>', '>Visit</h2>'),
    array('<p>Visit <strong>today<br> <!-- end --></strong> </p>', '<strong>today</strong></p>'),
    array('<ul><li>Visit<br></li></ul>', '>Visit</li>'),
    array('<button>Visit<br></button>', '>Visit</button>'),
    array('<p>Visit<br><br></p>', ">Visit<br>\u{200B}</p>"),
    array('<p>Visit<br>today</p>', '>Visit<br>today</p>'),
    array('<style>@media(max-width:600px){p br{display:none}}</style><p>Visit<br></p>', '>Visit<br></p>'),
    array('<p>Visit<br class="data-blocks-engine-capture-mobile-only"></p>', '<br></mark></p>'),
    array('<p style="white-space:pre">Visit<br> </p>', '>Visit<br> </p>'),
) as [$source, $expected]) {
    $compiled = $compiler->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $source)))->toWordPressSitePlanView();
    $markup = $compiled['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '';
    $assert(str_contains($markup, $expected), 'trailing break: ' . $source, $markup);
}

fwrite(STDOUT, "rich-text contract passed.\n");
