<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatBridge;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$videoResult = ( new HtmlTransformer() )->transform('<video src="hero.mp4" autoplay loop muted playsinline></video>')->toArray();
$assert(
    array(
        'autoplay'    => true,
        'loop'        => true,
        'muted'       => true,
        'playsInline' => true,
    ) === array_intersect_key($videoResult['blocks'][0]['attrs'] ?? array(), array_flip(array( 'autoplay', 'loop', 'muted', 'playsInline' ))),
    'video playback attributes should map to canonical core/video attributes'
);
$assert(
    str_contains($videoResult['blocks'][0]['innerHTML'] ?? '', '<video src="hero.mp4" autoplay="autoplay" loop="loop" muted="muted" playsinline="playsinline"></video>'),
    'video playback attributes should be preserved in native save markup'
);
$customHostVideoResult = ( new HtmlTransformer() )->transform('<media-host class="bg-video"><video class="player" src="hero.mp4" poster="hero.jpg" controls autoplay loop muted playsinline><track kind="captions" src="captions.vtt" srclang="en" label="English" default></video><div><img src="hero.jpg" alt=""></div></media-host>')->toArray();
$assert(
    'core/group' === ($customHostVideoResult['blocks'][0]['blockName'] ?? null)
        && 'bg-video' === ($customHostVideoResult['blocks'][0]['attrs']['className'] ?? null)
        && 'core/video' === ($customHostVideoResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null)
        && 'hero.jpg' === ($customHostVideoResult['blocks'][0]['innerBlocks'][0]['attrs']['poster'] ?? null)
        && array(array( 'kind' => 'captions', 'src' => 'captions.vtt', 'srcLang' => 'en', 'label' => 'English', 'default' => true )) === ($customHostVideoResult['blocks'][0]['innerBlocks'][0]['attrs']['tracks'] ?? null)
        && str_contains((string) ($customHostVideoResult['serialized_blocks'] ?? ''), '<track kind="captions" src="captions.vtt" srclang="en" label="English" default="default">')
        && array() === ($customHostVideoResult['fallbacks'] ?? array()),
    'a generic custom video host preserves its geometry wrapper and lowers its playable video to core/video'
);
$styledCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host style="display:block;width:320px;overflow:hidden;transform:scale(.9);border:1px solid red"><video src="hero.mp4"></video></media-host>')->toArray();
$assert(
    'core/group' === ($styledCustomVideoResult['blocks'][0]['blockName'] ?? null)
        && 'core/video' === ($styledCustomVideoResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null)
        && str_starts_with((string) ($styledCustomVideoResult['blocks'][0]['attrs']['className'] ?? ''), 'be-inline-geometry-')
        && '1px' === ($styledCustomVideoResult['blocks'][0]['attrs']['style']['border']['width'] ?? null)
        && ! str_contains((string) ($styledCustomVideoResult['serialized_blocks'] ?? ''), '<!-- wp:html'),
    'styled custom video hosts retain their wrapper presentation around editable core/video'
);
$ambiguousCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="hero.mp4"></video><video src="trailer.mp4"></video></media-host>')->toArray();
$assert(
    'core/video' !== ($ambiguousCustomVideoResult['blocks'][0]['blockName'] ?? null)
        && ! str_contains((string) ($ambiguousCustomVideoResult['serialized_blocks'] ?? ''), '<!-- wp:html'),
    'ambiguous custom media hosts remain typed gaps rather than raw HTML'
);
$unsafeCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="javascript:alert(1)" poster="hero.jpg"></video></media-host>')->toArray();
$assert(
    'core/video' !== ($unsafeCustomVideoResult['blocks'][0]['blockName'] ?? null),
    'custom video hosts with an unsafe source remain unpromoted'
);
$meaningfulCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="hero.mp4" poster="hero.jpg"></video><div aria-hidden="true">Poster label</div></media-host>')->toArray();
$assert(
    'media-host' === ($meaningfulCustomVideoResult['fallbacks'][0]['tag'] ?? null)
        && str_contains((string) ($meaningfulCustomVideoResult['fallbacks'][0]['html'] ?? ''), 'Poster label'),
    'aria-hidden alone does not discard meaningful custom video descendants'
);
$ariaHiddenPosterCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="hero.mp4" poster="hero.jpg"></video><img src="hero.jpg" alt="" aria-hidden="true"></media-host>')->toArray();
$assert(
    str_starts_with((string) ($ariaHiddenPosterCustomVideoResult['blocks'][0]['blockName'] ?? ''), 'custom/')
        && str_contains((string) ($ariaHiddenPosterCustomVideoResult['blocks'][0]['attrs']['content'] ?? ''), 'aria-hidden="true"'),
    'aria-hidden poster media remains preserved instead of being discarded as redundant'
);
$accessibleCustomVideoHostResult = ( new HtmlTransformer() )->transform('<media-host aria-label="Featured video"><video src="hero.mp4"></video></media-host>')->toArray();
$assert(
    'media-host' === ($accessibleCustomVideoHostResult['fallbacks'][0]['tag'] ?? null)
        && str_contains((string) ($accessibleCustomVideoHostResult['fallbacks'][0]['html'] ?? ''), 'aria-label="Featured video"'),
    'accessible custom video hosts remain preserved when their wrapper semantics cannot be represented by core/group'
);

