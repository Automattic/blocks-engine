<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator;

$fixedBackgroundLayer = ( new HtmlTransformer() )->transform(
    '<style>.page-bg{position:fixed;inset:0;z-index:-1;background:linear-gradient(180deg,#211,#000)}</style><main><div class="page-bg" aria-hidden="true"></div><section class="hero"><h1>Hero</h1></section></main>'
)->toArray();
$fixedBackgroundLayerMarkup = (string) ($fixedBackgroundLayer['serialized_blocks'] ?? '');
$assert(str_contains($fixedBackgroundLayerMarkup, 'page-bg'), 'fixed background visual layer keeps its CSS-addressable class');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*page-bg[^"]*"/', $fixedBackgroundLayerMarkup), 'fixed background visual layer materializes as an empty group wrapper for source CSS');
$fixedBackgroundEditorCss = implode("\n", array_map(static fn (array $asset): string => 'editor-static-state' === ($asset['source'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fixedBackgroundLayer['assets'] ?? array()));
$assert(str_contains($fixedBackgroundLayerMarkup, 'blocks-engine-empty-visual-group') && str_contains($fixedBackgroundEditorCss, '.blocks-engine-empty-visual-group.wp-block-group__placeholder{min-height:0!important}') && str_contains($fixedBackgroundEditorCss, '.block-editor-block-list__block>div:not([class]):not([id]):not([style]):has(>.blocks-engine-empty-visual-group.wp-block-group__placeholder){display:contents}'), 'empty painted groups retain source positioning while their WordPress transport wrapper cannot reserve flow geometry');
$assert(str_contains($fixedBackgroundEditorCss, '.blocks-engine-empty-visual-group.wp-block-group__placeholder>*{display:none!important}'), 'painted source layers withhold core empty-group variation pickers so they do not stack layout controls in the editor');
$assert(str_contains($fixedBackgroundEditorCss, '.blocks-engine-empty-visual-group.wp-block-group__placeholder>.components-placeholder.is-large{display:none!important}'), 'painted source layers override Core’s large empty-group placeholder display rule in the editor');
// Reserving height for a withheld picker displaces every following block, which
// moves the whole source composition down the editor canvas.

$authoredLayoutBackgroundLayer = ( new HtmlTransformer() )->transform(
    '<style>.hero{display:flex;position:relative}.hero-bg{position:absolute;inset:0;z-index:-1;background:linear-gradient(180deg,#211,#000)}</style><main><div class="hero"><div class="hero-bg"></div><h1>Hero</h1></div></main>'
)->toArray();
$authoredLayoutBackgroundLayerMarkup = (string) ($authoredLayoutBackgroundLayer['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*hero-bg[^"]*blocks-engine-empty-visual-group[^"]*"/', $authoredLayoutBackgroundLayerMarkup) || 1 === preg_match('/<div class="[^"]*wp-block-group[^"]*blocks-engine-empty-visual-group[^"]*hero-bg[^"]*"/', $authoredLayoutBackgroundLayerMarkup), 'contentless painted layers inside authored flex layouts use the empty-visual-group classification');
$assert(str_contains($authoredLayoutBackgroundLayerMarkup, '<h1') && str_contains($authoredLayoutBackgroundLayerMarkup, 'Hero'), 'authored flex content beside a painted empty layer remains native');

$styleOnlyVisualShell = ( new HtmlTransformer() )->transform(
    '<style>.footer-wrap{background:#000}.footer-wrap .container{padding:40px 0}</style><main><div class="footer-wrap"><div class="container"><style>.footer-wrap{min-height:80px}</style></div></div></main>'
)->toArray();
$styleOnlyVisualShellMarkup = (string) ($styleOnlyVisualShell['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*footer-wrap[^"]*"/', $styleOnlyVisualShellMarkup), 'visual shell containing only stylesheet metadata keeps its outer source wrapper');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*container[^"]*"/', $styleOnlyVisualShellMarkup), 'visual shell containing only stylesheet metadata keeps its nested source wrapper');
$assert(! str_contains($styleOnlyVisualShellMarkup, '<style') && ! str_contains($styleOnlyVisualShellMarkup, '<!-- wp:html'), 'stylesheet metadata does not materialize as visible block content');

// Theme options can mention columns without making their wrapper a column layout.
foreach ( array( 'theme-single-column-width-full', 'theme_single_columns_width_full' ) as $unrelatedColumnClass ) {
    $ordinaryDocument = ( new HtmlTransformer() )->transform(
        '<div class="document ' . $unrelatedColumnClass . '"><div class="page"><h1>About</h1><p>Story</p></div><div class="notice"><p>Notice</p></div><div class="widget"><p>Widget</p></div></div>'
    )->toArray();
    $assert('core/group' === ($ordinaryDocument['blocks'][0]['blockName'] ?? ''), 'an unrelated column fragment in ' . $unrelatedColumnClass . ' keeps normal document flow');
    $assert(
        array( 'core/group', 'core/group', 'core/group' ) === array_column($ordinaryDocument['blocks'][0]['innerBlocks'] ?? array(), 'blockName'),
        'ordinary document children do not become equal-width columns for ' . $unrelatedColumnClass
    );
}

$explicitColumnClass = ( new HtmlTransformer() )->transform(
    '<div class="layout columns featured"><div><p>First</p></div><div><p>Second</p></div></div>'
)->toArray();
$assert('core/columns' === ($explicitColumnClass['blocks'][0]['blockName'] ?? ''), 'a complete columns class token retains semantic column recognition');

$classOwnedGrid = ( new HtmlTransformer() )->transform('<style>.hero-inner{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(260px,.9fr);gap:4rem}</style><main><div class="hero-inner"><div>Text</div><div>Art</div></div></main>')->toArray();
$classOwnedGridMarkup = (string) ($classOwnedGrid['serialized_blocks'] ?? '');
$assert(str_contains($classOwnedGridMarkup, 'hero-inner'), 'class-owned CSS grid keeps the source class');
$assert(! str_contains($classOwnedGridMarkup, 'is-layout-grid'), 'class-owned CSS grid avoids WP layout classes that override exact source tracks');

$explicitGridPlacement = ( new HtmlTransformer() )->transform('<style>.essay{display:grid;grid-template-columns:1fr minmax(0,900px) 320px;gap:3rem}.essay__body{grid-column:2}.essay__side{grid-column:3}</style><main><div class="essay"><article class="essay__body">Body</article><aside class="essay__side">Sidebar</aside></div></main>')->toArray();
$explicitGridPlacementMarkup = (string) ($explicitGridPlacement['serialized_blocks'] ?? '');
$assert(str_contains($explicitGridPlacementMarkup, 'wp-block-group') && str_contains($explicitGridPlacementMarkup, 'essay') && str_contains($explicitGridPlacementMarkup, 'blocks-engine-css-owned-layout'), 'explicitly positioned grid children retain their core group track container');
$assert(! str_contains($explicitGridPlacementMarkup, '<!-- wp:columns'), 'explicitly positioned grid children do not become flex-based core columns');

$classOwnedFlex = ( new HtmlTransformer() )->transform('<style>.hero{display:flex;align-items:center;min-height:100vh}</style><main><section class="hero"><div>Text</div></section></main>')->toArray();
$classOwnedFlexMarkup = (string) ($classOwnedFlex['serialized_blocks'] ?? '');
$assert(str_contains($classOwnedFlexMarkup, 'hero'), 'class-owned CSS flex keeps the source class');
$assert(! str_contains($classOwnedFlexMarkup, 'is-layout-flex'), 'class-owned CSS flex avoids WP layout classes that override exact source layout');

$dataAncestryLayout = ( new HtmlTransformer() )->transform('<style>[data-layout="grid"]{display:grid;grid-template-rows:100px}[data-layout="grid"] > [id="hero"]{position:relative;grid-area:2 / 1 / 3 / 2}</style><main><div data-layout="grid"><section id="hero"><p>Hero</p></section></div></main>')->toArray();
$dataAncestryCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $dataAncestryLayout['assets'] ?? array()));
$assert(str_contains($dataAncestryCss, ':where(#hero)') && str_contains($dataAncestryCss, 'position:relative'), 'source-proven data-attribute ancestry projects onto a surviving matched element ID');
$assert(str_contains($dataAncestryCss, ':where(.blocks-engine-attribute-') && ! str_contains($dataAncestryCss, '[data-layout="grid"]{') && str_contains((string) ($dataAncestryLayout['serialized_blocks'] ?? ''), 'blocks-engine-attribute-'), 'direct data-attribute layout selectors project through deterministic structural marker classes');

$dataAttributeFlex = ( new HtmlTransformer() )->transform('<style>[data-label="copy"]{flex-grow:1}</style><main><div style="display:flex"><div data-label="copy"><p>A flexible label</p></div></div></main>')->toArray();
$dataAttributeFlexCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $dataAttributeFlex['assets'] ?? array()));
$assert(str_contains($dataAttributeFlexCss, ':where(.blocks-engine-attribute-') && str_contains($dataAttributeFlexCss, 'flex-grow:1') && ! str_contains($dataAttributeFlexCss, '[data-label="copy"]'), 'data-attribute selectors carrying flex growth project through deterministic structural marker classes');
$assert(str_contains((string) ($dataAttributeFlex['serialized_blocks'] ?? ''), 'blocks-engine-attribute-') && 'pass' === ($dataAttributeFlex['source_reports']['wp_block_validity']['status'] ?? ''), 'flex growth attribute projection survives valid Gutenberg serialization');

