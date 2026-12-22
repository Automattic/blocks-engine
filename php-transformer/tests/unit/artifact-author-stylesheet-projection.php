<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityProbe;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$inlinePath = static fn(string $css): string => 'inline/' . hash('sha256', "style\0\0" . $css) . '.css';

$result = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><style>.red{color:red}</style><link rel="stylesheet" href="a.css"><style>.hero p{color:green}</style><link rel="stylesheet" href="b.css"><link rel="stylesheet" href="a.css"></head><body><a class="cta" href="/go" style="padding:1px;background:#000">Go</a><div class="hero"><p>Copy</p></div></body></html>' ),
        array( 'path' => 'a.css', 'kind' => 'css', 'content_base64' => base64_encode('a.cta:hover{padding:1rem}') ),
        array( 'path' => 'b.css', 'kind' => 'css', 'content' => '[href="/go"]{color:blue}' ),
        array( 'path' => 'a.occurrence-2.css', 'kind' => 'css', 'content' => '.authored-collision{color:purple}' ),
    ),
) )->toArray();

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};
$assets = $result['assets'] ?? array();
$assetPaths = array_column($assets, 'path');
$assetsByPath = array_column($assets, null, 'path');
$assert(1 === preg_match('#^assets/css/engine-support-before-author-[a-f0-9]{16}\.css$#', $assetPaths[0] ?? '')
    && array( $inlinePath('.red{color:red}'), 'a.css', $inlinePath('.hero p{color:green}'), 'b.css', 'a.occurrence-2.css' ) === array_slice($assetPaths, 1, 5)
    && 1 === preg_match('#^assets/css/engine-support-after-author-[a-f0-9]{16}\.css$#', $assetPaths[6] ?? ''), 'source stylesheet order is preserved around before- and after-author support assets, and a repeated identical link adds no second copy');
foreach ( $assets as $asset ) {
    $content = (string) ($asset['content'] ?? '');
    $hash = hash('sha256', $content);
    $assert(strlen($content) === ($asset['bytes'] ?? null) && $hash === ($asset['hash'] ?? null), 'rewritten asset bytes and hashes describe emitted content');
}
$planAssets = $result['source_reports']['wordpress_site_plan']['assets'] ?? array();
foreach ( $planAssets as $asset ) {
    $content = (string) ($asset['content'] ?? '');
    $hash = hash('sha256', $content);
    $assert(strlen($content) === ($asset['bytes'] ?? null) && $hash === ($asset['content_hash'] ?? null), 'canonical plan payload hashes describe rewritten content');
}
$assert(hash('sha256', base64_encode('a.cta:hover{padding:1rem}')) === ($assetsByPath['a.css']['source_hash'] ?? null) && ($assetsByPath['a.css']['hash'] ?? '') !== ($assetsByPath['a.css']['source_hash'] ?? ''), 'source hash retains linked pre-projection provenance');
$assert('text' === ($assetsByPath['a.css']['content_encoding'] ?? '') && ! isset($assetsByPath['a.css']['content_base64']), 'projected linked CSS invalidates the stale source payload encoding');
$assert(! str_contains((string) ($assetsByPath['a.css']['content'] ?? ''), 'a.cta:hover') && str_contains((string) ($assetsByPath['a.css']['content'] ?? ''), '> :where(.wp-block-button__link):not(be-t-0):hover'), 'linked button CSS is rewritten in place');
$assert(hash('sha256', '.hero p{color:green}') === ($assetsByPath[$inlinePath('.hero p{color:green}')]['source_hash'] ?? null) && ! str_contains((string) ($assetsByPath[$inlinePath('.hero p{color:green}')]['content'] ?? ''), '.hero p') && str_contains((string) ($assetsByPath[$inlinePath('.hero p{color:green}')]['content'] ?? ''), ':where(.blocks-engine-source-p-'), 'inline CSS is rewritten in place with original source provenance');
$assert(! isset($assetsByPath['a.occurrence-2-generated-1.css']) && '.authored-collision{color:purple}' === ($assetsByPath['a.occurrence-2.css']['content'] ?? ''), 'a repeated identical link materializes no alias while authored collision CSS remains a deterministic orphan asset');

// Conditions and repeated positions are instances of one resource. Authored
// paths that resemble retired alias names remain unrelated resource inventory.
$mediaVariant = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="a.css"><link rel="stylesheet" href="a.css" media="print"><link rel="stylesheet" href="a.css"></head><body><p class="copy">Copy</p></body></html>' ),
        array( 'path' => 'a.css', 'kind' => 'css', 'content' => '.copy{color:red}' ),
        array( 'path' => 'a.occurrence-2.css', 'kind' => 'css', 'content' => '.authored-collision{color:purple}' ),
    ),
) )->toArray();
$mediaVariantPaths = array_column($mediaVariant['assets'] ?? array(), 'path');
$mediaVariantAssets = array_column($mediaVariant['assets'] ?? array(), null, 'path');
$mediaVariantPlanAssets = array_column($mediaVariant['source_reports']['wordpress_site_plan']['assets'] ?? array(), null, 'source_path');
$assert(
    in_array('a.css', $mediaVariantPaths, true)
        && 0 === count(array_filter($mediaVariantPaths, static fn (string $path): bool => str_contains($path, 'occurrence-2-generated')))
        && array('', 'print', '') === array_column($mediaVariantPlanAssets['a.css']['stylesheet_instances'] ?? array(), 'media')
        && '.authored-collision{color:purple}' === ($mediaVariantAssets['a.occurrence-2.css']['content'] ?? null),
    'three ordered link instances retain their conditions and one CSS resource without allocating URI aliases or touching authored collision files'
);

$runtimeReveal = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => <<<'HTML'
<style>
  [data-reveal] { opacity:0; transform:translateY(20px) }
  [data-reveal].in-view { opacity:1; transform:translateY(0) }
</style>
<main><section id="story" data-reveal><p>Story</p></section><section data-reveal><p>Menu</p></section></main>
<script>const revealEls = document.querySelectorAll('[data-reveal]'); const observer = new IntersectionObserver(function (entries) { entries.forEach(function (entry) { if (entry.isIntersecting) { entry.target.classList.add('in-view'); observer.unobserve(entry.target); } }); }); revealEls.forEach(function (el) { observer.observe(el); });</script>
HTML ),
) ) )->toArray();
$runtimeRevealMarkup = (string) ($runtimeReveal['serialized_blocks'] ?? '');
$runtimeRevealAssets = $runtimeReveal['assets'] ?? array();
$runtimeRevealCss = implode("\n", array_column(array_filter($runtimeRevealAssets, static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$runtimeRevealJs = implode("\n", array_column(array_filter($runtimeRevealAssets, static fn (array $asset): bool => in_array($asset['kind'] ?? '', array('js', 'mjs'), true)), 'content'));
preg_match_all('/blocks-engine-attribute-[a-f0-9]+-\d+/', $runtimeRevealMarkup, $runtimeRevealMarkerMatches);
$runtimeRevealMarkers = array_keys(array_fill_keys($runtimeRevealMarkerMatches[0] ?? array(), true));
$assert(2 === count($runtimeRevealMarkers) && ! str_contains($runtimeRevealMarkup, 'wp:html'), 'inline presentation runtime targets remain separate editable native blocks with deterministic identities');
// Expand serialization-only marker lists before checking each target's arms.
$runtimeRevealExpandedCss = (new \Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer())->transform($runtimeRevealCss, static fn(string $selector): string => \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorListCompactor::expand($selector));
$assert(! str_contains($runtimeRevealCss, '[data-reveal]') && array() === array_filter($runtimeRevealMarkers, static fn (string $marker): bool => ! str_contains($runtimeRevealExpandedCss, ':where(.' . $marker . ')') || ! str_contains($runtimeRevealExpandedCss, ':where(.' . $marker . '):not(.be-c-') || ! str_contains($runtimeRevealExpandedCss, '.in-view')), 'initial and runtime-mutated author selectors project onto every editable runtime target');
$assert(array() === array_filter($runtimeRevealMarkers, static fn (string $marker): bool => str_contains($runtimeRevealCss, ':root .' . $marker . '{opacity:1!important')), 'retained presentation runtimes keep their authored closed state instead of receiving inert-content visibility repairs');
$assert(! str_contains($runtimeRevealJs, '[data-reveal]') && array() === array_filter($runtimeRevealMarkers, static fn (string $marker): bool => ! str_contains($runtimeRevealJs, '.' . $marker)), 'materialized inline script queries the same projected identities as author CSS');

$restaurantRuntime = ( new ArtifactCompiler() )->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => file_get_contents(dirname(__DIR__, 2) . '/../fixtures/websites/14-restaurant/index.html')),
)))->toArray();
$restaurantRuntimeJs = implode("\n", array_column(array_filter($restaurantRuntime['assets'] ?? array(), static fn (array $asset): bool => in_array($asset['kind'] ?? '', array('js', 'mjs'), true)), 'content'));
$restaurantIslandPackage = json_encode($restaurantRuntime['source_reports']['runtime_island_package'] ?? array());
$assert(str_contains($restaurantRuntimeJs, "document.getElementById('nav-toggle') || document.createElement('div')") && str_contains($restaurantRuntimeJs, "document.getElementById('nav-links') || document.createElement('div')"), 'mixed runtime scripts use inert targets for superseded controls so retained presentation behavior can continue');
$assert(is_string($restaurantIslandPackage) && ! str_contains($restaurantIslandPackage, '[data-reveal]') && str_contains($restaurantIslandPackage, 'blocks-engine-attribute-') && str_contains($restaurantIslandPackage, "document.createElement('div')"), 'companion runtime packages carry the same projected script as the theme asset');
$assert('pass' === ($runtimeReveal['source_reports']['runtime_dependency_parity']['status'] ?? ''), 'runtime dependency parity validates the projected inline script against materialized block markup');

// Content-box restatements are support CSS: they are emitted in the
// after-author engine-support stylesheet, with the projected selector and
// conditions, and the projected author rule no longer carries them.
$afterAuthorSupportCss = static fn (array $result): string => implode("\n", array_map(
    static fn (array $asset): string => (string) ($asset['content'] ?? ''),
    array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? ''))
));
$contentBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.cascade-stack{display:block;width:640px;padding:48px;background:#fff;border:2px solid #18231d}</style><div class="cascade-stack"><p>Copy</p></div>' ),
) ) )->toArray();
$contentBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $contentBox['assets'] ?? array()));
$assert(str_contains($contentBoxCss, '.cascade-stack{display:block;width:640px;padding:48px;background:#fff;border:2px solid #18231d}'), 'the projected author rule keeps its authored declarations');
$assert(str_contains($afterAuthorSupportCss($contentBox), '.cascade-stack{box-sizing:content-box}'), 'definite source width plus box chrome retains the initial content-box model against the WordPress block reset');

$borderBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>*,*::before,*::after{box-sizing:border-box}.cascade-stack{display:block;width:640px;padding:48px;border:2px solid #18231d}</style><div class="cascade-stack"><p>Copy</p></div>' ),
) ) )->toArray();
$borderBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $borderBox['assets'] ?? array()));
$assert(! str_contains($borderBoxCss, '.cascade-stack{display:block;width:640px;padding:48px;border:2px solid #18231d;box-sizing:content-box}'), 'an authored border-box reset remains authoritative');

$inheritedBorderBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>html{box-sizing:border-box}*,*::before,*::after{box-sizing:inherit}.cascade-stack{display:block;width:640px;padding:48px;border:2px solid #18231d}</style><div class="cascade-stack"><p>Copy</p></div>' ),
) ) )->toArray();
$inheritedBorderBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $inheritedBorderBox['assets'] ?? array()));
$assert(! str_contains($inheritedBorderBoxCss, '.cascade-stack{display:block;width:640px;padding:48px;border:2px solid #18231d;box-sizing:content-box}'), 'an inherited universal border-box reset remains authoritative');

$rounded = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.dot{width:10px;height:10px;border-radius:50%;background:#ff5f57}</style><span class="dot"></span>' ),
) ) )->toArray();
$roundedCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $rounded['assets'] ?? array()));
$assert(! str_contains($roundedCss, 'box-sizing:content-box'), 'border radius alone is not box chrome and does not alter source sizing');

// A band sized by `height` with bottom padding is 35px shorter under the WordPress
// border-box reset, and everything below it moves up. Height is a definite size
// just like width.
$contentBoxHeight = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.band{display:block;height:245px;padding-right:35px;padding-bottom:35px;overflow:hidden;background:#9b9}</style><div class="band"><p>Copy</p></div>' ),
) ) )->toArray();
$contentBoxHeightCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $contentBoxHeight['assets'] ?? array()));
$assert(str_contains($contentBoxHeightCss, '.band{display:block;height:245px;padding-right:35px;padding-bottom:35px;overflow:hidden;background:#9b9}'), 'the projected height rule keeps its authored declarations');
$assert(str_contains($afterAuthorSupportCss($contentBoxHeight), '.band{box-sizing:content-box}'), 'definite source height plus box chrome retains the initial content-box model against the WordPress block reset');

// One rule sizes a component and another pads it. The source box is the
// content height plus both paddings; the paddings' negative margins cancel in
// flow, so the WordPress border-box reset would shrink the parent by both.
$splitRuleBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.frame{padding:40px 0;margin:-40px 0;overflow:hidden}#strip{height:300px}.lead{padding:12px}</style><section><div id="strip" class="frame"><p>Copy</p></div><div class="frame lead"><p>Auto</p></div></section>' ),
) ) )->toArray();
$splitRuleBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $splitRuleBox['assets'] ?? array()));
$splitRuleBoxSupport = $afterAuthorSupportCss($splitRuleBox);
$assert(str_contains($splitRuleBoxSupport, '.frame{box-sizing:content-box}'), 'a shared padding rule restates content-box when the cascade also sizes a matched element');
$assert(str_contains($splitRuleBoxSupport, '#strip{box-sizing:content-box}'), 'an id sizing rule restates content-box when the cascade also pads the element');
$assert(! str_contains($splitRuleBoxSupport, '.lead{box-sizing:content-box}'), 'padding on an auto-sized element keeps the WordPress box model');