$runtimeMediaMaskFixture = file_get_contents(dirname(__DIR__) . '/fixtures/unsupported-runtime-media-mask.html');
$runtimeMediaMaskResult = ( new HtmlTransformer() )->transform((string) $runtimeMediaMaskFixture)->toArray();
$runtimeMediaMaskMarkup = (string) ($runtimeMediaMaskResult['serialized_blocks'] ?? '');
$runtimeMediaMaskFallback = $runtimeMediaMaskResult['fallbacks'][0] ?? array();
$runtimeMediaMaskReportFallback = $runtimeMediaMaskResult['source_reports']['conversion_report']['fallback_diagnostics'][0] ?? array();
$assert(
    'runtime-slideshow' === ($runtimeMediaMaskFallback['tag'] ?? null)
        && 'runtime_media_mask' === ($runtimeMediaMaskFallback['dependent_losses'][0]['relationship'] ?? null)
        && 'omitted' === ($runtimeMediaMaskFallback['dependent_losses'][0]['disposition'] ?? null)
        && ($runtimeMediaMaskFallback['dependent_losses'] ?? null) === ($runtimeMediaMaskReportFallback['dependent_losses'] ?? null),
    'unsupported runtime media records its adjacent decorative mask as an explicit dependent loss'
);
$assert(
    ! str_contains($runtimeMediaMaskMarkup, '334.611')
        && str_contains($runtimeMediaMaskMarkup, 'Quality one')
        && str_contains($runtimeMediaMaskMarkup, 'Quality two')
        && str_contains($runtimeMediaMaskMarkup, 'Quality three'),
    'a dependent mask is omitted without discarding independent sibling labels'
);
$assert(
    1 === count(array_filter($runtimeMediaMaskResult['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? null)))
        && str_contains($runtimeMediaMaskMarkup, '<img src="assets/materialized-svg/')
        && str_contains(implode("\n", array_column($runtimeMediaMaskResult['assets'] ?? array(), 'content')), 'Independent mark'),
    'an independent labeled SVG still follows the normal native image materialization path'
);

$responsiveImageResult = ( new HtmlTransformer() )->transform('<img src="hero.jpg" srcset="hero.jpg 1x, hero-2x.jpg 2x" sizes="100vw" alt="Hero">')->toArray();
$assert(
    'core/image' === ($responsiveImageResult['blocks'][0]['blockName'] ?? null)
        && 'hero.jpg 1x, hero-2x.jpg 2x' === ($responsiveImageResult['blocks'][0]['attrs']['metadata']['blocksEngineImageSelection']['srcset'] ?? null)
        && '100vw' === ($responsiveImageResult['blocks'][0]['attrs']['metadata']['blocksEngineImageSelection']['sizes'] ?? null)
        && array() === ($responsiveImageResult['fallbacks'] ?? array()),
    'a density family whose src is its 1x candidate lowers to core/image and retains its authored selection'
);
$customImageResult = ( new HtmlTransformer() )->transform('<media-image id="hero" class="media-frame"><img class="photo" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP" data-src="hero.jpg" srcset="hero-small.jpg 340w, hero.jpg 680w" sizes="100vw" alt="Hero"></media-image>')->toArray();
$assert(
    'custom/responsive-media' === ($customImageResult['blocks'][0]['blockName'] ?? null)
        && str_contains((string) ($customImageResult['blocks'][0]['attrs']['content'] ?? ''), 'id="hero"')
        && str_contains((string) ($customImageResult['blocks'][0]['attrs']['content'] ?? ''), 'srcset="hero-small.jpg 340w, hero.jpg 680w"')
        && array() === ($customImageResult['fallbacks'] ?? array()),
    'image-only custom elements with identity and responsive source semantics remain responsive media'
);
$selectorBoundaryCustomElementResult = ( new HtmlTransformer() )->transform(
    '<style>.menu-host .menu-nav .menu-items{width:100%}.menu-items li{display:inline-block}</style><menu-host class="menu-host" data-mode="desktop"><nav class="menu-nav"><ul class="menu-items" style="text-align:right"><li>Home</li><li>About</li></ul></nav></menu-host>'
)->toArray();
$selectorBoundaryCustomElementMarkup = (string) ($selectorBoundaryCustomElementResult['serialized_blocks'] ?? '');
$selectorBoundaryCustomElementCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $selectorBoundaryCustomElementResult['assets'] ?? array()));
$assert(
    str_contains($selectorBoundaryCustomElementMarkup, '<!-- wp:custom/layout-shell')
        && str_contains($selectorBoundaryCustomElementMarkup, '<div class="menu-host" data-mode="desktop"><nav class="menu-nav">')
        && str_contains($selectorBoundaryCustomElementMarkup, '<!-- wp:list')
        && str_contains($selectorBoundaryCustomElementCss, 'text-align:right')
        && ! str_contains($selectorBoundaryCustomElementMarkup, '<!-- wp:html'),
    'static custom-element wrappers retain block display, selector boundaries, and alignment around editable blocks'
);
$dimensionedCustomImageResult = ( new HtmlTransformer() )->transform('<media-image style="display:block"><img src="hero.jpg" style="width:320px;height:281px;object-fit:cover" width="1951" height="1951" alt="Hero"></media-image>')->toArray();
$assert(
    str_contains((string) ($dimensionedCustomImageResult['serialized_blocks'] ?? ''), 'style="object-fit:cover;width:320px;height:281px"')
        && ! str_contains((string) ($dimensionedCustomImageResult['serialized_blocks'] ?? ''), 'width:1951px'),
    'explicit display dimensions override intrinsic HTML dimensions and serialize as valid CSS lengths'
);
$linkedDimensionedImageResult = ( new HtmlTransformer() )->transform('<a href="/profile"><img src="avatar.jpg" style="width:44px;height:44px" width="44" height="44" alt="Profile"></a>')->toArray();
$assert(
    'core/image' === ($linkedDimensionedImageResult['blocks'][0]['blockName'] ?? null)
        && '/profile' === ($linkedDimensionedImageResult['blocks'][0]['attrs']['href'] ?? null)
        && str_contains((string) ($linkedDimensionedImageResult['serialized_blocks'] ?? ''), 'style="width:44px;height:44px"'),
    'linked images use core/image while preserving native links and authored geometry'
);
$visualLayerImageResult = ( new HtmlTransformer() )->transform('<style>.media-column{position:relative}.visual-layer{position:absolute}</style><div class="media-column"><div class="visual-layer"><media-image><img src="hero.jpg" style="width:320px;height:281px" width="320" height="281" alt="Hero"></media-image></div></div>')->toArray();
$visualLayerImageCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $visualLayerImageResult['assets'] ?? array()));
// Render-safe geometry wrappers now fold into a shell without losing their CSS.
$assert(
    str_contains((string) ($visualLayerImageResult['serialized_blocks'] ?? ''), '<!-- wp:custom/layout-shell')
        && str_contains($visualLayerImageCss, 'min-height:281px')
        && str_contains($visualLayerImageCss, 'position:relative'),
    'a media-only container retains intrinsic height when its visual layer is out of flow'
);
$staticVisualMediaWrapperResult = ( new HtmlTransformer() )->transform('<style>.visual-layer{position:absolute}</style><div class="media-shell"><div class="visual-layer"><media-image><img src="hero.jpg" style="width:320px;height:281px" width="320" height="281" alt="Hero"></media-image></div></div>')->toArray();
$staticVisualMediaWrapperCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $staticVisualMediaWrapperResult['assets'] ?? array()));
// The geometry carrier stays on the native outer group.
$staticVisualMediaWrapperClass = (string) ($staticVisualMediaWrapperResult['blocks'][0]['attrs']['className'] ?? '');
preg_match('/(?:^|\s)(be-inline-geometry-[a-f0-9]+)(?:\s|$)/', $staticVisualMediaWrapperClass, $staticVisualMediaWrapperCarrier);
$assert(
    isset($staticVisualMediaWrapperCarrier[1])
        && str_contains($staticVisualMediaWrapperCss, 'min-height:281px')
        && ! preg_match('/\.' . preg_quote($staticVisualMediaWrapperCarrier[1], '/') . '\{[^}]*position:relative/', $staticVisualMediaWrapperCss),
    'a source-static visual media wrapper reserves intrinsic height without changing the absolute child containing block'
);
$stickyVisualLayerImageResult = ( new HtmlTransformer() )->transform('<style>.media-column{position:relative}.visual-layer{position:absolute}.sticky-image{position:sticky}</style><div class="media-column"><div class="visual-layer"><media-image class="sticky-image"><img src="hero.jpg" style="width:320px;height:281px" width="320" height="281" alt="Hero"></media-image></div><div class="content"><p>Caption establishes the section height.</p></div></div>')->toArray();
$stickyVisualLayerImageCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $stickyVisualLayerImageResult['assets'] ?? array()));
$assert(
    ! str_contains($stickyVisualLayerImageCss, 'min-height:281px'),
    'an absolute visual layer does not impose its image height when normal-flow content already establishes the section height'
);
$customPictureResult = ( new HtmlTransformer() )->transform('<media-image><picture><source media="(min-width: 800px)" srcset="hero-large.jpg 1200w"><img src="hero.jpg" alt="Hero"></picture></media-image>')->toArray();
$assert(
    'custom/responsive-media' === ($customPictureResult['blocks'][0]['blockName'] ?? null)
        && str_contains($customPictureResult['blocks'][0]['attrs']['content'] ?? '', '<media-image><picture>')
        && str_contains($customPictureResult['blocks'][0]['attrs']['content'] ?? '', 'media="(min-width: 800px)" srcset="hero-large.jpg 1200w"')
        && array() === ($customPictureResult['fallbacks'] ?? array()),
    'custom image wrappers preserve picture source selection in the reusable editable companion block'
);
$responsiveSrcsetSanitization = ( new HtmlTransformer() )->transform('<picture><source srcset="javascript:alert(1) 1x, safe.webp 2x"><img src="hero.jpg" srcset="data:image/png;base64,aGVsbG8= 1x, blob:https://example.com/id 2x, hero-2x.jpg 3x"></picture>')->toArray();
$responsiveSrcsetMarkup = (string) ($responsiveSrcsetSanitization['serialized_blocks'] ?? '');
$assert(
    str_contains($responsiveSrcsetMarkup, 'safe.webp 2x')
        && str_contains($responsiveSrcsetMarkup, 'data:image/png;base64,aGVsbG8= 1x')
        && str_contains($responsiveSrcsetMarkup, 'hero-2x.jpg 3x')
        && ! str_contains($responsiveSrcsetMarkup, 'javascript:')
        && ! str_contains($responsiveSrcsetMarkup, 'blob:'),
    'responsive core/html fallback strips unsafe srcset candidates while retaining safe URLs and descriptors'
);
$styledGenericFigure = (new HtmlTransformer())->transform('<style>.cap{font-weight:600;color:#715f53}</style><main><figure><div>Intro</div><figcaption class="cap">Pat Q.</figcaption></figure></main>')->toArray();
$assert(
    in_array('cap', explode(' ', (string) ($styledGenericFigure['blocks'][0]['innerBlocks'][1]['attrs']['className'] ?? '')), true),
    'generic figure caption paragraph retains its presentation class'
);
$responsiveGallery = ( new HtmlTransformer() )->transform('<div class="gallery"><figure><img src="one.jpg" srcset="one-2x.jpg 2x"></figure><figure><img src="two.jpg"></figure></div>')->toArray();
$assert(
    'core/group' === ($responsiveGallery['blocks'][0]['blockName'] ?? null)
        && array('core/image', 'core/image') === array_column($responsiveGallery['blocks'][0]['innerBlocks'] ?? array(), 'blockName')
        && array() === ($responsiveGallery['source_reports']['generated_blocks'] ?? array())
        && array() === ($responsiveGallery['fallbacks'] ?? array())
        && 'one-2x.jpg 2x' === ($responsiveGallery['blocks'][0]['innerBlocks'][0]['attrs']['metadata']['blocksEngineImageSelection']['srcset'] ?? null)
        && str_contains((string) ($responsiveGallery['serialized_blocks'] ?? ''), '"srcset":"one-2x.jpg 2x"')
        && ! str_contains((string) ($responsiveGallery['serialized_blocks'] ?? ''), 'custom/responsive-media')
        && ! str_contains((string) ($responsiveGallery['serialized_blocks'] ?? ''), '<!-- wp:html'),
    'responsive gallery figures lower to native editable images with serialized source selection and no companions or fallbacks'
);
$carouselSource = '<div class="service-carousel"><button aria-label="Previous slide">Previous</button><div role="list"><div role="listitem" aria-label="Back pain"><img src="back.jpg" alt="Back pain"><div class="title">Back pain</div><div class="description">Treatment for back pain.</div></div><div role="listitem" aria-label="Sciatica"><img src="sciatica.jpg" alt="Sciatica"><div class="title">Sciatica</div><div class="description">Treatment for sciatica.</div></div></div><button aria-label="Next slide">Next</button><div class="expanded-gallery"><div role="list"><div role="listitem"><img src="back-expanded.jpg" alt="Back pain expanded"></div><div role="listitem"><img src="sciatica-expanded.jpg" alt="Sciatica expanded"></div></div></div></div>';
$carouselResult = ( new HtmlTransformer() )->transform($carouselSource)->toArray();
$carouselBlock = $carouselResult['blocks'][0] ?? array();
$carouselMarkup = (string) ($carouselResult['serialized_blocks'] ?? '');
$carouselDefinitions = $carouselResult['source_reports']['generated_blocks'] ?? array();
$assert(
    'custom/authored-carousel' === ($carouselBlock['blockName'] ?? null)
        && 2 === count($carouselBlock['innerBlocks'] ?? array())
        && 'core/image' === ($carouselBlock['innerBlocks'][0]['blockName'] ?? null)
        && str_contains($carouselMarkup, 'back.jpg')
        && str_contains($carouselMarkup, 'sciatica.jpg')
        && str_contains($carouselMarkup, 'Treatment for back pain.')
        && ! str_contains($carouselMarkup, 'back-expanded.jpg')
        && ! str_contains($carouselMarkup, 'expanded-gallery'),
    'bounded carousel topology lowers one primary ordered rail to editable native slide blocks'
);
$assert(
    1 === count($carouselDefinitions)
        && 'authored-carousel' === ($carouselDefinitions[0]['name'] ?? null)
        && 'file:./view.js' === ($carouselDefinitions[0]['block_json']['viewScriptModule'] ?? null)
        && true === ($carouselDefinitions[0]['block_json']['supports']['interactivity'] ?? null)
        && str_contains((string) ($carouselDefinitions[0]['view_js'] ?? ''), "store( 'blocks-engine/carousel'")
        && isset($carouselDefinitions[0]['assets']['style.css']),
    'bounded carousel projection carries one generic editor block with scoped frontend behavior'
);
$staticGalleryResult = ( new HtmlTransformer() )->transform('<div class="service-gallery"><div role="list"><div role="listitem"><img src="one.jpg" alt="One"></div><div role="listitem"><img src="two.jpg" alt="Two"></div></div></div>')->toArray();
$assert(
    'custom/authored-carousel' !== ($staticGalleryResult['blocks'][0]['blockName'] ?? null),
    'an ordered image collection without previous and next controls is not promoted to an interactive carousel'
);