$dataAttributePointerTarget = ( new HtmlTransformer() )->transform('<style>[data-mesh-id$="inlineContent"]{pointer-events:none;position:relative}[data-mesh-id$="gridContainer"]{display:grid}[data-mesh-id$="gridContainer"] > *{pointer-events:auto}</style><main><div data-mesh-id="header-inlineContent"><div data-mesh-id="header-gridContainer"><div id="menu"><a href="/contact">Contact</a></div><p id="copy">Copy</p></div></div></main>')->toArray();
$dataAttributePointerTargetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $dataAttributePointerTarget['assets'] ?? array()));
$pointerTargetDom = new DOMDocument();
@$pointerTargetDom->loadHTML('<html><body>' . (string) ($dataAttributePointerTarget['serialized_blocks'] ?? '') . '</body></html>');
$pointerTargetCascade = new \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade($pointerTargetDom, $dataAttributePointerTargetCss);
$pointerTargets = array( 'none' => 0, 'auto' => array() );
foreach ( $pointerTargetDom->getElementsByTagName('*') as $element ) {
    $pointerEvents = $pointerTargetCascade->resolve($element, array( 'pointer-events' ), array())['pointer-events'] ?? '';
    if ( 'none' === $pointerEvents ) ++$pointerTargets['none'];
    if ( 'auto' === $pointerEvents ) $pointerTargets['auto'][] = $element->getAttribute('id');
}
$assert(array( 'none' => 1, 'auto' => array( 'menu', 'copy' ) ) === $pointerTargets, 'data-attribute interaction boundaries retain disabled-container and enabled-child hit targeting after selector projection');
$assert(str_contains((string) ($dataAttributePointerTarget['serialized_blocks'] ?? ''), 'blocks-engine-attribute-') && 'pass' === ($dataAttributePointerTarget['source_reports']['wp_block_validity']['status'] ?? ''), 'pointer-event attribute projection survives valid Gutenberg serialization');

$mixedIdentityPointerTarget = ( new HtmlTransformer() )->transform('<style>[data-mesh-id$="-gridContainer"] > *{pointer-events:auto}</style><main><div data-mesh-id="header-gridContainer"><div id="menu"><a href="/contact">Contact</a></div><div><p>Copy</p></div></div></main>')->toArray();
$mixedIdentityPointerCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $mixedIdentityPointerTarget['assets'] ?? array()));
$assert(str_contains($mixedIdentityPointerCss, ':where(#menu)') && str_contains($mixedIdentityPointerCss, ':where(.blocks-engine-attribute-') && ! str_contains($mixedIdentityPointerCss, '[data-mesh-id$="-gridContainer"]'), 'data-attribute ancestry projects mixed ID and marker targets without retaining dead source ancestry');
$assert(str_contains((string) ($mixedIdentityPointerTarget['serialized_blocks'] ?? ''), 'blocks-engine-attribute-') && 'pass' === ($mixedIdentityPointerTarget['source_reports']['wp_block_validity']['status'] ?? ''), 'mixed-identity pointer targets retain projection markers through valid Gutenberg serialization');

$fallbackAttributeFlex = ( new HtmlTransformer() )->transform('<style>label[data-hook="checkbox-core"] div[data-hook="label-wrapper"]{flex-grow:1}</style><form method="post" action="#"><label data-hook="checkbox-core"><input type="checkbox" name="consent"><div data-hook="label-wrapper">Consent copy</div></label><button type="submit">Send</button></form>')->toArray();
$fallbackAttributeFlexCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fallbackAttributeFlex['assets'] ?? array()));
$fallbackAttributeFlexHtml = implode("\n", array_map(static fn (array $fallback): string => (string) ($fallback['html'] ?? ''), $fallbackAttributeFlex['fallbacks'] ?? array()));
$assert(str_contains($fallbackAttributeFlexHtml, 'data-hook="label-wrapper"') && str_contains($fallbackAttributeFlexHtml, 'blocks-engine-attribute-'), 'data-attribute projection markers survive inside bounded fallback islands');
$assert(str_contains($fallbackAttributeFlexCss, ':where(.blocks-engine-attribute-') && str_contains($fallbackAttributeFlexCss, 'flex-grow:1') && 'pass' === ($fallbackAttributeFlex['source_reports']['wp_block_validity']['status'] ?? ''), 'bounded fallback attribute projection remains styled and Gutenberg-valid');

$fallbackTagReset = ( new HtmlTransformer() )->transform('<style>p{margin:0}label[data-hook="checkbox-core"] div[data-hook="label-wrapper"]{flex-grow:1}</style><form method="post" action="#"><label data-hook="checkbox-core"><input type="checkbox"><div data-hook="label-wrapper"><p>Consent copy</p></div></label><button type="submit">Send</button></form>')->toArray();
$fallbackTagResetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fallbackTagReset['assets'] ?? array()));
$fallbackTagResetHtml = implode("\n", array_map(static fn (array $fallback): string => (string) ($fallback['html'] ?? ''), $fallbackTagReset['fallbacks'] ?? array()));
$assert(str_contains($fallbackTagResetHtml, '<p class="blocks-engine-source-p-') && str_contains($fallbackTagResetCss, ':where(.blocks-engine-source-p-') && str_contains($fallbackTagResetCss, '{margin:0}'), 'source tag projection markers preserve authored resets on descendants inside bounded fallback islands');

$settledAttributeState = ( new HtmlTransformer() )->transform('<style>.animated:not([data-state="done"]){animation:fade 1s backwards paused}@keyframes fade{from{opacity:0}to{opacity:1}}</style><main><div class="animated" data-state="done"><img src="hero.jpg" alt="Hero"></div><div class="animated"><p>Pending</p></div></main>')->toArray();
$settledAttributeStateCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $settledAttributeState['assets'] ?? array()));
$assert(str_contains($settledAttributeStateCss, ':not(.blocks-engine-attribute-state-') && str_contains((string) ($settledAttributeState['serialized_blocks'] ?? ''), 'blocks-engine-attribute-state-'), 'negated data-attribute state selectors preserve source matching through specificity-equivalent marker classes');
$assert('pass' === ($settledAttributeState['source_reports']['wp_block_validity']['status'] ?? ''), 'settled data-attribute state projection preserves valid Gutenberg serialization');