// The same split cascade inside runtime-gated stylesheets: neither half reaches
// the unconditional cascade, so each rule resolves the other within its own
// condition domain.
$gatedSplitRuleBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><style media="not all">.frame{padding:40px 0;margin:-40px 0;overflow:hidden}</style><style media="not all">#strip{height:300px;display:block}</style><style>.lead{height:120px}</style></head><body><section><div id="strip" class="frame"><p>Copy</p></div><div class="lead"><p>Auto</p></div></section></body></html>' ),
) ) )->toArray();
$gatedSplitRuleBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $gatedSplitRuleBox['assets'] ?? array()));
$gatedSplitRuleBoxSupport = $afterAuthorSupportCss($gatedSplitRuleBox);
$assert(str_contains($gatedSplitRuleBoxSupport, '@media not all{.frame{box-sizing:content-box}}'), 'a gated padding rule restates content-box, under its stylesheet media, when a rule in the same condition domain sizes the element');
$assert(str_contains($gatedSplitRuleBoxSupport, '@media not all{#strip{box-sizing:content-box}}'), 'a gated sizing rule restates content-box, under its stylesheet media, when a rule in the same condition domain pads the element');
$assert(! str_contains($gatedSplitRuleBoxSupport, '.lead{box-sizing:content-box}'), 'an unconditional sizing rule ignores chrome that only a gated stylesheet declares on other elements');

// A component class that opts its own element into border-box keeps that box
// model when an id rule sizes it, gated or not.
foreach ( array( '', ' media="not all"' ) as $media ) {
    $classBorderBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><style' . $media . '>.rule{box-sizing:border-box;border-top:2px solid #333;height:0}</style><style' . $media . '>#divider{width:31px;height:5px}</style></head><body><section><div id="divider" class="rule"></div></section></body></html>' ),
    ) ) )->toArray();
    $classBorderBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $classBorderBox['assets'] ?? array()));
    $assert(str_contains($classBorderBoxCss, '{width:31px;height:5px}') && ! str_contains($classBorderBoxCss, 'box-sizing:content-box'), 'an element a class rule sets to border-box keeps border-box under a split size rule' . $media);
}

$splitRuleBorderBox = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>*{box-sizing:border-box}.frame{padding:40px 0;margin:-40px 0;overflow:hidden}#strip{height:300px}</style><section><div id="strip" class="frame"><p>Copy</p></div></section>' ),
) ) )->toArray();
$splitRuleBorderBoxCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $splitRuleBorderBox['assets'] ?? array()));
$assert(! str_contains($splitRuleBorderBoxCss, 'box-sizing:content-box'), 'a split size and padding cascade under an authored border-box reset stays border-box');

$heightOnly = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.band{display:block;height:245px;overflow:hidden;background:#9b9}</style><div class="band"><p>Copy</p></div>' ),
) ) )->toArray();
$heightOnlyCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $heightOnly['assets'] ?? array()));
$assert(! str_contains($heightOnlyCss, 'box-sizing:content-box'), 'a definite height without box chrome does not alter source sizing');

$projectedPinnedLayer = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>#projected-pinned-layer{position:fixed;top:0}</style><link rel="stylesheet" href="site.css"><main><div class="data-blocks-engine-capture-mobile-document"><div id="projected-pinned-layer">Header</div><div id="projected-mobile-pinned-layer">Mobile header</div></div></main>' ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => '@media (max-width:700px){:where(.data-blocks-engine-capture-mobile-document) #projected-mobile-pinned-layer{position:fixed;top:0}}' ),
    ),
) )->toArray();
$projectedPinnedAssets = $projectedPinnedLayer['assets'] ?? array();
$projectedPinnedAuthorIndex = array_search('site.css', array_column($projectedPinnedAssets, 'path'), true);
$projectedPinnedSupportIndex = null;
foreach ($projectedPinnedAssets as $index => $asset) {
    if ('engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? '')) {
        $projectedPinnedSupportIndex = $index;
        break;
    }
}
$projectedPinnedSupport = implode("\n", array_column(array_filter($projectedPinnedAssets, static fn(array $asset): bool => 'engine-support' === ($asset['source'] ?? '') && 'after-author' === ($asset['stylesheet_placement'] ?? '')), 'content'));
$assert(is_int($projectedPinnedAuthorIndex) && is_int($projectedPinnedSupportIndex) && $projectedPinnedAuthorIndex < $projectedPinnedSupportIndex, 'projected linked stylesheet loads before its post-author admin-bar support asset');
$assert(str_contains($projectedPinnedSupport, 'body.admin-bar #projected-pinned-layer{top:calc((0px) + var(--wp-admin--admin-bar--height, 32px))!important}') && str_contains($projectedPinnedSupport, '@media (max-width:700px){body.admin-bar :where(.data-blocks-engine-capture-mobile-document) #projected-mobile-pinned-layer{top:calc((0px) + var(--wp-admin--admin-bar--height, 32px))!important}' . "\n" . '@media screen and (max-width: 600px){body.admin-bar :where(.data-blocks-engine-capture-mobile-document) #projected-mobile-pinned-layer{top:0!important}}}'), 'projected inline fixed runtime selector and nested linked mobile selector receive admin-bar offsets, with the reset kept in the linked rule scope');
$projectedPinnedCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $projectedPinnedAssets));
$projectedPinnedDocument = new DOMDocument();
$projectedPinnedDocument->loadHTML('<html><body class="admin-bar"><div id="projected-pinned-layer">Header</div></body></html>');
$projectedPinnedElement = $projectedPinnedDocument->getElementById('projected-pinned-layer');
$projectedPinnedTop = $projectedPinnedElement instanceof DOMElement
    ? (new StaticCssCascade($projectedPinnedDocument, $projectedPinnedCss))->resolve($projectedPinnedElement, array('top'), array())['top'] ?? ''
    : '';
$assert('calc((0px) + 32px)' === $projectedPinnedTop, 'authenticated desktop cascade resolves the projected pinned layer top through post-author support CSS');

$richText = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="a.css"><link rel="stylesheet" href="b.css"></head><body><p><span class="quote-mark">&quot;</span>Testimonial</p></body></html>' ),
        array( 'path' => 'a.css', 'kind' => 'css', 'content' => '.quote-mark{color:#e8a020}' ),
        array( 'path' => 'b.css', 'kind' => 'css', 'content' => 'p{margin:0}' ),
    ),
) )->toArray();
$richTextAssets = $richText['assets'] ?? array();
$assert('engine-support' === ($richTextAssets[0]['source'] ?? '') && 'before-author' === ($richTextAssets[0]['stylesheet_placement'] ?? '') && str_starts_with((string) ($richTextAssets[0]['content'] ?? ''), 'html mark:where([style*="--blocks-engine-richtext-marker:"]){background-color:transparent;color:inherit}') && str_contains((string) ($richTextAssets[1]['content'] ?? ''), '{color:#e8a020}') && ! str_contains((string) ($richTextAssets[1]['content'] ?? ''), 'background-color:transparent;color:inherit'), 'artifact projection emits one marker-reset support asset before the first projected author stylesheet');

$importedFont = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="style.css"></head><body><p><span class="accent">Text</span></p></body></html>' ),
    array( 'path' => 'style.css', 'kind' => 'css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter");.accent{color:red}' ),
) ) )->toArray();
$importedFontAssets = array_column($importedFont['assets'] ?? array(), null, 'path');
$importedFontCss = (string) ($importedFontAssets['style.css']['content'] ?? '');
$assert(str_starts_with($importedFontCss, '@import url("https://fonts.googleapis.com/css2?family=Inter");') && ! str_contains($importedFontCss, 'html mark:where([style*="--blocks-engine-richtext-marker:"])') && 'before-author' === ($importedFont['assets'][0]['stylesheet_placement'] ?? '') && 'style.css' === ($importedFont['assets'][1]['path'] ?? ''), 'author stylesheet imports retain their leading preamble while marker support loads from a preceding asset');

