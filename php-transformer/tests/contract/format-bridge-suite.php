<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatAdapterInterface;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatBridge;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$formatResult = ( new FormatBridge() )->convertResult('# Format report', 'markdown', 'blocks')->toArray();
TransformerResult::assertCanonicalEnvelope($formatResult);
$assert('blocks-engine/php-transformer/conversion-report/v1' === ($formatResult['source_reports']['conversion_report']['schema'] ?? ''), 'format bridge exposes canonical conversion report');

$bridge = new FormatBridge();

assertSame(array( 'blocks', 'html', 'markdown' ), $bridge->supportedFormats(), 'Default supported formats should be stable for adapter authors.');
assertSame(true, $bridge->supports('html'), 'Format bridge should expose adapter support checks.');
assertSame(false, $bridge->supports('xml'), 'Format bridge support checks should require a registered adapter.');
$markdownNormalizeResult = $bridge->convertResult("# Title\r\n\r\nBody\r\n", 'markdown', 'markdown')->toArray();
assertSame("# Title\n\nBody\n", $markdownNormalizeResult['documents'][0]['content'], 'Markdown line endings should normalize to LF through the result envelope.');
$htmlNormalizeResult = $bridge->convertResult('<main><h1>Hello</h1></main>', 'html', 'html')->toArray();
assertSame('<main><h1>Hello</h1></main>', $htmlNormalizeResult['documents'][0]['content'], 'HTML normalization should preserve valid HTML through the result envelope.');
$blocksNormalizeResult = $bridge->convertResult('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', 'blocks', 'blocks')->toArray();
assertSame('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', $blocksNormalizeResult['documents'][0]['content'], 'Serialized blocks should pass validation through the result envelope.');
$markdownToBlocksResult = $bridge->convertResult("# Title\n\nBody", 'markdown', 'blocks')->toArray();
assertSame('core/heading', $markdownToBlocksResult['blocks'][0]['blockName'], 'Markdown input should convert through the default markdown adapter.');
$blocksToHtmlResult = $bridge->convertResult('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', 'blocks', 'html')->toArray();
assertSame('<p>Hello</p>', $blocksToHtmlResult['documents'][0]['content'], 'Serialized blocks should render to HTML through the default blocks/html adapters.');
$markdownToHtmlResult = $bridge->convertResult("# Title\n\nBody", 'markdown', 'html')->toArray();
assertStringContains('<h1>Title</h1>', $markdownToHtmlResult['documents'][0]['content'], 'Markdown should convert directly to canonical HTML without block save-shape classes.');
assertSame(false, str_contains($markdownToHtmlResult['documents'][0]['content'], 'wp-block-heading'), 'Direct Markdown-to-HTML conversion should not round-trip through blocks.');
$htmlToMarkdownResult = $bridge->convertResult('<article><h2>Direct HTML</h2><p>Body with <strong>weight</strong>.</p></article>', 'html', 'markdown')->toArray();
assertStringContains("## Direct HTML\n\nBody with **weight**.", $htmlToMarkdownResult['documents'][0]['content'], 'HTML should convert directly to Markdown across the canonical HTML boundary.');
$blocksToMarkdownResult = $bridge->convertResult('<!-- wp:heading {"content":"Hello","level":1} --><h1>Hello</h1><!-- /wp:heading -->', 'blocks', 'markdown')->toArray();
assertStringContains('# Hello', $blocksToMarkdownResult['documents'][0]['content'], 'Serialized blocks should convert to markdown through rendered HTML.');
$htmlToBlocksResult = $bridge->convertResult('<h2>Hello</h2>', 'html', 'blocks')->toArray();
assertSame('success', $htmlToBlocksResult['status'], 'Format bridge result conversion should succeed for public default adapters.');
assertSame('blocks-engine/php-transformer/result/v1', $htmlToBlocksResult['schema'], 'Format bridge result conversion should use the shared result envelope.');
assertSame('core/heading', $htmlToBlocksResult['blocks'][0]['blockName'], 'Format bridge result conversion should expose block arrays.');
assertStringContains('<!-- wp:heading {"level":2} -->', $htmlToBlocksResult['serialized_blocks'], 'Format bridge result conversion should expose serialized blocks for block targets.');
assertSame('blocks', $htmlToBlocksResult['documents'][0]['format'], 'Format bridge result conversion should expose target document format.');
$htmlAssetResult = $bridge->convertResult('<style>.logo{display:inline-flex}</style><a class="logo" href="/"><span class="logo-mark"></span><span>Logo</span></a>', 'html', 'blocks')->toArray();
$htmlAssetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $htmlAssetResult['assets'] ?? array()));
assertSame('core/paragraph', $htmlAssetResult['blocks'][0]['blockName'] ?? '', 'HTML format conversion should keep a classed-span text logo on the paragraph path.');
assertStringContains('.logo{display:inline-flex}', $htmlAssetCss, 'HTML format conversion should preserve generated author stylesheet assets.');
$inlineStyleFixture = '<section class="card"><style>.card{color:rebeccapurple}</style><style type="text/css" media="(min-width:40rem)">.card{padding:1rem}</style><h1>Card</h1></section>';
$directInlineStyleResult = (new HtmlTransformer())->transform($inlineStyleFixture)->toArray();
$artifactInlineStyleResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $inlineStyleFixture)))->toArray();
$directInlineStyleAssets = array_values(array_filter($directInlineStyleResult['assets'], static fn (array $asset): bool => 'author-css' === ($asset['source'] ?? '') && 'css' === ($asset['kind'] ?? '')));
$directInlineStyleCss = implode("\n", array_column($directInlineStyleAssets, 'content'));
assertSame(array(), array_values(array_filter($directInlineStyleResult['fallbacks'], static fn (array $fallback): bool => 'style' === ($fallback['tag'] ?? ''))), 'Direct HTML conversion collects nested CSS style elements instead of emitting unsupported fallbacks.');
assertSame(array(), array_values(array_filter($artifactInlineStyleResult['fallbacks'], static fn (array $fallback): bool => 'style' === ($fallback['tag'] ?? ''))), 'Artifact compilation keeps collected nested CSS style elements out of fallbacks.');
assertSame(true, str_contains($directInlineStyleCss, '.card{color:rebeccapurple}') && str_contains($directInlineStyleCss, '.card{padding:1rem}') && strpos($directInlineStyleCss, '.card{color:rebeccapurple}') < strpos($directInlineStyleCss, '.card{padding:1rem}'), 'Direct HTML stylesheet assets retain nested style source order.');
assertSame(true, array('both', 'both') === array_column($directInlineStyleAssets, 'stylesheet_target') && array('', '(min-width:40rem)') === array_column($directInlineStyleAssets, 'media') && array('', 'text/css') === array_column($directInlineStyleAssets, 'type'), 'Direct HTML stylesheet assets preserve media/type scope and remain applicable in frontend and editor contexts.');
assertSame(true, str_contains(implode("\n", array_column($artifactInlineStyleResult['assets'], 'content')), '.card{color:rebeccapurple}') && str_contains(implode("\n", array_column($artifactInlineStyleResult['assets'], 'content')), '.card{padding:1rem}'), 'Artifact compilation retains the same nested stylesheet content.');
assertSame('blocks-engine/php-transformer/wp-block-validity-report/v1', $htmlAssetResult['source_reports']['wp_block_validity']['schema'] ?? '', 'HTML format conversion should preserve source transformer reports.');
$strictHtmlResult = $bridge->convertResult(
    '<main><applet code="clock.class"></applet></main>',
    'html',
    'blocks',
    array('context' => array('strict' => true, 'allow_fallbacks' => false))
)->toArray();
assertSame('failed', $strictHtmlResult['status'], 'Strict unsupported HTML conversion should remain failed through the format bridge.');
assertSame(count($strictHtmlResult['diagnostics']), $strictHtmlResult['metrics']['diagnostic_count'], 'HTML bridge diagnostics metric should include the completion diagnostic.');
assertSame($strictHtmlResult['metrics'], $strictHtmlResult['source_reports']['conversion_report']['metrics'], 'HTML bridge conversion-report metrics should match top-level metrics.');
$nestedHtml = '<main><h2>Nested</h2><p>Content</p></main>';
$nestedHtmlTransformerResult = ( new HtmlTransformer() )->transform($nestedHtml)->toArray();
$nestedHtmlBridgeResult = $bridge->convertResult($nestedHtml, 'html', 'blocks')->toArray();
$assert($nestedHtmlBridgeResult['metrics']['block_count'] > count($nestedHtmlBridgeResult['blocks']), 'HTML bridge metrics should recursively count nested blocks.');
assertSame($nestedHtmlTransformerResult['metrics']['block_count'], $nestedHtmlBridgeResult['metrics']['block_count'], 'HTML bridge should preserve the transformer recursive block count.');
$unsupportedSourceResult = $bridge->convertResult('<p>Hello</p>', 'xml', 'html')->toArray();
assertSame('failed', $unsupportedSourceResult['status'], 'Unsupported source formats should fail through diagnostics.');
assertSame('unsupported_source_format', $unsupportedSourceResult['diagnostics'][0]['code'], 'Unsupported source diagnostics should identify the source format.');
$unsupportedTargetResult = $bridge->convertResult('<p>Hello</p>', 'html', 'xml')->toArray();
assertSame('failed', $unsupportedTargetResult['status'], 'Unsupported target formats should fail through diagnostics.');
assertSame('unsupported_target_format', $unsupportedTargetResult['diagnostics'][0]['code'], 'Unsupported target diagnostics should identify the target format.');
assertThrows(static fn () => $bridge->normalize('<!-- wp:paragraph /-->', 'markdown'), 'Declared markdown content contains serialized block comments.');
assertThrows(static fn () => $bridge->normalize("# Title\n<p>Hello</p>", 'html'), 'Declared HTML content contains markdown markers.');
$codeHtml = "<style>\n* { margin: 0; }\n</style><script>\n/* Clock\n * Docs: https://example.com\n */\n</script><!--\n- note\n--><pre>\n# shell\n</pre><p>Hello</p>";
assertSame($codeHtml, $bridge->normalize($codeHtml, 'html'), 'Code inside comments, script, style and pre should not read as HTML markdown markers.');
assertThrows(static fn () => $bridge->normalize('<p>Hello</p>', 'blocks'), 'Declared blocks content does not contain serialized block comments.');
assertThrows(static fn () => $bridge->normalize('<!-- wp:paragraph --><p>Hello</p>', 'blocks'), 'Serialized block markup contains an unclosed block comment.');
assertThrows(static fn () => $bridge->normalize('<!-- wp:paragraph --><p>Hello</p><!-- /wp:heading -->', 'blocks'), 'Mismatched serialized block closing comment.');
assertThrows(static fn () => $bridge->convert('<p>Hello</p>', 'html', 'xml'), 'No format adapter is registered for format "xml".');