$numericImageDimensions = ( new HtmlTransformer() )->transform(
    '<main><img src="photo.jpg" alt="Photo" width="181" height="217" style="object-fit:cover;width:181;height:217"></main>'
)->toArray();
$numericImageAttrs = $numericImageDimensions['blocks'][0]['attrs'] ?? array();
$numericImageMarkup = (string) ($numericImageDimensions['serialized_blocks'] ?? '');
$assert('181px' === ($numericImageAttrs['width'] ?? null) && '217px' === ($numericImageAttrs['height'] ?? null) && str_contains($numericImageMarkup, 'style="object-fit:cover;width:181px;height:217px"'), 'numeric image display dimensions use canonical CSS lengths in both block attributes and saved markup');

$numericLinkedImageDimensions = ( new HtmlTransformer() )->transform(
    '<main><a href="https://example.com"><img src="photo.jpg" alt="Photo" width="44" height="44" style="object-fit:cover;width:44;height:44"></a></main>'
)->toArray();
$numericLinkedImageAttrs = $numericLinkedImageDimensions['blocks'][0]['attrs'] ?? array();
$numericLinkedImageMarkup = (string) ($numericLinkedImageDimensions['serialized_blocks'] ?? '');
$assert('core/image' === ($numericLinkedImageDimensions['blocks'][0]['blockName'] ?? null) && 'https://example.com' === ($numericLinkedImageAttrs['href'] ?? null) && str_contains($numericLinkedImageMarkup, 'style="object-fit:cover;width:44px;height:44px"'), 'numeric linked-image dimensions remain valid in native image markup');

$inlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<main><svg class="album-art" viewBox="0 0 100 100" role="img" aria-label="Album art"><rect width="100" height="100" fill="#111"/><circle cx="50" cy="50" r="30" fill="#c4581a"/></svg></main>'
)->toArray();
$inlineSvgMarkup = (string) ($inlineSvgArtwork['serialized_blocks'] ?? '');
$assert('core/image' === ($inlineSvgArtwork['blocks'][0]['blockName'] ?? ''), 'passive meaningful inline SVG artwork materializes as native core/image');
$assert(str_contains($inlineSvgMarkup, '<!-- wp:image'), 'passive meaningful inline SVG artwork serializes as core/image');
$assert(str_contains($inlineSvgMarkup, 'assets/materialized-svg/'), 'passive meaningful inline SVG artwork uses a materialized SVG asset URL');
$assert(str_contains((string) ($inlineSvgArtwork['assets'][0]['content'] ?? ''), '<svg'), 'passive meaningful inline SVG artwork carries sanitized SVG asset content');
$assert(str_contains($inlineSvgMarkup, 'class="wp-block-image album-art be-inline-geometry-'), 'passive meaningful inline SVG artwork preserves source class and inline line-box geometry on the image block wrapper');
$assert(str_contains($inlineSvgMarkup, 'alt="Album art"'), 'passive meaningful inline SVG artwork maps accessible label to image alt text');
$inlineSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $inlineSvgArtwork['assets'] ?? array()));
$assert(str_contains($inlineSvgMarkup, 'be-inline-geometry-') && ! str_contains($inlineSvgMarkup, 'line-height:0') && str_contains($inlineSvgCss, '>img{display:inline;vertical-align:baseline;width:100%;height:auto}'), 'default-inline SVG core/image restores the source baseline over WordPress image alignment');

foreach ( array( '512 512', '800 800', '448 512' ) as $shareViewBox ) {
    $shareSvg = ( new HtmlTransformer() )->transform(
        '<p><span style="display:flex;width:16px;height:16px;justify-content:center"><svg viewBox="0 0 ' . $shareViewBox . '"><path fill="#fff" d="M0 0h448v512H0z"/></svg></span></p>'
    )->toArray();
    $shareMarkup = (string) ($shareSvg['serialized_blocks'] ?? '');
    $shareCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $shareSvg['assets'] ?? array()));
    $assert(! str_contains($shareMarkup, 'height:512px') && ! str_contains($shareMarkup, 'height:800px'), 'flex SVG does not pin viewBox pixels: ' . $shareViewBox);
    $assert(str_contains($shareCss, 'width:auto;height:100%'), 'flex SVG transfers the stretched cross size through its intrinsic ratio: ' . $shareViewBox);
}

foreach ( array(
    '.steam{animation:steamRise 3s infinite}',
    '@media (prefers-reduced-motion:no-preference){.drawing path{animation:steamRise 3s ease-out both}}',
) as $animationRule ) {
    $externallyAnimatedSvg = ( new HtmlTransformer() )->transform(
        '<style>' . $animationRule . '@keyframes steamRise{to{transform:translateY(-10px);opacity:0}}</style>'
        . '<svg class="drawing" viewBox="0 0 20 20" aria-hidden="true"><path class="steam" d="M10 18V2"/></svg>'
    )->toArray();
    $externallyAnimatedSvgMarkup = (string) ($externallyAnimatedSvg['serialized_blocks'] ?? '');
    $externallyAnimatedSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $externallyAnimatedSvg['assets'] ?? array()));
    $externallyAnimatedSvgInline = $externallyAnimatedSvg['blocks'][0]['attrs']['metadata']['blocksEngineInlineSvg'] ?? array();
    $assert('core/image' === ($externallyAnimatedSvg['blocks'][0]['blockName'] ?? '') && str_contains((string) ($externallyAnimatedSvgInline['svg'] ?? ''), '<path class="steam"') && ($externallyAnimatedSvgInline['src'] ?? null) === ($externallyAnimatedSvg['blocks'][0]['attrs']['url'] ?? '') && ! str_contains($externallyAnimatedSvgMarkup, '/svg-artwork') && ! str_contains($externallyAnimatedSvgMarkup, '<!-- wp:html'), 'page-CSS animated SVG descendants render inline from a native image: ' . $animationRule);
    $assert(str_contains($externallyAnimatedSvgCss, $animationRule) && str_contains($externallyAnimatedSvgCss, '@keyframes steamRise'), 'projected CSS retains the binding, its conditions and keyframes: ' . $animationRule);
}

// The inline image runtime renders only plain shapes; animated artwork using
// other SVG elements keeps the typed artwork companion in the page document.
$animatedTextSvg = ( new HtmlTransformer() )->transform(
    '<style>.drawing path{animation:steamRise 3s infinite}@keyframes steamRise{to{opacity:0}}</style>'
    . '<svg class="drawing" viewBox="0 0 20 20" aria-hidden="true"><defs><linearGradient id="g"><stop offset="0" stop-color="red"/></linearGradient></defs><path fill="url(#g)" d="M10 18V2"/></svg>'
)->toArray();
$assert('custom/svg-artwork' === ($animatedTextSvg['blocks'][0]['blockName'] ?? ''), 'animated SVG outside the inline image runtime keeps the typed artwork');

$exportedSvgArtwork = ( new HtmlTransformer() )->transform(
    '<main><svg version="1.1" class="quote-icon" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" x="0px" y="0px" viewBox="0 0 25.666 20.188" enable-background="new 0 0 25.666 20.188" xml:space="preserve"><g><path d="M9.33,9.33H4.814V0h9.33V9.33z"></path></g></svg></main>'
)->toArray();
$exportedSvgMarkup = (string) ($exportedSvgArtwork['serialized_blocks'] ?? '');
$assert('core/image' === ($exportedSvgArtwork['blocks'][0]['blockName'] ?? '') && ! str_contains($exportedSvgMarkup, '<!-- wp:html'), 'passive exported SVG metadata remains native core/image artwork');