$inlineLayoutLeaves = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="layout.css"><div class="artifact-card"><span class="card-label">Input</span><strong>index.html</strong><span class="card-label">styles.css</span><span class="card-label">assets/</span></div><p>Ordinary <strong>prose</strong> and <span>inline text</span>.</p>' ),
    array( 'path' => 'layout.css', 'kind' => 'css', 'content' => '.artifact-card{display:grid;grid-template-columns:1fr auto}.artifact-card > strong{display:block;margin:12px 0 4.8px}.artifact-card .card-label{display:block;grid-column:1 / -1;color:#6040cc;margin:2px 0}' ),
) ) )->toArray();
$inlineLayoutMarkup = (string) ($inlineLayoutLeaves['serialized_blocks'] ?? '');
$inlineLayoutCss = implode("\n", array_column(array_filter($inlineLayoutLeaves['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$inlineLayoutBlocks = $inlineLayoutLeaves['blocks'] ?? array();
$assert(2 === count($inlineLayoutBlocks) && 'core/group' === ($inlineLayoutBlocks[0]['blockName'] ?? '') && 4 === count($inlineLayoutBlocks[0]['innerBlocks'] ?? array()) && ! array_filter($inlineLayoutBlocks[0]['innerBlocks'] ?? array(), static fn (array $block): bool => 'core/paragraph' !== ($block['blockName'] ?? '')), 'external card layout retains standalone semantic leaves in core Group and Paragraph blocks');
$assert(str_contains($inlineLayoutMarkup, 'artifact-card blocks-engine-css-owned-layout blocks-engine-css-owned-grid') && str_contains($inlineLayoutMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>index.html</strong></p>') && 3 === preg_match_all('/<p class="[^"]*\bcard-label blocks-engine-synthetic-paragraph blocks-engine-semantic-[^"]*"[^>]*>(?:Input|styles\.css|assets\/)<\/p>/', $inlineLayoutMarkup) && ! str_contains($inlineLayoutMarkup, 'blocks-engine/author-layout') && ! str_contains($inlineLayoutMarkup, 'wp:html'), 'card saves CSS-owned parent and real source leaves as core paragraphs (text spans as their own paragraphs, the strong in a neutral carrier) without custom or HTML blocks');
$assert(str_contains($inlineLayoutCss, '.artifact-card > p.blocks-engine-inline-layout-carrier > strong{display:block}') && preg_match('/\.artifact-card > p\.blocks-engine-inline-layout-carrier > strong:not\(\.be-c-[^)]+\)\{margin:12px 0 4\.8px\}/', $inlineLayoutCss) === 1 && preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{]*\{display:block;grid-column:1 \/ -1;color:#6040cc\}/', $inlineLayoutCss) === 1 && preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)(?::not\([^)]+\))*:not\(\.be-c-[^)]+\)\{margin:2px 0\}/', $inlineLayoutCss) === 1 && str_contains($inlineLayoutCss, ":where(p.blocks-engine-inline-layout-carrier){display:contents}\n:where(p.blocks-engine-inline-layout-carrier:not([style*=margin])){margin:0!important}\n:where(p.blocks-engine-inline-layout-carrier:not([style*=padding])){padding:0!important}") && str_contains($inlineLayoutCss, ':root :where(.blocks-engine-css-owned-layout)>.block-editor-inner-blocks>.block-editor-block-list__layout{display:contents}') && str_contains($inlineLayoutCss, ':root :where(.blocks-engine-css-owned-grid)>:where(:not(h1,h2,h3,h4,h5,h6)){margin-block-start:0;margin-block-end:0}'), 'carrier projection preserves direct grid items through Gutenberg editor wrappers, reset-resistant descendant margins, and authored order');
$inlineLayoutValidity = ( new HtmlTransformer() )->transform('<style>.artifact-card{display:grid;grid-template-columns:1fr auto}.artifact-card > strong{display:block;margin:12px 0 4.8px}.artifact-card .card-label{display:block;grid-column:1 / -1;color:#6040cc;margin:2px 0}</style><div class="artifact-card"><span class="card-label">Input</span><strong>index.html</strong><span class="card-label">styles.css</span><span class="card-label">assets/</span></div><p>Ordinary <strong>prose</strong> and <span>inline text</span>.</p>')->toArray();
$assert(5 === substr_count($inlineLayoutMarkup, '<!-- wp:paragraph') && str_contains($inlineLayoutMarkup, '<p>Ordinary <strong>prose</strong> and <span>inline text</span>.</p>') && 'pass' === ($inlineLayoutValidity['source_reports']['wp_block_validity']['status'] ?? ''), 'ordinary prose inline semantics remain one valid RichText paragraph');

$standaloneFallback = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="layout.css"><div class="card-grid"><div class="fallback-card"><strong>index.html</strong></div></div><p>Ordinary <strong>prose</strong> and <span>inline text</span>.</p>' ),
    array( 'path' => 'layout.css', 'kind' => 'css', 'content' => '.card-grid{display:grid}.fallback-card > strong{display:block;margin:12px 0 4.8px}' ),
) ) )->toArray();
$standaloneFallbackMarkup = (string) ($standaloneFallback['serialized_blocks'] ?? '');
$standaloneFallbackCss = implode("\n", array_column(array_filter($standaloneFallback['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$standaloneFallbackValidity = ( new HtmlTransformer() )->transform('<style>.card-grid{display:grid}.fallback-card > strong{display:block;margin:12px 0 4.8px}</style><div class="card-grid"><div class="fallback-card"><strong>index.html</strong></div></div><p>Ordinary <strong>prose</strong> and <span>inline text</span>.</p>')->toArray();
$assert(str_contains($standaloneFallbackMarkup, '<div class="wp-block-group fallback-card blocks-engine-css-owned-layout"><!-- wp:paragraph {"className":"blocks-engine-inline-layout-carrier"') && str_contains($standaloneFallbackMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>index.html</strong></p>') && ! str_contains($standaloneFallbackMarkup, '<p class="fallback-card"') && ! str_contains($standaloneFallbackMarkup, 'wp:html'), 'ordinary fallback cards retain CSS-owned group behavior and their direct standalone strong in a core paragraph carrier when only a grandparent establishes grid');
$assert(str_contains($standaloneFallbackCss, '.fallback-card > p.blocks-engine-inline-layout-carrier > strong{display:block}') && preg_match('/\.fallback-card > p\.blocks-engine-inline-layout-carrier > strong:not\(\.be-c-[^)]+\)\{margin:12px 0 4\.8px\}/', $standaloneFallbackCss) === 1 && str_contains($standaloneFallbackCss, ":where(p.blocks-engine-inline-layout-carrier){display:contents}\n:where(p.blocks-engine-inline-layout-carrier:not([style*=margin])){margin:0!important}\n:where(p.blocks-engine-inline-layout-carrier:not([style*=padding])){padding:0!important}") && str_contains($standaloneFallbackMarkup, '<p>Ordinary <strong>prose</strong> and <span>inline text</span>.</p>') && 'pass' === ($standaloneFallbackValidity['source_reports']['wp_block_validity']['status'] ?? ''), 'standalone fallback carrier preserves authored reset-resistant block margins while ordinary prose remains valid native RichText');

$standaloneAnchorCarriers = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="layout.css"><a class="flex-link" href="/flex">Flex link</a><a class="grid-link" href="/grid">Grid link</a><a class="standalone-link" href="/standalone">Standalone link</a><a class="standalone-link explicit-none" href="/none">Explicit none</a><div class="suppressed"><a class="standalone-link" href="/context">Context none</a></div><footer><a class="standalone-link" href="/top">Footer underline</a><a class="standalone-link" href="/footer">Footer none</a></footer><p>Normal <a href="/prose">prose link</a>.</p>' ),
    array( 'path' => 'layout.css', 'kind' => 'css', 'content' => '.flex-link{display:flex}.grid-link{display:grid}.standalone-link{display:block}.explicit-none{text-decoration:none}.suppressed>a:not(.button){text-decoration:none}footer>a:last-child{text-decoration-line:none}' ),
) ) )->toArray();
$standaloneAnchorMarkup = (string) ($standaloneAnchorCarriers['serialized_blocks'] ?? '');
$standaloneAnchorCss = implode("\n", array_column(array_filter($standaloneAnchorCarriers['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$standaloneAnchorCandidate = StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($standaloneAnchorMarkup);
$standaloneAnchorProbes = ( new StaticStyleParityProbe() )->extract($standaloneAnchorCandidate, $standaloneAnchorCss)['probes'] ?? array();
$standaloneAnchorDecorations = array();
foreach ( $standaloneAnchorProbes as $probe ) {
    if ( 'a' === ($probe['tag'] ?? '') ) {
        $standaloneAnchorDecorations[(string) ($probe['text'] ?? '')] = (string) ($probe['style']['text-decoration'] ?? '');
    }
}
$standaloneAnchorValidity = ( new HtmlTransformer() )->transform('<style>.flex-link{display:flex}.grid-link{display:grid}.standalone-link{display:block}.explicit-none{text-decoration:none}.suppressed>a:not(.button){text-decoration:none}footer>a:last-child{text-decoration-line:none}</style><a class="flex-link" href="/flex">Flex link</a><a class="grid-link" href="/grid">Grid link</a><a class="standalone-link" href="/standalone">Standalone link</a><a class="standalone-link explicit-none" href="/none">Explicit none</a><div class="suppressed"><a class="standalone-link" href="/context">Context none</a></div><footer><a class="standalone-link" href="/top">Footer underline</a><a class="standalone-link" href="/footer">Footer none</a></footer><p>Normal <a href="/prose">prose link</a>.</p>')->toArray();
$assert(7 === substr_count($standaloneAnchorMarkup, '<p class=') && str_contains($standaloneAnchorMarkup, '<p>Normal <a href="/prose">prose link</a>.</p>') && ! str_contains($standaloneAnchorMarkup, 'wp:html'), 'direct flex, grid, and standalone anchors retain native editable links in synthetic paragraph carriers without changing normal prose links or using HTML fallback');
$assert(str_contains($standaloneAnchorCss, ':where(p.blocks-engine-synthetic-paragraph)>a{text-decoration:underline}') && str_contains($standaloneAnchorCss, ':where(p.blocks-engine-synthetic-paragraph.blocks-engine-synthetic-anchor-undecorated)>a{text-decoration:none}') && 6 === substr_count($standaloneAnchorMarkup, 'blocks-engine-synthetic-anchor-undecorated') && 'none' === ($standaloneAnchorDecorations['Explicit none'] ?? '') && 'pass' === ($standaloneAnchorValidity['source_reports']['wp_block_validity']['status'] ?? ''), 'source-resolved explicit, direct-child :not(), and :last-child text-decoration suppressions survive synthetic carriers while default underline anchors remain covered by the baseline rule');

// A Tailwind Preflight-style `a{text-decoration:inherit}` reset resolves to
// `none` on a plain, undeclared ancestor: the inherited chain must be walked
// to find that resolution, not just the anchor's own declaration (#4 of the
// harrykahanhai.lovable.app regressions). An ancestor that itself declares
// `underline` must keep the same inherited anchor underlined, so the walk
// does not turn every reset anchor into an undecorated one. `text-decoration`
// is not a cascade-inheritable property for the static parity probe (it isn't
// one in real CSS either — only the explicit `inherit` keyword propagates it),
// so this asserts directly on the marker class the engine emits rather than on
// a probed computed value.
$inheritedAnchorCarriers = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="reset.css"><div class="plain-wrap"><a class="reset-link" href="/reset">Reset link</a></div><div class="underline-wrap"><a class="reset-link" href="/underline">Underline link</a></div>' ),
    array( 'path' => 'reset.css', 'kind' => 'css', 'content' => 'a{text-decoration:inherit}.underline-wrap{text-decoration:underline}' ),
) ) )->toArray();
$inheritedAnchorMarkup = (string) ($inheritedAnchorCarriers['serialized_blocks'] ?? '');
$inheritedAnchorValidity = ( new HtmlTransformer() )->transform('<style>a{text-decoration:inherit}.underline-wrap{text-decoration:underline}</style><div class="plain-wrap"><a class="reset-link" href="/reset">Reset link</a></div><div class="underline-wrap"><a class="reset-link" href="/underline">Underline link</a></div>')->toArray();
$assert(2 === substr_count($inheritedAnchorMarkup, 'blocks-engine-synthetic-anchor-undecorated')
    && str_contains($inheritedAnchorMarkup, '<p class="blocks-engine-synthetic-paragraph blocks-engine-synthetic-anchor-undecorated" style="text-decoration:inherit"><a class="reset-link" href="/reset">Reset link</a></p>')
    && str_contains($inheritedAnchorMarkup, '<p class="blocks-engine-synthetic-paragraph" style="text-decoration:inherit"><a class="reset-link" href="/underline">Underline link</a></p>')
    && 'pass' === ($inheritedAnchorValidity['source_reports']['wp_block_validity']['status'] ?? ''),
    'an inherited text-decoration reset that resolves to none through a plain ancestor is marked undecorated, while the same reset resolving to underline through an explicitly-underlined ancestor is not');

// A flex or grid container BLOCKIFIES its inline-level children: a plain <a>
// with no authored `display` of its own resolves to a block-level box as a
// flex/grid item, invisibly to any single selector -- exactly the "Listen"
// section socials on harrykahanhai.lovable.app (measured height 16px source
// vs 14px import, from the UA `inline` default winning on the synthetic
// carrier). #1899 fixed the sibling defect where these same three anchors'
// resolved text-decoration was lost the same way; this extends that
// mechanism to resolved display. A bare anchor outside any flex/grid parent
// must keep its ordinary inline resolution (no marker, no override).
$blockifiedAnchorCarriers = ( new ArtifactCompiler() )->compile(array( 'files' => array(
    array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="layout.css"><div class="social-row"><a href="/spotify">Open in Spotify</a><a href="/apple">Apple Music</a></div><div class="grid-row"><a href="/grid">Grid child</a></div><div class="prose-row"><a href="/plain">Plain link</a></div>' ),
    array( 'path' => 'layout.css', 'kind' => 'css', 'content' => '.social-row{display:flex;gap:1rem}.grid-row{display:grid}' ),
) ) )->toArray();
$blockifiedAnchorMarkup = (string) ($blockifiedAnchorCarriers['serialized_blocks'] ?? '');
$blockifiedAnchorCss = implode("\n", array_column(array_filter($blockifiedAnchorCarriers['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$blockifiedAnchorCandidate = StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($blockifiedAnchorMarkup);
$blockifiedAnchorProbes = ( new StaticStyleParityProbe() )->extract($blockifiedAnchorCandidate, $blockifiedAnchorCss)['probes'] ?? array();
$blockifiedAnchorDisplays = array();
foreach ( $blockifiedAnchorProbes as $probe ) {
    if ( 'a' === ($probe['tag'] ?? '') ) {
        $blockifiedAnchorDisplays[(string) ($probe['text'] ?? '')] = (string) ($probe['style']['display'] ?? '');
    }
}
$blockifiedAnchorValidity = ( new HtmlTransformer() )->transform('<style>.social-row{display:flex;gap:1rem}.grid-row{display:grid}</style><div class="social-row"><a href="/spotify">Open in Spotify</a><a href="/apple">Apple Music</a></div><div class="grid-row"><a href="/grid">Grid child</a></div><div class="prose-row"><a href="/plain">Plain link</a></div>')->toArray();
$assert(str_contains($blockifiedAnchorCss, ':where(p.blocks-engine-synthetic-paragraph.blocks-engine-synthetic-anchor-block-display)>a:not([hidden]){display:block}')
    && 6 === substr_count($blockifiedAnchorMarkup, 'blocks-engine-synthetic-anchor-block-display')
    && str_contains($blockifiedAnchorMarkup, '<p class="blocks-engine-synthetic-paragraph"><a href="/plain">Plain link</a></p>')
    && 'block' === ($blockifiedAnchorDisplays['Open in Spotify'] ?? '')
    && 'block' === ($blockifiedAnchorDisplays['Apple Music'] ?? '')
    && 'block' === ($blockifiedAnchorDisplays['Grid child'] ?? '')
    && '' === ($blockifiedAnchorDisplays['Plain link'] ?? '')
    && 'pass' === ($blockifiedAnchorValidity['source_reports']['wp_block_validity']['status'] ?? ''),
    'a flex or grid parent blockifies its plain anchor children to resolved display:block on the synthetic carrier, while a bare anchor outside any flex/grid parent keeps its ordinary unmarked inline resolution');

$nexusGeometryArtifact = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="site.css"><footer><div class="flex items-center"><img class="h-9 w-auto max-w-[120px] object-contain" src="/logo.png" alt="Logo"><span>International NGO Conference</span></div></footer><div class="fixed bottom-5 left-5 flex flex-col"><a class="w-12 h-12 flex" href="https://wa.me/example">Chat</a><a class="w-12 h-12 flex" href="https://t.me/example">Telegram</a></div>' ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => '.flex{display:flex}.h-9{height:2.25rem}.w-auto{width:auto}.max-w-[120px]{max-width:120px}.fixed{position:fixed}.bottom-5{bottom:1.25rem}.left-5{left:1.25rem}.flex-col{flex-direction:column}' ),
    ),
))->toArray();
$nexusGeometryMarkup = (string) ($nexusGeometryArtifact['serialized_blocks'] ?? '');
$nexusGeometryCss = implode("\n", array_column(array_filter($nexusGeometryArtifact['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$nexusGeometryValidity = ( new HtmlTransformer() )->transform('<style>.flex{display:flex}.h-9{height:2.25rem}.w-auto{width:auto}.max-w-[120px]{max-width:120px}.fixed{position:fixed}.bottom-5{bottom:1.25rem}.left-5{left:1.25rem}.flex-col{flex-direction:column}</style><footer><div class="flex items-center"><img class="h-9 w-auto max-w-[120px] object-contain" src="/logo.png" alt="Logo"><span>International NGO Conference</span></div></footer><div class="fixed bottom-5 left-5 flex flex-col"><a class="w-12 h-12 flex" href="https://wa.me/example">Chat</a><a class="w-12 h-12 flex" href="https://t.me/example">Telegram</a></div>')->toArray();
$assert(! str_contains($nexusGeometryMarkup, 'wp-block-media-text is-stacked-on-mobile h-9')
    && ! str_contains($nexusGeometryMarkup, '<figure class="wp-block-media-text__media h-9')
    && str_contains($nexusGeometryCss, '.wp-block-media-text__media > img')
    && str_contains($nexusGeometryCss, 'height:2.25rem')
    && str_contains($nexusGeometryCss, 'width:auto')
    && str_contains($nexusGeometryCss, 'max-width:120px')
    && ! str_contains($nexusGeometryCss, '.h-9 .wp-block-media-text__media > img')
    && ! str_contains($nexusGeometryCss, '.max-w-[120px]{max-width:120px}')
    && ! str_contains($nexusGeometryCss, '.h-9{height:2.25rem}')
    && str_contains($nexusGeometryCss, ':where(p.blocks-engine-synthetic-paragraph:not(.blocks-engine-source-box-paragraph):has(>a)){display:contents}')
     && 'pass' === ($nexusGeometryValidity['source_reports']['wp_block_validity']['status'] ?? ''),
    'full artifact geometry fixture preserves footer image classes and makes floating link carriers transparent while remaining valid');

$mediaRoleArtifact = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.first-media{width:80px}.second-media{width:20px}</style><section style="display:flex"><img class="first-media" src="first.jpg"><div><p>First</p></div></section><section style="display:flex"><img class="second-media" src="second.jpg"><div><p>Second</p></div></section>' ),
    ),
))->toArray();
$mediaRoleMarkup = (string) ($mediaRoleArtifact['serialized_blocks'] ?? '');
$mediaRoleCss = implode("\n", array_column(array_filter($mediaRoleArtifact['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$mediaRoleValidity = ( new HtmlTransformer() )->transform('<style>.first-media{width:80px}.second-media{width:20px}</style><section style="display:flex"><img class="first-media" src="first.jpg"><div><p>First</p></div></section><section style="display:flex"><img class="second-media" src="second.jpg"><div><p>Second</p></div></section>')->toArray();
preg_match_all('/:where\(\.blocks-engine-media-text-image-[^)]+\) \.wp-block-media-text__media > img[^\{]*\{width:(?:80|20)px\}/', $mediaRoleCss, $mediaRoleRules);
$assert(2 === count($mediaRoleRules[0] ?? array())
    && str_contains($mediaRoleCss, 'width:80px')
    && str_contains($mediaRoleCss, 'width:20px')
    && ! str_contains($mediaRoleCss, '.wp-block-media-text__media > img{width:80px}')
    && ! str_contains($mediaRoleCss, '.wp-block-media-text__media > img{width:20px}')
    && 2 === preg_match_all('/className":"blocks-engine-media-text-image-[^"]+"/', $mediaRoleMarkup)
    && 'pass' === ($mediaRoleValidity['source_reports']['wp_block_validity']['status'] ?? ''), 'media image declarations bind to each emitted media-text role instead of leaking to every native media image');

$multiPage = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="site.css"><main><p>Home</p></main>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="site.css"><style>.rows li{gap:1rem}</style><main><ul class="rows"><li><span>About</span><span>Now</span></li></ul></main>' ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => 'p{margin:0}.rows li{display:grid}' ),
    ),
) )->toArray();
$multiPageAssets = array_column($multiPage['assets'] ?? array(), null, 'path');
$sharedCss = (string) ($multiPageAssets['site.css']['content'] ?? '');
$aboutCss = (string) ($multiPageAssets[$inlinePath('.rows li{gap:1rem}')]['content'] ?? '');
$assert(str_contains($sharedCss, 'blocks-engine-source-p-') && str_contains($sharedCss, 'blocks-engine-source-li-'), 'shared stylesheet merges projections required by entry and sibling HTML documents');
$assert(str_contains($aboutCss, 'blocks-engine-source-li-') && ! str_contains($aboutCss, '.rows li{gap:1rem}'), 'sibling inline stylesheets emit their complete projected form without appending dead source selectors');
$multiPageCompiledAssetPaths = array_column($multiPage['source_reports']['compiled_site']['assets'] ?? array(), 'path');
$assert(count($multiPageCompiledAssetPaths) === count(array_unique($multiPageCompiledAssetPaths)), 'multi-page compilation deduplicates byte-identical generated assets by source path');
$assert(isset($multiPage['source_reports']['wordpress_site_plan']), 'multi-page generated asset aggregation remains a valid WordPress site plan');

$sharedChromeHeader = static function (string $home, string $about): string {
    return '<header id="site-chrome" class="site-header"><span class="logo-slot"><img src="logo.png" alt="Brand"></span><nav><a href="' . $home . '">Home</a><a href="' . $about . '">About</a></nav></header>';
};
$sharedChromeDocument = static function (string $header, string $title): string {
    return '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><a class="skip-link" href="#content">Skip to content</a>'
        . $header
        . '<main id="content"><h1>' . $title . '</h1></main><footer><p>Footer ' . $title . '</p></footer></body></html>';
};
$sharedChromePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$sharedChrome = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => $sharedChromeDocument($sharedChromeHeader('index.html', 'about.html'), 'Home') ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => $sharedChromeDocument($sharedChromeHeader('index.html', 'about.html'), 'About') ),
        array( 'path' => 'team.html', 'kind' => 'html', 'content' => $sharedChromeDocument($sharedChromeHeader('index.html', 'about.html'), 'Team') ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => '.logo-slot{display:block;background-color:#123456}' ),
        array( 'path' => 'logo.png', 'kind' => 'image', 'content_base64' => base64_encode($sharedChromePng), 'mime_type' => 'image/png' ),
    ),
) )->toArray();
$sharedChromePlan = $sharedChrome['source_reports']['wordpress_site_plan'] ?? array();
$sharedChromeHeaderPart = array_values(array_filter(
    $sharedChromePlan['template_parts'] ?? array(),
    static fn (array $part): bool => 'header' === ($part['area'] ?? null)
))[0] ?? array();
$sharedChromeCss = '';
foreach ( $sharedChromePlan['assets'] ?? array() as $asset ) {
    if ( 'css' === ($asset['kind'] ?? '') ) {
        $sharedChromeCss .= (string) ($asset['content'] ?? '') . "\n";
    }
}
$sharedChromeHeaderMarkup = (string) ($sharedChromeHeaderPart['canonical_block_markup'] ?? '');
$sharedChromeHeaderHtml = preg_replace(
    '/\sstyle="[^"]*"/',
    '',
    StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($sharedChromeHeaderMarkup)
) ?? '';
$sharedChromeHeaderProbes = ( new StaticStyleParityProbe() )->extract($sharedChromeHeaderHtml, $sharedChromeCss)['probes'] ?? array();
$sharedChromeLogoPaint = '';
foreach ( $sharedChromeHeaderProbes as $probe ) {
    if ( in_array('logo-slot', $probe['classes'] ?? array(), true) ) {
        $sharedChromeLogoPaint = strtolower((string) ($probe['style']['background-color'] ?? ''));
        break;
    }
}
$assert('header' === ($sharedChromeHeaderPart['slug'] ?? null) && str_contains($sharedChromeHeaderMarkup, 'logo-slot'), 'shared chrome with a class-bound logo wrapper extracts as a header template part that keeps the authored class');
$assert(in_array($sharedChromeLogoPaint, array( '#123456', 'rgb(18, 52, 86)', 'rgb(18,52,86)' ), true), 'a shared stylesheet class rule still matches the logo wrapper in every consuming document');

$siblingSettledState = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<main><h1>Home</h1></main>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<style>.animated:not([data-state="done"]){animation:fade 1s backwards paused}</style><main><div class="animated" data-state="done"><p>Settled</p></div></main>' ),
    ),
) )->toArray();
$siblingSettledAssets = array_column($siblingSettledState['assets'] ?? array(), null, 'path');
$siblingSettledCss = (string) ($siblingSettledAssets[$inlinePath('.animated:not([data-state="done"]){animation:fade 1s backwards paused}')]['content'] ?? '');
$assert(str_contains($siblingSettledCss, ':not(.blocks-engine-attribute-state-') && ! str_contains($siblingSettledCss, '[data-state="done"]'), 'sibling-only inline state gates retain only their Gutenberg marker projection');
$assert(str_contains((string) ($siblingSettledState['source_reports']['wordpress_site_plan']['pages'][1]['canonical_block_markup'] ?? ''), 'blocks-engine-attribute-state-'), 'sibling-only settled state markers survive into canonical page markup');

$sharedSettledState = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="shared.css"><link rel="stylesheet" href="about.css"><main><div id="animated" data-state="done"><p>Home settled</p></div></main>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="shared.css"><main><div id="animated" data-state="done"><p>About settled</p></div></main>' ),
        array( 'path' => 'contact.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="about.css"><main><div id="animated" data-state="done"><p>Contact settled</p></div></main>' ),
        array( 'path' => 'shared.css', 'kind' => 'css', 'content' => '#animated:not([data-state="done"]){animation:fade 1s backwards running}' ),
        array( 'path' => 'about.css', 'kind' => 'css', 'content' => '#animated:not([data-state="done"]){animation:fade 1s backwards running}' ),
    ),
) )->toArray();
$sharedSettledAssets = array_column($sharedSettledState['assets'] ?? array(), null, 'path');
$sharedSettledCss = (string) ($sharedSettledAssets['shared.css']['content'] ?? '') . (string) ($sharedSettledAssets['about.css']['content'] ?? '');
preg_match_all('/#animated[^,{]*\{animation:fade/', $sharedSettledCss, $sharedSettledSelectors);
preg_match_all('/blocks-engine-attribute-state-[a-f0-9]+-\d+/', implode('', $sharedSettledSelectors[0] ?? array()), $sharedSettledMarkerMatches);
$sharedSettledMarkers = array_fill_keys($sharedSettledMarkerMatches[0] ?? array(), true);
$assert(1 === count($sharedSettledMarkers) && array() !== ($sharedSettledSelectors[0] ?? array()) && array() === array_filter($sharedSettledSelectors[0], static fn(string $selector): bool => array() !== array_filter(array_keys($sharedSettledMarkers), static fn(string $marker): bool => !str_contains($selector, ':not(.' . $marker . ')'))), 'shared state gates use a stable source-predicate marker across stylesheet paths so equivalent negated selectors deduplicate without reviving settled animations');

$multiPageRuntime = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<main><h1>Home</h1></main>' ),
        array( 'path' => 'contact.html', 'kind' => 'html', 'content' => '<main><form action="#" method="post"><input type="email" name="email" required><button type="submit">Send</button></form></main>' ),
        array( 'path' => 'shop.html', 'kind' => 'html', 'content' => '<main><ul class="products"><li><article class="product-card"><h3>Tour Tee</h3><p>Heavy cotton shirt.</p><div class="price">$30</div><div aria-label="Quantity"><button data-dir="down">-</button><span aria-live="polite">1</span><button data-dir="up">+</button></div><button class="add-to-cart">Add to cart</button></article></li><li><article class="product-card"><h3>Signed CD</h3><p>Hand-signed disc.</p><div class="price">$15</div><button class="add-to-cart">Add to cart</button></article></li></ul></main>' ),
    ),
) )->toArray();
$runtimeFallbacks = array_column($multiPageRuntime['fallbacks'] ?? array(), null, 'diagnostic_code');
$runtimeReportFallbacks = array_column($multiPageRuntime['source_reports']['conversion_report']['fallback_diagnostics'] ?? array(), null, 'diagnostic_code');
$assert('contact.html' === ($runtimeFallbacks['html_form_fallback']['source'] ?? ''), 'sibling form finding reaches the artifact result with source-page identity');
$assert('shop.html' === ($runtimeFallbacks['html_product_grid_fallback']['source'] ?? ''), 'sibling product finding reaches the artifact result with source-page identity');
$assert(isset($runtimeReportFallbacks['html_form_fallback'], $runtimeReportFallbacks['html_product_grid_fallback']), 'site conversion report exposes sibling form and product provider targets');