$emptyDataLayoutCarrier = ( new HtmlTransformer() )->transform('<style>[data-mesh-id="header"]{height:auto;min-height:83px}</style><header id="site-header"><div><div data-mesh-id="header"></div></div></header>')->toArray();
$emptyDataLayoutCarrierCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyDataLayoutCarrier['assets'] ?? array()));
$assert(str_contains((string) ($emptyDataLayoutCarrier['serialized_blocks'] ?? ''), 'blocks-engine-attribute-'), 'empty data-addressed layout carriers survive as editable structural groups');
$assert(str_contains($emptyDataLayoutCarrierCss, ':where(.blocks-engine-attribute-') && str_contains($emptyDataLayoutCarrierCss, 'min-height:83px'), 'empty data-addressed layout carriers retain projected box geometry');

$separatorResult = ( new HtmlTransformer() )->transform('<main><hr class="wp-block-separator has-alpha-channel-opacity has-css-opacity divider"></main>')->toArray();
$separatorMarkup = (string) ($separatorResult['serialized_blocks'] ?? '');
$separatorAttrs = $separatorResult['blocks'][0]['attrs'] ?? array();
$assert('divider' === ($separatorAttrs['className'] ?? ''), 'separator filters generated core classes from promoted className');
$assert(str_contains($separatorMarkup, 'class="wp-block-separator has-alpha-channel-opacity has-css-opacity divider"'), 'separator emits canonical generated classes plus source divider class exactly once');
$assert(1 === substr_count($separatorMarkup, 'has-alpha-channel-opacity'), 'separator serialization emits has-alpha-channel-opacity exactly once');
$assert(1 === substr_count($separatorMarkup, 'has-css-opacity'), 'separator serialization emits has-css-opacity exactly once');
$assert(! str_contains($separatorMarkup, 'wp-block-separator divider wp-block-separator'), 'separator serialization does not duplicate generated classes');

$boundedSeparator = ( new HtmlTransformer() )->transform('<main><hr class="rule" style="max-width:var(--max);margin:0 auto"></main>')->toArray();
$boundedSeparatorAttrs = $boundedSeparator['blocks'][0]['attrs'] ?? array();
$boundedSeparatorMarkup = (string) ($boundedSeparator['serialized_blocks'] ?? '');
$boundedSeparatorCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $boundedSeparator['assets'] ?? array()));
$assert(array('top' => '0', 'bottom' => '0') === ($boundedSeparatorAttrs['style']['spacing']['margin'] ?? null) && ! isset($boundedSeparatorAttrs['style']['dimensions']), 'separator keeps only spacing supported by its canonical core block attributes');
$assert(! str_contains($boundedSeparatorMarkup, 'margin-left:auto') && ! str_contains($boundedSeparatorMarkup, 'max-width:var(--max)') && str_contains($boundedSeparatorCss, 'margin-left:auto !important') && str_contains($boundedSeparatorCss, 'margin-right:auto !important') && str_contains($boundedSeparatorCss, 'max-width:var(--max) !important'), 'separator moves unsupported horizontal and width geometry to its generated carrier stylesheet');

$boundedColumn = ( new HtmlTransformer() )->transform(
    '<main><div class="column-row" style="display:flex"><article class="bounded-column"><h2>Article</h2><p>Body</p></article><aside><p>Aside</p></aside></div></main>',
    array('static_css' => ':root{--measure:42rem}.bounded-column{max-width:var(--measure);padding:1rem}')
)->toArray();
$boundedColumnBlock = $boundedColumn['blocks'][0]['innerBlocks'][0] ?? array();
$boundedColumnAttrs = $boundedColumnBlock['attrs'] ?? array();
$boundedColumnMarkup = (string) ($boundedColumn['serialized_blocks'] ?? '');
$boundedColumnCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $boundedColumn['assets'] ?? array()));
$assert('core/group' === ($boundedColumnBlock['blockName'] ?? '') && str_contains((string) ($boundedColumnAttrs['className'] ?? ''), 'bounded-column') && 'article' === ($boundedColumnAttrs['tagName'] ?? ''), 'CSS-owned flex rows retain semantic article children through core/group');
$assert(! isset($boundedColumnAttrs['style']['dimensions']['maxWidth']) && ! str_contains($boundedColumnMarkup, 'max-width:var(--measure)'), 'column omits max-width unsupported by its canonical Gutenberg save wrapper');
$assert(str_contains($boundedColumnCss, '.bounded-column{max-width:var(--measure);padding:1rem}'), 'generated stylesheet retains the exact class-owned column max-width geometry');
$assert('pass' === ($boundedColumn['source_reports']['wp_block_validity']['status'] ?? ''), 'bounded column serialization passes canonical Gutenberg wrapper validity');

$inlineSvgVisualWrapper = ( new HtmlTransformer() )->transform(
    '<main><section class="visual-region"><div class="map-layer"><div class="map-image" style="background-image:url(assets/map.png)"><svg><path d="M0 0h1v1z"></path></svg></div></div></section></main>'
)->toArray();
$serializedInlineSvgVisualWrapper = (string) ($inlineSvgVisualWrapper['serialized_blocks'] ?? '');
$assert(str_contains($serializedInlineSvgVisualWrapper, 'visual-region'), 'HTML transform preserves CSS-addressable visual wrapper classes');
$assert(str_contains($serializedInlineSvgVisualWrapper, 'map-layer'), 'HTML transform preserves nested visual wrapper classes');
$assert(str_contains($serializedInlineSvgVisualWrapper, 'map-image'), 'HTML transform preserves background-image visual leaf classes when inline SVG children are present');

$backgroundContainer = ( new HtmlTransformer() )->transform(
    '<main><section class="hero" style="height:640px;background-image:url(assets/hero.jpg)"><div class="content"><h1>Hero</h1><p>Body</p></div></section></main>'
)->toArray();
$serializedBackgroundContainer = (string) ($backgroundContainer['serialized_blocks'] ?? '');
$backgroundContainerCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $backgroundContainer['assets'] ?? array()));
$assert(! str_contains($serializedBackgroundContainer, 'blocks-engine-background-image'), 'background images on content containers do not become in-flow image children');
$assert(str_contains($serializedBackgroundContainer, 'class="wp-block-cover hero') && str_contains($serializedBackgroundContainer, 'class="wp-block-group content'), 'gated background heroes emit core/cover while retaining their CSS-addressable content wrapper');
$assert(! str_contains($backgroundContainerCss, 'background-image:url(assets/hero.jpg)'), 'cover-consumed background paint is not duplicated in the generated author stylesheet');

$emptyBackgroundVisual = ( new HtmlTransformer() )->transform(
    '<main><div class="map-image" style="width:640px;height:320px;background-image:url(assets/map.png)" aria-label="Service area"></div></main>'
)->toArray();
$serializedEmptyBackgroundVisual = (string) ($emptyBackgroundVisual['serialized_blocks'] ?? '');
$assert(str_contains($serializedEmptyBackgroundVisual, 'blocks-engine-background-image'), 'empty background visual elements remain editable image blocks');