$annotatedSvgArtwork = ( new HtmlTransformer() )->transform(
    '<main><svg viewBox="0 0 24 24" data-producer-node="vector" data-source-node-id="icon:1"><path d="M2 12h20"></path></svg></main>'
)->toArray();
$assert('core/image' === ($annotatedSvgArtwork['blocks'][0]['blockName'] ?? '') && array() === ($annotatedSvgArtwork['fallbacks'] ?? array()), 'passive SVG producer data attributes remain native core/image metadata');

$positionedFillSvg = ( new HtmlTransformer() )->transform(
    '<style>.hero-media{position:relative;width:1280px;height:760px}@media(max-width:700px){.hero-media{width:320px;height:240px}}</style><main><div class="hero-media"><svg class="hero-art" width="100%" height="100%" style="object-fit:cover" viewBox="0 0 1280 728.88"><rect width="1280" height="728.88" fill="#111"/></svg></div></main>'
)->toArray();
$positionedFillMarkup = (string) ($positionedFillSvg['serialized_blocks'] ?? '');
$positionedFillCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $positionedFillSvg['assets'] ?? array()));
$positionedFillRoundTrip = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->serializeBlocks(( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->parseBlocks($positionedFillMarkup));
$assert(str_contains($positionedFillMarkup, 'wp-block-image hero-art be-inline-geometry-') && str_contains($positionedFillCss, '.wp-block-image.be-inline-geometry-') && str_contains($positionedFillCss, '>img{width:100%;height:100%;-o-object-fit:cover;object-fit:cover}'), 'positioned SVG fill serializes native image wrapper and image rules with greater specificity than WordPress core intrinsic-image CSS');
$assert(str_contains($positionedFillRoundTrip, 'wp-block-image hero-art be-inline-geometry-'), 'positioned SVG fill survives the serialized WordPress block parse/save contract without dropping its native fill carrier');

// The parent-fill intent reads the same whether object-fit is authored inline or
// in a stylesheet: `object-fit` is a resolvable presentation declaration, so a
// `.hero-art svg{object-fit:cover}` rule drives the fill carrier exactly as the
// inline declaration above does, instead of collapsing to intrinsic geometry.
$stylesheetFillSvg = ( new HtmlTransformer() )->transform(
    '<style>.hero{position:relative;width:1280px;height:760px}.hero-art{position:absolute;inset:0;width:100%;height:100%}.hero-art svg{object-fit:cover}</style><main><section class="hero"><div class="hero-art"><svg width="100%" height="100%" viewBox="0 0 1280 728.88"><rect width="1280" height="728.88" fill="#111"/></svg></div></section></main>'
)->toArray();
$stylesheetFillMarkup = (string) ($stylesheetFillSvg['serialized_blocks'] ?? '');
$stylesheetFillCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $stylesheetFillSvg['assets'] ?? array()));
$assert(str_contains($stylesheetFillMarkup, 'class="wp-block-image be-inline-geometry-') && str_contains($stylesheetFillCss, 'line-height:0'), 'stylesheet-sourced object-fit drives the SVG parent-fill carrier and drops the image line box');
$assert(str_contains($stylesheetFillCss, '{margin:0;width:100%;height:100%;line-height:0}') && str_contains($stylesheetFillCss, '>img{width:100%;height:100%;-o-object-fit:cover;object-fit:cover}'), 'stylesheet-sourced object-fit projects the same fill rules as an inline object-fit declaration');
$assert(! str_contains($stylesheetFillMarkup, 'is-resized') && ! str_contains($stylesheetFillMarkup, 'style="width:100%"'), 'stylesheet-sourced object-fit no longer falls back to intrinsic resized geometry');

$cssOwnedSvgFill = ( new HtmlTransformer() )->transform(
    '<style>.grid-scene,.flex-scene{width:640px;height:1496px}.grid-scene{display:grid}.flex-scene{display:flex}.grid-scene svg,.flex-scene svg{width:100%;height:100%}</style><main><div class="grid-scene"><svg class="grid-art" viewBox="0 0 700 780" preserveAspectRatio="xMidYMid slice"><rect width="700" height="780" fill="#111"/></svg></div><div class="flex-scene"><svg class="flex-art" viewBox="0 0 700 780" preserveAspectRatio="xMidYMid slice"><rect width="700" height="780" fill="#111"/></svg></div></main>'
)->toArray();
$cssOwnedSvgFillCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $cssOwnedSvgFill['assets'] ?? array()));
$assert(str_contains($cssOwnedSvgFillCss, ':is(.grid-scene,.flex-scene) :where(figure)') && str_contains($cssOwnedSvgFillCss, '.wp-block-image > img:where([src*="/inline-svg-"]),') && str_contains($cssOwnedSvgFillCss, '.wp-block-image > a > img:where([src*="/inline-svg-"]){width:100%;height:100%;object-fit:inherit'), 'CSS-owned slice SVG selectors project their media box onto native images in sized grid and flex parents');
$assert(str_contains($cssOwnedSvgFillCss, '.wp-block-image > img:where([src*="/inline-svg-"]),') && str_contains($cssOwnedSvgFillCss, '.wp-block-image > a > img:where([src*="/inline-svg-"]){width:100%;height:100%;object-fit:inherit'), 'CSS-owned slice SVG projection does not add object-fit over the source preserveAspectRatio behavior');

$viewportBoundSvg = ( new HtmlTransformer() )->transform(
    '<style>.desktop-target-2{position:absolute;width:30px;height:35px}.desktop-target-2 svg{width:var(--svg-calculated-width,100%);height:var(--svg-calculated-height,100%);margin:auto;position:absolute;inset:0}</style><main><div class="desktop-target-2"><svg preserveAspectRatio="none" viewBox="29.524 20 140.952 159.999" width="200" height="200" role="presentation"><path d="M30 20h140v160z"/></svg></div></main>'
)->toArray();
$viewportBoundSvgMarkup = (string) ($viewportBoundSvg['serialized_blocks'] ?? '');
$viewportBoundSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $viewportBoundSvg['assets'] ?? array()));
$assert(! str_contains($viewportBoundSvgMarkup, 'style="width:200px;height:200px"') && ! str_contains($viewportBoundSvgMarkup, '"width":"200px"'), 'CSS-owned viewport-bound SVGs do not serialize their intrinsic canvas dimensions over authored layout');
$assert(str_contains($viewportBoundSvgCss, '>img{display:block;width:var(--svg-calculated-width,100%);height:var(--svg-calculated-height,100%)}'), 'CSS-owned viewport-bound SVGs retain their responsive media-box rule on the native image');
$assert(str_contains((string) ($viewportBoundSvg['assets'][0]['content'] ?? ''), 'preserveAspectRatio="none"') && str_contains((string) ($viewportBoundSvg['assets'][0]['content'] ?? ''), 'viewBox="29.524 20 140.952 159.999"'), 'viewport-bound SVG assets retain their source viewport behavior and viewBox');

$retainedViewportArtifact = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        'website/index.html' => '<html><body><main>Desktop</main></body></html>',
        'website/mobile.html' => '<html><head><style>.iL7Pq5 svg{width:var(--svg-calculated-width,100%);height:var(--svg-calculated-height,100%);margin:auto;position:absolute;inset:0}</style></head><body class="data-blocks-engine-capture-mobile-document"><main><div id="comp-m1yrz8m1"><div class="iL7Pq5 gx51wo"><svg preserveAspectRatio="none" viewBox="29.524 20 140.952 159.999" width="200" height="200"><path/></svg></div></div></main></body></html>',
    ),
    'document_variants' => array(array(
        'source_path' => 'website/index.html',
        'variants' => array(array('id' => 'mobile', 'source_path' => 'website/mobile.html', 'media' => '(max-width:980px)')),
    )),
))->toArray();
$retainedViewportMarkup = (string) ($retainedViewportArtifact['source_reports']['compiled_site']['pages'][0]['block_markup'] ?? '');
preg_match('~id="comp-m1yrz8m1".*?<img\b[^>]*~s', $retainedViewportMarkup, $retainedViewportImage);
$assert(isset($retainedViewportImage[0]) && ! str_contains($retainedViewportImage[0], 'width:200px') && ! str_contains($retainedViewportImage[0], '"width":"200px"'), 'retained responsive artifact SVGs preserve the CSS-owned viewport instead of serializing their 200px source canvas');

$intrinsicSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.intrinsic-scene{display:grid;width:640px;height:1496px}.intrinsic-scene svg{color:#111}</style><main><div class="intrinsic-scene"><svg class="intrinsic-art" viewBox="0 0 700 780" preserveAspectRatio="xMidYMid slice"><rect width="700" height="780" fill="currentColor"/></svg></div></main>'
)->toArray();
$intrinsicSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $intrinsicSvgArtwork['assets'] ?? array()));
$assert(! str_contains($intrinsicSvgCss, '.intrinsic-scene .wp-block-image > img'), 'intrinsic slice SVGs without CSS-owned width and height do not receive fill-image projection');

$flexItemSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.signal-icon{width:26px;height:26px;display:flex;align-items:center;justify-content:center}</style><div class="signal-icon" style="background:#7657ff"><svg width="14" height="14" viewBox="0 0 14 14"><circle cx="7" cy="7" r="6"/></svg></div>'
)->toArray();
$flexItemSvgWrapper = $flexItemSvgArtwork['blocks'][0] ?? array();
$flexItemSvg = $flexItemSvgArtwork['blocks'][0]['innerBlocks'][0] ?? array();
$assert('core/group' === ($flexItemSvgWrapper['blockName'] ?? '') && array() === ($flexItemSvgArtwork['source_reports']['generated_blocks'] ?? array()), 'single-child flex media wrappers retain source layout ownership through core/group');
$assert(str_contains((string) ($flexItemSvg['attrs']['className'] ?? ''), 'be-inline-geometry-') && ! isset($flexItemSvg['attrs']['style']['typography']['lineHeight']), 'standalone SVG flex items carry metadata-skipped baseline styling outside native image attributes');

$classSizedInlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.map-art{width:100%}</style><main><div><svg class="map-art" viewBox="0 0 440 280" role="img" aria-label="Map"><rect width="440" height="280" fill="#111"/></svg></div></main>'
)->toArray();
$classSizedInlineSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $classSizedInlineSvgArtwork['assets'] ?? array()));
$assert(str_contains($classSizedInlineSvgCss, '>img{display:inline;vertical-align:baseline;width:100%;height:auto}'), 'inline SVG core/image applies class-owned responsive width to the image element and frees the axis the box does not size');

$spacerCases = array(
    'height only' => array( '<div style="height:24px"></div>', 'core/spacer', 'height', '24px' ),
    'painted box' => array( '<style>.painted-gap{background:#123456}</style><div class="painted-gap" style="height:24px"></div>', 'core/group', null, null ),
    'box with content' => array( '<div style="height:24px"><span>Visible content</span></div>', 'core/paragraph', 'content', '<span>Visible content</span>' ),
);
foreach ( $spacerCases as $label => [$html, $name, $attribute, $value] ) {
    $spacerBlocks = ( new HtmlTransformer() )->transform($html)->toArray()['blocks'];
    $assert(array( $name ) === array_column($spacerBlocks, 'blockName'), "Structural spacer ($label): expected $name");
    if ( null !== $attribute ) {
        $assert($value === ($spacerBlocks[0]['attrs'][$attribute] ?? null), "Structural spacer ($label): preserves $attribute");
    }
}

$emptyVisualCluster = ( new HtmlTransformer() )->transform(
    '<style>.titlebar-dots{display:flex;gap:5px}.titlebar-dots span{width:10px;height:10px;border-radius:50%}.titlebar-dots span:nth-child(1){background:#ff5f57}.titlebar-dots span:nth-child(2){background:#ffbd2e}.titlebar-dots span:nth-child(3){background:#28ca41}</style><div class="titlebar-dots"><span></span><span></span><span></span></div>'
)->toArray();
$emptyVisualItems = $emptyVisualCluster['blocks'][0]['innerBlocks'] ?? array();
$emptyVisualCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyVisualCluster['assets'] ?? array()));
$assert(3 === count($emptyVisualItems), 'classless empty inline items in a decorative cluster remain native blocks');
$assert(! array_filter($emptyVisualItems, static fn (array $block): bool => 'core/spacer' !== ($block['blockName'] ?? '') || '10px' !== ($block['attrs']['height'] ?? '') || '10px' !== ($block['attrs']['width'] ?? '')), 'decorative cluster items use direct native spacer carriers with source dimensions');
$assert(str_contains($emptyVisualCss, 'blocks-engine-semantic-') && str_contains($emptyVisualCss, '{width:10px;height:10px;border-radius:50%}') && str_contains($emptyVisualCss, 'background:#ff5f57') && str_contains($emptyVisualCss, 'background:#ffbd2e') && str_contains($emptyVisualCss, 'background:#28ca41'), 'decorative cluster items preserve projected selectors, dimensions, and background paint through author CSS');
$assert(str_contains($emptyVisualCss, 'blocks-engine-css-owned-flow') && str_contains($emptyVisualCss, 'margin-block-start:revert'), 'decorative cluster neutralizes only the marked core group flow defaults');

$cssSizedInlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.album-cover{width:100%;max-width:380px;aspect-ratio:1;display:block;box-shadow:0 40px 80px rgba(0,0,0,.6)}</style><main><div class="album-card"><svg class="album-cover" viewBox="0 0 500 500" role="img" aria-label="Album cover"><rect width="500" height="500" fill="#111"/></svg></div></main>'
)->toArray();
$cssSizedInlineSvgArtworkMarkup = (string) ($cssSizedInlineSvgArtwork['serialized_blocks'] ?? '');
$cssSizedInlineSvgArtworkCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $cssSizedInlineSvgArtwork['assets'] ?? array()));
$assert(str_contains($cssSizedInlineSvgArtworkMarkup, 'wp-block-image') && str_contains($cssSizedInlineSvgArtworkMarkup, 'album-cover') && str_contains($cssSizedInlineSvgArtworkMarkup, 'be-inline-geometry-') && str_contains($cssSizedInlineSvgArtworkMarkup, 'blocks-engine-synthetic-image-figure'), 'CSS-sized inline SVG artwork preserves the media class on the native image wrapper');
$assert(! str_contains($cssSizedInlineSvgArtworkMarkup, 'is-resized album-cover'), 'CSS-sized inline SVG artwork does not add resized wrapper geometry over source CSS');
$assert(! str_contains($cssSizedInlineSvgArtworkMarkup, 'style="width:500px;height:500px"'), 'CSS-sized inline SVG artwork does not force intrinsic SVG dimensions over source CSS sizing');
$assert(str_contains($cssSizedInlineSvgArtworkCss, 'line-height:0') && str_contains($cssSizedInlineSvgArtworkCss, '>img{display:block;width:100%;max-width:380px;aspect-ratio:1;height:auto}'), 'explicit block SVG core/image carries metadata-skipped line-box geometry with its materialized image rules');

$artifactInlineSvg = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'website/index.html',
        'files'      => array(
            'website/index.html' => '<main><div><svg class="feature-icon" viewBox="0 0 48 48" aria-hidden="true"><rect width="48" height="48"/></svg><h3>Feature</h3></div></main>',
        ),
    )
)->toArray();
$artifactInlineSvgMarkup = (string) ($artifactInlineSvg['serialized_blocks'] ?? '');
$assert(str_contains($artifactInlineSvgMarkup, '<!-- wp:paragraph') && str_contains($artifactInlineSvgMarkup, 'assets/materialized-svg/'), 'source-relative materialized SVG remains a native RichText image object');
$assert(! str_contains($artifactInlineSvgMarkup, '<!-- wp:html'), 'source-relative materialized SVG does not fall back to core/html');

$largeCssSizedInlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.hero-cover{width:100%;max-width:380px;aspect-ratio:1;display:block}</style><main><svg class="hero-cover" viewBox="0 0 500 500" role="img" aria-label="Hero cover">' . str_repeat('<rect width="500" height="500" fill="#111"/>', 2000) . '</svg></main>'
)->toArray();
$largeCssSizedInlineSvgArtworkMarkup = (string) ($largeCssSizedInlineSvgArtwork['serialized_blocks'] ?? '');
$assert(str_contains($largeCssSizedInlineSvgArtworkMarkup, '<!-- wp:image'), 'large CSS-sized inline SVG artwork materializes as native image without a data URI budget');
$assert(! str_contains($largeCssSizedInlineSvgArtworkMarkup, '<svg class="hero-cover" viewBox="0 0 500 500" role="img" aria-label="Hero cover" width="500" height="500"'), 'large CSS-sized inline SVG artwork does not inject intrinsic SVG dimensions over source CSS sizing');

$percentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="100%" viewBox="0 0 620 380" role="img" aria-label="Responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$percentageWidthSvgMarkup = (string) ($percentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($percentageWidthSvgMarkup, 'style="width:100%;height:auto"') && ! str_contains($percentageWidthSvgMarkup, 'height:380px') && str_contains((string) ($percentageWidthSvg['assets'][0]['content'] ?? ''), 'viewBox="0 0 620 380"'), 'percentage-width inline SVG core/image matches the WordPress 7.0.4 width-only save shape');

$fractionalPercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width=".5%" viewBox="0 0 620 380" role="img" aria-label="Fractional responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$fractionalPercentageWidthSvgMarkup = (string) ($fractionalPercentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($fractionalPercentageWidthSvgMarkup, 'style="width:.5%;height:auto"') && ! str_contains($fractionalPercentageWidthSvgMarkup, 'height:380px'), 'fractional percentage-width inline SVG core/image uses the WordPress width-only save shape');

$signedPercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="+.5%" viewBox="0 0 620 380" role="img" aria-label="Signed responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$signedPercentageWidthSvgMarkup = (string) ($signedPercentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($signedPercentageWidthSvgMarkup, 'style="width:+.5%;height:auto"') && ! str_contains($signedPercentageWidthSvgMarkup, 'height:380px'), 'signed fractional percentage-width inline SVG core/image uses the WordPress width-only save shape');

$exponentPercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="1e2%" viewBox="0 0 620 380" role="img" aria-label="Exponent responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$exponentPercentageWidthSvgMarkup = (string) ($exponentPercentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($exponentPercentageWidthSvgMarkup, 'style="width:1e2%;height:auto"') && ! str_contains($exponentPercentageWidthSvgMarkup, 'height:380px'), 'exponent percentage-width inline SVG core/image uses the WordPress width-only save shape');

$negativePercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="-1%" viewBox="0 0 620 380" role="img" aria-label="Invalid negative responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$negativePercentageWidthSvgMarkup = (string) ($negativePercentageWidthSvg['serialized_blocks'] ?? '');
$assert(! str_contains($negativePercentageWidthSvgMarkup, 'width:-1%') && str_contains($negativePercentageWidthSvgMarkup, 'height:380px'), 'negative SVG percentage width is rejected as invalid non-negative SVG geometry');

$unlinkedWrappedImage = ( new HtmlTransformer() )->transform('<div class="image"><a><img src="testimonial.jpg" alt="Clients"></a><div class="caption"></div></div>')->toArray();
$unlinkedWrappedImageMarkup = (string) ($unlinkedWrappedImage['serialized_blocks'] ?? '');
$assert(str_contains($unlinkedWrappedImageMarkup, '<!-- wp:image') && str_contains($unlinkedWrappedImageMarkup, 'src="testimonial.jpg"'), 'image-only anchors without href preserve their image as a native block');

$imageCarrierButton = ( new HtmlTransformer() )->transform('<main><button class="gallery-trigger" type="button"><div class="gallery-frame"><media-image class="source-image"><img src="product.jpg" alt="Product"></media-image></div><svg aria-hidden="true"><path d="M0 0h1v1z"/></svg></button></main>')->toArray();
$imageCarrierButtonMarkup = (string) ($imageCarrierButton['serialized_blocks'] ?? '');
$assert(str_contains($imageCarrierButtonMarkup, '<!-- wp:image') && str_contains($imageCarrierButtonMarkup, 'src="product.jpg"') && str_contains($imageCarrierButtonMarkup, 'wp-block-group source-image') && ! str_contains($imageCarrierButtonMarkup, '/responsive-media'), 'an unlabeled image carrier control keeps its custom image host box around native media');
$assert(! str_contains($imageCarrierButtonMarkup, '<!-- wp:button'), 'an unlabeled image carrier control does not route media through core/button RichText');
$multiImageCarrierButton = ( new HtmlTransformer() )->transform('<main><button class="gallery-trigger" type="button"><media-image><img src="one.jpg" alt="Product"></media-image><media-image><img src="two.jpg" alt="Product"></media-image></button></main>')->toArray();
$multiImageCarrierButtonMarkup = (string) ($multiImageCarrierButton['serialized_blocks'] ?? '');
$assert(2 === substr_count($multiImageCarrierButtonMarkup, '<!-- wp:image') && str_contains($multiImageCarrierButtonMarkup, 'src="one.jpg"') && str_contains($multiImageCarrierButtonMarkup, 'src="two.jpg"') && ! str_contains($multiImageCarrierButtonMarkup, '/responsive-media'), 'an unlabeled multi-image gallery control exposes every hosted image as native media');
$assert(! str_contains($multiImageCarrierButtonMarkup, '<!-- wp:button'), 'an unlabeled multi-image gallery control does not flatten image alternatives into button RichText');

$paragraphSvgResult = ( new HtmlTransformer() )->transform(
    '<main><p class="social-link"><a class="social-link" href="#" aria-label="Follow"><svg viewBox="0 0 10 10" aria-hidden="true"><path d="M0 0h10v10H0z"></path></svg></a></p></main>'
)->toArray();
$paragraphSvgBlock = $paragraphSvgResult['blocks'][0] ?? array();
$paragraphSvgSerialized = (string) ($paragraphSvgResult['serialized_blocks'] ?? '');
$assert('core/paragraph' === ($paragraphSvgBlock['blockName'] ?? ''), 'paragraph content with a safe inline SVG remains a native RichText paragraph');
$assert(str_contains($paragraphSvgSerialized, '<!-- wp:paragraph'), 'paragraph inline SVG serializes as a native paragraph block');
$assert(str_contains($paragraphSvgSerialized, '<a class="social-link" href="#" aria-label="Follow"><img src="assets/materialized-svg/'), 'paragraph inline SVG materializes as a linked RichText image object with its source link identity');
$assert(! str_contains($paragraphSvgSerialized, '<svg'), 'paragraph inline SVG is not stored as unsupported SVG RichText markup');

$inlineFlexSvgResult = ( new HtmlTransformer() )->transform(
    '<style>.track{display:flex}.token{display:inline-flex;align-items:center;gap:8px}.token svg{width:18px;height:18px}</style><main><div class="track"><span class="token">Open Source <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"/></svg></span></div></main>'
)->toArray();
$inlineFlexSvgMarkup = (string) ($inlineFlexSvgResult['serialized_blocks'] ?? '');
$assert(! str_contains($inlineFlexSvgMarkup, 'wp-block-blocks-engine-author-layout') && str_contains($inlineFlexSvgMarkup, '<!-- wp:paragraph'), 'inline flex text and SVG retain valid native paragraph blocks');
$assert(str_contains($inlineFlexSvgMarkup, 'token') && str_contains($inlineFlexSvgMarkup, '<img src="assets/materialized-svg/'), 'inline flex text and its native SVG image retain source styling and materialized media');
$inlineFlexSvgCss = implode("\n", array_column($inlineFlexSvgResult['assets'] ?? array(), 'content'));
$assert(! str_contains($inlineFlexSvgMarkup, 'style="width:18px;height:18px"') && str_contains($inlineFlexSvgCss, 'width:18px;height:18px'), 'CSS-owned inline SVG geometry is carried by stylesheet rather than frozen inline');

$nestedControlSvg = ( new HtmlTransformer() )->transform('<style>.nested-control{display:flex;align-items:center;gap:14px;height:72px;border:6px solid #65625d;border-top-left-radius:36px;border-top-right-radius:36px;border-bottom-right-radius:36px;border-bottom-left-radius:36px}.nested-control>.nested-icon{width:36px;height:36px}.nested-control>.nested-icon>*{width:100%;height:100%}.nested-icon-source{width:77px;height:77px}</style><button class="nested-control"><span>WhatsApp</span><div class="nested-icon" data-source-visual-width="77" data-source-visual-height="77"><div class="nested-icon-source" data-source-visual-width="77" data-source-visual-height="77"><svg width="100%" height="100%" viewBox="0 0 77 77" aria-hidden="true"><path d="M0 0h77v77H0z"/></svg></div></div></button>')->toArray();
$nestedControlSvgMarkup = (string) ($nestedControlSvg['serialized_blocks'] ?? '');
$nestedControlSvgCss = implode("\n", array_column($nestedControlSvg['assets'] ?? array(), 'content'));
$assert(str_contains($nestedControlSvgMarkup, '<button type="button" class="wp-block-button__link') && str_contains($nestedControlSvgMarkup, '<img src="assets/materialized-svg/'), 'nested button artwork remains native button RichText media');
$assert(str_contains($nestedControlSvgMarkup, 'style="width:36px;height:36px"'), 'nested button artwork resolves percentage geometry through flattened wrappers');
$assert(str_contains($nestedControlSvgCss, '.wp-block-button{height:100%}') && str_contains($nestedControlSvgCss, 'height:100%!important'), 'fixed-height native button fills its projected intermediate wrapper');
$assert(str_contains($nestedControlSvgCss, 'border-top-left-radius:36px!important') && str_contains($nestedControlSvgCss, 'border-bottom-right-radius:36px!important'), 'native outline button preserves authored individual corner radii');
$assert('pass' === ($inlineFlexSvgResult['source_reports']['wp_block_validity']['status'] ?? ''), 'inline flex SVG paragraph remains editor-valid');

$flexIconRow = ( new HtmlTransformer() )->transform(
    '<main><div class="notice-row" style="display: flex; gap: 1rem;"><svg aria-hidden="true" viewBox="0 0 10 10"><circle cx="5" cy="5" r="5"></circle><path d="M2 5h6"></path></svg><div><strong>Venue address</strong><br>Asheville, NC</div></div></main>'
)->toArray();
$serializedFlexIconRow = (string) ($flexIconRow['serialized_blocks'] ?? '');
$assert(array() === ($flexIconRow['fallbacks'] ?? array()), 'decorative SVG flex rows and standalone line breaks do not emit unsupported fallback diagnostics');
$assert(str_contains($serializedFlexIconRow, 'notice-row'), 'decorative SVG flex rows preserve the CSS-addressable wrapper');
$assert(str_contains($serializedFlexIconRow, 'Venue address'), 'decorative SVG flex rows preserve adjacent text content');
$assert(str_contains($serializedFlexIconRow, 'Asheville, NC'), 'standalone line break siblings preserve following text content');
$assert(! str_contains($serializedFlexIconRow, '<!-- wp:columns'), 'decorative SVG flex rows are not misclassified as columns');