$types = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style type="TEXT/CSS; charset=UTF-8">.style-ok{color:red}</style><style type="text/css-not-a-mime">.style-bad{color:red}</style><link rel="stylesheet" href="ok.css" type="text/css; charset=utf-8"><link rel="stylesheet" href="bad.css" type="text/css-not-a-mime"><main><p class="style-ok style-bad link-ok link-bad">Types</p></main>' ),
        array( 'path' => 'ok.css', 'kind' => 'css', 'content' => '.link-ok{color:green}' ),
        array( 'path' => 'bad.css', 'kind' => 'css', 'content' => '.link-bad{color:blue}' ),
    ),
) )->toArray();
$typeAssets = $types['assets'] ?? array();
$typeContents = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $typeAssets));
$assert(str_contains($typeContents, '.style-ok{color:red}') && str_contains($typeContents, '.link-ok{color:green}') && ! str_contains($typeContents, '.style-bad{color:red}') && ! str_contains($typeContents, '.link-bad{color:blue}'), 'CSS MIME parsing accepts case-insensitive text/css parameters and rejects non-MIME prefixes for style and link occurrences');

$embeddedStyles = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><style>.shared{color:red}</style><link rel="stylesheet" href="site.css"><style media="(min-width: 48rem)">.wide{color:blue}</style></head><body><style>.hero{background:url("images/banner.svg")}</style><main class="shared wide hero"><p>Home</p></main><embed src="plugin"></body></html>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<style>.shared{color:red}</style><main class="shared"><p>About</p></main>' ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => '.linked{display:block}' ),
        array( 'path' => 'images/banner.svg', 'kind' => 'asset', 'mime_type' => 'image/svg+xml', 'content' => '<svg xmlns="http://www.w3.org/2000/svg"/>' ),
    ),
) )->toArray();
$embeddedStyleAssets = $embeddedStyles['assets'] ?? array();
$embeddedStylePaths = array_column($embeddedStyleAssets, 'path');
$embeddedStyleContents = implode("\n", array_column($embeddedStyleAssets, 'content'));
$embeddedStyleFallbacks = $embeddedStyles['fallbacks'] ?? array();
$styleFallbacks = array_filter($embeddedStyleFallbacks, static fn (array $fallback): bool => 'html_unsupported_element' === ($fallback['diagnostic_code'] ?? '') && 'style' === ($fallback['tag'] ?? ''));
$unsupportedBodyFallbacks = array_filter($embeddedStyleFallbacks, static fn (array $fallback): bool => 'html_unsupported_element' === ($fallback['diagnostic_code'] ?? '') && 'embed' === ($fallback['tag'] ?? ''));
$assert(array( $inlinePath('.shared{color:red}'), 'site.css', $inlinePath('.wide{color:blue}'), $inlinePath('.hero{background:url("images/banner.svg")}') ) === array_slice($embeddedStylePaths, 0, 4), 'head and body styles preserve source-order stylesheet occurrences across pages');
$assert('(min-width: 48rem)' === (($embeddedStyleAssets[2]['inline_references'][0]['media'] ?? '')), 'embedded media styles retain their stylesheet media scope');
$assert(str_contains($embeddedStyleContents, '.hero{background:url("images/banner.svg")}'), 'embedded CSS URL references retain canonical artifact-relative resolution');
$assert(array() === $styleFallbacks && 1 === count($unsupportedBodyFallbacks), 'materialized style elements avoid unsupported-element fallbacks while genuine unsupported body elements remain reported');