// Slice 4 case 1: a gated hero serializes to the exact canonical core/cover
// shape and passes the pure-PHP save-shape validator.
$coverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background-image:url(https://example.com/hero.jpg);background-size:cover;min-height:480px"><h1>Build</h1><p>Ship faster with blocks.</p></section>'
)->toArray();
$coverHeroSerialized = (string) ($coverHero['serialized_blocks'] ?? '');
$expectedCoverHeroSerialized = '<!-- wp:cover {"className":"hero blocks-engine-cover-source-padding blocks-engine-cover-inherit-color","url":"https://example.com/hero.jpg","alt":"","dimRatio":0,"minHeight":480,"tagName":"section","metadata":{"blocksEngineCoverFile":{"src":"https://example.com/hero.jpg"},"name":"Build"}} --><section class="wp-block-cover hero blocks-engine-cover-source-padding blocks-engine-cover-inherit-color" style="min-height:480px"><img class="wp-block-cover__image-background" alt="" src="https://example.com/hero.jpg" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim-0 has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Build</h1><!-- /wp:heading --><!-- wp:paragraph --><p>Ship faster with blocks.</p><!-- /wp:paragraph --></div></section><!-- /wp:cover -->';
$assert($expectedCoverHeroSerialized === $coverHeroSerialized, 'gated hero serializes to the exact canonical core/cover golden', $coverHeroSerialized);
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($coverHero['blocks'] ?? array()), 'canonical hero cover passes save-shape validation');

// Slice 4 case 2: a uniform dim overlay moves to cover attributes and the
// overlay span without retaining a second background paint on the hero.
$dimCoverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background:linear-gradient(rgba(0,0,0,0.5),rgba(0,0,0,0.5)),url(https://example.com/hero.jpg) center/cover;min-height:480px"><h1>Build</h1><p>Ship faster with blocks.</p></section>'
)->toArray();
$dimCoverBlock = $dimCoverHero['blocks'][0] ?? array();
$dimCoverAttrs = is_array($dimCoverBlock['attrs'] ?? null) ? $dimCoverBlock['attrs'] : array();
$dimCoverCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $dimCoverHero['assets'] ?? array()));
$assert(50 === ($dimCoverAttrs['dimRatio'] ?? null), 'dim overlay cover records dimRatio 50', json_encode($dimCoverAttrs));
$assert('#000000' === ($dimCoverAttrs['customOverlayColor'] ?? null), 'dim overlay cover records the uniform custom overlay color', json_encode($dimCoverAttrs));
$assert(str_contains((string) ($dimCoverBlock['innerHTML'] ?? ''), '<span aria-hidden="true" class="wp-block-cover__background has-background-dim" style="background-color:#000000"></span>'), 'dim overlay cover paints the overlay span with the custom color');
$assert(! isset($dimCoverAttrs['style']['color']['gradient']) && ! isset($dimCoverAttrs['style']['color']['background']), 'dim overlay cover attrs do not retain hero background paint', json_encode($dimCoverAttrs));
$assert(! str_contains($dimCoverCss, 'background') && ! str_contains($dimCoverCss, 'gradient') && ! str_contains($dimCoverCss, 'hero.jpg'), 'dim overlay cover generated author CSS does not double-paint the hero', $dimCoverCss);

// Slice 4 case 3: a repeating texture remains byte-identical to trunk's
// core/group serialization and never enters the cover path.
$repeatingTexture = ( new HtmlTransformer() )->transform(
    '<div style="background-image:url(https://example.com/texture.png);background-repeat:repeat"><h2>Pricing</h2><p>Plans</p></div>'
)->toArray();
$repeatingTextureSerialized = (string) ($repeatingTexture['serialized_blocks'] ?? '');
$expectedRepeatingTextureSerialized = '<!-- wp:group {"className":"be-inline-geometry-1863c29b68a4c6e8"} --><div class="wp-block-group be-inline-geometry-1863c29b68a4c6e8"><!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Pricing</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Plans</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$assert($expectedRepeatingTextureSerialized === $repeatingTextureSerialized, 'repeating texture preserves byte-identical trunk core/group serialization', $repeatingTextureSerialized);
$assert('core/group' === ($repeatingTexture['blocks'][0]['blockName'] ?? null) && ! str_contains($repeatingTextureSerialized, '<!-- wp:cover'), 'repeating texture is rejected from core/cover');

// Slice 4 case 4: a cover may wrap a recognized two-column content split while
// both wrappers retain canonical save() shapes.
$columnsCoverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background-image:url(https://example.com/hero.jpg);background-size:cover;min-height:480px"><div class="hero-columns" style="display:flex;gap:24px"><div><h2>Build</h2><p>Plan</p></div><div><h2>Ship</h2><p>Launch</p></div></div></section>'
)->toArray();
$columnsCoverBlock = $columnsCoverHero['blocks'][0] ?? array();
$assert('core/cover' === ($columnsCoverBlock['blockName'] ?? null) && 'core/group' === ($columnsCoverBlock['innerBlocks'][0]['blockName'] ?? null), 'core/cover wraps the CSS-owned core group', json_encode($columnsCoverBlock));
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($columnsCoverHero['blocks'] ?? array()), 'cover with nested columns passes save-shape validation');

// Slice 4 case 5: an empty background container keeps the tagged core/image
// projection and never enters the text-bearing cover path.
$emptyCoverCandidate = ( new HtmlTransformer() )->transform(
    '<div style="background-image:url(https://example.com/decor.png);background-size:cover;min-height:400px"></div>'
)->toArray();
$emptyCoverCandidateSerialized = (string) ($emptyCoverCandidate['serialized_blocks'] ?? '');
$expectedEmptyCoverCandidateSerialized = '<!-- wp:group {"className":"be-inline-geometry-b82468ff211c3240 be-inline-geometry-49ee7bd51de1ad4f blocks-engine-background-image-host","style":{"dimensions":{"minHeight":"400px"}}} --><div class="wp-block-group be-inline-geometry-b82468ff211c3240 be-inline-geometry-49ee7bd51de1ad4f blocks-engine-background-image-host" style="min-height:400px"><!-- wp:image {"className":"blocks-engine-background-image blocks-engine-background-image-cover be-inline-geometry-42df0e077e6dc8cd blocks-engine-synthetic-image-figure","scale":"cover"} --><figure class="wp-block-image blocks-engine-background-image blocks-engine-background-image-cover be-inline-geometry-42df0e077e6dc8cd blocks-engine-synthetic-image-figure blocks-engine-image"><img src="https://example.com/decor.png" alt="" style="object-fit:cover"/></figure><!-- /wp:image --></div><!-- /wp:group -->';
$assert($expectedEmptyCoverCandidateSerialized === $emptyCoverCandidateSerialized, 'empty background container preserves exact tagged core/image serialization', $emptyCoverCandidateSerialized);
$assert('core/image' === ($emptyCoverCandidate['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) && 'blocks-engine-background-image blocks-engine-background-image-cover be-inline-geometry-42df0e077e6dc8cd blocks-engine-synthetic-image-figure' === ($emptyCoverCandidate['blocks'][0]['innerBlocks'][0]['attrs']['className'] ?? null) && ! str_contains($emptyCoverCandidateSerialized, '<!-- wp:cover'), 'empty background container retains the tagged core/image path without core/cover');

// A capture sentinel is not a drawable image. Keep the authored carrier box,
// but do not turn its unavailable decorative paint into a broken core/image.
$neutralBackground = ( new HtmlTransformer() )->transform(
    '<main><div class="hero" style="position:relative;height:400px;background-image:url(about:blank);background-size:cover"></div></main>'
)->toArray();
$neutralBackgroundSerialized = (string) ($neutralBackground['serialized_blocks'] ?? '');
$neutralBackgroundCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $neutralBackground['assets'] ?? array()));
$assert(str_contains($neutralBackgroundSerialized, 'blocks-engine-empty-visual-group') && ! str_contains($neutralBackgroundSerialized, '<!-- wp:image') && ! str_contains($neutralBackgroundSerialized, 'about:blank'), 'about:blank decorative backgrounds retain their carrier without materializing a broken image');
$assert(str_contains($neutralBackgroundCss, 'height:400px') && str_contains($neutralBackgroundCss, 'position:relative'), 'about:blank decorative backgrounds retain the carrier geometry');
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($neutralBackground['blocks'] ?? array()), 'about:blank decorative background carrier passes save-shape validation');
$neutralLayeredBackground = ( new HtmlTransformer() )->transform(
    '<main><div style="height:400px;background:linear-gradient(#fff,#000),url(about:blank)"></div></main>'
)->toArray();
$neutralLayeredSerialized = (string) ($neutralLayeredBackground['serialized_blocks'] ?? '');
$assert(str_contains($neutralLayeredSerialized, 'linear-gradient(#fff,#000),url(about:blank)') && ! str_contains($neutralLayeredSerialized, '<!-- wp:image'), 'neutralized image layers do not discard an accompanying gradient paint');

