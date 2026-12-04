<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$safeProviderIframe = ( new HtmlTransformer() )->transform(
    '<main><iframe title="Demo" src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315"></iframe></main>'
)->toArray();
$safeProviderBlock = $safeProviderIframe['blocks'][0] ?? array();
$assert('core/embed' === ($safeProviderBlock['blockName'] ?? ''), 'safe provider iframe converts to core/embed');
$assert('https://www.youtube.com/watch?v=dQw4w9WgXcQ' === ($safeProviderBlock['attrs']['url'] ?? ''), 'safe provider iframe canonicalizes embed URL');
$assert('youtube' === ($safeProviderBlock['attrs']['providerNameSlug'] ?? ''), 'safe provider iframe records provider slug');
$assert(array() === ($safeProviderIframe['fallbacks'] ?? array()), 'safe provider iframe does not emit fallback metadata');

$facebookProviderIframe = ( new HtmlTransformer() )->transform(
    '<main><iframe title="Facebook video" src="https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Fexample%2Fvideos%2F123&amp;autoplay=true" width="637" height="358"></iframe></main>'
)->toArray();
$facebookProviderBlock = $facebookProviderIframe['blocks'][0] ?? array();
$assert('core/embed' === ($facebookProviderBlock['blockName'] ?? ''), 'Facebook plugin iframe converts to core/embed');
$assert('https://www.facebook.com/example/videos/123' === ($facebookProviderBlock['attrs']['url'] ?? ''), 'Facebook plugin iframe extracts its canonical video URL');
$assert('facebook' === ($facebookProviderBlock['attrs']['providerNameSlug'] ?? ''), 'Facebook plugin iframe records provider slug');
$assert(array() === ($facebookProviderIframe['fallbacks'] ?? array()), 'Facebook plugin iframe does not emit fallback metadata');