// Stylesheet occurrences must keep source order for analysis, but a media
// attribute must remain a condition rather than becoming unconditional input.
$mediaScopedCascade = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>.card{display:grid}</style><link rel="stylesheet" href="screen.css"><link rel="stylesheet" href="print.css" media="print"><main><div class="card"><p>One</p><p>Two</p></div></main>' ),
        array( 'path' => 'screen.css', 'kind' => 'css', 'content' => '.card{display:block}' ),
        array( 'path' => 'print.css', 'kind' => 'css', 'content' => '.card{display:grid}' ),
    ),
) )->toArray();
$mediaScopedAssets = array_column($mediaScopedCascade['assets'] ?? array(), null, 'path');
$mediaScopedMarkup = (string) ($mediaScopedCascade['serialized_blocks'] ?? '');
$assert(
    ! str_contains($mediaScopedMarkup, 'blocks-engine-css-owned-grid')
        && 'print' === ($mediaScopedAssets['print.css']['media'] ?? null)
        && 1 === substr_count((string) ($mediaScopedAssets['print.css']['content'] ?? ''), '.card{display:grid}'),
    'source-ordered inline and linked styles resolve the screen layout without treating print-only CSS as unconditional, while the print stylesheet is emitted once with its media scope'
);

$image = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="image.css"><img class="root-photo" src="photo.jpg" alt="Root photo"><main><img class="photo relative-photo" src="photo.jpg" alt="Photo"></main>' ),
        array( 'path' => 'image.css', 'kind' => 'css', 'content_base64' => base64_encode('img{display:block;max-width:100%}.photo{position:absolute;width:123px;height:106px;object-fit:cover}img.photo{display:block}.relative-photo{width:86.356%;height:auto;aspect-ratio:727.431 / 593.583}body>.root-photo{height:80px}') ),
        array( 'path' => 'photo.jpg', 'kind' => 'image', 'content' => 'image-bytes' ),
    ),
) )->toArray();
$imageStylesheet = array_values(array_filter($image['assets'] ?? array(), static fn (array $asset): bool => 'image.css' === ($asset['path'] ?? '')))[0] ?? array();
$imageCss = (string) ($imageStylesheet['content'] ?? '');
$assert(str_contains($imageCss, '.photo{position:absolute;width:123px;height:106px;object-fit:cover}') && str_contains($imageCss, '.relative-photo{width:86.356%;height:auto;aspect-ratio:727.431 / 593.583}'), 'source image geometry remains on the canonical core/image wrapper');
$assert(str_contains($imageCss, '{display:block;width:100%;height:100%;object-fit:inherit;object-position:inherit;border-radius:inherit}') && ! str_contains($imageCss, '> img{width:123px') && ! str_contains($imageCss, '> img{width:86.356%'), 'canonical nested images fill explicitly owned wrapper geometry instead of applying source dimensions twice');
$assert(str_contains($imageCss, '{display:block;object-fit:inherit;object-position:inherit;border-radius:inherit}') && ! preg_match('/source-tag-img[^,{]*\.wp-block-image > img\{[^}]*width:100%/', $imageCss), 'generic image presentation selectors do not impose nested image geometry');
$assert(preg_match('/where\(figure\).*\.photo\.wp-block-image > img,[^{]*\.wp-block-image > a > img\{display:block;object-fit:inherit/', $imageCss) && preg_match('/blocks-engine-root-child-.*\.wp-block-image > img,[^{]*\.wp-block-image > a > img\{display:block;height:inherit;object-fit:inherit/', $imageCss), 'type selectors avoid invented dimensions while the root-child image inherits its authored single-axis height');
$assert('text' === ($imageStylesheet['content_encoding'] ?? '') && ! isset($imageStylesheet['content_base64']) && '' !== $imageCss, 'stylesheet projection drops the stale base64 twin and keeps the rewritten text as the sole payload representation');
$assert(1 === preg_match('/<!-- wp:image [\s\S]*<figure[^>]*photo[^>]*><img/', (string) ($image['serialized_blocks'] ?? '')), 'image projection preserves canonical core/image figure markup');

$positionedImage = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="map.css"><main><img class="map" src="map.png" alt="Map" style="object-fit:fill;object-position:-197.702px -102.702px"></main>' ),
        array( 'path' => 'map.css', 'kind' => 'css', 'content' => '.map{width:872.97px;height:731.531px}' ),
        array( 'path' => 'map.png', 'kind' => 'image', 'content' => 'map-bytes' ),
    ),
) )->toArray();
$positionedImageCss = implode("\n", array_column($positionedImage['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($positionedImage['serialized_blocks'] ?? ''), 'map be-inline-geometry-'), 'unsupported inline image presentation uses a deterministic carrier class');
$assert(str_contains($positionedImageCss, 'object-fit:fill !important;object-position:-197.702px -102.702px !important'), 'image presentation carrier preserves source object fit and position for the nested image bridge');
$assert(str_contains($positionedImageCss, '.map.wp-block-image > img,.map.wp-block-image > a > img{display:block;width:100%;height:100%;object-fit:inherit;object-position:inherit;border-radius:inherit}'), 'nested image fills a wrapper with explicitly owned width and height, linked or not');

// Corner radius follows whichever box the source rule paints after projection:
// the figure when the image's class moved onto it, the image itself when the
// rule's subject is a bare `img`.
foreach (array(
    'class moved to figure' => array('<img class="photo" src="p.jpg" alt="a">', '.photo{width:120px;height:120px;border-radius:50%}'),
    'descendant img subject' => array('<div class="avatar"><img src="p.jpg" alt="a"></div>', '.avatar img{width:120px;height:120px;border-radius:50%}'),
    'later radius-less breakpoint rule' => array('<div class="avatar"><img src="p.jpg" alt="a"></div>', '.avatar img{width:120px;height:120px;border-radius:50%}@media (min-width:1px){.avatar img{width:100px;height:100px}}'),
    'mixed selector list' => array('<img class="photo" src="p.jpg" alt="a"><div class="avatar"><img src="p.jpg" alt="b"></div>', '.photo,.avatar img{width:120px;height:120px;border-radius:50%}'),
    'universal rule over a linked logo' => array('<a class="brand" href="/"><img src="p.jpg" alt="a"></a>', '*{box-sizing:border-box}.brand img{height:58px;width:auto;border-radius:50%}'),
    'universal rule over a linked logo beside an inline svg' => array('<a class="brand" href="/"><img src="p.jpg" alt="a"></a><a class="cart" href="/cart"><svg viewBox="0 0 24 24" width="24" height="24"><path d="M0 0h24v24H0z"/></svg></a>', '*{box-sizing:border-box}.brand img{height:58px;width:auto;border-radius:50%}'),
) as $case => [$radiusHtml, $radiusCss]) {
    $radius = ( new ArtifactCompiler() )->compile(array(
        'files' => array(
            array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="r.css">' . $radiusHtml ),
            array( 'path' => 'r.css', 'kind' => 'css', 'content_base64' => base64_encode($radiusCss) ),
            array( 'path' => 'p.jpg', 'kind' => 'image', 'content' => 'image-bytes' ),
        ),
    ) )->toArray();
    $radiusDocument = new DOMDocument();
    @$radiusDocument->loadHTML('<body>' . preg_replace('/<!--.*?-->/s', '', (string) ($radius['serialized_blocks'] ?? '')) . '</body>');
    $radiusCascade = new StaticCssCascade($radiusDocument, implode("\n", array_column($radius['assets'] ?? array(), 'content')));
    $radii = array();
    foreach ( $radiusDocument->getElementsByTagName('img') as $radiusImage ) {
        if ( str_contains($radiusImage->getAttribute('src'), 'materialized-svg') ) continue;
        $value = $radiusCascade->resolve($radiusImage, array( 'border-radius' ), array())['border-radius'] ?? '';
        $radii[] = 'inherit' === $value && $radiusImage->parentNode instanceof DOMElement
            ? ($radiusCascade->resolve($radiusImage->parentNode, array( 'border-radius' ), array())['border-radius'] ?? '')
            : $value;
    }
    $assert(array() !== $radii && array( '50%' ) === array_values(array_unique($radii)), 'projected image keeps its source corner radius: ' . $case . ' (got ' . implode(', ', $radii) . ')');
}

$multiPage = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="shared.css"><main><p><span class="quote-mark">&quot;</span>Home</p></main>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="shared.css"><main><p><span class="quote-mark">&quot;</span>About</p></main>' ),
        array( 'path' => 'shared.css', 'kind' => 'css', 'content' => '.quote-mark{color:#e8a020}' ),
    ),
) )->toArray();
$multiPageSupportAssets = array_values(array_filter($multiPage['assets'] ?? array(), static fn (array $asset): bool => 'engine-support' === ($asset['source'] ?? '')));
$assert(1 === count($multiPageSupportAssets), 'identical generated engine support stylesheets are emitted once across HTML routes');
$multiPageAssetPaths = array_column($multiPage['assets'] ?? array(), 'path');
$multiPageWordPressAssets = $multiPage['source_reports']['wordpress_site_plan']['assets'] ?? array();
$assert(1 === preg_match('#^assets/css/engine-support-before-author-[a-f0-9]{16}\.css$#', $multiPageAssetPaths[0] ?? '') && 'shared.css' === ($multiPageAssetPaths[1] ?? '') && 'shared' === ($multiPageSupportAssets[0]['compilation']['scope'] ?? '') && 'global' === ($multiPageWordPressAssets[0]['scopes'][0]['kind'] ?? ''), 'identical multi-page support is ordered before author CSS and promoted to global scope');
$multiPageAboutCss = $multiPage['assets'][2] ?? array();
// Stable per-path markers make every page's projection byte-identical, so the
// two consuming pages land in one shared asset with both pages in scope
// instead of one page-scoped copy consuming the site-wide projection.
$multiPagePlanSharedScopes = array();
foreach ($multiPageWordPressAssets as $planAsset) {
    if ('shared.css' === ($planAsset['source_path'] ?? '')) {
        $multiPagePlanSharedScopes = $planAsset['scopes'] ?? array();
        break;
    }
}
$multiPageScopeSources = array_map(static fn (array $scope): string => (string) ($scope['source_path'] ?? ''), $multiPagePlanSharedScopes);
$multiPageHasPageCopy = array() !== array_map(static fn (array $asset): string => (string) $asset['path'], array_values(array_filter($multiPage['assets'] ?? array(), static fn (array $asset): bool => 1 === preg_match('#^shared\.page-[a-f0-9]{12}\.css$#', (string) ($asset['path'] ?? '')))));
$assert(array(array('kind' => 'global')) === $multiPagePlanSharedScopes && ! $multiPageHasPageCopy, 'an identically projected shared stylesheet linked by every page is emitted once, site-wide across its consuming pages, with no per-page copy');
$assert('blocks-engine/wordpress-site-plan/v3' === ($multiPage['source_reports']['wordpress_site_plan']['schema'] ?? null), 'deduplicated multi-route assets produce a canonical WordPress site plan');

// A text-only inline-block span in a flex row is first routed as an inline
// layout carrier, then adopted as its own paragraph block carrying subject
// classes. The subject arm covers it on every page, so no page keeps a
// per-element arm and the stylesheet stays one shared asset.
$adoptedSpanPage = static fn (string $icon, string $title): string => '<link rel="stylesheet" href="icons.css"><main><section><div class="row"><span class="icon text-4xl">' . $icon . '</span><h2>' . $title . '</h2></div></section></main>';
$adoptedSpan = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => $adoptedSpanPage('construction', 'Program A') ),
        array( 'path' => 'b.html', 'kind' => 'html', 'content' => $adoptedSpanPage('campaign', 'Program B') ),
        array( 'path' => 'icons.css', 'kind' => 'css', 'content' => '.icon{display:inline-block;line-height:1}.text-4xl{font-size:2.25rem;line-height:2.5rem}.row{display:flex;gap:12px;align-items:center}' ),
    ),
) )->toArray();
$adoptedSpanCss = array_values(array_filter($adoptedSpan['assets'] ?? array(), static fn (array $asset): bool => str_starts_with((string) ($asset['path'] ?? ''), 'icons.')));
$adoptedSpanPages = array_column($adoptedSpan['source_reports']['compiled_site']['pages'] ?? array(), 'block_markup', 'source_path');
$adoptedSpanCarriers = preg_match_all('/<p class="[^"]*blocks-engine-synthetic-paragraph[^"]*blocks-engine-role-semantic blocks-engine-subject [^"]*">(?:construction|campaign)</', implode('', $adoptedSpanPages));
$assert(2 === $adoptedSpanCarriers && 1 === count($adoptedSpanCss) && 'icons.css' === ($adoptedSpanCss[0]['path'] ?? '') && 0 === preg_match('/blocks-engine-semantic-[a-f0-9]{12}-\d+/', (string) ($adoptedSpanCss[0]['content'] ?? '')) && str_contains((string) ($adoptedSpanCss[0]['content'] ?? ''), 'font-size:2.25rem'), 'a text-only span adopted as its own paragraph is covered by the subject arm, so its stylesheet stays one shared asset with no per-element arm');