// Slice 4 L6: support-derived color and spacing declarations retain canonical
// wrapper attribute order before the cover-owned min-height declaration.
$styledCoverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background-image:url(https://example.com/hero.jpg);background-size:cover;min-height:480px;padding:24px;background-color:#123456"><h1>Build</h1></section>'
)->toArray();
$styledCoverBlock = $styledCoverHero['blocks'][0] ?? array();
$styledCoverOpeningContent = (string) ($styledCoverBlock['innerContent'][0] ?? '');
$styledCoverOpeningEnd = strpos($styledCoverOpeningContent, '>');
$styledCoverWrapperOpening = false === $styledCoverOpeningEnd ? '' : substr($styledCoverOpeningContent, 0, $styledCoverOpeningEnd + 1);
$styledCoverCss = implode("\n", array_column($styledCoverHero['assets'] ?? array(), 'content'));
$assert(str_contains($styledCoverWrapperOpening, 'class="wp-block-cover hero blocks-engine-cover-source-padding blocks-engine-cover-inherit-color be-inline-geometry-') && str_contains($styledCoverWrapperOpening, 'padding-top:24px;padding-right:24px;padding-bottom:24px;padding-left:24px;min-height:480px') && str_contains($styledCoverCss, 'background-color:#123456 !important'), 'styled cover carries metadata-rejected background while retaining spacing and min-height order', $styledCoverWrapperOpening);
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($styledCoverHero['blocks'] ?? array()), 'styled cover passes save-shape validation');

$asideContainer = ( new HtmlTransformer() )->transform(
    '<main><aside class="sidebar"><h2>Docs</h2><nav><a href="/start">Start</a><a href="/api">API</a></nav></aside><section><h1>Content</h1></section></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$asideSerialized = (string) ($asideContainer['serialized_blocks'] ?? '');
$assert('success' === ($asideContainer['status'] ?? ''), 'semantic aside containers convert without strict fallback failures', (string) ($asideContainer['status'] ?? ''));
$assert(array() === ($asideContainer['fallbacks'] ?? array()), 'semantic aside containers are treated as layout wrappers, not unsupported fallbacks');
$assert(str_contains($asideSerialized, 'sidebar'), 'semantic aside container preserves CSS-addressable sidebar class');
$assert(str_contains($asideSerialized, '<!-- wp:navigation'), 'semantic aside container preserves nested navigation patterns');

$sidebarFormLayout = ( new HtmlTransformer() )->transform(
    '<main><div class="contact-content"><!-- left rail --><aside class="contact-sidebar"><h2>Booking</h2><p>Email us.</p></aside><!-- form pane --><div class="contact-form-wrap"><h2>Contact</h2><form><label>Name<input name="name"></label><button type="submit">Send</button></form></div></div></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => true,
    )
)->toArray();
$sidebarFormSerialized = (string) ($sidebarFormLayout['serialized_blocks'] ?? '');
$assert(str_contains($sidebarFormSerialized, '<!-- wp:columns'), 'sidebar plus form layouts convert to native columns instead of one raw HTML island');
$assert(str_contains($sidebarFormSerialized, 'contact-sidebar'), 'sidebar plus form layout preserves sidebar class on the column wrapper');
$assert(str_contains($sidebarFormSerialized, 'contact-form-wrap'), 'sidebar plus form layout preserves form-side class on the column wrapper');

$bodyStateProjection = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="fixed-shell no-header-page"><div class="wrapper"><div class="main-wrap"><p>Content</p></div></div></body></html>',
    array( 'static_css' => '.no-header-page .main-wrap{padding-top:80px}body.fixed-shell .main-wrap{background:#fff}' )
)->toArray();
$bodyStateSerialized = (string) ($bodyStateProjection['serialized_blocks'] ?? '');
$bodyStateCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $bodyStateProjection['assets'] ?? array()));
$assert(str_contains($bodyStateSerialized, 'wrapper') && !str_contains($bodyStateSerialized, 'fixed-shell') && !str_contains($bodyStateSerialized, 'no-header-page'), 'document body state stays separate from converted root blocks');
$assert(str_contains($bodyStateCss, '.no-header-page .main-wrap{padding-top:80px}'), 'body-state descendant selectors continue matching beneath the projected root block state');
$assert(str_contains($bodyStateCss, 'body.fixed-shell .main-wrap{background:#fff}'), 'explicit body-state selectors retain their ancestor and specificity');

// Webflow-style `<body class="body">` with `.body{background}`: body paint
// propagates to the canvas behind negative z-index layers, so it must stay on
// the rendered body rather than painting every projected root block.
$bodySubjectProjection = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body"><div class="main-wrapper"><section class="hero"><figure class="hero-bg" style="position:absolute;inset:0;z-index:-2"><img src="hero.jpg" alt=""></figure><div class="gradient-bg" style="position:absolute;inset:0;z-index:-1"></div><h1>Hero</h1></section></div></body></html>',
    array( 'static_css' => '.body{background-color:#f0f0f0;color:#333}body.body{font-size:16px}.body .hero{position:relative}' )
)->toArray();
$bodySubjectSerialized = (string) ($bodySubjectProjection['serialized_blocks'] ?? '');
$bodySubjectCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $bodySubjectProjection['assets'] ?? array()));
$assert(str_contains($bodySubjectSerialized, 'main-wrapper') && !str_contains($bodySubjectSerialized, 'main-wrapper body'), 'body classes are not copied onto unrelated subjects');
$assert(str_contains($bodySubjectCss, '.body .hero{position:relative}'), 'body-class descendant selectors keep matching beneath the projected root block');
$assert(str_contains($bodySubjectCss, '.body{background-color:#f0f0f0;color:#333}'), 'body-subject class rules retain their state and class specificity');
$assert(str_contains($bodySubjectCss, 'body.body{font-size:16px}'), 'type-qualified body-subject rules retain their type specificity');

$sharedBodyClassProjection = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body"><div class="card"><div class="body">Card body</div></div></body></html>',
    array( 'static_css' => '.body{padding:4px}' )
)->toArray();
$sharedBodyClassCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $sharedBodyClassProjection['assets'] ?? array()));
$assert(str_contains($sharedBodyClassCss, '.body{padding:4px}'), 'body classes shared with content elements keep their class subject');