$safeInlineSvg = ( new HtmlTransformer() )->transform(
    '<main><section class="icon-row"><span class="icon"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M0 0h16v16H0z"></path></svg></span></section></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$safeInlineSvgSerialized = (string) ($safeInlineSvg['serialized_blocks'] ?? '');
$assert('success' === ($safeInlineSvg['status'] ?? ''), 'safe inline SVG does not trip strict fallback gates', (string) ($safeInlineSvg['status'] ?? ''));
$assert(array() === ($safeInlineSvg['fallbacks'] ?? array()), 'safe decorative inline SVG is consumed instead of recorded as fallback metadata');
$safeInlineSvgRow = $safeInlineSvg['blocks'][0] ?? array();
$safeInlineSvgIcon = $safeInlineSvgRow['innerBlocks'][0] ?? array();
$assert('core/group' === ($safeInlineSvgRow['blockName'] ?? '') && 'section' === ($safeInlineSvgRow['attrs']['tagName'] ?? '') && 'icon-row' === ($safeInlineSvgRow['attrs']['className'] ?? '') && 'core/group' === ($safeInlineSvgIcon['blockName'] ?? '') && in_array('icon', explode(' ', (string) ($safeInlineSvgIcon['attrs']['className'] ?? '')), true), 'decorative inline SVG preserves its CSS-addressable semantic wrapper chain as native Groups');
$assert('core/image' === ($safeInlineSvgIcon['innerBlocks'][0]['blockName'] ?? ''), 'icon-context decorative SVG is represented as native core/image, not dynamic core/icon');
$assert(str_contains($safeInlineSvgSerialized, '<!-- wp:image'), 'icon-context inline SVG is serialized through core/image');
$assert(str_contains($safeInlineSvgSerialized, 'assets/materialized-svg/'), 'decorative inline SVG uses a materialized SVG asset source');
$assert(! str_contains($safeInlineSvgSerialized, 'style="width:16px;height:16px"'), 'unsized decorative SVG does not turn its viewBox into used pixel dimensions');

$safeInlineSvgAsset = ( new HtmlTransformer() )->transform(
    '<svg role="img" aria-label="Status badge" viewBox="0 0 10 10"><title>Status badge</title><circle cx="5" cy="5" r="4"></circle></svg>'
)->toArray();
$safeInlineSvgAssetUrl = (string) ($safeInlineSvgAsset['blocks'][0]['attrs']['url'] ?? '');
$assert('core/image' === ($safeInlineSvgAsset['blocks'][0]['blockName'] ?? ''), 'simple accessible inline SVG is represented as native core/image, not dynamic core/icon');
$assert('Status badge' === ($safeInlineSvgAsset['blocks'][0]['attrs']['alt'] ?? ''), 'safe accessible inline SVG maps its accessible label to image alt text');
$assert(str_contains($safeInlineSvgAssetUrl, 'assets/materialized-svg/'), 'safe accessible inline SVG serializes a materialized SVG asset URL');
$assert(str_contains((string) ($safeInlineSvgAsset['assets'][0]['content'] ?? ''), 'viewBox="0 0 10 10"'), 'safe accessible inline SVG preserves its correct-case viewBox in the materialized SVG source');
$assert(1 === count(array_filter($safeInlineSvgAsset['assets'] ?? array(), static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? ''))), 'safe accessible inline SVG icon generates one image asset');

$exportedSvgMetadata = ( new HtmlTransformer() )->transform('<svg preserveAspectRatio="none" data-bbox="0 0 200 200" data-type="color" viewBox="0 0 200 200" role="presentation" aria-hidden="true"><g><path data-color="1" d="M200 100c0 55-45 100-100 100S0 155 0 100 45 0 100 0s100 45 100 100z"></path></g></svg>')->toArray();
$assert('core/image' === ($exportedSvgMetadata['blocks'][0]['blockName'] ?? '') && array() === ($exportedSvgMetadata['fallbacks'] ?? array()), 'passive exported SVG metadata and stretched artwork remain native image compatible');

$exportedSvgFilter = ( new HtmlTransformer() )->transform('<svg viewBox="0 0 40 40" focusable="false"><defs><filter id="shadow"><feGaussianBlur stdDeviation="2" result="blur"></feGaussianBlur><feOffset in="blur" x="1" y="1" result="offset"></feOffset><feColorMatrix in="offset" values="1 0 0 0 0 0 1 0 0 0 0 0 1 0 0 0 0 .5 0"></feColorMatrix></filter></defs><rect data-testid="shape" width="40" height="40" filter="url(#shadow)"></rect></svg>')->toArray();
$assert('core/image' === ($exportedSvgFilter['blocks'][0]['blockName'] ?? '') && array() === ($exportedSvgFilter['fallbacks'] ?? array()), 'passive exported SVG filter primitives materialize without raw HTML fallback');

$exportedSvgBoxVariables = ( new HtmlTransformer() )->transform('<div><svg viewBox="0 0 24 24" width="24" height="24" style="height:1em;min-height:calc(var(--nav-icon-width)*1px);min-width:calc(var(--nav-icon-width)*1px);width:1em"><path fill-rule="evenodd" d="M15 5 L16 6 L9 12 L16 18 L15 19 L8 12 Z"></path></svg></div>')->toArray();
$assert('core/image' === ($exportedSvgBoxVariables['blocks'][0]['blockName'] ?? '') && array() === ($exportedSvgBoxVariables['fallbacks'] ?? array()), 'passive SVG root box variables transfer to native image geometry without raw HTML fallback');

$unhyphenatedSvgPresentation = ( new HtmlTransformer() )->transform('<div class="variant-select-icon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="12" style="display:block"><path fillrule="evenodd" cliprule="evenodd" d="M0.439453 1.49825L1.56057 0.501709L9.00001 8.87108L16.4395 0.501709L17.5606 1.49825L9.00001 11.1289L0.439453 1.49825Z"></path></svg></div>')->toArray();
$unhyphenatedSvgHtmlCount = 0;
$walkUnhyphenatedSvg = static function (array $blocks) use (&$walkUnhyphenatedSvg, &$unhyphenatedSvgHtmlCount): void {
    foreach ( $blocks as $block ) {
        if ( 'core/html' === ($block['blockName'] ?? null) ) {
            $unhyphenatedSvgHtmlCount++;
        }
        $walkUnhyphenatedSvg($block['innerBlocks'] ?? array());
    }
};
$walkUnhyphenatedSvg($unhyphenatedSvgPresentation['blocks'] ?? array());
$assert(0 === $unhyphenatedSvgHtmlCount, 'HTML-serialized SVG fillrule/cliprule stay native instead of core/html');
$assert(array() === ($unhyphenatedSvgPresentation['fallbacks'] ?? array()), 'HTML-serialized SVG fillrule/cliprule emit no fallback diagnostic');

$exportedSvgPaintVariable = ( new HtmlTransformer() )->transform('<div><svg viewBox="0 0 24 24" style="fill:var(--icon-color)"><path d="M0 0h24v24H0z"></path></svg></div>')->toArray();
$assert('core/html' === ($exportedSvgPaintVariable['blocks'][0]['blockName'] ?? ''), 'SVG paint variables remain inline because an image document cannot inherit the source custom property');

$complexSvgAsset = ( new HtmlTransformer() )->transform(
    '<svg role="img" aria-label="Site illustration" viewBox="0 0 400 200"><title>Site illustration</title><path d="M0 0h400v200H0z"></path></svg>'
)->toArray();
$complexSvgContent = (string) ($complexSvgAsset['assets'][0]['content'] ?? '');
$assert('core/image' === ($complexSvgAsset['blocks'][0]['blockName'] ?? ''), 'large passive illustrative inline SVG is represented as native core/image');
$assert(1 === count(array_filter($complexSvgAsset['assets'] ?? array(), static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? ''))), 'inline illustrative SVG is externalized to one generated .svg image asset');
$assert(str_contains($complexSvgContent, '<svg') && str_contains($complexSvgContent, 'viewBox="0 0 400 200"'), 'inline illustrative SVG preserves its viewBox casing so it scales correctly');
$assert(str_contains($complexSvgContent, 'role="img"') && str_contains($complexSvgContent, 'aria-label="Site illustration"'), 'inline illustrative SVG preserves accessibility attributes');

$unsafeInlineSvg = ( new HtmlTransformer() )->transform('<main><svg onload="alert(1)"><path d="M0 0h1v1z"></path></svg></main>')->toArray();
$unsafeInlineSvgContent = (string) ($unsafeInlineSvg['blocks'][0]['attrs']['content'] ?? '');
$assert('core/html' === ($unsafeInlineSvg['blocks'][0]['blockName'] ?? ''), 'unsafe inline SVG is sanitized and preserved as a core/html block instead of being dropped');
$assert(array() === ($unsafeInlineSvg['fallbacks'] ?? array()), 'inline SVG with stripped unsafe parts keeps its artwork and emits no fallback diagnostic');
$assert(str_contains($unsafeInlineSvgContent, '<svg') && str_contains($unsafeInlineSvgContent, '<path'), 'sanitized inline SVG keeps its shape markup');
$assert(! str_contains($unsafeInlineSvgContent, 'onload'), 'sanitized inline SVG strips event-handler attributes while keeping the shapes');

$decoratedImageLink = ( new HtmlTransformer() )->transform(
    '<a href="/photo.jpg" class="lightbox"><img src="/photo.jpg" alt="Photo"><div class="overlay"></div><div class="overlay-inner"></div></a>'
)->toArray();
$assert('core/image' === ($decoratedImageLink['blocks'][0]['blockName'] ?? null) && true === ($decoratedImageLink['blocks'][0]['attrs']['lightbox']['enabled'] ?? false) && str_contains((string) ($decoratedImageLink['serialized_blocks'] ?? ''), 'photo.jpg'), 'an image-only lightbox with decorative overlay siblings lowers to native core/image lightbox');