// A universal rule reaches a linked logo, which its figure owns, and the
// same icon on every page. The icon's projection must not depend on whether
// the page also has the logo, so it keeps one class on both pages.
$logoPage = static fn (string $logo): string => '<link rel="stylesheet" href="site.css">' . $logo . '<main><section><div class="row"><span class="icon">i</span><h2>Title</h2></div></section></main>';
$logoSite = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => $logoPage('<section><figure class="logo"><div><div><a class="home" href="/"><img src="logo.png" width="40" height="40" alt="Home"></a></div></div></figure></section>') ),
        array( 'path' => 'b.html', 'kind' => 'html', 'content' => $logoPage('') ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => '*,::before,::after{box-sizing:border-box}.icon{display:inline-block;line-height:1}.row{display:flex;gap:12px}.home{display:block;width:40px}' ),
        array( 'path' => 'logo.png', 'kind' => 'image', 'content' => 'image-bytes' ),
    ),
) )->toArray();
$iconClasses = array_map(static fn (string $markup): string => 1 === preg_match('/<p class="icon [^"]*?(blocks-engine-semantic-[a-f0-9]{12}-\d+)/', $markup, $icon) ? $icon[1] : '', array_column($logoSite['source_reports']['compiled_site']['pages'] ?? array(), 'block_markup', 'source_path'));
$assert(2 === count($iconClasses) && '' !== ($iconClasses['b.html'] ?? '') && ($iconClasses['index.html'] ?? '') === $iconClasses['b.html'], 'a page-wide rule projects a content carrier the same way whether or not the page has a linked logo: ' . json_encode($iconClasses));

// A source grid's attribute-specific desktop winner must remain later than a
// shared fallback that still matches the attribute-free editable Group.
$responsiveGrid = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="cards.css"><header class="shared">Shared header</header><main><ul class="cards" data-count="2"><li>One</li><li>Two</li></ul></main>' ),
        array( 'path' => 'people.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="cards.css"><header class="shared" data-owner="people">Shared header</header><main><ul class="cards" data-count="4" style="grid-gap:100px 100px"><li><img src="one.jpg" alt="One"></li><li>Two</li><li>Three</li><li>Four</li></ul></main>' ),
        array( 'path' => 'cards.css', 'kind' => 'css', 'content' => '.shared{color:#456}.shared[data-owner="people"]{color:red}.cards{display:grid;gap:20px;grid-template-columns:1fr}.cards:not([data-count="1"]){grid-template-columns:repeat(2,1fr)}@media(min-width:768px){.cards[data-count="4"]{grid-template-columns:repeat(3,1fr)}}@media(min-width:1100px){.cards[data-count="4"]{grid-template-columns:repeat(4,1fr)}}@media(max-width:600px){.cards[data-count="4"]{grid-template-columns:1fr}}' ),
        array( 'path' => 'one.jpg', 'kind' => 'image', 'content' => 'image-bytes' ),
    ),
) )->toArray();
$gridAssets = $responsiveGrid['assets'] ?? array();
$gridBaseIndex = array_search('cards.css', array_column($gridAssets, 'path'), true);
$gridPageAssets = array_values(array_filter($gridAssets, static fn (array $asset): bool => str_starts_with((string) ($asset['path'] ?? ''), 'cards.page-')));
$gridPageCss = implode('', array_column($gridPageAssets, 'content'));
$gridBaseCss = false !== $gridBaseIndex ? (string) ($gridAssets[$gridBaseIndex]['content'] ?? '') : '';
$gridMarker = '';
preg_match('/blocks-engine-attribute-[a-f0-9]+-\d+/', $gridBaseCss, $gridMarkerMatch);
$gridMarker = $gridMarkerMatch[0] ?? '';
$gridPages = array_column($responsiveGrid['source_reports']['compiled_site']['pages'] ?? array(), null, 'source_path');
$gridMarkup = (string) ($gridPages['people.html']['block_markup'] ?? '');
$assert(false !== $gridBaseIndex && array() === $gridPageAssets, 'the responsive grid projection stays in its shared stylesheet');
$gridPlan = $responsiveGrid['source_reports']['wordpress_site_plan'];
$gridPlanPages = array_column($gridPlan['pages'], null, 'source_path');
$assert(!str_contains(implode('', array_column($gridPlan['assets'], 'source_path')), 'cards.page-'), 'the generated theme needs no page-specific grid copy');
$assert('' !== $gridMarker && str_contains($gridBaseCss, 'grid-template-columns:repeat(4,1fr)') && str_contains($gridBaseCss, '@media(max-width:600px)') && str_contains($gridBaseCss, 'grid-template-columns:repeat(2,1fr)'), 'shared grid projection retains both layouts and their responsive winners');
$assert(str_contains(implode("\n", array_column($gridAssets, 'content')), 'grid-gap:100px 100px') && str_contains($gridMarkup, 'be-inline-geometry-'), 'the editable grid keeps its inline-authored legacy gap through the existing layout carrier');
$assert(str_contains($gridMarkup, 'blocks-engine-css-owned-grid') && str_contains($gridMarkup, $gridMarker) && 'pass' === ( new Runtime() )->validateBlockSerialization($gridMarkup)['status'], 'the attribute-selected four-card grid remains a valid editable Group document');
$gridDocument = new DOMDocument();
@$gridDocument->loadHTML('<body>' . preg_replace('/<!--.*?-->/s', '', $gridMarkup) . '</body>');
$gridElement = null;
foreach ( $gridDocument->getElementsByTagName('ul') as $candidate ) {
    if ( str_contains($candidate->getAttribute('class'), $gridMarker) ) {
        $gridElement = $candidate;
        break;
    }
}
foreach ($gridPages['people.html']['document_metadata']['root_attributes'] ?? array() as $name => $value) $gridDocument->documentElement->setAttribute($name, $value);
$gridCascade = new StaticCssCascade($gridDocument, $gridBaseCss);
$assert($gridElement instanceof DOMElement && 'repeat(4,1fr)' === ($gridCascade->resolve($gridElement, array( 'grid-template-columns' ), array())['grid-template-columns'] ?? ''), 'the projected four-column rule wins the shared two-column fallback in source order at the desktop reference');
foreach ($gridPlanPages['people.html']['document_metadata']['root_attributes'] ?? array() as $name => $value) $gridDocument->documentElement->setAttribute($name, $value);
$gridCascade = new StaticCssCascade($gridDocument, implode("\n", array_column($gridPlan['assets'], 'content')));
$assert('repeat(4,1fr)' === ($gridCascade->resolve($gridElement, array('grid-template-columns'), array())['grid-template-columns'] ?? ''), 'the final site-plan stylesheet order preserves the four-column browser winner');

$pageSubsetArtifact = array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<main><p>Home</p></main>' ),
        array( 'path' => 'services.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="section.css"><link rel="stylesheet" href="explicit-shared.css"><main><div class="section"><p class="shared">Services</p></div></main>' ),
        array( 'path' => 'portfolio.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="section.css"><link rel="stylesheet" href="explicit-shared.css"><main><div class="section"><p>Portfolio</p></div></main>' ),
        array( 'path' => 'section.css', 'kind' => 'css', 'content' => '.section p{display:grid}' ),
        array( 'path' => 'explicit-shared.css', 'kind' => 'css', 'content' => '.shared{color:green}', 'metadata' => array('compilation' => array('scope' => 'shared')) ),
        array( 'path' => 'unreferenced.css', 'kind' => 'css', 'content' => '.orphan{color:gray}' ),
    ),
);
$pageSubsetCompiler = new ArtifactCompiler();
$pageSubsetStylesheet = $pageSubsetCompiler->compile($pageSubsetArtifact)->toArray();
$pageSubsetAssets = array_column($pageSubsetStylesheet['source_reports']['wordpress_site_plan']['assets'] ?? array(), null, 'source_path');
$pageSubsetScopes = array_column($pageSubsetAssets['section.css']['scopes'] ?? array(), 'source_path');
$assert(array('services.html', 'portfolio.html') === $pageSubsetScopes, 'a stylesheet linked by a subset of pages retains every owning page scope without becoming global');
$pageSubsetWrites = array_column($pageSubsetStylesheet['source_reports']['wordpress_site_plan']['writes'] ?? array(), null, 'target_path');
$pageSubsetBootstrap = (string) ($pageSubsetWrites['functions.php']['payload']['data'] ?? '');
$assert(str_contains($pageSubsetBootstrap, "'services' === \$blocks_engine_page_uri") && str_contains($pageSubsetBootstrap, "'portfolio' === \$blocks_engine_page_uri"), 'a subset-scoped stylesheet bootstrap matches every owning WordPress route');
$assert(array(array('kind' => 'global')) === ($pageSubsetAssets['explicit-shared.css']['scopes'] ?? null), 'explicitly shared linked stylesheets retain global scope');
$assert('asset' === ($pageSubsetAssets['unreferenced.css']['kind'] ?? null) && 'source-provenance' === ($pageSubsetAssets['unreferenced.css']['role'] ?? null), 'unreferenced author stylesheets are retained as provenance, not active CSS');
$pageSubsetCompiledAssets = array_column($pageSubsetStylesheet['source_reports']['compiled_site']['assets'] ?? array(), null, 'path');
$assert(!isset($pageSubsetCompiledAssets['section.css']['compilation']) && array('services.html', 'portfolio.html') === array_values(array_unique(array_column($pageSubsetCompiledAssets['section.css']['references'] ?? array(), 'source_path'))), 'linked-page scope reuses existing asset references without extending compiled ownership metadata');
$pageSubsetShared = $pageSubsetCompiler->prepareShared($pageSubsetArtifact);
$pageSubsetReceipts = array();
foreach ($pageSubsetShared['analysis']['page_ids'] as $pageId) $pageSubsetReceipts[] = $pageSubsetCompiler->compilePage($pageSubsetArtifact, $pageSubsetShared, $pageId);
$pageSubsetStaged = $pageSubsetCompiler->compose($pageSubsetShared, array_reverse($pageSubsetReceipts))->toArray();
$pageSubsetStagedAssets = array_column($pageSubsetStaged['source_reports']['wordpress_site_plan']['assets'] ?? array(), null, 'source_path');
$assert(array('services.html', 'portfolio.html') === array_column($pageSubsetStagedAssets['section.css']['scopes'] ?? array(), 'source_path'), 'staged compilation retains the same subset page scopes as monolithic compilation');

$sharedShellResponsive = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="shared.css"><style>.home-grid{display:grid;grid-template-columns:1fr 1fr}@media(max-width:700px){.home-grid{grid-template-columns:1fr}}</style></head><body><header class="site-chrome">Brand</header><main><div class="home-grid"><div>One</div><div>Two</div></div></main></body></html>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="shared.css"><style>.about-grid{display:grid;grid-template-columns:1fr 1fr}@media(max-width:700px){.about-grid{grid-template-columns:1fr}}</style></head><body><header class="site-chrome">Brand</header><main><div class="about-grid"><div>One</div><div>Two</div></div></main></body></html>' ),
        array( 'path' => 'shared.css', 'kind' => 'css', 'content' => '.site-chrome{display:block;color:#123456}main{display:block}' ),
    ),
) )->toArray();
$sharedShellPlanAssets = $sharedShellResponsive['source_reports']['wordpress_site_plan']['assets'] ?? array();
$sharedShellPageStyles = array_values(array_filter($sharedShellPlanAssets, static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && 'shared.css' !== ($asset['source_path'] ?? '') && 'global' !== (($asset['scopes'][0]['kind'] ?? null))));
$sharedShellPageCss = implode("\n", array_column($sharedShellPageStyles, 'content'));
$sharedShellSharedAsset = array_values(array_filter($sharedShellPlanAssets, static fn (array $asset): bool => 'shared.css' === ($asset['source_path'] ?? '')))[0] ?? array();
$assert(array(array('kind' => 'global')) === ($sharedShellSharedAsset['scopes'] ?? array()) && ! str_contains($sharedShellPageCss, 'site-chrome'), 'a stylesheet linked by its two consuming pages is site-wide without absorbing route CSS');
$assert(str_contains($sharedShellPageCss, 'home-grid') && str_contains($sharedShellPageCss, 'about-grid'), 'route-owned responsive styles remain in page-scoped assets after shared-shell extraction');
$sharedShellHome = new DOMDocument();
$sharedShellHome->loadHTML('<html><body><div class="home-grid"><div>One</div><div>Two</div></div></body></html>');
$sharedShellHomeElement = $sharedShellHome->getElementsByTagName('div')->item(0);
$sharedShellAbout = new DOMDocument();
$sharedShellAbout->loadHTML('<html><body><div class="about-grid"><div>One</div><div>Two</div></div></body></html>');
$sharedShellAboutElement = $sharedShellAbout->getElementsByTagName('div')->item(0);
$assert($sharedShellHomeElement instanceof DOMElement && $sharedShellAboutElement instanceof DOMElement, 'responsive multi-page fixture exposes both grid roots');
$sharedShellDesktopCss = $sharedShellPageCss;
$sharedShellDesktopHome = ( new StaticCssCascade($sharedShellHome, $sharedShellDesktopCss) )->resolve($sharedShellHomeElement, array('display', 'grid-template-columns'), array('width' => 1000));
$sharedShellDesktopAbout = ( new StaticCssCascade($sharedShellAbout, $sharedShellDesktopCss) )->resolve($sharedShellAboutElement, array('display', 'grid-template-columns'), array('width' => 1000));
$assert('grid' === ($sharedShellDesktopHome['display'] ?? '') && '1fr 1fr' === ($sharedShellDesktopHome['grid-template-columns'] ?? '') && 'grid' === ($sharedShellDesktopAbout['display'] ?? '') && '1fr 1fr' === ($sharedShellDesktopAbout['grid-template-columns'] ?? ''), 'desktop declared cascade retains two columns independently on both routes');
$assert(str_contains($sharedShellPageCss, '@media(max-width:700px){.home-grid{grid-template-columns:1fr}}'), 'mobile route media rule retains its one-column override');