// A capture that records responsive document variants copies the source body's
// classes onto each variant root so body-scoped rules keep applying inside that
// branch. Those roots stand in for the body rather than sharing its class with
// content, so body-subject rules must still reach the rendered body instead of
// painting the projected root blocks over the negative z-index hero layers.
$variantBodySubject = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body">'
    . '<div class="data-blocks-engine-capture-desktop-document body"><div class="main-wrapper"><section class="hero"><figure class="hero-bg" style="position:absolute;inset:0;z-index:-2"><img src="hero.jpg" alt=""></figure><div class="gradient-bg" style="position:absolute;inset:0;z-index:-1"></div><h1>Hero</h1></section></div></div>'
    . '<div class="data-blocks-engine-capture-mobile-document body"><div class="main-wrapper"><section class="hero"><h1>Hero</h1></section></div></div>'
    . '</body></html>',
    array( 'static_css' => '.body{background-color:#f0f0f0;flex-flow:column;font-family:Georgia,serif}.body .hero{position:relative}@media (max-width:479px){.body{display:flex}}' )
)->toArray();
$variantBodySubjectSerialized = (string) ($variantBodySubject['serialized_blocks'] ?? '');
$variantBodySubjectCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $variantBodySubject['assets'] ?? array()));
$assert(str_contains($variantBodySubjectSerialized, 'data-blocks-engine-capture-desktop-document body'), 'captured document variant roots keep the projected body class for descendant matching');
$assert(str_contains($variantBodySubjectCss, ':where(body).body{background-color:#f0f0f0;flex-flow:column;font-family:Georgia,serif}'), 'synthetic document variant classes target the real body without losing state or class specificity');
$assert(str_contains($variantBodySubjectCss, '@media (max-width:479px){:where(body).body{display:flex}}'), 'conditional variant body-subject rules retain their state');
$assert(str_contains($variantBodySubjectCss, '.body .hero{position:relative}'), 'body-class descendant selectors keep matching inside a captured document variant');

$escapedVariantBodySubject = (new HtmlTransformer())->transform(
    '<body class="paint:canvas"><div class="data-blocks-engine-capture-desktop-document paint:canvas"><p>Content</p></div></body>',
    array('static_css' => '.paint\\:canvas{background-color:#f0f0f0}')
)->toArray();
$escapedVariantBodyCss = implode("\n", array_column($escapedVariantBodySubject['assets'] ?? array(), 'content'));
$assert(str_contains($escapedVariantBodyCss, ':where(body).paint\\:canvas{background-color:#f0f0f0}'), 'escaped body class subjects keep canvas ownership when copied onto synthetic document variants');

$variantSharedBodyClass = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body"><div class="data-blocks-engine-capture-desktop-document body"><div class="card"><div class="body">Card body</div></div></div></body></html>',
    array( 'static_css' => '.body{padding:4px;background-color:#f0f0f0}' )
)->toArray();
$variantSharedBodyClassCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $variantSharedBodyClass['assets'] ?? array()));
$assert(str_contains($variantSharedBodyClassCss, '.body{padding:4px;background-color:#f0f0f0}'), 'a body class genuinely shared with content keeps its subject even beneath a document variant root');
$assert(!str_contains($variantSharedBodyClassCss, 'body:not('), 'a genuine shared class paints both source subjects without duplicated canvas compensation');

$artifactGeometry = $compiler->compile(
    array(
        'schema'         => ArtifactCompiler::INPUT_SCHEMA,
        'generated_html' => '<main><section class="feature" style="width:75%;max-width:72rem;aspect-ratio:16 / 9"><p>Geometry</p></section></main>',
    )
)->toArray();
$artifactGeometryAssets = is_array($artifactGeometry['assets'] ?? null) ? $artifactGeometry['assets'] : array();
$artifactGeometryCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactGeometryAssets));
$artifactGeometryMarkup = (string) ($artifactGeometry['serialized_blocks'] ?? '');
$assert(str_contains($artifactGeometryMarkup, 'be-inline-geometry-'), 'artifact compiler serializes geometry carrier classes into primary block output', $artifactGeometryMarkup);
$assert(str_contains($artifactGeometryCss, 'width:75%') && str_contains($artifactGeometryCss, 'max-width:72rem') && str_contains($artifactGeometryCss, 'aspect-ratio:16 / 9'), 'artifact compiler exposes carrier CSS in primary assets', $artifactGeometryCss);
$artifactPlanCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactGeometry['source_reports']['wordpress_site_plan']['assets'] ?? array()));
$assert(str_contains($artifactPlanCss, 'width:75%') && str_contains($artifactPlanCss, 'max-width:72rem'), 'canonical plan carries the primary geometry asset');

$artifactGeometryCascade = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><p id="target" style="width:30rem">Cascade</p></main></body></html>',
            'site.css' => '#target{width:12rem}.authored-important{width:8rem!important}',
        ),
    )
)->toArray();
$geometryAssetIndex = null;
$authorAssetIndex = null;
foreach (($artifactGeometryCascade['assets'] ?? array()) as $index => $asset) {
    if (str_contains((string) ($asset['content'] ?? ''), '.be-inline-geometry-')) {
        $geometryAssetIndex = $index;
    }
    if ('site.css' === ($asset['path'] ?? '')) {
        $authorAssetIndex = $index;
    }
}
$assert(is_int($geometryAssetIndex) && is_int($authorAssetIndex) && $geometryAssetIndex < $authorAssetIndex, 'artifact compiler orders geometry carriers before authored CSS to preserve !important cascade');

// Canonical block style attributes (#261 / #259): core blocks must carry a
// structured `style` OBJECT (style.typography/color/spacing/border) plus the
// `layout` attribute, never a raw inline `style` STRING. Anything unmappable to
// a block support rides on `className`, and responsive/JS-revealed base hidden
// states (display:none) are never frozen onto content-bearing elements.
$canonicalStyleResult = ( new HtmlTransformer() )->transform(
    '<style>.class-owned-flex{display:flex;flex-direction:column;gap:1rem}.frozen-panel{display:none;visibility:hidden;height:0;overflow:hidden}.frozen-trigger:hover + .frozen-panel{display:block;visibility:visible;height:auto;overflow:visible}</style>'
    . '<main>'
    . '<h2 class="eyebrow" style="font-size:2rem;color:#c0392b;font-weight:700">Styled heading</h2>'
    . '<p class="lede" style="color:#222;line-height:1.6;text-align:center;font-family:var(--font-mono)">Styled paragraph</p>'
    . '<div class="hero" style="display:flex;gap:1rem;padding:2rem;background:#101010;color:#fff;position:fixed;inset:0;overflow:hidden">'
    . '<h3>Hero heading</h3><p>Hero content</p></div>'
    . '<div class="class-owned-flex"><p>Class-owned layout</p></div>'
    . '<nav class="main-nav" style="display:none;gap:1.6rem"><a href="/a">Home</a></nav>'
    . '<div class="frozen-trigger">Reveal panel</div><section id="canonical-frozen-panel" class="frozen-panel"><p>Recovered panel</p></section>'
    . '</main>'
)->toArray();

$collectStyleViolations = static function (array $blocks) use (&$collectStyleViolations): array {
    $violations = array();
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        $style = $block['attrs']['style'] ?? null;
        if ( is_string($style) ) {
            $violations[] = ($block['blockName'] ?? '?') . ' => ' . $style;
        }
        $violations = array_merge($violations, $collectStyleViolations($block['innerBlocks'] ?? array()));
    }
    return $violations;
};

$findBlock = static function (array $blocks, string $name) use (&$findBlock): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( ($block['blockName'] ?? '') === $name ) {
            return $block;
        }
        $found = $findBlock($block['innerBlocks'] ?? array(), $name);
        if ( null !== $found ) {
            return $found;
        }
    }
    return null;
};

// Guard: no emitted core block carries a raw string `style` attribute.
$styleViolations = $collectStyleViolations($canonicalStyleResult['blocks']);
$assert(array() === $styleViolations, 'core blocks must never emit a raw style string', implode('; ', $styleViolations));
$assert(! str_contains($canonicalStyleResult['serialized_blocks'], 'style="display:'), 'serialized blocks must not carry a raw display style', $canonicalStyleResult['serialized_blocks']);