$bridge->registerAdapter(new class implements FormatAdapterInterface {
    public function slug(): string
    {
        return 'plain';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function toBlocks(string $content, array $options = array()): array
    {
        return array(
            array(
                'blockName'    => 'core/paragraph',
                'attrs'        => array(),
                'innerBlocks'  => array(),
                'innerHTML'    => '<p>' . $content . '</p>',
                'innerContent' => array( '<p>' . $content . '</p>' ),
            ),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    public function fromBlocks(array $blocks, array $options = array()): string
    {
        return 'plain output';
    }

    public function detect(string $content): bool
    {
        return '' !== trim($content);
    }
});

assertSame(array( 'blocks', 'html', 'markdown', 'plain' ), $bridge->supportedFormats(), 'Registered adapters should extend supported formats.');
$plainResult = $bridge->convertResult('<p>Hello</p>', 'html', 'plain')->toArray();
assertSame('plain output', $plainResult['documents'][0]['content'], 'Conversion stubs should hand block pivot to registered target adapters.');

$optionCalls = array();
$bridge->registerAdapter(new class($optionCalls) implements FormatAdapterInterface {
    /**
     * @param array<int, array<string, mixed>> $calls
     */
    public function __construct(private array &$calls)
    {
    }

    public function slug(): string
    {
        return 'optioned';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function toBlocks(string $content, array $options = array()): array
    {
        $this->calls[] = array('method' => 'toBlocks', 'options' => $options);

        return array(
            'sparse-key' => array(
                'blockName'    => 'core/paragraph',
                'attrs'        => array('content' => $options['marker'] ?? ''),
                'innerBlocks'  => array(),
                'innerHTML'    => '<p>' . $content . '</p>',
                'innerContent' => array('<p>' . $content . '</p>'),
            ),
        );
    }

    /**
     * @param array<int|string, array<string, mixed>> $blocks
     */
    public function fromBlocks(array $blocks, array $options = array()): string
    {
        $this->calls[] = array('method' => 'fromBlocks', 'options' => $options, 'block_keys' => array_keys($blocks));

        return (string) ($options['marker'] ?? '');
    }

    public function detect(string $content): bool
    {
        return '' !== trim($content);
    }
});

$optionedBlocks = $bridge->toBlocks('Optioned', 'optioned', array('marker' => 'forwarded'));
assertSame(array(0), array_keys($optionedBlocks), 'FormatBridge::toBlocks should return list-shaped block arrays.');
$optionedResult = $bridge->convertResult('Optioned', 'optioned', 'plain', array('marker' => 'forwarded'))->toArray();
assertSame('forwarded', $optionedResult['blocks'][0]['attrs']['content'], 'convertResult should forward options to source adapters.');
assertSame(2, count($optionCalls), 'convertResult should not call source adapters more than once after explicit toBlocks use.');
assertSame('toBlocks', $optionCalls[1]['method'], 'convertResult should use the source adapter directly for the block pivot.');
assertSame(array('marker' => 'forwarded'), $optionCalls[1]['options'], 'convertResult should preserve option arrays.');

$contextualBridgeResult = $bridge->convertResult(
    '<h2>Context</h2>',
    'html',
    'blocks',
    array(
        'context' => array(
            'strict'          => true,
            'allow_fallbacks' => false,
        ),
        'provenance' => array(
            'source' => 'fixture:format-bridge',
            'scope'  => 'contract-test',
        ),
    )
)->toArray();
assertSame(array('strict' => true, 'allow_fallbacks' => false), $contextualBridgeResult['context'], 'convertResult should expose normalized context flags.');
assertSame('fixture:format-bridge', $contextualBridgeResult['provenance'][0]['source'], 'convertResult should expose generic provenance source metadata.');
assertSame('contract-test', $contextualBridgeResult['provenance'][0]['scope'], 'convertResult should expose generic provenance scope metadata.');

fwrite(STDOUT, "format-bridge contract passed.\n");