$siblingSupport = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="index.css"><main><p>Home</p></main>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="about.css"><main><div class="grid"><div>A</div><div>B</div></div></main>' ),
        array( 'path' => 'index.css', 'kind' => 'css', 'content' => 'p{margin:0}' ),
        array( 'path' => 'about.css', 'kind' => 'css', 'content' => '.grid{display:grid;grid-template-columns:1fr 1fr}' ),
    ),
) )->toArray();
$siblingSupportAssets = $siblingSupport['assets'] ?? array();
$siblingWordPressAssets = $siblingSupport['source_reports']['wordpress_site_plan']['assets'] ?? array();
$assert(1 === preg_match('#^assets/css/engine-support-before-author-[a-f0-9]{16}\.css$#', (string) ($siblingSupportAssets[0]['path'] ?? '')) && 'before-author' === ($siblingSupportAssets[0]['stylesheet_placement'] ?? '') && 'index.css' === ($siblingSupportAssets[1]['path'] ?? '') && 'about.css' === ($siblingSupportAssets[2]['path'] ?? '') && 'about.html' === ($siblingSupportAssets[0]['compilation']['id'] ?? '') && 'about.html' === ($siblingWordPressAssets[0]['scopes'][0]['source_path'] ?? ''), 'non-entry page support stays page-scoped and precedes every author stylesheet');

$scopedResponsive = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<style>:where(.mobile-document) [data-mesh-id="content"] > #copy{position:relative;margin:36px 0 52px}</style><main><div class="mobile-document"><div data-mesh-id="content"><div id="copy">Copy</div></div></div></main>' ),
    ),
) )->toArray();
// Editor-only repairs name the original selector inside their lost-identity guard.
$scopedResponsiveCss = implode("\n", array_column(array_filter($scopedResponsive['assets'] ?? array(), static fn (array $asset): bool => 'editor' !== ($asset['stylesheet_target'] ?? '')), 'content'));
$assert(preg_match('/:where\(\.mobile-document\)\s+:where\(\.blocks-engine-attribute-[a-f0-9-]+\)>:where\(#copy\)/', $scopedResponsiveCss) && ! str_contains($scopedResponsiveCss, '[data-mesh-id="content"] > #copy'), 'zero-specificity responsive scopes retain attribute-ancestry combinators through canonical block markup');

$dataMeshGrid = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        array( 'path' => 'website/index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="assets/services.css"><main><div data-mesh-id="services-gridContainer"><div id="service-one">One</div><div id="service-two">Two</div><div id="service-three">Three</div><div id="service-four">Four</div><div id="service-five">Five</div><div id="service-six">Six</div></div></main>' ),
        array( 'path' => 'website/assets/services.css', 'kind' => 'css', 'content' => '[data-mesh-id="services-gridContainer"]{display:grid;grid-template-columns:repeat(3,1fr);gap:20px}[data-mesh-id="services-gridContainer"]>[id]{grid-column:span 1}@media(max-width:600px){[data-mesh-id="services-gridContainer"]{grid-template-columns:1fr}}' ),
    ),
) )->toArray();
$dataMeshGridMarkup = (string) ($dataMeshGrid['serialized_blocks'] ?? '');
require_once dirname(__DIR__) . '/Support/expand-compacted-selectors.php';
$dataMeshGridCss = expandCompactedSelectors(implode("\n", array_column($dataMeshGrid['assets'] ?? array(), 'content')));
preg_match('/\b(blocks-engine-attribute-[a-f0-9-]+)\b/', $dataMeshGridMarkup, $dataMeshGridMarker);
$dataMeshGridMarker = $dataMeshGridMarker[1] ?? '';
$dataMeshGridDom = new DOMDocument();
@$dataMeshGridDom->loadHTML('<html><body>' . $dataMeshGridMarkup . '</body></html>');
$dataMeshGridCascade = new \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade($dataMeshGridDom, $dataMeshGridCss);
$dataMeshGridItems = array();
foreach ( $dataMeshGridDom->getElementsByTagName('*') as $element ) {
    if ( 'span 1' === ($dataMeshGridCascade->resolve($element, array( 'grid-column' ), array())['grid-column'] ?? '') ) {
        $dataMeshGridItems[] = $element->getAttribute('id');
    }
}
$assert(
    '' !== $dataMeshGridMarker
        && array( 'service-one', 'service-two', 'service-three', 'service-four', 'service-five', 'service-six' ) === $dataMeshGridItems
        && str_contains($dataMeshGridCss, '@media(max-width:600px){:where(.' . $dataMeshGridMarker . ')')
        && ! str_contains($dataMeshGridCss, '[data-mesh-id="services-gridContainer"]'),
    'artifact stylesheet projection retains a data-addressed grid root and its direct-child combinator through the responsive cascade'
);

// Real failure shape from the Jen Derrick homepage services grid (captured
// statically): a class-less, id-less grid container identified only by an
// (unquoted) data attribute, paired child selectors that also retain a
// non-existent `interact-element` wrapper variant, positioned children with
// explicit grid-areas, and a template that collapses to one column in a
// narrow-media override. Compiled through the artifact path, the projected
// stylesheet must keep the desktop grid computing at 1440 and the single
// column at 390.
$dataMeshPositionedGrid = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        array( 'path' => 'website/index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="assets/mesh.css"><main><div data-mesh-id="services-meshinlineContent-gridContainer" data-testid="mesh-container-content"><div id="svc-copy" style="margin:65px 0 19px">Web copywriting</div><div id="svc-social">Social media copywriting</div><div id="svc-proof">Proofing &amp; editing</div><div id="svc-email">Email marketing copywriting</div><div id="svc-seo">SEO copywriting services</div><div id="svc-strategy">Content strategy</div></div></main>' ),
        array( 'path' => 'website/assets/mesh.css', 'kind' => 'css', 'content' => '[data-mesh-id=services-meshinlineContent-gridContainer]{position:static;display:grid;height:auto;width:100%;min-height:auto;grid-template-rows:repeat(10, min-content) 1fr;grid-template-columns:100%}[data-mesh-id=services-meshinlineContent-gridContainer] > [id="svc-copy"], [data-mesh-id=services-meshinlineContent-gridContainer] > interact-element > [id="svc-copy"]{position:relative;left:72px;grid-area:1 / 1 / 2 / 2;justify-self:start;align-self:start}[data-mesh-id=services-meshinlineContent-gridContainer] > [id="svc-strategy"], [data-mesh-id=services-meshinlineContent-gridContainer] > interact-element > [id="svc-strategy"]{position:relative;left:36px;grid-area:10 / 1 / 11 / 2;justify-self:start;align-self:start}@media(max-width:980px){[data-mesh-id=services-meshinlineContent-gridContainer]{grid-template-columns:1fr}[data-mesh-id=services-meshinlineContent-gridContainer] > [id="svc-copy"], [data-mesh-id=services-meshinlineContent-gridContainer] > interact-element > [id="svc-copy"]{left:20px;grid-area:1 / 1 / 2 / 2}}' ),
    ),
) )->toArray();
$dataMeshPositionedGridMarkup = (string) ($dataMeshPositionedGrid['serialized_blocks'] ?? '');
$dataMeshPositionedGridCss = implode("\n", array_column($dataMeshPositionedGrid['assets'] ?? array(), 'content'));
$dataMeshPositionedCopyMarker = '';
$dataMeshPositionedStrategyMarker = '';
if ( preg_match('/:where\(\.(blocks-engine-attribute-[a-f0-9-]+)\)>:where\(#svc-copy\)/', $dataMeshPositionedGridCss, $dataMeshPositionedCopyMarkerMatch) ) {
    $dataMeshPositionedCopyMarker = $dataMeshPositionedCopyMarkerMatch[1];
}
if ( preg_match('/:where\(\.(blocks-engine-attribute-[a-f0-9-]+)\)>:where\(#svc-strategy\)/', $dataMeshPositionedGridCss, $dataMeshPositionedStrategyMarkerMatch) ) {
    $dataMeshPositionedStrategyMarker = $dataMeshPositionedStrategyMarkerMatch[1];
}
$assert(
    '' !== $dataMeshPositionedCopyMarker
        && '' !== $dataMeshPositionedStrategyMarker
        && str_contains($dataMeshPositionedGridMarkup, $dataMeshPositionedCopyMarker)
        && str_contains($dataMeshPositionedGridMarkup, $dataMeshPositionedStrategyMarker)
        && str_contains($dataMeshPositionedGridCss, 'grid-area:1 / 1 / 2 / 2')
        && str_contains($dataMeshPositionedGridCss, 'grid-area:10 / 1 / 11 / 2')
        && str_contains($dataMeshPositionedGridCss, 'grid-template-columns:100%')
        && (bool) preg_match('/@media\(max-width:980px\)\{[^@]*:where\(\.blocks-engine-attribute-[a-f0-9-]+\)/', $dataMeshPositionedGridCss),
    'artifact stylesheet projection keeps a data-identified, positioned-child grid computing through the paired interact-element selector family'
);