// Positive: a styled heading maps to canonical typography + color.
$heading = $findBlock($canonicalStyleResult['blocks'], 'core/heading');
$assert(is_array($heading), 'styled heading block is emitted');
$assert(is_array($heading['attrs']['style'] ?? null), 'heading style is a canonical object');
assertSame('2rem', $heading['attrs']['style']['typography']['fontSize'] ?? null, 'heading font-size maps to style.typography.fontSize');
assertSame('700', $heading['attrs']['style']['typography']['fontWeight'] ?? null, 'heading font-weight maps to style.typography.fontWeight');
assertSame('#c0392b', $heading['attrs']['style']['color']['text'] ?? null, 'heading color maps to style.color.text');

// Positive: a styled paragraph maps to canonical color.
$paragraph = $findBlock($canonicalStyleResult['blocks'], 'core/paragraph');
$assert(is_array($paragraph), 'styled paragraph block is emitted');
$assert(is_array($paragraph['attrs']['style'] ?? null), 'paragraph style is a canonical object');
assertSame('#222', $paragraph['attrs']['style']['color']['text'] ?? null, 'paragraph color maps to style.color.text');
assertSame('var(--font-mono)', $paragraph['attrs']['style']['typography']['fontFamily'] ?? null, 'paragraph font-family maps to style.typography.fontFamily');
assertSame('center', $paragraph['attrs']['style']['typography']['textAlign'] ?? null, 'paragraph text-align maps to native typography text alignment');
$assert(str_contains((string) ($paragraph['innerHTML'] ?? ''), 'has-text-align-center'), 'paragraph saved markup carries native text alignment class');
$assert(str_contains((string) ($paragraph['innerHTML'] ?? ''), 'font-family:var(--font-mono)'), 'paragraph saved markup carries canonical font-family style');

// Positive + negative: display:flex maps to layout; unmappable props (position,
// inset, overflow) drop to className instead of a raw style string; the mappable
// color/padding still ride canonically.
$findBlockByClass = static function (array $blocks, string $class) use (&$findBlockByClass): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        $classes = preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) ?: array();
        if ( in_array($class, $classes, true) ) {
            return $block;
        }
        $found = $findBlockByClass($block['innerBlocks'] ?? array(), $class);
        if ( null !== $found ) {
            return $found;
        }
    }
    return null;
};

$hero = $findBlockByClass($canonicalStyleResult['blocks'], 'hero');
$assert(is_array($hero), 'styled container block is emitted');
$assert('core/group' === ($hero['blockName'] ?? null) && ! isset($hero['attrs']['layout']), 'display:flex routes CSS-owned layout containers to core/group without core layout support');
$assert(str_contains((string) ($hero['attrs']['className'] ?? ''), 'blocks-engine-css-owned-layout'), 'CSS-owned core groups carry the scoped neutralization marker');
$assert(str_contains((string) ($hero['attrs']['className'] ?? ''), 'hero'), 'container className is preserved for unmappable CSS');

$cachedStyleTransformer = new HtmlTransformer();
$cachedStyleFirst = $cachedStyleTransformer->transform(
    '<main><section class="hero"><p>First</p></section></main>',
    array('static_css' => '.hero{color:#111}')
)->toArray();
$cachedStyleSecond = $cachedStyleTransformer->transform(
    '<main><section class="hero"><p>Second</p></section></main>',
    array('static_css' => '.hero{color:#222}')
)->toArray();
$cachedStyleFirstHero = $findBlockByClass($cachedStyleFirst['blocks'], 'hero');
$cachedStyleSecondHero = $findBlockByClass($cachedStyleSecond['blocks'], 'hero');
assertSame('#111', $cachedStyleFirstHero['attrs']['style']['color']['text'] ?? null, 'presentation cache resolves first transform static CSS');
assertSame('#222', $cachedStyleSecondHero['attrs']['style']['color']['text'] ?? null, 'presentation cache resets between transforms');

$responsiveClassResult = (new HtmlTransformer())->transform(
    '<main><section class="responsive-panel"><p>Responsive panel</p></section></main>',
    array('static_css' => '.responsive-panel{display:flex;flex-direction:row;padding:40px 80px;color:#111}@media (max-width:800px){.responsive-panel{flex-direction:column;padding-left:16px;color:#222}}')
)->toArray();
$responsivePanel = $findBlockByClass($responsiveClassResult['blocks'], 'responsive-panel');
$assert(is_array($responsivePanel), 'responsive class-owned container block is emitted');
$assert(! isset($responsivePanel['attrs']['layout']), 'responsive class-owned layout is not frozen into block supports', json_encode($responsivePanel['attrs'] ?? array()));
$assert(! isset($responsivePanel['attrs']['style']['spacing']['padding']), 'responsive class-owned padding is not frozen into block supports', json_encode($responsivePanel['attrs'] ?? array()));
$assert(! isset($responsivePanel['attrs']['style']['color']['text']), 'responsive class-owned color is not frozen into block supports', json_encode($responsivePanel['attrs'] ?? array()));
$assert(! str_contains((string) ($responsivePanel['innerHTML'] ?? ''), 'padding-'), 'responsive class-owned padding remains stylesheet-owned', (string) ($responsivePanel['innerHTML'] ?? ''));

$responsiveInlineResult = (new HtmlTransformer())->transform(
    '<main><section class="responsive-panel" style="padding-left:12px"><p>Inline override</p></section></main>',
    array('static_css' => '.responsive-panel{padding:40px 80px}@media (max-width:800px){.responsive-panel{padding-left:16px}}')
)->toArray();
$responsiveInlinePanel = $findBlockByClass($responsiveInlineResult['blocks'], 'responsive-panel');
assertSame('12px', $responsiveInlinePanel['attrs']['style']['spacing']['padding']['left'] ?? null, 'explicit inline padding retains canonical block support priority');
$assert(! isset($responsiveInlinePanel['attrs']['style']['spacing']['padding']['right']), 'class-owned padding shorthand is not promoted beside an inline responsive override', json_encode($responsiveInlinePanel['attrs'] ?? array()));

$classOwnedFlex = $findBlockByClass($canonicalStyleResult['blocks'], 'class-owned-flex');
$assert(is_array($classOwnedFlex), 'class-owned flex container block is emitted');
$assert(! isset($classOwnedFlex['attrs']['layout']), 'class-owned flex CSS does not synthesize a WordPress layout attribute');

// A base display:none without source reveal evidence remains authored rather than
// being globally repaired into an exposed navigation state.
$nav = $findBlock($canonicalStyleResult['blocks'], 'core/navigation');
$assert(is_array($nav), 'navigation block is emitted');
$assert(! is_string($nav['attrs']['style'] ?? null), 'navigation style is never a raw string');
$navStyle = $nav['attrs']['style'] ?? array();
$assert(! (is_array($navStyle) && isset($navStyle['display'])), 'navigation must not freeze display:none');
$frozen = $canonicalStyleResult['source_reports']['html']['frozen_hidden_state'] ?? array();
$frozenPanel = array_values(array_filter($frozen, static fn (array $finding): bool => '#canonical-frozen-panel' === ($finding['editor_selector'] ?? '') && array('display:none', 'visibility:hidden', 'height:0', 'overflow:hidden') === ($finding['declarations'] ?? array())));
$assert(1 === count($frozenPanel), 'the canonical revealable panel is surfaced once with its complete recovery finding');