$unknownIframe = ( new HtmlTransformer() )->transform(
    '<main><section><h2>Playground</h2><p>Before embed.</p><iframe title="Interactive demo" src="https://example.test/playground" width="640" height="360" allow="fullscreen" loading="lazy" sandbox="allow-scripts" referrerpolicy="no-referrer"></iframe><p>After embed.</p></section></main>'
)->toArray();
$unknownDiagnostics = $unknownIframe['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$unknownIframeDiagnostics = array_values(array_filter($unknownDiagnostics, static fn (array $diagnostic): bool => 'html_iframe_embed_fallback' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(array() === $unknownIframeDiagnostics, 'bounded visual iframe does not emit a fallback diagnostic');
$assert(array() === ($unknownIframe['fallbacks'] ?? array()), 'bounded visual iframe does not increase fallback count');
$unknownIframeIslands = array_values(array_filter($unknownIframe['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'iframe' === ($island['kind'] ?? '')));
$assert(1 === count($unknownIframeIslands), 'unknown iframe projects as a runtime island');
$assert('iframe_requires_embed_runtime' === ($unknownIframeIslands[0]['preservation_reason'] ?? ''), 'unknown iframe runtime island exposes preservation reason');
$unknownVisualIframeBlock = array_values(array_filter($unknownIframe['blocks'][0]['innerBlocks'] ?? array(), static fn (array $block): bool => null !== \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($block)))[0] ?? array();
$unknownSerialized = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($unknownIframe['serialized_blocks'] ?? ''));
$assert(! str_contains((string) ($unknownIframe['serialized_blocks'] ?? ''), '"providerNameSlug"'), 'unknown iframe does not become a provider embed block');
$assert('core/embed' === ($unknownVisualIframeBlock['blockName'] ?? ''), 'bounded visible unknown iframe is materialized as a core embed frame');
$assert(! str_contains($unknownSerialized, '<!-- wp:html') && array() === ($unknownIframe['source_reports']['generated_blocks'] ?? array()), 'bounded visual iframe does not use a core HTML fallback or a generated block');
$assert(str_contains($unknownSerialized, '<iframe') && str_contains($unknownSerialized, 'width="640"') && str_contains($unknownSerialized, 'height="360"'), 'bounded iframe source dimensions survive the rendered frame');
$assert(str_contains($unknownSerialized, 'title="Interactive demo"') && str_contains($unknownSerialized, 'loading="lazy"') && str_contains($unknownSerialized, 'sandbox="allow-scripts"') && str_contains($unknownSerialized, 'referrerpolicy="no-referrer"'), 'bounded iframe accessibility and safe runtime attributes survive the rendered frame');
$assert(str_contains($unknownSerialized, 'Playground'), 'ancestor content around unknown iframe still converts heading content');
$assert(str_contains($unknownSerialized, 'Before embed.'), 'ancestor content before unknown iframe still converts');
$assert(str_contains($unknownSerialized, 'After embed.'), 'ancestor content after unknown iframe still converts');
$assert('pass' === ($unknownIframe['source_reports']['wp_block_validity']['status'] ?? ''), 'bounded iframe companion save shape is Gutenberg-valid');

$responsiveIframeWrapper = ( new HtmlTransformer() )->transform(
    '<main><wix-iframe data-src=""><div class="map-container"><iframe title="Map" src="https://example.test/map" width="1280" height="350"></iframe></div></wix-iframe><wix-iframe data-src=""><div class="map-container"></div></wix-iframe></main>'
)->toArray();
$assert(array() === ($responsiveIframeWrapper['fallbacks'] ?? array()), 'an inactive custom media placeholder does not emit an unsupported-element fallback');
$assert(1 === substr_count(\Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($responsiveIframeWrapper['serialized_blocks'] ?? '')), '<iframe'), 'the active custom media variant still lowers through bounded iframe conversion');

$customIframeMap = ( new HtmlTransformer() )->transform(
    '<main><vendor-iframe data-src="https://example.test/map" title="Studio map" width="1280" height="350"><div class="map-container"></div></vendor-iframe></main>'
)->toArray();
$customIframeMapMarkup = (string) ($customIframeMap['serialized_blocks'] ?? '');
$customIframeMapBlock = array_values(array_filter($customIframeMap['blocks'][0]['innerBlocks'] ?? array(), static fn (array $block): bool => null !== \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($block)))[0] ?? ($customIframeMap['blocks'][0] ?? array());
$assert(null !== \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($customIframeMapBlock), 'portable custom iframe map materializes as a core embed frame');
$assert('https://example.test/map' === ($customIframeMapBlock['attrs']['url'] ?? '') && '1280' === (\Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($customIframeMapBlock)['width'] ?? ''), 'portable custom iframe map retains destination and geometry');
$assert(array() === ($customIframeMap['fallbacks'] ?? array()) && ! str_contains($customIframeMapMarkup, '<!-- wp:html') && ! str_contains($customIframeMapMarkup, 'html_unsupported_element'), 'portable custom iframe map does not emit raw HTML or unsupported-element fallbacks');
$assert('pass' === ($customIframeMap['source_reports']['wp_block_validity']['status'] ?? ''), 'portable custom iframe map save shape is Gutenberg-valid');
$customIframeMapIslands = array_values(array_filter($customIframeMap['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'iframe' === ($island['kind'] ?? '')));
$assert(1 === count($customIframeMapIslands) && 'typed_visual_iframe_companion' === ($customIframeMapIslands[0]['preservation_strategy'] ?? ''), 'portable custom iframe map keeps runtime-dependency parity as a typed island');

$customIframeGaps = ( new HtmlTransformer() )->transform(
    '<main><vendor-iframe src="https://example.test/one" data-src="https://example.test/two" width="640" height="360"></vendor-iframe><vendor-iframe data-widget-id="comp-runtime" width="640" height="360"></vendor-iframe></main>'
)->toArray();
$customIframeGapRows = array_values(array_filter($customIframeGaps['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_iframe_surface_capability_gap' === ($fallback['diagnostic_code'] ?? '')));
$assert(2 === count($customIframeGapRows), 'ambiguous and source-runtime-only custom iframes emit capability-gap diagnostics');
$assert(array( 'ambiguous_iframe_destination', 'source_runtime_only_iframe' ) === array_values(array_map(static fn (array $fallback): string => (string) ($fallback['reason'] ?? ''), $customIframeGapRows)), 'custom iframe capability gaps keep explicit rejection reasons');
$assert(array() === array_values(array_filter($customIframeGaps['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_unsupported_element' === ($fallback['diagnostic_code'] ?? ''))), 'classified custom iframe rejections do not use html_unsupported_element');
$assert(! str_contains((string) ($customIframeGaps['serialized_blocks'] ?? ''), '<!-- wp:html'), 'rejected custom iframe surfaces do not emit core/html fallbacks');

$visualIframeGeometry = ( new HtmlTransformer() )->transform(
    '<main><div style="width:1280px;height:350px;margin:0 80px 10px"><iframe title="Map surface" src="https://example.test/map" width="100%" height="100%"></iframe></div><p>Following content</p></main>'
)->toArray();
$visualIframeGeometryMarkup = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($visualIframeGeometry['serialized_blocks'] ?? ''));
$visualIframeGeometryCss = (string) ($visualIframeGeometry['css'] ?? '');
$assert(str_contains($visualIframeGeometryMarkup, 'width="100%"') && str_contains($visualIframeGeometryMarkup, 'height="100%"') && str_contains($visualIframeGeometryMarkup, 'title="Map surface"'), 'bounded iframe retains source sizing and title within its geometry-owning wrapper');
$assert((str_contains($visualIframeGeometryMarkup, 'margin-bottom:10px') || str_contains($visualIframeGeometryCss, 'margin-bottom:10px')) && str_contains($visualIframeGeometryMarkup, 'Following content'), 'iframe wrapper margins and following content layout remain serialized');

$suppressedIframe = ( new HtmlTransformer() )->transform(
    '<main><iframe src="https://example.test/tag-manager" width="0" height="0" style="display:none"></iframe><iframe src="javascript:alert(1)" width="640" height="360" srcdoc="<p>unsafe</p>"></iframe><iframe src="https://example.test/unbounded"></iframe></main>'
)->toArray();
$suppressedIframeMarkup = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($suppressedIframe['serialized_blocks'] ?? ''));
$assert(! str_contains($suppressedIframeMarkup, '<iframe'), 'zero-size, unsafe, and unbounded iframes remain suppressed');

fwrite(STDOUT, "embeds contract passed.\n");