$externalLayouts = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="styles.css"><main><div class="hero-visual"><div class="artifact-card"><span class="card-label">Input</span><strong>index.html</strong><span>styles.css</span><span>assets/</span></div></div></main>' ),
        array( 'path' => 'styles.css', 'kind' => 'css', 'content' => '.hero-visual{display:grid;gap:2rem}.artifact-card{display:grid;grid-template-columns:1fr auto}.artifact-card > span:not(.card-label){grid-column:2}.artifact-card > strong{grid-column:1}.artifact-card .card-label{grid-column:1 / -1}' ),
    ),
) )->toArray();
$externalLayoutPage = (string) ($externalLayouts['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$externalLayoutCard = $externalLayouts['blocks'][0] ?? array();
$externalLayoutCardChildren = $externalLayoutCard['innerBlocks'][0]['innerBlocks'] ?? array();
$externalLayoutCss = implode("\n", array_column($externalLayouts['assets'] ?? array(), 'content'));
$assert(
    str_contains($externalLayoutPage, 'hero-visual blocks-engine-css-owned-layout blocks-engine-css-owned-grid')
    && str_contains($externalLayoutPage, 'artifact-card blocks-engine-css-owned-layout')
    && ! str_contains($externalLayoutPage, 'is-layout-grid')
    && 'core/group' === ($externalLayoutCard['blockName'] ?? '')
    && 'core/group' === ($externalLayoutCard['innerBlocks'][0]['blockName'] ?? '')
    && 4 === count($externalLayoutCardChildren)
    && 'core/paragraph' === ($externalLayoutCardChildren[0]['blockName'] ?? '')
    && 'core/paragraph' === ($externalLayoutCardChildren[1]['blockName'] ?? '')
    && str_contains((string) ($externalLayoutCardChildren[1]['attrs']['className'] ?? ''), 'blocks-engine-inline-layout-carrier')
    && ! str_contains($externalLayoutPage, 'blocks-engine-css-owned-layout-item')
    && str_contains($externalLayoutCss, ':root :where(.blocks-engine-css-owned-grid)>:where(:not(h1,h2,h3,h4,h5,h6)){margin-block-start:0;margin-block-end:0}')
    && ! str_contains($externalLayoutCss, '.artifact-card > span:not(.card-label)')
    && ! str_contains($externalLayoutCss, '.artifact-card > strong'),
    'linked implicit and explicit grids retain valid paragraph layout-item carriers with grid-owned flow in canonical site-plan markup'
);

// Collapsed-paragraph cascade isolation via the source-`p` tag marker. A shared
// stylesheet carries a descendant-`p` body-copy rule (`.page-header p`) and an
// eyebrow (`.label`) that collapses to a paragraph. The projected `.page-header
// p` rule must target the source-`p` marker — carried only by elements that were
// `<p>` in the source — so it styles the real intro paragraph but never captures
// the collapsed eyebrow, which keeps its own class-owned type scale. No bare
// `.page-header p` may survive to capture the promoted paragraph.
$collapse = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="shared.css"><header class="page-header"><div class="label">Home Eyebrow</div><h1>Home</h1><p>Home intro copy.</p></header>' ),
        array( 'path' => 'about.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="shared.css"><header class="page-header"><div class="label">About Eyebrow</div><h1>About</h1><p>About intro copy.</p></header>' ),
        array( 'path' => 'shared.css', 'kind' => 'css', 'content' => '*,*::before,*::after{margin:0;padding:0}.label{display:inline-flex;gap:.5rem;font-size:.68rem;letter-spacing:.2em;text-transform:uppercase}.page-header p{font-size:1.2rem;font-style:italic}' ),
    ),
) )->toArray();
$collapseCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_values(array_filter($collapse['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '') && str_contains((string) ($asset['content'] ?? ''), 'page-header')))));
$assert(str_contains($collapseCss, 'font-size:.68rem'), 'collapsed eyebrow keeps its own class-owned font-size rule');
$assert(! preg_match('/(?:^|[\s>~+])\.page-header p\s*\{/', $collapseCss), 'no bare .page-header p rule survives to capture the collapsed eyebrow');
$assert(preg_match('/\.page-header\s+:where\(\.blocks-engine-source-p-[a-f0-9]+-\d+\)/', $collapseCss) === 1, 'descendant .page-header p is projected through the source-p tag marker so it matches only real source paragraphs');

$listStyles = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="site.css"><main><ol class="pipeline maintenance-loop"><li class="stage"><div class="stage-copy">Build source<p>Maintenance detail</p><ul class="chips"><li>HTML</li></ul><ul class="check-list"><li>Verified delivery</li></ul></div></li></ol></main>' ),
        array( 'path' => 'site.css', 'kind' => 'css', 'content' => '.stage-copy{display:grid}.maintenance-loop li > div > p{margin:.25rem 0 0;color:#c8ded3;font-size:.78rem}.check-list li{position:relative;padding:0 0 0 1.75rem;margin:0 0 .75rem;font-size:1.125rem;line-height:1.5}.check-list li::before{content:"x";position:absolute;left:0}.chips li{position:relative;padding:.25rem .75rem;margin:0 .5rem .5rem 0;font-size:.875rem}.chips li:hover{color:#123456}' ),
    ),
) )->toArray();
$findBlocks = static function (array $blocks, string $name) use (&$findBlocks): array {
    $found = array();
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( $name === ($block['blockName'] ?? '') ) {
            $found[] = $block;
        }
        $found = array_merge($found, $findBlocks($block['innerBlocks'] ?? array(), $name));
    }
    return $found;
};
$listStyleItems = $findBlocks($listStyles['blocks'] ?? array(), 'core/list-item');
$listStyleGroups = $findBlocks($listStyles['blocks'] ?? array(), 'core/group');
$listStyleCss = implode("\n", array_column($listStyles['assets'] ?? array(), 'content'));
$listStyleMarkup = (string) ($listStyles['serialized_blocks'] ?? '');
$assert(2 === count($findBlocks($listStyles['blocks'] ?? array(), 'core/list')) && 2 === count($listStyleItems) && 3 <= count($listStyleGroups) && ! str_contains($listStyleMarkup, '<!-- wp:html'), 'wrapped structural list content decomposes into editable native Groups while representable nested lists remain core/list');
$assert(str_contains($listStyleMarkup, 'tagName":"ol"') && 1 === substr_count($listStyleMarkup, 'tagName":"li"') && str_contains($listStyleMarkup, 'stage-copy blocks-engine-css-owned-layout') && str_contains($listStyleMarkup, 'blocks-engine-source-div-') && str_contains($listStyleMarkup, '>Maintenance detail</p>') && str_contains($listStyleMarkup, 'className":"chips"') && str_contains($listStyleMarkup, '>HTML</li>') && str_contains($listStyleMarkup, 'className":"check-list"') && str_contains($listStyleMarkup, '>Verified delivery</li>'), 'native structural groups retain source-tag provenance, nested list topology, and editable leaves');
$assert(str_contains($listStyleCss, 'blocks-engine-source-') && str_contains($listStyleCss, 'display:grid') && str_contains($listStyleCss, 'margin:.25rem 0 0') && str_contains($listStyleCss, 'position:relative') && str_contains($listStyleCss, 'padding:0 0 0 1.75rem') && str_contains($listStyleCss, '::before') && str_contains($listStyleCss, ':hover{color:#123456}'), 'projected author CSS continues to address native structural descendants, nested list leaves, and pseudo-elements');
$assert(isset($listStyles['source_reports']['wordpress_site_plan']) && ! str_contains((string) ($listStyles['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), '<!-- wp:html') && str_contains((string) ($listStyles['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), 'tagName":"ol"'), 'external structural-list styling survives artifact compilation through native block decomposition');
$listStyleValidity = ( new HtmlTransformer() )->transform(
    '<main><ol class="pipeline maintenance-loop"><li class="stage"><div class="stage-copy">Build source<p>Maintenance detail</p><ul class="chips"><li>HTML</li></ul><ul class="check-list"><li>Verified delivery</li></ul></div></li></ol></main>',
    array( 'static_css' => '.stage-copy{display:grid}.maintenance-loop li > div > p{margin:.25rem 0 0;color:#c8ded3;font-size:.78rem}.check-list li{position:relative;padding:0 0 0 1.75rem;margin:0 0 .75rem;font-size:1.125rem;line-height:1.5}.chips li{position:relative;padding:.25rem .75rem;margin:0 .5rem .5rem 0;font-size:.875rem}' )
)->toArray();
$assert('pass' === ($listStyleValidity['source_reports']['wp_block_validity']['status'] ?? ''), 'resolved external list-item styles serialize as Gutenberg-valid native blocks');
$directNestedList = ( new HtmlTransformer() )->transform('<ol><li>Stage<ul><li>Leaf</li></ul></li></ol>')->toArray();
$assert(2 === count($findBlocks($directNestedList['blocks'] ?? array(), 'core/list')) && 2 === count($findBlocks($directNestedList['blocks'] ?? array(), 'core/list-item')), 'direct-child nested lists continue to serialize as native nested list blocks');

$nativeTable = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        array( 'path' => 'website/index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="/table.css"><main><table><thead><tr><th>Layer</th><th>Owns</th></tr></thead><tbody><tr><th>Blocks Engine</th><td class="stack-cell">Compilation</td></tr><tr><th>Importer</th><td class="stack-cell"><div class="paragraph">Materialization</div></td></tr></tbody></table></main>' ),
        array( 'path' => 'website/table.css', 'kind' => 'css', 'content' => 'th,td{padding:1.35rem 1rem;vertical-align:top}thead th{font-size:.66rem;text-transform:uppercase}tbody th{width:22%;font-size:.9rem}tbody td{width:39%;color:#4c5851;font-size:.86rem}div.paragraph{padding-bottom:20px}@media(max-width:600px){td.stack-cell{display:block;width:100%;padding:10px 0}}' ),
    ),
) )->toArray();
$nativeTableMarkup = (string) ($nativeTable['serialized_blocks'] ?? '');
$nativeTableCss = implode("\n", array_column(array_filter($nativeTable['assets'] ?? array(), static fn (array $asset): bool => 'website/table.css' === ($asset['path'] ?? '')), 'content'));
$assert(preg_match('/<figure class="wp-block-table (blocks-engine-table-[^"]+)"><table/', $nativeTableMarkup, $nativeTableMarker) === 1 && str_contains($nativeTableMarkup, '<!-- wp:table'), 'external table stylesheet retains a native core/table with an isolated projection marker');
$assert(str_contains($nativeTableCss, '.' . ($nativeTableMarker[1] ?? '') . '>table>thead>tr:nth-child(n)>:is(td,th):nth-child(n):not(be-t-') && str_contains($nativeTableCss, '.' . ($nativeTableMarker[1] ?? '') . '>table>tbody>tr:nth-child(n)>:is(td,th):nth-child(2):not(be-t-') && ! str_contains($nativeTableCss, ':where(.' . ($nativeTableMarker[1] ?? '') . '>table>') && str_contains($nativeTableCss, 'padding:1.35rem 1rem'), 'direct th and td selectors use an isolated table class and exact path that beats .wp-block-table td/th defaults');
$assert(str_contains($nativeTableCss, 'font-size:.66rem') && str_contains($nativeTableCss, 'width:22%') && str_contains($nativeTableCss, 'width:39%'), 'thead and tbody cell selectors retain their external stylesheet presentation');
$assert(str_contains($nativeTableCss, '@media(max-width:600px)') && str_contains($nativeTableCss, '.' . ($nativeTableMarker[1] ?? '') . '>table>tbody>tr:nth-child(n)>:is(td,th):nth-child(2)') && str_contains($nativeTableCss, 'display:block;width:100%;padding:10px 0'), 'external responsive cell selectors project through the isolated native table marker');
$assert(preg_match('/<div class="paragraph (blocks-engine-source-div-[^"]+)">Materialization<\/div>/', $nativeTableMarkup, $nativeTableDescendantMarker) === 1 && str_contains($nativeTableCss, ':where(.' . ($nativeTableDescendantMarker[1] ?? '') . ')') && str_contains($nativeTableCss, 'padding-bottom:20px'), 'preserved table-cell descendants retain source-tag selector markers');
$assert('pass' === ( new Runtime() )->validateBlockSerialization($nativeTableMarkup)['status'], 'projected artifact table markup remains editor-valid');

$tableNormalization = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="table.css"><main><div class="table-wrap"><table><thead><tr><th>Header</th></tr></thead><tbody><tr><td>Body</td></tr></tbody></table></div></main>' ),
        array( 'path' => 'table.css', 'kind' => 'css', 'content' => '.table-wrap{margin-bottom:2rem}table{margin:3rem 0;border-collapse:collapse;border-spacing:0}th,td{border-bottom:1px solid #d8d9d1}' ),
    ),
) )->toArray();
$tableNormalizationMarkup = (string) ($tableNormalization['serialized_blocks'] ?? '');
$tableNormalizationCss = implode("\n", array_column(array_filter($tableNormalization['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(preg_match('/<figure class="wp-block-table (blocks-engine-table-[^"]+)">/', $tableNormalizationMarkup, $tableNormalizationMarker) === 1, 'native table normalization uses an isolated table marker');
$tableCellReset = '.' . ($tableNormalizationMarker[1] ?? '') . '>table th,.' . ($tableNormalizationMarker[1] ?? '') . '>table td{border:0}';
$tableBottomBorder = '.' . ($tableNormalizationMarker[1] ?? '') . '>table>tbody>tr:nth-child(n)>td:nth-child(n)';
$tableNormalizationCss = expandCompactedSelectors($tableNormalizationCss);
$assert(str_contains($tableNormalizationCss, '.' . ($tableNormalizationMarker[1] ?? '') . '{margin:0}') && ! str_contains($tableNormalizationCss, '.wp-block-table.' . ($tableNormalizationMarker[1] ?? '') . '{margin:0}') && str_contains($tableNormalizationCss, '.' . ($tableNormalizationMarker[1] ?? '') . '>table{border-collapse:collapse;border-spacing:0}') && str_contains($tableNormalizationCss, $tableCellReset) && str_contains($tableNormalizationCss, '.' . ($tableNormalizationMarker[1] ?? '') . '>table>thead{border-bottom:0}') && false !== strpos($tableNormalizationCss, $tableCellReset) && false !== strpos($tableNormalizationCss, $tableBottomBorder) && strpos($tableNormalizationCss, $tableCellReset) < strpos($tableNormalizationCss, $tableBottomBorder) && str_contains($tableNormalizationCss, $tableBottomBorder . ':not(be-t-'), 'collapsed border tables clear all synthetic cell sides before projected bottom-only author rules restore the source geometry');
$assert(preg_match('/\.table-wrap:not\(\.be-c-[^)]+\)\{margin-bottom:2rem\}/', $tableNormalizationCss) === 1 && preg_match('/table:not\(\.be-c-[^)]+\)\{margin:3rem 0\}/', $tableNormalizationCss) === 1 && str_contains($tableNormalizationCss, 'table{border-collapse:collapse;border-spacing:0}'), 'authored wrapper and table margins remain reset-resistant in the source stylesheet rather than becoming a broad table override');
$assert('pass' === ( new Runtime() )->validateBlockSerialization($tableNormalizationMarkup)['status'], 'table normalization preserves editor-valid native markup');

$borderedTable = ( new ArtifactCompiler() )->compile(array(
    'files' => array(
        array( 'path' => 'index.html', 'kind' => 'html', 'content' => '<link rel="stylesheet" href="table.css"><main><table><tbody><tr><td>Framed</td></tr></tbody></table></main>' ),
        array( 'path' => 'table.css', 'kind' => 'css', 'content' => 'table{border:2px solid #123456;border-collapse:collapse}td{border-bottom:1px solid #d8d9d1}' ),
    ),
) )->toArray();
$borderedTableMarkup = (string) ($borderedTable['serialized_blocks'] ?? '');
$borderedTableCss = implode("\n", array_column(array_filter($borderedTable['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(preg_match('/<figure class="wp-block-table (blocks-engine-table-[^"]+)">/', $borderedTableMarkup, $borderedTableMarker) === 1 && str_contains($borderedTableCss, '.' . ($borderedTableMarker[1] ?? '') . '>table th,.' . ($borderedTableMarker[1] ?? '') . '>table td{border:0}') && str_contains($borderedTableCss, 'table{border:2px solid #123456;border-collapse:collapse}'), 'authored table borders retain their outer frame while generated cell borders are reset');
$assert('pass' === ( new Runtime() )->validateBlockSerialization($borderedTableMarkup)['status'], 'authored bordered tables remain editor-valid');

// #2125: rules no page rewrites must be emitted once, however many pages project the stylesheet.
$sharedRules = '';
for ( $index = 0; $index < 40; ++$index ) {
    $sharedRules .= ".card-{$index}{margin:{$index}px}.quote{color:#" . sprintf('%06x', $index) . '}';
}
$sharedSize = static function (int $pages) use ($sharedRules): int {
    $files = array( array( 'path' => 'site.css', 'kind' => 'css', 'content' => $sharedRules ) );
    for ( $page = 0; $page < $pages; ++$page ) {
        $files[] = array( 'path' => 0 === $page ? 'index.html' : "page-{$page}/index.html", 'kind' => 'html', 'content' => '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body><section class="card-' . ($page % 6) . '"><p><span class="quote">&quot;</span>Page ' . $page . '</p></section></body></html>' );
    }
    $compiled = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => $files ))->toArray();
    // Only stylesheets every page loads count; a page's own rules are page-scoped.
    return array_sum(array_map(static fn (array $asset): int => str_starts_with((string) $asset['path'], 'site') && 'page' !== ($asset['compilation']['scope'] ?? '') ? strlen((string) ($asset['content'] ?? '')) : 0, $compiled['assets'] ?? array()));
};
// Pages cycle through six cards, so both sites render the same cards.
$sixPages = $sharedSize(6);
$twelvePages = $sharedSize(12);
$assert($sixPages > 0 && $twelvePages === $sixPages, "the site-wide copy of a shared stylesheet stays the same size however many pages project it (6 pages: {$sixPages} bytes, 12 pages: {$twelvePages} bytes)");

if ( $failures > 0 ) {
    exit(1);
}
fwrite(STDOUT, "Artifact author stylesheet projection unit tests passed\n");