$editorStaticStateResult = (new HtmlTransformer())->transform(
    '<main><section id="process"><p class="reveal feature-copy">Revealed copy</p><p class="animated-copy">Animated copy</p></section></main>',
    array('static_css' => '#process{background:#111;padding:4rem}@media(max-width:600px){#process{padding:2rem}}.reveal{opacity:0;transform:translateY(2rem);transition:opacity .5s}.reveal.is-visible{opacity:1;transform:none}.animated-copy{transform:translateY(115%);animation:slide-up .9s forwards}@keyframes slide-up{to{transform:none}}')
)->toArray();
$editorStaticStateAsset = current(array_filter(
    $editorStaticStateResult['assets'] ?? array(),
    static fn (array $asset): bool => 'editor-static-state' === ($asset['source'] ?? '')
));
$assert(is_array($editorStaticStateAsset) && 'editor' === ($editorStaticStateAsset['stylesheet_target'] ?? null), 'editor static-state repair is an explicit editor-only stylesheet asset');
$editorStaticStateCss = (string) ($editorStaticStateAsset['content'] ?? '');
$assert(str_contains($editorStaticStateCss, 'animation-delay:-999999s!important') && str_contains($editorStaticStateCss, ':root .reveal.feature-copy{opacity:1!important;transform:none!important}'), 'editor static-state CSS settles authored animation and restores conversion-proven hidden content', $editorStaticStateCss);
$editorAnchorProcess = ':where\\(\\.blocks-engine-editor-anchor-process\\):not\\(#be-i-\\d+\\):where\\(:not\\(#process\\)\\)';
$assert(str_contains((string) ($editorStaticStateResult['serialized_blocks'] ?? ''), 'blocks-engine-editor-anchor-process') && 1 === preg_match('/' . $editorAnchorProcess . '\\{background:#111;padding:4rem\\}/', $editorStaticStateCss) && 1 === preg_match('/@media\\(max-width:600px\\)\\{' . $editorAnchorProcess . '\\{padding:2rem\\}\\}/', $editorStaticStateCss), 'editor static-state CSS projects authored anchor selectors onto deterministic Gutenberg wrapper classes at authored id specificity', $editorStaticStateCss);

$hiddenRichTextMarker = (new HtmlTransformer())->transform('<style>.scroll-target span{display:none}</style><div class="scroll-target"><span>Bottom of page</span></div>')->toArray();
$hiddenRichTextCss = implode("\n", array_column($hiddenRichTextMarker['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($hiddenRichTextMarker['serialized_blocks'] ?? ''), 'blocks-engine-hidden-richtext-marker') && str_contains($hiddenRichTextCss, ':where(.blocks-engine-hidden-richtext-marker){display:none!important}'), 'hidden RichText selector carriers collapse their synthetic paragraph instead of adding an empty editable line');

$hiddenEmptyResult = (new HtmlTransformer())->transform(
    '<main><div class="caption" style="display:none;font-size:90%"></div>'
    . '<div id="runtime-panel" style="display:none"></div>'
    . '<div id="anchor-panel" style="display:none"></div>'
    . '<div class="responsive-panel" style="display:none"></div></main>',
    array(
        'runtime_dom_selectors' => array('#runtime-panel'),
        'static_css' => '@media (min-width:600px){.responsive-panel{display:block}}',
    )
)->toArray();
$assert(null === $findBlockByClass($hiddenEmptyResult['blocks'], 'caption'), 'inert hidden empty elements are pruned instead of becoming empty groups');
$assert(is_array($findBlockByClass($hiddenEmptyResult['blocks'], 'responsive-panel')), 'responsive-revealed hidden empty elements remain available at their visible breakpoint');
$assert(str_contains($hiddenEmptyResult['serialized_blocks'], 'id="runtime-panel"'), 'runtime-targeted hidden empty elements preserve their identifiers');
$assert(! str_contains($hiddenEmptyResult['serialized_blocks'], 'id="anchor-panel"'), 'an unreferenced hidden empty named container is pruned');

$emptyFeatureShellResult = (new HtmlTransformer())->transform(
    '<header><div class="empty-search-shell"><div class="container"><span></span></div></div>'
    . '<div class="mini-cart"></div><div class="real-search-shell"><input type="search" aria-label="Search"></div>'
    . '<div class="cart-status">2 items</div><div id="runtime-cart" class="cart"></div></header>',
    array('runtime_dom_selectors' => array('#runtime-cart'))
)->toArray();
$emptyFeatureShellSerialized = (string) ($emptyFeatureShellResult['serialized_blocks'] ?? '');
$assert(! str_contains($emptyFeatureShellSerialized, 'empty-search-shell'), 'empty search chrome and its wrapper subtree are pruned');
$assert(! str_contains($emptyFeatureShellSerialized, 'mini-cart'), 'empty cart chrome is pruned instead of becoming an empty group');
$assert(str_contains($emptyFeatureShellSerialized, '<!-- wp:search') && str_contains($emptyFeatureShellSerialized, '"className":"real-search-shell"') && str_contains($emptyFeatureShellSerialized, '"label":"Search"'), 'a bounded real search control converts to native search semantics');
$assert(str_contains($emptyFeatureShellSerialized, '2 items'), 'cart chrome carrying visible state remains authored content');
$assert(str_contains($emptyFeatureShellSerialized, 'runtime-cart'), 'runtime-bound empty cart shells remain available to their behavior owner');

$layoutFeatureShellResult = (new HtmlTransformer())->transform(
    '<header class="toolbar"><div class="empty-search-shell"></div><nav><a href="/">Home</a></nav><div class="mini-cart"></div></header>',
    array('static_css' => '.toolbar{display:flex;justify-content:space-between}.mini-cart{display:inline-block;vertical-align:middle}')
)->toArray();
$layoutFeatureShellSerialized = (string) ($layoutFeatureShellResult['serialized_blocks'] ?? '');
$assert(str_contains($layoutFeatureShellSerialized, 'empty-search-shell'), 'empty feature chrome participating in author-owned layout remains available to preserve sibling placement');
$assert(str_contains($layoutFeatureShellSerialized, 'mini-cart'), 'empty inline feature chrome with explicit vertical alignment remains available to preserve the inline baseline');

$runtimeGeometryResult = (new HtmlTransformer())->transform(
    '<main><div id="runtime-geometry" style="width:290px !important;height:62px !important"></div></main>',
    array('runtime_dom_selectors' => array('#runtime-geometry'))
)->toArray();
$findBlockByAnchor = static function (array $blocks, string $anchor) use (&$findBlockByAnchor): ?array {
    foreach ($blocks as $block) {
        if (! is_array($block)) continue;
        if ($anchor === ($block['attrs']['anchor'] ?? '')) return $block;
        $found = $findBlockByAnchor($block['innerBlocks'] ?? array(), $anchor);
        if (null !== $found) return $found;
    }
    return null;
};
$runtimeGeometryBlock = $findBlockByAnchor($runtimeGeometryResult['blocks'], 'runtime-geometry');
$runtimeGeometryCss = implode("\n", array_column(array_filter($runtimeGeometryResult['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(is_array($runtimeGeometryBlock) && 'core/group' === ($runtimeGeometryBlock['blockName'] ?? ''), 'runtime-targeted empty geometry remains represented as a Group');
$assert(! str_contains((string) ($runtimeGeometryBlock['innerHTML'] ?? ''), 'style='), 'runtime Group saved markup does not duplicate arbitrary geometry that core save cannot reproduce');
$assert(str_contains($runtimeGeometryCss, 'width:290px !important') && str_contains($runtimeGeometryCss, 'height:62px !important'), 'runtime Group geometry remains preserved by its generated carrier stylesheet');
$assert(! str_contains($runtimeGeometryCss, '!important !important'), 'runtime Group carrier emits valid priority for source-important geometry');

fwrite(STDOUT, "layout-and-style contract passed.\n");