$emptySvgPlaceholder = ( new HtmlTransformer() )->transform(
    '<main><div role="button" aria-label="Open gallery image"><svg class="zoom-mask" viewBox="0 0 10000 10000"></svg><img src="portrait.jpg" alt="Portrait"></div></main>'
)->toArray();
$assert(array() === ($emptySvgPlaceholder['fallbacks'] ?? array()), 'a structurally empty SVG placeholder does not emit fallback metadata');
$assert(str_contains((string) ($emptySvgPlaceholder['serialized_blocks'] ?? ''), 'portrait.jpg'), 'discarding an empty SVG placeholder preserves its independent image sibling');
$unsafeEmptySvg = ( new HtmlTransformer() )->transform('<main><svg onload="alert(1)"></svg></main>')->toArray();
$assert('html_unsafe_inline_svg' === ($unsafeEmptySvg['fallbacks'][0]['diagnostic_code'] ?? ''), 'an unsafe empty SVG retains its fallback diagnostic');

$assetMetadataOptions = array(
    'context' => array(
        'asset_metadata' => array(
            'assets/hero.jpg' => array(
                'id'  => 42,
                'url' => 'https://example.test/wp-content/uploads/hero.jpg',
            ),
            'media/root-hero.jpg' => array(
                'id'  => 43,
                'url' => 'https://example.test/wp-content/uploads/root-hero.jpg',
            ),
            'media/root-background.jpg' => array(
                'url' => 'https://example.test/wp-content/uploads/root-background.jpg',
            ),
        ),
    ),
);
$resolvedImage = ( new HtmlTransformer() )->transform('<main><img src="assets/hero.jpg" alt="Hero alt"></main>', $assetMetadataOptions)->toArray();
$resolvedImageAttrs = $resolvedImage['blocks'][0]['attrs'] ?? array();
$assert(42 === ($resolvedImageAttrs['id'] ?? null), 'HTML image transform applies resolved asset id from context metadata');
$assert('https://example.test/wp-content/uploads/hero.jpg' === ($resolvedImageAttrs['url'] ?? ''), 'HTML image transform applies resolved asset URL from context metadata');
$assert('Hero alt' === ($resolvedImageAttrs['alt'] ?? ''), 'HTML image transform preserves original alt text while resolving asset metadata');
$assert(str_contains((string) ($resolvedImage['serialized_blocks'] ?? ''), 'src="https://example.test/wp-content/uploads/hero.jpg"'), 'HTML image transform serializes resolved asset URL');
$assert(str_contains((string) ($resolvedImage['serialized_blocks'] ?? ''), 'class="wp-image-42"'), 'HTML image transform serializes resolved image id class');

$resolvedRootImage = ( new HtmlTransformer() )->transform('<main><img src="/media/root-hero.jpg?size=large#hero" srcset="/media/root-hero.jpg?size=small 480w, /media/root-hero.jpg?size=large 960w" alt="Root hero"></main>', $assetMetadataOptions)->toArray();
$resolvedRootImageAttrs = $resolvedRootImage['blocks'][0]['attrs'] ?? array();
$assert('custom/responsive-media' === ($resolvedRootImage['blocks'][0]['blockName'] ?? null), 'fallback metadata does not collapse an authored source family into core/image');
$assert(str_contains($resolvedRootImageAttrs['content'] ?? '', 'src="/media/root-hero.jpg?size=large#hero"'), 'responsive boundary preserves source identity and suffixes for asset reference binding');
$assert(str_contains($resolvedRootImageAttrs['content'] ?? '', 'srcset="/media/root-hero.jpg?size=small 480w, /media/root-hero.jpg?size=large 960w"'), 'responsive boundary preserves every source descriptor independently of fallback metadata');

$resolvedRootBackground = ( new HtmlTransformer() )->transform('<main><div style="width:640px;height:320px;background-image:url(/media/root-background.jpg?crop=wide#panel)"></div></main>', $assetMetadataOptions)->toArray();
$resolvedRootBackgroundMarkup = (string) ($resolvedRootBackground['serialized_blocks'] ?? '');
$assert(str_contains($resolvedRootBackgroundMarkup, 'src="https://example.test/wp-content/uploads/root-background.jpg?crop=wide#panel"'), 'metadata-backed extracted root-relative background preserves its authored query and fragment suffix');
$assert(str_contains($resolvedRootBackgroundMarkup, 'blocks-engine-background-image'), 'metadata-backed root-relative background remains an extracted editable image reference');

$linkedRuntimeImage = ( new HtmlTransformer() )->transform(
    '<main><a id="productHero" class="product-detail__main-image" href="/product"><img src="assets/product.jpg" alt="Product"></a></main>',
    array('runtime_dom_selectors' => array('#productHero', '.product-detail__main-image'))
)->toArray();
$linkedRuntimeImageSerialized = (string) ($linkedRuntimeImage['serialized_blocks'] ?? '');
$linkedRuntimeImageContent = (string) ($linkedRuntimeImage['blocks'][0]['attrs']['content'] ?? '');
$assert(str_contains($linkedRuntimeImageContent, 'id="productHero"'), 'linked image conversion preserves linked media anchor IDs for runtime selectors');
$assert(str_contains($linkedRuntimeImageContent, 'class="product-detail__main-image"'), 'linked image conversion preserves linked media classes for runtime selectors');

$bridgeImageBlocks = ( new FormatBridge() )->toBlocks('<main><img src="assets/hero.jpg" alt="Hero alt"></main>', 'html', $assetMetadataOptions);
$bridgeImageAttrs = $bridgeImageBlocks[0]['attrs'] ?? array();
$assert(42 === ($bridgeImageAttrs['id'] ?? null), 'FormatBridge HTML adapter applies resolved asset id from context metadata');
$assert('https://example.test/wp-content/uploads/hero.jpg' === ($bridgeImageAttrs['url'] ?? ''), 'FormatBridge HTML adapter applies resolved asset URL from context metadata');
$assert('Hero alt' === ($bridgeImageAttrs['alt'] ?? ''), 'FormatBridge HTML adapter preserves original alt text while resolving asset metadata');

$artifactInlineSvg = $compiler->compile(
    array(
        'schema'         => ArtifactCompiler::INPUT_SCHEMA,
        'generated_html' => '<svg role="img" aria-label="Inline logo" viewBox="0 0 12 12"><title>Inline logo</title><path d="M0 0h12v12H0z"></path></svg>',
    )
)->toArray();
$artifactInlineSvgAssets = $artifactInlineSvg['source_reports']['wordpress_site_plan']['assets'] ?? array();
$artifactInlineSvgImageAssets = array_values(array_filter($artifactInlineSvgAssets, static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? '')));
$assert('core/image' === ($artifactInlineSvg['blocks'][0]['blockName'] ?? ''), 'artifact safe passive inline SVG is represented as native core/image');
$assert(1 === count($artifactInlineSvgImageAssets), 'artifact safe inline SVG is externalized to one generated .svg image asset');
$assert(str_contains((string) ($artifactInlineSvgImageAssets[0]['content'] ?? ''), 'aria-label="Inline logo"'), 'artifact inline SVG asset preserves sanitized SVG content');
$assert('importer_owned' === ($artifactInlineSvgImageAssets[0]['source_role'] ?? '') && true === ($artifactInlineSvgImageAssets[0]['pipeline_sanitized'] ?? null), 'artifact materialization plan preserves generated SVG ownership and sanitization provenance');
$assert(str_contains((string) ($artifactInlineSvg['serialized_blocks'] ?? ''), 'assets/materialized-svg/'), 'artifact safe inline SVG serializes a materialized image URL');

$artifactNonEntryInlineSvg = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<main><h1>Home</h1></main>',
            'about.html' => '<main><svg role="img" aria-label="About icon" viewBox="0 0 8 8"><title>About icon</title><circle cx="4" cy="4" r="3"></circle></svg></main>',
        ),
    )
)->toArray();
$artifactNonEntryInlineSvgPage = $artifactNonEntryInlineSvg['source_reports']['wordpress_site_plan']['pages'][1] ?? array();
$artifactNonEntryInlineSvgAssets = $artifactNonEntryInlineSvg['source_reports']['wordpress_site_plan']['assets'] ?? array();
$artifactNonEntryInlineSvgImageAssets = array_values(array_filter($artifactNonEntryInlineSvgAssets, static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? '')));
$assert(str_contains((string) ($artifactNonEntryInlineSvgPage['canonical_block_markup'] ?? ''), '<!-- wp:image'), 'non-entry artifact simple icon SVG is represented as native core/image, not a dynamic core/icon');
$assert(str_contains((string) ($artifactNonEntryInlineSvgImageAssets[0]['content'] ?? ''), 'aria-label="About icon"') && str_contains((string) ($artifactNonEntryInlineSvgImageAssets[0]['content'] ?? ''), 'viewBox="0 0 8 8"'), 'non-entry artifact faithful SVG preserves its accessible label and correct-case viewBox in the generated asset');
$assert(1 === count(array_filter($artifactNonEntryInlineSvgAssets, static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? ''))), 'non-entry artifact simple icon SVG materializes one generated image asset');

fwrite(STDOUT, "media contract passed.\n");
