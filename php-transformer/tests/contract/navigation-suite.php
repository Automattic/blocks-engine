<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$navigationResult = ( new HtmlTransformer() )->transform('<nav class="primary"><a href="/about">About</a><a href="/contact">Contact</a></nav>')->toArray();
$navigationBlock = $navigationResult['blocks'][0] ?? array();
$assert('core/navigation' === ($navigationBlock['blockName'] ?? null), 'navigation conversion still emits a navigation block');
$assert(2 === count($navigationBlock['innerBlocks'] ?? array()), 'navigation conversion still preserves direct navigation links');
$assert('About' === ($navigationBlock['innerBlocks'][0]['attrs']['label'] ?? null), 'navigation conversion still preserves link labels');
$assert('/about' === ($navigationBlock['innerBlocks'][0]['attrs']['url'] ?? null), 'navigation conversion still preserves link URLs');

$anchorResponsiveNavigation = ( new HtmlTransformer() )->transform('<nav class="hidden md:flex"><a href="/about">About</a><a href="/contact">Contact</a><button class="md:hidden" aria-label="Menu" aria-expanded="false"><span></span><span></span><span></span></button></nav>')->toArray();
$listResponsiveNavigation = ( new HtmlTransformer() )->transform('<nav class="hidden md:flex"><ul><li><a href="/about">About</a></li><li><a href="/contact">Contact</a></li></ul><button class="md:hidden" aria-label="Menu" aria-expanded="false"><span></span><span></span><span></span></button></nav>')->toArray();
$anchorResponsiveClassName = (string) ( $anchorResponsiveNavigation['blocks'][0]['attrs']['className'] ?? '' );
$listResponsiveClassName = (string) ( $listResponsiveNavigation['blocks'][0]['attrs']['className'] ?? '' );
$assert(str_contains($anchorResponsiveClassName, 'blocks-engine-anchor-items-navigation'), 'responsive direct-anchor navigation is marked to preserve block link display');
$assert(! str_contains($listResponsiveClassName, 'blocks-engine-anchor-items-navigation'), 'responsive list navigation does not receive the direct-anchor marker');

$socialLinksResult = ( new HtmlTransformer() )->transform('<style>.social-links .social-item{display:inline-block;width:22px;height:22px;margin:0 11px 0 0}</style><ul class="social-links"><li class="social-item"><a href="https://github.com/Automattic" aria-label="GitHub"><svg width="22" height="22" aria-hidden="true"></svg></a></li><li class="social-item"><a href="https://www.instagram.com/wordpress/" title="Instagram"><svg width="22" height="22" aria-hidden="true"></svg></a></li></ul>')->toArray();
$socialLinksBlock = $socialLinksResult['blocks'][0] ?? array();
$assert('core/social-links' === ($socialLinksBlock['blockName'] ?? null), 'explicit social profile clusters convert to core/social-links instead of generic navigation');
$assert('github' === ($socialLinksBlock['innerBlocks'][0]['attrs']['service'] ?? null) && 'instagram' === ($socialLinksBlock['innerBlocks'][1]['attrs']['service'] ?? null), 'social profile hosts map to WordPress social-link service semantics');
$assert('GitHub' === ($socialLinksBlock['innerBlocks'][0]['attrs']['label'] ?? null) && 'Instagram' === ($socialLinksBlock['innerBlocks'][1]['attrs']['label'] ?? null), 'icon-only social links retain accessible profile labels');
$socialLinksMarkup = (string) ($socialLinksResult['serialized_blocks'] ?? '');
$assert(str_contains((string) ($socialLinksBlock['className'] ?? $socialLinksBlock['attrs']['className'] ?? ''), 'is-style-logos-only'), 'image-backed social clusters use core logos-only presentation instead of adding provider backgrounds');
$assert('has-normal-icon-size' === ($socialLinksBlock['attrs']['size'] ?? null) && str_contains($socialLinksMarkup, 'has-normal-icon-size'), 'explicit source icon dimensions select the nearest core Social Links size preset');
$assert(in_array('social-item', explode(' ', (string) ($socialLinksBlock['innerBlocks'][0]['attrs']['className'] ?? '')), true), 'social-link children retain their structural item class where core renders it');
$assert(str_contains((string) ($socialLinksBlock['attrs']['className'] ?? ''), 'blocks-engine-source-social-item-spacing'), 'structural social items mark the wrapper so source item spacing remains authoritative');
$socialLinksCss = implode("\n", array_column($socialLinksResult['assets'] ?? array(), 'content'));
$assert(str_contains($socialLinksCss, '.wp-block-social-links.blocks-engine-source-social-item-spacing{gap:0}'), 'engine support CSS neutralizes the core default gap without adding invalid saved styles');
$assert(str_contains($socialLinksCss, '.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-style-logos-only .wp-social-link{background-image:none;background-color:transparent}'), 'logos-only social links drop source sprite backgrounds without !important');
$assert(! str_contains($socialLinksMarkup, 'style="gap:') && ! str_contains($socialLinksMarkup, '<li ') && ! str_contains($socialLinksMarkup, '<a href='), 'social-link children preserve their dynamic empty-save contract inside the canonical social-links wrapper');
$assert('pass' === ($socialLinksResult['source_reports']['wp_block_validity']['status'] ?? ''), 'dynamic social-link children and their static parent remain WordPress-valid');

$visibleSocialLabels = ( new HtmlTransformer() )->transform('<div class="social-links"><a href="https://github.com/Automattic/blocks-engine"><i class="icon-github"></i>Blocks Engine</a><a href="https://github.com/Automattic/static-site-importer"><i class="icon-github"></i>Static Site Importer</a></div>')->toArray();
$assert(str_contains((string) ($visibleSocialLabels['serialized_blocks'] ?? ''), 'class="wp-block-social-links has-visible-labels social-links blocks-engine-social-source-non-list blocks-engine-social-source-inline-items blocks-engine-social-source-cluster"'), 'social-links save markup carries the canonical has-visible-labels class when labels are shown');

$spanSocialSource = '<span class="wsite-social wsite-social-default"><a class="wsite-social-item wsite-social-facebook" href="https://www.facebook.com/tasteandtravelitaly" aria-label="Facebook"><span class="wsite-social-item-inner"></span></a><a class="wsite-social-item wsite-social-twitter" href="//#" aria-label="Twitter"><span class="wsite-social-item-inner"></span></a><a class="wsite-social-item wsite-social-instagram" href="https://instagram.com/tasteandtravel_italy" aria-label="Instagram"><span class="wsite-social-item-inner"></span></a><a class="wsite-social-item wsite-social-mail" href="mailto:hello@example.com" aria-label="Mail"><span class="wsite-social-item-inner"></span></a></span>';
$spanSocialResult = ( new HtmlTransformer() )->transform($spanSocialSource)->toArray();
$spanSocialBlock = $spanSocialResult['blocks'][0] ?? array();
$spanSocialServices = array_map(static fn(array $link): string => (string) ($link['attrs']['service'] ?? ''), $spanSocialBlock['innerBlocks'] ?? array());
$assert('core/social-links' === ($spanSocialBlock['blockName'] ?? null), 'inline social clusters convert to core/social-links instead of empty mark hooks');
$assert(array( 'facebook', 'twitter', 'instagram', 'mail' ) === $spanSocialServices, 'explicit labeled social placeholders infer their service while mailto maps to mail', json_encode($spanSocialServices));
$assert(str_contains((string) ($spanSocialBlock['attrs']['className'] ?? ''), 'is-style-logos-only'), 'empty generated-content inners count as icon-only social presentation');
$assert('has-small-icon-size' === ($spanSocialBlock['attrs']['size'] ?? null), 'icon-font social clusters default to compact core size when source icons are not measured bitmaps');
$assert(! str_contains((string) ($spanSocialResult['serialized_blocks'] ?? ''), '<mark'), 'icon-font inner spans are not lowered to mark');

$placeholderSocialSource = '<style>.footer-social{display:flex;gap:14px}.footer-social a{display:inline-flex;width:32px;height:32px}</style><div class="footer-social"><a href="#" aria-label="LinkedIn"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="X / Twitter"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="YouTube"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="GitHub"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a></div>';
// Empty SVGs request core artwork; authored paths are covered by the SVG parity tests.
$placeholderSocialSource = str_replace('<path d="M0 0h1v1z"/>', '', $placeholderSocialSource);
$placeholderSocialResult = ( new HtmlTransformer() )->transform($placeholderSocialSource)->toArray();
$placeholderSocialBlock = $placeholderSocialResult['blocks'][0] ?? array();
$placeholderSocialServices = array_map(static fn(array $link): string => (string) ($link['attrs']['service'] ?? ''), $placeholderSocialBlock['innerBlocks'] ?? array());
$placeholderSocialUrls = array_map(static fn(array $link): string => (string) ($link['attrs']['url'] ?? ''), $placeholderSocialBlock['innerBlocks'] ?? array());
$placeholderSocialLabels = array_map(static fn(array $link): string => (string) ($link['attrs']['label'] ?? ''), $placeholderSocialBlock['innerBlocks'] ?? array());
$assert('core/social-links' === ($placeholderSocialBlock['blockName'] ?? null), 'explicit labeled social placeholders convert to core/social-links');
$assert(array( 'linkedin', 'x', 'youtube', 'github' ) === $placeholderSocialServices, 'social placeholder services infer from accessible labels', json_encode($placeholderSocialServices));
$assert(array( '#', '#', '#', '#' ) === $placeholderSocialUrls, 'social placeholder URLs survive unchanged', json_encode($placeholderSocialUrls));
$assert(array( 'LinkedIn', 'X / Twitter', 'YouTube', 'GitHub' ) === $placeholderSocialLabels, 'social placeholder accessible labels survive', json_encode($placeholderSocialLabels));
$assert(str_contains((string) ($placeholderSocialBlock['attrs']['className'] ?? ''), 'is-style-logos-only'), 'labeled SVG placeholders retain logos-only presentation');

$descriptiveSocialSource = '<div class="footer-socials"><a href="#" aria-label="Driftwood Roasters on Instagram"><svg><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="Driftwood Roasters on X / Twitter"><svg><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="Driftwood Roasters on Facebook"><svg><path d="M0 0h1v1z"/></svg></a></div>';
$descriptiveSocialSource = str_replace('<path d="M0 0h1v1z"/>', '', $descriptiveSocialSource);
$descriptiveSocialResult = ( new HtmlTransformer() )->transform($descriptiveSocialSource)->toArray();
$descriptiveSocialServices = array_map(static fn(array $link): string => (string) ($link['attrs']['service'] ?? ''), $descriptiveSocialResult['blocks'][0]['innerBlocks'] ?? array());
$assert(array( 'instagram', 'x', 'facebook' ) === $descriptiveSocialServices, 'descriptive accessible labels resolve complete social service tokens, including one-character aliases', json_encode($descriptiveSocialServices));

$unknownPlaceholderSocial = ( new HtmlTransformer() )->transform('<div class="footer-social"><a href="#" aria-label="Community"><svg aria-hidden="true"></svg></a></div>')->toArray();
$assert('core/social-links' !== ($unknownPlaceholderSocial['blocks'][0]['blockName'] ?? null), 'unknown placeholder labels do not fabricate social services');

$ordinaryFooterLinks = ( new HtmlTransformer() )->transform('<nav aria-label="Company"><a href="/about">About</a><a href="/contact">Contact</a></nav>')->toArray();
$assert('core/navigation' === ($ordinaryFooterLinks['blocks'][0]['blockName'] ?? null), 'ordinary navigation does not become social links without profile-host or social-cluster semantics');

// core/navigation emits its own item markup, so a builder wrapper that carried
// the menu's type and colour does not survive and its rule matches nothing.
// Recover that presentation onto the native counterpart, and deliver it as CSS:
// shell identity compares block markup across documents, so a per-page value in
// that markup would split one shared template part into several.
$navInherited = ( new HtmlTransformer() )->transform(
    '<style>body{font-family:Arial;font-size:10px;color:#000}.labelBox{color:rgb(238,255,255);font-family:helvetica-w01-roman;font-size:15.75px}</style>'
    . '<body><header><nav class="menu navbar" aria-label="Main"><ul>'
    . '<li><div class="labelBox"><a href="/features">Features</a></div></li>'
    . '<li><div class="labelBox"><a href="/benefits">Benefits</a></div></li>'
    . '</ul></nav></header></body>'
)->toArray();
$navInheritedCss = implode("\n", array_column($navInherited['assets'] ?? array(), 'content'));
$navInheritedMarkup = (string) ($navInherited['serialized_blocks'] ?? '');
$assert(str_contains($navInheritedCss, '.wp-block-navigation__container>.wp-block-navigation-item>div') && str_contains($navInheritedCss, '{color:rgb(238,255,255);font-family:helvetica-w01-roman;font-size:15.75px}') && str_contains($navInheritedMarkup, '"boxes":[{"tag":"div"'), 'menu presentation stays on its retained native source wrapper rather than freezing the inherited anchor');
$assert(! str_contains($navInheritedCss, '.wp-block-navigation.menu.navbar .wp-block-navigation-item__content{color:#000') && ! str_contains($navInheritedCss, 'font-family:Arial;font-size:10px}'), 'recovery reads the source menu rather than the document default that surrounds it');
preg_match('/<!--\s*wp:navigation\s*(\{.*?\})\s*-->/s', $navInheritedMarkup, $navInheritedAttrs);
$navInheritedBlock = $navInheritedAttrs[1] ?? '';
$assert('' !== $navInheritedBlock && ! str_contains($navInheritedBlock, 'customTextColor') && ! str_contains($navInheritedBlock, 'helvetica-w01-roman'), 'recovered navigation presentation stays out of the navigation block so documents sharing a shell keep identical markup: ' . $navInheritedBlock);
$navNoInheritance = ( new HtmlTransformer() )->transform(
    '<header><nav class="plain-nav" aria-label="Main"><ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li></ul></nav></header>'
)->toArray();
$assert(! str_contains(implode("\n", array_column($navNoInheritance['assets'] ?? array(), 'content')), '.wp-block-navigation.plain-nav '), 'a menu with no distinct presentation gets no fabricated rule');

// A source nav landmark with links beyond social profiles keeps native menu
// semantics, so its icon-only anchors must not silently lose the artwork core/navigation-link cannot save.
$navIconResult = ( new HtmlTransformer() )->transform(
    '<style>.icon-nav a svg{width:23px;height:23px}</style><nav class="icon-nav" aria-label="Tools"><a href="/search" aria-label="Search"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M0 0h24v24H0z"></path></svg></a><a href="/account" aria-label="Account"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle></svg></a></nav>'
)->toArray();
$navIconMarkup = (string) ($navIconResult['serialized_blocks'] ?? '');
$navIconCss = implode("\n", array_column($navIconResult['assets'] ?? array(), 'content'));
$assert('core/navigation' === ($navIconResult['blocks'][0]['blockName'] ?? null), 'icon-only anchors inside a nav landmark stay native navigation');
$assert(str_contains($navIconMarkup, 'screen-reader-text') && str_contains($navIconMarkup, 'Search') && str_contains($navIconMarkup, 'Account'), 'icon-only navigation links keep their accessible name as a hidden saved label');
$assert(1 === preg_match('/blocks-engine-navigation-link-icon-[a-f0-9]{12}/', $navIconMarkup), 'icon-only navigation links carry an opaque icon marker');
$assert(str_contains($navIconCss, 'background-image:url("data:image/svg+xml,') && str_contains($navIconCss, 'width:23px;height:23px'), 'recovered navigation icons project the source artwork at its source box');
$assert(str_contains($navIconMarkup, 'screen-reader-text') && ! str_contains($navIconCss, 'visibility:hidden;background-image'), 'recovered navigation icons hide the label without removing it from the accessibility tree');
$navTextLinks = ( new HtmlTransformer() )->transform(
    '<nav class="main-nav" aria-label="Main"><a href="/work">Work</a><a href="/about">About</a></nav>'
)->toArray();
$assert(! str_contains((string) ($navTextLinks['serialized_blocks'] ?? ''), 'blocks-engine-navigation-link-icon-'), 'text navigation links do not fabricate icon markers');

// A nav item whose anchor shows BOTH an icon and a text label (a builder's
// "icon left of label" pill) must keep the label AND get the icon back as a
// leading mark — neither the icon-only replacement (which would hide the
// word) nor silent icon loss (which was the prior behavior) is correct.
$navIconLabelResult = ( new HtmlTransformer() )->transform(
    '<style>.pill{display:flex;align-items:center;gap:0.375rem}</style>'
    . '<nav aria-label="Main"><a href="/Home"><div class="pill"><svg viewBox="0 0 24 24" width="14" height="14"><path d="M3 3h18v18H3z"></path></svg>Home</div></a>'
    . '<a href="/Browse"><div class="pill"><svg viewBox="0 0 24 24" width="14" height="14"><circle cx="11" cy="11" r="8"></circle></svg>Browse</div></a></nav>'
)->toArray();
$navIconLabelMarkup = (string) ($navIconLabelResult['serialized_blocks'] ?? '');
$navIconLabelCss = implode("\n", array_column($navIconLabelResult['assets'] ?? array(), 'content'));
$assert(
    str_contains($navIconLabelMarkup, '"label":"Home"') && str_contains($navIconLabelMarkup, '"label":"Browse"'),
    'an icon-plus-label navigation link keeps its plain text label',
    $navIconLabelMarkup
);
$assert(
    ! preg_match('/"label":"[^"]*<svg/', $navIconLabelMarkup),
    'an icon-plus-label navigation link does not leak raw SVG markup into the saved label',
    $navIconLabelMarkup
);
$assert(
    2 === preg_match_all('/blocks-engine-navigation-link-leading-icon-[a-f0-9]{12}/', $navIconLabelMarkup),
    'each icon-plus-label navigation link carries its own opaque leading-icon marker',
    $navIconLabelMarkup
);
$assert(
    str_contains($navIconLabelCss, '__content::before{content:"";display:inline-block')
        && str_contains($navIconLabelCss, 'background-image:url("data:image/svg+xml,')
        && str_contains($navIconLabelCss, 'margin-inline-end:0.375rem'),
    'the recovered leading icon projects as a `::before` mark using the source icon-to-label gap',
    $navIconLabelCss
);

$inlineBreadcrumb = ( new HtmlTransformer() )->transform(
    '<style>.crumb{display:flex;gap:.5rem;padding:20px 0 0}.crumb > a{color:blue}.crumb > .sep{color:#666}</style><main><nav class="crumb" aria-label="Breadcrumb"><a href="/exhibitions">Exhibitions</a><span class="sep">/</span><span>Current</span></nav><section>Exhibition</section></main>'
)->toArray();
$inlineBreadcrumbMarkup = (string) ($inlineBreadcrumb['serialized_blocks'] ?? '');
$inlineBreadcrumbCss = implode("\n", array_column($inlineBreadcrumb['assets'] ?? array(), 'content'));
$inlineBreadcrumbNavMarkup = strstr($inlineBreadcrumbMarkup, '</nav>', true) ?: '';
$assert(str_contains($inlineBreadcrumbMarkup, '<nav class="wp-block-group crumb '), 'inline-only semantic navigation retains its nav group wrapper');
$assert(1 === substr_count($inlineBreadcrumbNavMarkup, '<p class="blocks-engine-inline-layout-carrier blocks-engine-inline-anchor-carrier">') && 2 === preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-paragraph\b[^"]*\bblocks-engine-semantic-/', $inlineBreadcrumbNavMarkup), 'authored flex navigation keeps each direct token as an atomic layout item: the link in a focusable inline carrier, each text span as its own paragraph');
$assert(str_contains($inlineBreadcrumbMarkup, '<a href="/exhibitions">Exhibitions</a>') && str_contains($inlineBreadcrumbMarkup, '>Current<'), 'inline-only semantic navigation preserves link and text token order');
$assert(str_contains($inlineBreadcrumbCss, '.crumb > :where(p.blocks-engine-inline-layout-carrier) > a{color:blue}') && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{]*\{color:#666\}/', $inlineBreadcrumbCss), 'authored flex navigation projects direct-child selectors through the link carrier and the separator paragraph');
$assert('pass' === ($inlineBreadcrumb['source_reports']['wp_block_validity']['status'] ?? ''), 'authored flex navigation carriers remain editor-valid');

$anchorMenu = ( new HtmlTransformer() )->transform(
    '<style>.site-header nav{display:flex}.site-header .nav-action{padding:.58rem .9rem;border:1px solid #fff}</style><header class="site-header"><nav><a href="#pipeline">Pipeline</a><a class="nav-action" href="#maintenance">Maintenance</a></nav></header>'
)->toArray();
$anchorMenuMarkup = (string) ($anchorMenu['serialized_blocks'] ?? '');
$anchorMenuCss = implode("\n", array_column($anchorMenu['assets'] ?? array(), 'content'));
$assert(str_contains($anchorMenuMarkup, '<!-- wp:navigation '), 'all-anchor flex navigation remains a native navigation block');
$assert(str_contains($anchorMenuCss, '.site-header .nav-action{padding:.58rem .9rem;border:1px solid #fff}'), 'all-anchor navigation preserves class selectors on native navigation items');
$assert(! str_contains($anchorMenuCss, 'blocks-engine-inline-layout-carrier > .nav-action'), 'all-anchor navigation selectors are not projected through absent inline carriers');

$nonprofitNavigation = ( new HtmlTransformer() )->transform(
    '<header><nav aria-label="Main navigation"><ul><li><a href="/">Home</a></li><li><a href="/the-measure/">The Measure</a></li><li><a href="/supporters/">Supporters</a></li><li><a href="/volunteer/">Volunteer</a></li><li><a href="/donate/">Donate</a></li><li><a href="/faq/">FAQ</a></li><li><a href="/vote-yes/">Vote YES</a></li></ul></nav></header><main><h1>Campaign</h1></main><footer>Paid for by neighbors.</footer>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$nonprofitSemanticParity = $nonprofitNavigation['source_reports']['semantic_parity'] ?? array();
$nonprofitConversionSemanticParity = $nonprofitNavigation['source_reports']['conversion_report']['semantic_parity'] ?? array();
$nonprofitBlockMenu = $nonprofitSemanticParity['navigation_menus']['blocks'][0] ?? array();
$assert('success' === ($nonprofitNavigation['status'] ?? ''), 'nonprofit-style navigation converts without strict fallback failures', (string) ($nonprofitNavigation['status'] ?? ''));
$assert('pass' === ($nonprofitSemanticParity['status'] ?? ''), 'semantic parity passes for nonprofit-style source navigation');
$assert('pass' === ($nonprofitConversionSemanticParity['status'] ?? ''), 'conversion report projects semantic parity status');
$assert(1 === ($nonprofitSemanticParity['landmarks']['source']['nav'] ?? null), 'semantic parity counts source nav landmarks');
$assert(1 === ($nonprofitSemanticParity['landmarks']['blocks']['nav'] ?? null), 'semantic parity counts generated core navigation landmarks');
$assert(7 === ($nonprofitBlockMenu['item_count'] ?? null), 'semantic parity counts generated core navigation menu items');
$assert(true === ($nonprofitBlockMenu['represented_as_core_navigation'] ?? null), 'semantic parity reports menus represented as core/navigation');
$assert('The Measure' === ($nonprofitBlockMenu['items'][1]['label'] ?? ''), 'semantic parity preserves navigation item labels');
$assert('/vote-yes/' === ($nonprofitBlockMenu['items'][6]['url'] ?? ''), 'semantic parity preserves navigation item URLs');

$navigationLabelResult = ( new HtmlTransformer() )->transform(
    '<header><nav><a href="/docs"><h3>Docs</h3><span aria-hidden="true"></span></a><ul><li><a href="/guides"><div>Guides</div></a><ul><li><a href="/api"><p>API</p></a></li></ul></li></ul></nav></header>'
)->toArray();
$navigationLabelBlocks = $navigationLabelResult['blocks'][0]['innerBlocks'] ?? array();
$assert('Docs' === ($navigationLabelBlocks[0]['attrs']['label'] ?? ''), 'direct navigation link label unwraps block-level markup for valid inline RichText');
$assert('Guides' === ($navigationLabelBlocks[1]['attrs']['label'] ?? ''), 'navigation submenu label unwraps block-level markup for valid inline RichText');
$assert('API' === ($navigationLabelBlocks[1]['innerBlocks'][0]['attrs']['label'] ?? ''), 'nested navigation link label unwraps block-level markup for valid inline RichText');
$assert(! str_contains((string) ($navigationLabelResult['serialized_blocks'] ?? ''), '<h3>Docs</h3>'), 'navigation serialization avoids heading markup inside link text');
$assert(! str_contains((string) ($navigationLabelResult['serialized_blocks'] ?? ''), '<div>Guides</div>'), 'navigation serialization avoids div markup inside submenu link text');
$assert('pass' === ($navigationLabelResult['source_reports']['wp_block_validity']['status'] ?? ''), 'navigation labels with block-level source markup pass WordPress block validity');

$listGapNavigation = ( new HtmlTransformer() )->transform(
    '<nav><ul style="gap:0"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></nav>'
)->toArray();
$listGapNavigationBlock = $listGapNavigation['blocks'][0] ?? array();
$listGapNavigationSerialized = (string) ($listGapNavigation['serialized_blocks'] ?? '');
$assert('0' === ($listGapNavigationBlock['attrs']['style']['spacing']['blockGap'] ?? ''), 'direct navigation list gap projects onto core/navigation');
$assert('pass' === ($listGapNavigation['source_reports']['semantic_parity']['status'] ?? ''), 'direct navigation list gap preserves semantic parity');
$assert('pass' === ($listGapNavigation['source_reports']['wp_block_validity']['status'] ?? ''), 'direct navigation list gap serializes to a valid WordPress block');
$assert(str_contains($listGapNavigationSerialized, '<!-- wp:navigation ') && str_contains($listGapNavigationSerialized, '"blockGap":"0"'), 'direct navigation list gap uses canonical dynamic navigation serialization');

$wrappedListGapNavigation = ( new HtmlTransformer() )->transform(
    '<style>.wsite-menu-default{display:flex;gap:20px}</style><nav aria-label="Primary"><div class="nav-wrap"><ul class="wsite-menu-default"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></div></nav>'
)->toArray();
$wrappedListGapNavigationAttrs = $wrappedListGapNavigation['blocks'][0]['attrs'] ?? array();
$wrappedListGapNavigationSerialized = (string) ($wrappedListGapNavigation['serialized_blocks'] ?? '');
$assert('20px' === ($wrappedListGapNavigationAttrs['style']['spacing']['blockGap'] ?? ''), '#748 wrapper-originated navigation preserves the authored list gap');
$assert(str_contains((string) ($wrappedListGapNavigationAttrs['className'] ?? ''), 'wsite-menu-default'), '#748 wrapper-originated navigation keeps the logical source-list class');
$assert(str_contains($wrappedListGapNavigationSerialized, '"blockGap":"20px"'), '#748 wrapper-originated navigation serializes native block spacing');
$assert('pass' === ($wrappedListGapNavigation['source_reports']['semantic_parity']['status'] ?? ''), '#748 wrapper-originated navigation preserves semantic parity');
$assert('pass' === ($wrappedListGapNavigation['source_reports']['wp_block_validity']['status'] ?? ''), '#748 wrapper-originated navigation stays editor-valid');
$wrappedListGapNavigationCss = implode("\n", array_column($wrappedListGapNavigation['assets'] ?? array(), 'content'));
$assert(str_contains($wrappedListGapNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation{align-items:normal}'), 'list-navigation restores the source flex alignment default');
$assert(str_contains($wrappedListGapNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation:not(.blocks-engine-native-responsive-navigation)>.wp-block-navigation__container{display:contents!important}') && str_contains($wrappedListGapNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation .wp-block-navigation__container{display:flex;flex-direction:inherit;align-items:inherit;flex-wrap:var(--navigation-layout-wrap,wrap);list-style:none}'), 'the non-overlay list transport is transparent while responsive navigation keeps its native layout');

$outerGapNavigation = ( new HtmlTransformer() )->transform(
    '<nav style="gap:1rem"><ul style="gap:0"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></nav>'
)->toArray();
$assert('1rem' === ($outerGapNavigation['blocks'][0]['attrs']['style']['spacing']['blockGap'] ?? ''), 'outer navigation gap takes precedence over direct list gap');

$brandedListNavigation = ( new HtmlTransformer() )->transform(
    '<style>nav{display:flex}.links{display:flex}</style><nav><a class="brand" href="/">Brand</a><ul class="links"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul><a class="cta" href="/start">Start</a></nav>'
)->toArray();
$assert('pass' === ($brandedListNavigation['source_reports']['semantic_parity']['status'] ?? ''), 'navigation parity counts a direct list menu without counting brand and CTA siblings');
$assert(2 === ($brandedListNavigation['source_reports']['semantic_parity']['navigation_menus']['source'][0]['item_count'] ?? null), 'source navigation menu uses the direct list item count when sibling controls are present');

$footerNavigationSections = ( new HtmlTransformer() )->transform(
    '<footer><div class="footer-grid"><nav aria-label="Product"><h3>Product</h3><ul><li><a class="footer-link" href="/features">Features</a></li><li><a class="footer-link" href="/pricing">Pricing</a></li></ul></nav><nav aria-label="Company"><p class="nav-title">Company</p><a class="footer-link" href="/about">About</a><a class="footer-link" href="/contact">Contact</a></nav><nav class="social-links" aria-label="Social"><a class="social-link" href="https://example.com/mastodon" aria-label="Mastodon"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a><a class="social-link" href="https://example.com/github" title="GitHub"><span aria-hidden="true"></span></a></nav></div></footer>'
)->toArray();
$footerNavigationParity = $footerNavigationSections['source_reports']['semantic_parity'] ?? array();
$footerNavigationMenus = $footerNavigationParity['navigation_menus']['blocks'] ?? array();
$footerNavigationSerialized = (string) ($footerNavigationSections['serialized_blocks'] ?? '');
$assert('pass' === ($footerNavigationParity['status'] ?? ''), 'footer navigation sections with headings and social labels pass semantic parity');
$assert(3 === count($footerNavigationMenus), 'footer navigation sections emit one core/navigation block per source nav landmark');
$assert(2 === ($footerNavigationMenus[0]['item_count'] ?? null), 'footer heading nav preserves list link count');
$assert('Mastodon' === ($footerNavigationMenus[2]['items'][0]['label'] ?? ''), 'icon-only social links use aria-label as navigation label');
$assert('GitHub' === ($footerNavigationMenus[2]['items'][1]['label'] ?? ''), 'icon-only social links use title as navigation label');
$assert(str_contains($footerNavigationSerialized, 'footer-link'), 'footer navigation preserves link classes for styling and script targets');
$assert(str_contains($footerNavigationSerialized, 'social-link'), 'social navigation preserves social link classes for styling and script targets');
$assert(str_contains($footerNavigationSerialized, '<!-- wp:heading {"level":3}') && str_contains($footerNavigationSerialized, '>Product</h3>'), 'labeled footer navigation preserves its heading as native content');
$assert(str_contains($footerNavigationSerialized, '<!-- wp:paragraph {"className":"nav-title"}') && str_contains($footerNavigationSerialized, '>Company</p>'), 'paragraph-labeled footer navigation preserves its descriptive title');
// A labeled list of UA list items stacks in core flow like an unlabeled one
// (#8810); the labeled links without a list keep core's vertical column.
$assert(1 === substr_count($footerNavigationSerialized, '"orientation":"vertical"') && str_contains($footerNavigationSerialized, '"className":"blocks-engine-list-navigation","overlayMenu":"never","layout":{"type":"default"}'), 'labeled footer navigation stacks its list in flow and its bare links in a vertical column without changing unlabeled social navigation');

$complexHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<header class="site-header"><div class="header-inner"><button class="menu-toggle" aria-expanded="false" aria-controls="menu">Menu</button><nav class="primary-nav" aria-label="Primary"><div id="menu" class="nav-list"><a href="/">Home</a><a class="nav-divider" role="separator" href="#">/</a><span class="separator">|</span><button class="dropdown-toggle" aria-expanded="false">More</button><a href="/shop"><span>Shop</span><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a><ul><li><a href="/services">Services</a><ul><li><a href="/consulting">Consulting</a></li></ul></li></ul><a class="icon-button" href="/cart" aria-label="Cart"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a></div></nav><div class="mobile-nav overlay"><div class="drawer-panel"><nav class="drawer-nav" aria-label="Mobile"><a href="/">Home</a><a href="/shop">Shop</a><ul><li><a href="/services">Services</a><ul><li><a href="/consulting">Consulting</a></li></ul></li></ul><a class="icon-button" href="/cart" aria-label="Cart"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a></nav></div></div></div></header>'
)->toArray();
$complexHeaderParity = $complexHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$complexHeaderBlockMenus = $complexHeaderParity['navigation_menus']['blocks'] ?? array();
$complexHeaderSourceMenus = $complexHeaderParity['navigation_menus']['source'] ?? array();
$assert('pass' === ($complexHeaderParity['status'] ?? ''), 'complex header navigation chrome preserves semantic parity');
$assert(1 === count($complexHeaderSourceMenus), 'source semantic parity dedupes duplicated mobile drawer navigation');
$assert(1 === count($complexHeaderBlockMenus), 'generated navigation dedupes duplicated mobile drawer navigation');
$assert(5 === ($complexHeaderBlockMenus[0]['item_count'] ?? null), 'complex header navigation skips chrome and preserves real item count');
$assert('Cart' === ($complexHeaderBlockMenus[0]['items'][4]['label'] ?? ''), 'icon-only header navigation links use accessible labels');
$assert(! str_contains((string) ($complexHeaderNavigation['serialized_blocks'] ?? ''), 'drawer-nav'), 'complex header navigation removes duplicate mobile drawer core/navigation children');

$visibleVariantNavigation = ( new HtmlTransformer() )->transform(
    '<header><nav class="placeholder" style="display:none"><a href="/">Home</a><a href="/about">About</a></nav><nav class="primary"><a href="/">Home</a><a href="/about">About</a></nav><label><span><div></div><div></div><div></div></span><span>menu</span><span>close</span></label></header><nav class="collapsed-nav" style="display:none"><a href="/">Home</a><a href="/about">About</a></nav>'
)->toArray();
$visibleVariantSerialized = (string) ($visibleVariantNavigation['serialized_blocks'] ?? '');
$assert(1 === substr_count($visibleVariantSerialized, '<!-- wp:navigation {'), 'equivalent sibling navigation variants retain only the visible source variant');
$assert(str_contains($visibleVariantSerialized, 'primary') && ! str_contains($visibleVariantSerialized, 'placeholder') && ! str_contains($visibleVariantSerialized, 'collapsed-nav'), 'navigation deduplication prefers the visible source variant over hidden placeholder and collapsed variants');
$assert(! str_contains($visibleVariantSerialized, '>menu<') && ! str_contains($visibleVariantSerialized, '>close<'), 'input-free label hamburger chrome is superseded by native navigation controls');

$splitResponsiveSubmenu = ( new HtmlTransformer() )->transform(
    '<header><div class="desktop"><ul class="menu"><li id="home"><a href="/">Home</a></li><li id="portfolio"><a>Portfolio</a></li><li id="about"><a href="/about">About</a></li></ul></div>'
    . '<div class="mobile" style="display:none"><ul class="menu"><li id="home"><a href="/">Home</a></li><li id="portfolio" class="has-submenu"><a>Portfolio</a><div class="menu-wrap"><ul><li><a href="/portraits">Portraits</a></li><li><a href="/families">Families</a></li></ul></div></li><li id="about"><a href="/about">About</a></li></ul></div></header>'
)->toArray();
$splitResponsiveSubmenuSerialized = (string) ($splitResponsiveSubmenu['serialized_blocks'] ?? '');
$splitResponsiveSubmenuMenus = $splitResponsiveSubmenu['source_reports']['semantic_parity']['navigation_menus']['blocks'] ?? array();
$assert(1 === substr_count($splitResponsiveSubmenuSerialized, '<!-- wp:navigation {'), 'split responsive menu variants reconcile into one canonical navigation block');
$assert(1 === substr_count($splitResponsiveSubmenuSerialized, '<!-- wp:navigation-submenu '), 'visible shallow navigation item adopts the duplicate responsive submenu');
$assert(str_contains($splitResponsiveSubmenuSerialized, '"label":"Portfolio"') && str_contains($splitResponsiveSubmenuSerialized, '"label":"Portraits","url":"/portraits"') && str_contains($splitResponsiveSubmenuSerialized, '"label":"Families","url":"/families"'), 'reconciled submenu preserves the parent label and ordered child destinations');
$assert(5 === ($splitResponsiveSubmenuMenus[0]['item_count'] ?? null), 'reconciled responsive navigation reports every parent and submenu item');
$assert('pass' === ($splitResponsiveSubmenu['source_reports']['wp_block_validity']['status'] ?? ''), 'reconciled responsive submenu remains WordPress block-valid');

$styledLogo = ( new HtmlTransformer() )->transform(
    '<style>#wordmark{font-family:Fjalla One,sans-serif;font-size:36px}</style><a class="logo" href="/"><span id="wordmark">Brand Name</span></a>'
)->toArray();
$styledLogoSerialized = (string) ($styledLogo['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<mark (?:class="[^"]*" )?style="/', $styledLogoSerialized) && str_contains($styledLogoSerialized, 'Brand Name</mark>'), 'selector-addressed logo labels retain a valid RichText semantic marker instead of flattening to plain text');
$assert('pass' === ($styledLogo['source_reports']['wp_block_validity']['status'] ?? ''), 'selector-addressed logo label markers remain editor-valid');

$nestedStyledLogo = ( new HtmlTransformer() )->transform(
    '<style>.header #wordmark{font-family:Fjalla One,sans-serif;font-size:36px}</style><div class="header"><div class="logo"><span><a href="/"><span id="wordmark">Nested Brand</span></a></span></div></div>'
)->toArray();
$nestedStyledLogoSerialized = (string) ($nestedStyledLogo['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<a href="\/"><mark (?:class="[^"]*" )?style="/', $nestedStyledLogoSerialized) && str_contains($nestedStyledLogoSerialized, 'Nested Brand</mark></a>'), 'nested logo chrome unwraps presentational containers while preserving the styled semantic label and link');
$assert(str_contains($nestedStyledLogoSerialized, '"margin":{"top":"0","right":"0","bottom":"0","left":"0"}'), 'div-based logos neutralize core paragraph margins that the source element did not have');
$explicitLogoMargin = ( new HtmlTransformer() )->transform('<div class="logo" style="margin-bottom:4px"><a href="/">Brand</a></div>')->toArray();
$explicitLogoMarginSerialized = (string) ($explicitLogoMargin['serialized_blocks'] ?? '');
$assert(str_contains($explicitLogoMarginSerialized, '"margin":{"top":"0","right":"0","bottom":"4px","left":"0"}'), 'div-based logo margin defaults preserve explicitly authored source sides');

$brandedHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<header><div class="container"><nav class="nav-inner" aria-label="Main navigation"><a href="/" class="nav-logo" aria-label="Acme home"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg><span>Acme</span></a><ul class="nav-links"><li><a href="/work">Work</a></li><li><a href="/pricing">Pricing</a></li><li><a href="/about">About</a></li></ul><div class="nav-actions"><a href="/start" class="button">Get Started</a><button class="nav-toggle" aria-label="Open menu" aria-expanded="false"><span></span><span></span></button></div></nav></div></header>'
)->toArray();
$brandedHeaderParity = $brandedHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$brandedHeaderBlockMenu = $brandedHeaderParity['navigation_menus']['blocks'][0] ?? array();
$assert('pass' === ($brandedHeaderParity['status'] ?? ''), 'branded header nav with mobile toggle preserves semantic parity');
$assert(3 === ($brandedHeaderBlockMenu['item_count'] ?? null), 'branded header nav counts signaled menu links while preserving surrounding chrome separately');
$assert('Work' === ($brandedHeaderBlockMenu['items'][0]['label'] ?? ''), 'branded header nav preserves first menu link label');
$assert(3 === ($brandedHeaderParity['navigation_menus']['source'][0]['item_count'] ?? null), 'branded header source parity counts the same signaled menu subset as generated navigation');

$dropdownHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<style>.dropdown{background:#181818;color:#f2f2f2}</style><header><nav class="main-nav" aria-label="Main navigation"><div class="nav-item"><a href="/shop" class="nav-link">Shop All</a></div><div class="nav-item"><a href="/outing" class="nav-link">By Outing <svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a><div class="dropdown"><a href="/outing#day" class="dropdown__link">Day Hike</a><a href="/outing#camp" class="dropdown__link">Weekend Camp</a></div></div><div class="nav-item"><a href="/bundles" class="nav-link">Bundles</a></div></nav></header>'
)->toArray();
$dropdownHeaderSerialized = (string) ($dropdownHeaderNavigation['serialized_blocks'] ?? '');
$dropdownHeaderCss = implode("\n", array_column($dropdownHeaderNavigation['assets'] ?? array(), 'content'));
$dropdownHeaderParity = $dropdownHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$dropdownHeaderBlockMenu = $dropdownHeaderParity['navigation_menus']['blocks'][0] ?? array();
$assert('pass' === ($dropdownHeaderParity['status'] ?? ''), 'dropdown header nav wrappers preserve semantic parity');
$assert(5 === ($dropdownHeaderBlockMenu['item_count'] ?? null), 'dropdown header nav counts parent and submenu items consistently');
$assert('Day Hike' === ($dropdownHeaderBlockMenu['items'][2]['label'] ?? ''), 'dropdown header nav preserves submenu item labels');
$assert(! str_contains($dropdownHeaderSerialized, '"color":{"background":"#181818"}') && str_contains($dropdownHeaderCss, '.dropdown{background:#181818;color:#f2f2f2}'), 'dropdown header navigation retains authored submenu background in its projected stylesheet');

$nestedNavMenu = ( new HtmlTransformer() )->transform(
    '<nav aria-label="Main"><ul><li><a href="/coffee">Coffee</a><nav id="nav-links" class="wp-block-navigation nav-links" style="display:none;align-items:flex-start;gap:1.4rem;background:var(--cream);flex-direction:column;padding:1.8rem var(--gutter) 2rem;box-shadow:0 10px 20px rgba(0,0,0,.2)"><a href="#espresso">Espresso</a><a href="#latte">Latte</a></nav></li><li><a href="/visit">Visit</a></li></ul></nav>'
)->toArray();
$nestedNavMenuSerialized = (string) ($nestedNavMenu['serialized_blocks'] ?? '');
$nestedNavMenuParity = $nestedNavMenu['source_reports']['semantic_parity'] ?? array();
$nestedNavMenuBlock = $nestedNavMenuParity['navigation_menus']['blocks'][0] ?? array();
$nestedNavMenuSubmenuSource = array_values(array_filter(
    $nestedNavMenu['source_reports']['html']['source_provenance'] ?? array(),
    static fn (array $entry): bool => str_contains((string) ($entry['navigation_source_ownership']['submenu']['class_name'] ?? ''), 'nav-links')
));
$assert('pass' === ($nestedNavMenu['source_reports']['wp_block_validity']['status'] ?? ''), 'nested nav/menu serializes to valid WordPress navigation blocks');
$assert(str_contains($nestedNavMenuSerialized, '<!-- wp:navigation-submenu'), 'nested nav/menu emits a canonical navigation-submenu block');
$assert(! str_contains($nestedNavMenuSerialized, '<nav id="nav-links"'), 'nested nav/menu does not embed a raw nav wrapper inside core/navigation content');
$assert(! str_contains($nestedNavMenuSerialized, 'style="display:none'), 'nested nav/menu does not freeze hidden raw inline nav styles into serialized block markup');
$assert(! str_contains($nestedNavMenuSerialized, 'wp-block-navigation nav-links'), 'nested nav/menu strips core wrapper classes while preserving custom nav classes');
$assert(str_contains((string) ($nestedNavMenuSubmenuSource[0]['navigation_source_ownership']['submenu']['class_name'] ?? ''), 'nav-links'), 'nested nav/menu preserves custom submenu ownership in the stable source report');
$assert(! str_contains($nestedNavMenuSerialized, 'anchorClassName') && ! str_contains($nestedNavMenuSerialized, 'submenuClassName'), 'nested nav/menu serializes no unregistered navigation source attributes');
$assert(4 === ($nestedNavMenuBlock['item_count'] ?? null), 'nested nav/menu preserves parent, submenu, and sibling link items');
$assert('Latte' === ($nestedNavMenuBlock['items'][2]['label'] ?? ''), 'nested nav/menu preserves submenu item labels');

// Regression: a <nav> that sits as a SIBLING of a brand/logo and a menu-toggle
// inside header/footer "chrome" container divs (direct-anchor menus, no <ul>)
// must still be represented as core/navigation. This locks in the diagnostic
// findings html_semantic_parity_landmark_count_mismatch (header nav) and
// html_semantic_parity_navigation_menu_missing (footer nav) reported against an
// earlier deployed transformer for shared-chrome static sites. Markup is generic
// (structural signals only — no fixture-specific class names).
$chromeHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<header class="masthead" role="banner"><div class="bar inner"><a class="logo" href="/" aria-label="Brand home"><svg viewBox="0 0 10 10" aria-hidden="true"><path d="M0 0h1v1z"></path></svg><span>Brand</span></a><nav class="primary" aria-label="Primary navigation"><a href="/">Home</a><a href="/about">About</a><a href="/teams">Teams</a><a href="/contact">Contact</a></nav><button class="burger" aria-label="Open navigation menu" aria-expanded="false" aria-controls="drawer"><span></span><span></span><span></span></button></div></header><nav class="drawer" id="drawer" aria-label="Mobile navigation"><a href="/">Home</a><a href="/about">About</a><a href="/teams">Teams</a><a href="/contact">Contact</a></nav>'
)->toArray();
$chromeHeaderParity = $chromeHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$chromeHeaderBlockMenu = $chromeHeaderParity['navigation_menus']['blocks'][0] ?? array();
$chromeHeaderFindingCodes = array_map(static fn ($f): string => (string) ($f['code'] ?? ''), $chromeHeaderParity['findings'] ?? array());
$assert('pass' === ($chromeHeaderParity['status'] ?? ''), 'header chrome sibling nav (brand + nav + toggle) preserves semantic parity');
$assert(! in_array('landmark_count_mismatch', $chromeHeaderFindingCodes, true), 'header chrome sibling nav avoids landmark_count_mismatch loss');
$assert(($chromeHeaderParity['landmarks']['source']['nav'] ?? -1) === ($chromeHeaderParity['landmarks']['blocks']['nav'] ?? -2), 'header chrome sibling nav generates one core navigation landmark per source nav landmark');
$assert(1 === count($chromeHeaderParity['navigation_menus']['blocks'] ?? array()), 'header chrome sibling nav dedupes the mobile drawer duplicate menu');
$assert(true === ($chromeHeaderBlockMenu['represented_as_core_navigation'] ?? null), 'header chrome sibling nav is represented as core/navigation');
$assert(4 === ($chromeHeaderBlockMenu['item_count'] ?? null), 'header chrome sibling nav preserves all direct-anchor menu items');
$assert('Home' === ($chromeHeaderBlockMenu['items'][0]['label'] ?? ''), 'header chrome sibling nav preserves menu item labels');

$chromeFooterNavigation = ( new HtmlTransformer() )->transform(
    '<footer class="colophon"><div class="wrap"><div class="cols"><div class="about"><span>Brand Org</span></div><nav class="secondary" aria-label="Footer navigation"><a href="/">Home</a><a href="/about">About</a><a href="/teams">Teams</a><a href="/contact">Contact</a></nav></div><div class="legal">(c) 2026 Brand.</div></div></footer>'
)->toArray();
$chromeFooterParity = $chromeFooterNavigation['source_reports']['semantic_parity'] ?? array();
$chromeFooterBlockMenu = $chromeFooterParity['navigation_menus']['blocks'][0] ?? array();
$chromeFooterFindingCodes = array_map(static fn ($f): string => (string) ($f['code'] ?? ''), $chromeFooterParity['findings'] ?? array());
$assert('pass' === ($chromeFooterParity['status'] ?? ''), 'footer chrome nested-div sibling nav preserves semantic parity');
$assert(! in_array('navigation_menu_missing', $chromeFooterFindingCodes, true), 'footer chrome nested-div sibling nav avoids navigation_menu_missing loss');
$assert(true === ($chromeFooterBlockMenu['represented_as_core_navigation'] ?? null), 'footer chrome nested-div nav is represented as core/navigation');
$assert(4 === ($chromeFooterBlockMenu['item_count'] ?? null), 'footer chrome nested-div nav preserves all direct-anchor menu items');
$assert('Contact' === ($chromeFooterBlockMenu['items'][3]['label'] ?? ''), 'footer chrome nested-div nav preserves last menu item label');

// Regression: a JS-only hamburger menu-toggle that opens a nav which converts to
// core/navigation is redundant chrome (core/navigation ships its own responsive
// overlay) and must be dropped instead of emitted as a dead core/button. The
// toggle is detected by generic structural signals (aria-controls/aria-expanded
// plus empty decorative bars), never by a fixture-specific class string.
$redundantToggleHeader = ( new HtmlTransformer() )->transform(
    '<header><div class="header-inner"><a class="brand" href="/">Logo</a><nav class="nav-links"><a href="/">Home</a><a href="/about">About</a><a href="/contact">Contact</a></nav><button class="nav-toggle" aria-label="Open navigation menu" aria-controls="mobile-nav" aria-expanded="false"><span></span><span></span><span></span></button></div></header><nav class="mobile-nav" id="mobile-nav"><a href="/">Home</a><a href="/about">About</a><a href="/contact">Contact</a></nav>'
)->toArray();
$redundantToggleSerialized = (string) ($redundantToggleHeader['serialized_blocks'] ?? '');
$assert(str_contains($redundantToggleSerialized, '<!-- wp:navigation'), 'redundant menu-toggle header still converts the nav to core/navigation');
$assert(! str_contains($redundantToggleSerialized, '<!-- wp:button'), 'redundant JS hamburger menu-toggle is dropped instead of emitted as a dead core/button');
$assert(! str_contains($redundantToggleSerialized, 'nav-toggle'), 'redundant menu-toggle chrome class is not emitted into block output');

// Negative: a real labeled button, and a toggle-looking control with no associated
// navigation, must still convert to core/button — only redundant chrome is dropped.
$labeledButtons = ( new HtmlTransformer() )->transform(
    '<div class="cta"><button type="submit">Sign Up</button></div><header><button aria-controls="missing" aria-expanded="false"><span></span></button></header>'
)->toArray();
$labeledButtonsSerialized = (string) ($labeledButtons['serialized_blocks'] ?? '');
$assert(str_contains($labeledButtonsSerialized, '<!-- wp:button'), 'labeled/standalone buttons still convert to core/button');
$assert(str_contains($labeledButtonsSerialized, 'Sign Up'), 'labeled button text is preserved as core/button');
$assert(! str_contains($labeledButtonsSerialized, 'aria-controls="missing"'), 'a toggle-looking control with no associated nav omits unsupported ARIA from native core/button markup');

// Recursively counts blocks by name across the block tree (the serialized string
// renders nested navigation/buttons without block-comment delimiters, so structural
// counts are the reliable signal).
$countBlockName = static function (array $blocks, string $name) use (&$countBlockName): int {
    $count = 0;
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( $name === ( $block['blockName'] ?? '' ) ) {
            $count++;
        }
        if ( ! empty($block['innerBlocks']) && is_array($block['innerBlocks']) ) {
            $count += $countBlockName($block['innerBlocks'], $name);
        }
    }
    return $count;
};

// Regression (#232): the common "navbar" header — a brand/logo anchor + a list of
// nav links + a hamburger toggle inside ONE <nav> — must convert the link list to
// core/navigation, lift the brand out separately (not as a menu item), and drop the
// dead hamburger. Generic structural markup only (no fixture-specific class names).
$navbarHeader = ( new HtmlTransformer() )->transform(
    '<nav class="masthead" role="navigation" aria-label="Main navigation"><a href="/" class="brand">Studio <em>Vale</em></a><ul class="primary-menu"><li><a href="/">Home</a></li><li><a href="/music">Music</a></li><li><a href="/tour">Tour</a></li></ul><button class="burger" aria-label="Toggle menu" aria-expanded="false"><span></span><span></span><span></span></button></nav>'
)->toArray();
$navbarBlocks = $navbarHeader['blocks'] ?? array();
$navbarSerialized = (string) ($navbarHeader['serialized_blocks'] ?? '');
$navbarParity = $navbarHeader['source_reports']['semantic_parity'] ?? array();
$navbarBlockMenu = $navbarParity['navigation_menus']['blocks'][0] ?? array();
$assert('pass' === ($navbarParity['status'] ?? ''), 'navbar (brand + ul links + toggle) preserves semantic parity');
$assert(true === ($navbarBlockMenu['represented_as_core_navigation'] ?? null), 'navbar link list is represented as core/navigation');
$assert(1 === $countBlockName($navbarBlocks, 'core/navigation'), 'navbar emits exactly one core/navigation block for the link list');
$assert(3 === ($navbarBlockMenu['item_count'] ?? null), 'navbar core/navigation carries the link list while the brand is lifted out separately');
$assert(str_contains($navbarSerialized, 'Studio'), 'navbar brand/logo is preserved (lifted out of the menu) rather than dropped');
$assert(0 === $countBlockName($navbarBlocks, 'core/button'), 'navbar hamburger toggle is dropped instead of emitted as a dead core/button');
$assert(! str_contains($navbarSerialized, 'burger'), 'navbar hamburger toggle chrome class is not emitted into block output');

// Regression (#232): broaden #221 — a hamburger toggle associated with a nav that
// does NOT convert to core/navigation (e.g. its list has a non-link item) must STILL
// be dropped, never emitted as an always-visible dead core/button the source hid
// behind responsive CSS/JS the importer cannot carry ("added UI" defect).
$nonConvertingNavbar = ( new HtmlTransformer() )->transform(
    '<header><a class="brand" href="/">Studio</a><nav class="primary" aria-label="Primary"><ul class="primary-menu"><li>Plain announcement copy</li><li><a href="/music">Music</a></li></ul></nav><button class="burger" aria-label="Toggle menu" aria-controls="primary-menu" aria-expanded="false"><span></span><span></span></button></header>'
)->toArray();
$nonConvertingBlocks = $nonConvertingNavbar['blocks'] ?? array();
$nonConvertingSerialized = (string) ($nonConvertingNavbar['serialized_blocks'] ?? '');
$assert(0 === $countBlockName($nonConvertingBlocks, 'core/button'), 'hamburger toggle for a non-converting nav is dropped rather than emitted as a dead core/button');
$assert(! str_contains($nonConvertingSerialized, 'burger'), 'non-converting navbar hamburger toggle chrome class is not emitted into block output');
$assert(str_contains($nonConvertingSerialized, 'Studio'), 'non-converting navbar preserves the brand/logo content');

// Negative (#232): a labelless toggle-shaped control with no associated navigation in
// scope must NOT be over-suppressed by the broadened rule — it still converts to
// core/button (only navigation-associated dead hamburgers are dropped).
$standaloneToggle = ( new HtmlTransformer() )->transform(
    '<section class="widget"><button aria-controls="panel" aria-expanded="false"><span></span><span></span></button></section>'
)->toArray();
$standaloneToggleBlocks = $standaloneToggle['blocks'] ?? array();
$assert(1 === $countBlockName($standaloneToggleBlocks, 'core/button'), 'a toggle-shaped control with no navigation in scope still converts to core/button');

$runtimeTargetNavigation = ( new HtmlTransformer() )->transform(
    '<nav aria-label="Docs"><ul><li><a class="nav-link" href="/guide">Guide</a></li></ul></nav>',
    array('runtime_dom_selectors' => array('.nav-link'))
)->toArray();
$runtimeTargetNavigationSerialized = (string) ($runtimeTargetNavigation['serialized_blocks'] ?? '');
$runtimeTargetNavigationItemAttrs = $runtimeTargetNavigation['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$assert('nav-link' === ($runtimeTargetNavigationItemAttrs['className'] ?? ''), 'runtime-target navigation link classes are preserved on navigation item attrs');
// core/navigation-link is dynamic (save() returns null): the canonical stored
// block carries no static <li> markup, so the runtime-target class rides in the
// block comment className attribute, which core's className support renders onto
// the navigation item at runtime. Emitting a static <li> here would make
// wp.blocks.validateBlock flag the block invalid in the editor.
$assert(str_contains($runtimeTargetNavigationSerialized, '"className":"nav-link"'), 'runtime-target navigation link classes are preserved in the canonical navigation-link block comment');
$assert(! str_contains($runtimeTargetNavigationSerialized, '<li class="wp-block-navigation-item'), 'canonical navigation-link emits no static <li> markup that the editor would reject');

$activeNavigation = ( new HtmlTransformer() )->transform(
    '<nav aria-label="Primary"><ul class="nav-links"><li><a href="/" class="active">Home</a></li><li><a href="/music">Music</a></li></ul></nav>'
)->toArray();
$activeNavigationLinks = $activeNavigation['blocks'][0]['innerBlocks'] ?? array();
$assert('0px' === ($activeNavigation['blocks'][0]['attrs']['style']['spacing']['blockGap'] ?? ''), 'list navigation neutralizes the core default gap when the source has no authored gap');
$assert(str_contains((string) ($activeNavigationLinks[0]['attrs']['className'] ?? ''), 'blocks-engine-current-navigation-item'), 'active navigation link carries a frontend current-item styling marker');
$assert(! isset($activeNavigationLinks[0]['attrs']['style']['typography']['textDecoration']), 'current navigation signals do not invent an underline absent source styling');
$assert(! isset($activeNavigationLinks[1]['attrs']['style']['typography']['textDecoration']), 'inactive navigation link does not get active underline styling');
$assert(! str_contains((string) ($activeNavigation['serialized_blocks'] ?? ''), '"textDecoration":"underline"'), 'unstyled current navigation remains visually faithful in serialized block attrs');

$activeNavigationColor = ( new HtmlTransformer() )->transform(
    '<style>.nav-links a{color:var(--bone);font-family:monospace;font-size:12px;line-height:1.65;letter-spacing:.05em}.nav-links a.active{color:var(--bone);text-decoration:underline}.nav-links a.active::after{content:"";display:block;background:var(--ember);height:2px;width:100%}</style><nav aria-label="Primary"><ul class="nav-links"><li><a href="/" class="active">Home</a></li><li><a href="/music">Music</a></li></ul></nav>'
)->toArray();
$activeNavigationColorLinks = $activeNavigationColor['blocks'][0]['innerBlocks'] ?? array();
$activeNavigationColorAttrs = $activeNavigationColor['blocks'][0]['attrs'] ?? array();
$activeNavigationColorSerialized = (string) ($activeNavigationColor['serialized_blocks'] ?? '');
$activeNavigationColorCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $activeNavigationColor['assets'] ?? array()));
$assert(! isset($activeNavigationColorLinks[0]['attrs']['style']['color']['text']) && str_contains($activeNavigationColorCss, 'color:var(--bone)'), 'navigation link retains source anchor text color in projected CSS instead of an unsupported native attribute');
$assert(str_contains((string) ($activeNavigationColorLinks[0]['attrs']['className'] ?? ''), 'blocks-engine-current-navigation-underline'), 'source-authored active underline carries an explicit frontend compatibility marker');
$assert(! isset($activeNavigationColorLinks[0]['attrs']['style']['typography']['fontFamily']) && str_contains($activeNavigationColorCss, 'font-family:monospace'), 'list navigation leaves anchor typography in mapped author CSS instead of applying it to the core list item');
// The navigation owns the size its links share, for links added later. The li
// line box is governed by the inherited font-size rather than by the inline
// anchor, so the imported items keep the size they inherited in the source.
$assert(! isset($activeNavigationColorAttrs['customTextColor']) && array( 'fontSize' => '12px' ) === ($activeNavigationColorAttrs['style']['typography'] ?? null) && 1 === preg_match('/>\.wp-block-navigation-item:is\([^)]*\)\)\{font-size:16px\}/', $activeNavigationColorCss) && str_contains((string) ($activeNavigationColorAttrs['className'] ?? ''), 'blocks-engine-list-navigation') && str_contains($activeNavigationColorCss, 'color:var(--bone)'), 'list navigation owns the shared link size while its items keep their source line box and an unresolved shared color stays in projected CSS');
$assert(! str_contains($activeNavigationColorCss, '.wp-block-navigation__container{gap:') && str_contains($activeNavigationColorCss, '.wp-block-navigation:where(.blocks-engine-list-navigation) .wp-block-navigation-item{display:list-item;align-items:normal}') && str_contains($activeNavigationColorCss, ':where(.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.wp-block-navigation-link){font:inherit}') && str_contains($activeNavigationColorCss, '.wp-block-navigation-item__content{display:inline}'), 'list navigation uses native block gap while preserving source list-item and inline-anchor formatting semantics');
$assert('var(--ember)' === ($activeNavigationColorLinks[0]['attrs']['style']['typography']['textDecorationColor'] ?? ''), 'active navigation underline color carries source pseudo underline paint');
$assert(! isset($activeNavigationColorLinks[1]['attrs']['style']['typography']['textDecorationColor']), 'inactive navigation link does not get underline color styling');
$assert(str_contains($activeNavigationColorSerialized, '<!-- wp:navigation-link'), 'active navigation color case keeps canonical navigation-link serialization');
$assert(str_contains($activeNavigationColorSerialized, '"textDecorationColor":"var(--ember)"'), 'active navigation underline color is serialized into the dynamic navigation-link block attrs');
$assert(! str_contains($activeNavigationColorSerialized, '<li class="wp-block-navigation-item'), 'active navigation color serialization emits no invalid static navigation item markup');

$authoredNavigationGap = ( new HtmlTransformer() )->transform(
    '<style>.nav-links{display:flex;gap:2px}</style><nav aria-label="Primary"><ul class="nav-links"><li><a href="/">Product</a></li><li><a href="/features">Features</a></li></ul></nav>'
)->toArray();
$authoredNavigationGapAttrs = $authoredNavigationGap['blocks'][0]['attrs'] ?? array();
$authoredNavigationGapCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $authoredNavigationGap['assets'] ?? array()));
$assert('2px' === ($authoredNavigationGapAttrs['style']['spacing']['blockGap'] ?? ''), 'list navigation preserves an authored gap as native block spacing');
$assert(! str_contains($authoredNavigationGapCss, '.wp-block-navigation__container{gap:'), 'list navigation does not override an authored gap with generated runtime CSS');

$leadingStyleRules = implode('', array_map(static fn (int $index): string => '.rule-' . $index . '{color:#111}', range(1, 201)));
$lateNavigationStyle = ( new HtmlTransformer() )->transform(
    '<style>' . $leadingStyleRules . '.footer-links a{color:#637188;font-family:monospace;font-size:11px;letter-spacing:.05em}</style><footer><nav class="footer-links"><a href="#privacy">Privacy</a></nav></footer>'
)->toArray();
$lateNavigationLinkAttrs = $lateNavigationStyle['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$lateNavigationAttrs = $lateNavigationStyle['blocks'][0]['attrs'] ?? array();
$lateNavigationCss = implode("\n", array_column($lateNavigationStyle['assets'] ?? array(), 'content'));
$assert(! isset($lateNavigationLinkAttrs['style']['color']['text']) && str_contains($lateNavigationCss, '.footer-links a{color:#637188'), 'stylesheet rules after the first 200 preserve navigation text color through projected CSS');
$assert('monospace' === ($lateNavigationLinkAttrs['style']['typography']['fontFamily'] ?? ''), 'stylesheet rules after the first 200 preserve navigation typography');
$assert('#637188' === ($lateNavigationAttrs['customTextColor'] ?? '') && str_contains($lateNavigationCss, '.footer-links a{color:#637188'), 'late shared link color reaches core navigation context and remains in navigation CSS');

$headerCluster = ( new HtmlTransformer() )->transform(
    '<header class="site-header"><a class="site-logo" href="/">Acme Lab</a><nav class="primary-nav" aria-label="Primary"><a class="nav-link" href="/work">Work</a><a class="nav-link" href="/docs"><span>Docs</span></a></nav><form class="site-search" role="search" action="/search"><label for="q">Search</label><input id="q" type="search" name="q" placeholder="Search docs"><button type="submit">Search</button></form><div class="header-actions"><a class="cta" href="/start" style="padding:10px 16px;background:#135e96">Get started</a></div></header>'
)->toArray();
$headerClusterSerialized = (string) ($headerCluster['serialized_blocks'] ?? '');
$headerClusterParity = $headerCluster['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($headerClusterParity['status'] ?? ''), 'header logo/nav/search/CTA clusters preserve source navigation semantic parity');
$assert(str_contains($headerClusterSerialized, 'site-logo'), 'header cluster preserves logo link wrapper');
$assert(str_contains($headerClusterSerialized, 'nav-link'), 'header cluster preserves nav link class target');
$assert(str_contains($headerClusterSerialized, '<!-- wp:search'), 'header cluster converts a constrained GET search form to native core/search');
$assert(1 === preg_match('/"className":"site-search[ "]/', $headerClusterSerialized), 'header search conversion preserves the source form class');
$assert(str_contains($headerClusterSerialized, '"label":"Search"') && str_contains($headerClusterSerialized, '"showLabel":true'), 'header search conversion preserves its visible label');
$assert(str_contains($headerClusterSerialized, '"placeholder":"Search docs"') && str_contains($headerClusterSerialized, '"buttonText":"Search"'), 'header search conversion preserves placeholder and submit text');
$assert(! str_contains($headerClusterSerialized, '<form class="site-search"'), 'native search conversion emits no invalid static form payload');
$assert(str_contains($headerClusterSerialized, '<!-- wp:buttons'), 'header cluster converts CTA action to buttons');

$expandableHeaderSearch = ( new HtmlTransformer() )->transform(
    '<style>.search-icon{display:none;height:80px}.search-icon.visible{display:block}</style><script>document.querySelector(".search-icon").classList.add("visible")</script><header><div class="site-utils"><span class="provider-search"><form id="provider-search" action="/apps/search" method="get"><input type="text" name="q" placeholder="Search"></form></span><button class="search-icon"><svg width="12px" height="13px" viewBox="0 0 12 13"><path d="M1 1"></path></svg></button><button class="search-close">close</button></div></header>'
)->toArray();
$expandableHeaderSearchSerialized = (string) ($expandableHeaderSearch['serialized_blocks'] ?? '');
$expandableHeaderSearchCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $expandableHeaderSearch['assets'] ?? array()));
$assert(str_contains($expandableHeaderSearchSerialized, '<!-- wp:search'), 'provider search cluster migrates to native WordPress search');
$assert(str_contains($expandableHeaderSearchSerialized, '"buttonPosition":"button-only"') && str_contains($expandableHeaderSearchSerialized, '"buttonUseIcon":true'), 'adjacent icon trigger maps to expandable icon-only core/search');
$assert(! str_contains($expandableHeaderSearchSerialized, '"text":"#000000"') && str_contains($expandableHeaderSearchCss, 'color:#000!important') && str_contains($expandableHeaderSearchCss, 'background:none!important') && str_contains($expandableHeaderSearchCss, 'border:0!important'), 'expandable native search preserves borderless black icon treatment through the carrier');
$assert(str_contains($expandableHeaderSearchSerialized, '"showLabel":false') && str_contains($expandableHeaderSearchSerialized, '"placeholder":"Search"'), 'provider search cluster uses an accessible hidden label and preserves placeholder text');
$assert(! str_contains($expandableHeaderSearchSerialized, '/apps/search') && ! str_contains($expandableHeaderSearchSerialized, 'name="q"'), 'native search migration removes provider-specific endpoint semantics');
$assert(str_contains($expandableHeaderSearchSerialized, 'search-icon blocks-engine-source-search-icon-') && ! str_contains($expandableHeaderSearchSerialized, 'search-close'), 'native search cluster carries the trigger presentation onto core search');
$assert(str_contains($expandableHeaderSearchCss, 'flex:0 0 24px!important;width:24px!important;height:80px!important') && str_contains($expandableHeaderSearchCss, 'width:12px;height:13px') && str_contains($expandableHeaderSearchCss, 'data:image/svg+xml,'), 'native icon search replays the source trigger flex geometry and exact SVG artwork');
$assert(str_contains($expandableHeaderSearchCss, 'viewBox%3D') && ! str_contains($expandableHeaderSearchCss, 'viewbox%3D'), 'native search icon data preserves case-sensitive SVG attribute names');

$viewBoxOnlyHeaderSearch = ( new HtmlTransformer() )->transform(
    '<header><form role="search"><input name="s" type="search"></form><button class="search-trigger"><svg viewBox="0 0 12 13"><path d="M1 1"></path></svg></button></header>'
)->toArray();
$viewBoxOnlyHeaderSearchCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $viewBoxOnlyHeaderSearch['assets'] ?? array()));
$assert(str_contains($viewBoxOnlyHeaderSearchCss, 'width:12px;height:13px'), 'native icon search derives intrinsic dimensions from an HTML-normalized lowercase viewBox attribute');

$cssSizedHeaderSearch = ( new HtmlTransformer() )->transform(
    '<style>.search-trigger{width:48px;height:32px}.search-trigger svg{width:20px;height:21px}</style><header><form role="search"><input name="s" type="search"></form><button class="search-trigger"><svg viewBox="0 0 12 13"><path d="M1 1"></path></svg></button></header>'
)->toArray();
$cssSizedHeaderSearchCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $cssSizedHeaderSearch['assets'] ?? array()));
$assert(str_contains($cssSizedHeaderSearchCss, 'width:48px!important;height:32px!important') && str_contains($cssSizedHeaderSearchCss, 'width:20px;height:21px'), 'native icon search honors authored trigger and SVG dimensions before intrinsic dimensions');

$emptyFlexUtility = ( new HtmlTransformer() )->transform(
    '<style>.utils{display:flex}.placeholder{visibility:hidden;height:80px}</style><div class="utils"><span>Action</span><div class="placeholder"></div></div>'
)->toArray();
$emptyFlexUtilitySerialized = (string) ($emptyFlexUtility['serialized_blocks'] ?? '');
$emptyFlexUtilityCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyFlexUtility['assets'] ?? array()));
$assert(str_contains($emptyFlexUtilitySerialized, 'placeholder blocks-engine-empty-flex-item'), 'preserved empty flex children carry a zero-intrinsic-size compatibility marker');
$assert(str_contains($emptyFlexUtilityCss, 'flex:0 0 0!important;width:0!important;min-width:0!important;margin-left:0!important;margin-right:0!important'), 'empty flex compatibility CSS prevents core group chrome and margins from adding a source-absent footprint');

$boundedHeaderSearch = ( new HtmlTransformer() )->transform(
    '<header><div class="site-utils"><div class="search-shell">Search our catalog<form role="search"><input type="search" name="s"></form></div><button class="search-help" aria-label="Search help"><svg viewBox="0 0 10 10"><path d="M1 1"></path></svg></button></div></header>'
)->toArray();
$boundedHeaderSearchSerialized = (string) ($boundedHeaderSearch['serialized_blocks'] ?? '');
$assert(str_contains($boundedHeaderSearchSerialized, 'Search our catalog'), 'search conversion preserves meaningful wrapper text');
$assert(str_contains($boundedHeaderSearchSerialized, 'search-shell'), 'search conversion preserves a non-cluster wrapper presentation hook');
$assert(str_contains($boundedHeaderSearchSerialized, 'search-help'), 'search conversion preserves unrelated adjacent icon-only search utility controls');

$arbitrarySearchForm = ( new HtmlTransformer() )->transform(
    '<form class="catalog-filter" role="search" action="/products" method="post" data-endpoint="catalog"><input type="hidden" name="token" value="abc"><label for="term">Find</label><input id="term" type="search" name="term" value="chairs"><select name="category"><option>All</option></select><button type="submit" data-track="filter">Go</button></form>'
)->toArray();
$arbitrarySearchFormSerialized = (string) ($arbitrarySearchForm['serialized_blocks'] ?? '');
$assert(str_contains($arbitrarySearchFormSerialized, '<!-- wp:html'), 'arbitrary imported search forms are preserved as raw HTML');
$assert(str_contains($arbitrarySearchFormSerialized, 'method="post"'), 'arbitrary imported search form method is preserved');
$assert(str_contains($arbitrarySearchFormSerialized, 'data-endpoint="catalog"'), 'arbitrary imported search form data attributes are preserved');
$assert(str_contains($arbitrarySearchFormSerialized, '<select name="category">'), 'arbitrary imported search form controls are preserved');
$assert(! str_contains($arbitrarySearchFormSerialized, '<!-- wp:search'), 'arbitrary imported search forms never convert to static core/search');

$unmappedNavigation = ( new HtmlTransformer() )->transform(
    '<main><nav aria-label="Main navigation"><ul><li><a href="/">Home</a></li></ul><p>Unexpected helper copy</p></nav></main>'
)->toArray();
$unmappedSemanticParity = $unmappedNavigation['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($unmappedSemanticParity['status'] ?? ''), 'semantic parity accepts a native list retained inside a nav-tagged Group');
$assert(1 === ($unmappedSemanticParity['landmarks']['blocks']['nav'] ?? null), 'semantic parity recognizes a native nav-tagged Group landmark');
$assert(true === ($unmappedSemanticParity['navigation_menus']['blocks'][0]['represented_as_native_list_navigation'] ?? false), 'semantic parity identifies the native list navigation representation');
$assert(array('label' => 'Home', 'url' => '/') === (($unmappedSemanticParity['navigation_menus']['blocks'][0]['items'] ?? array())[0] ?? array()), 'semantic parity extracts native list navigation items');

$breadcrumbNavigation = ( new HtmlTransformer() )->transform(
    '<main><nav class="breadcrumbs" style="display:flex"><a href="/">Docs</a><span>/</span><a href="#guide">Guide</a><span>/</span><span>Current</span></nav><nav class="pagination"><a href="/">Previous</a><a href="#next">Next</a></nav></main>'
)->toArray();
$breadcrumbSemanticParity = $breadcrumbNavigation['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($breadcrumbSemanticParity['status'] ?? ''), 'semantic parity pairs a native breadcrumb nav Group independently from adjacent core navigation');
$assert(2 === count($breadcrumbSemanticParity['navigation_menus']['blocks'] ?? array()), 'semantic parity inventories both breadcrumb and pagination navigation representations');
$assert(true === ($breadcrumbSemanticParity['navigation_menus']['blocks'][0]['represented_as_native_group_navigation'] ?? false), 'semantic parity identifies a direct-anchor nav Group representation');
$assert(array('label' => 'Guide', 'url' => '#guide') === (($breadcrumbSemanticParity['navigation_menus']['blocks'][0]['items'] ?? array())[1] ?? array()), 'semantic parity extracts direct-anchor nav Group items in document order');

$assertNoInnerContentChildCountMismatch = static function (array $result, string $message) use ($assert): void {
    $findingCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $result['source_reports']['wp_block_validity']['findings'] ?? array());
    $assert(! in_array('inner_content_child_count_mismatch', $findingCodes, true), $message, implode(', ', $findingCodes));
};
$assertPlaceholderCountsMatchChildren = static function (array $blocks, string $path = 'blocks') use (&$assertPlaceholderCountsMatchChildren, $assert): void {
    foreach ( $blocks as $index => $block ) {
        if ( ! is_array($block) ) {
            continue;
        }

        $blockPath = $path . '.' . $index;
        $innerBlocks = is_array($block['innerBlocks'] ?? null) ? array_values($block['innerBlocks']) : array();
        $innerContent = is_array($block['innerContent'] ?? null) ? $block['innerContent'] : array();
        $placeholderCount = count(array_filter($innerContent, static fn ($part): bool => null === $part));
        $assert(count($innerBlocks) === $placeholderCount, 'innerContent placeholder count matches innerBlocks count at ' . $blockPath, 'children=' . count($innerBlocks) . ' placeholders=' . $placeholderCount);
        $assertPlaceholderCountsMatchChildren($innerBlocks, $blockPath . '.innerBlocks');
    }
};

$deduplicatedMobileNavigation = ( new HtmlTransformer() )->transform(
    '<header class="site-header"><nav class="primary-nav"><a href="/">Home</a><a href="/shop">Shop</a><a href="/contact">Contact</a></nav><div class="mobile-nav overlay"><div class="mobile-nav-panel"><nav class="drawer-nav"><a href="/">Home</a><a href="/shop">Shop</a><a href="/contact">Contact</a></nav></div></div></header>'
)->toArray();
$assert('pass' === ($deduplicatedMobileNavigation['source_reports']['wp_block_validity']['status'] ?? ''), 'deduplicated desktop/mobile navigation passes WordPress block validity');
$assertNoInnerContentChildCountMismatch($deduplicatedMobileNavigation, 'deduplicated desktop/mobile navigation does not report innerContent child-count mismatch');
$assertPlaceholderCountsMatchChildren($deduplicatedMobileNavigation['blocks'] ?? array());
$assert(2 === count($deduplicatedMobileNavigation['blocks'][0]['innerBlocks'] ?? array()), 'deduplicated desktop/mobile navigation preserves drawer target wrapper');
$assert(str_contains((string) ($deduplicatedMobileNavigation['serialized_blocks'] ?? ''), 'mobile-nav'), 'deduplicated desktop/mobile navigation preserves mobile navigation target class');
$assert(! str_contains((string) ($deduplicatedMobileNavigation['serialized_blocks'] ?? ''), 'drawer-nav'), 'deduplicated desktop/mobile navigation removes duplicate drawer navigation children');

$centeredSocialLinks = ( new HtmlTransformer() )->transform(
    '<div style="text-align:center"><span class="social-links"><a href="https://facebook.com/example" aria-label="Facebook"><span></span></a><a href="https://instagram.com/example" aria-label="Instagram"><span></span></a></span></div>'
)->toArray();
$assert(str_contains((string) ($centeredSocialLinks['serialized_blocks'] ?? ''), '"justifyContent":"center"'), 'social links inherit explicit alignment from their source wrapper');
$assert(str_contains((string) ($centeredSocialLinks['serialized_blocks'] ?? ''), 'is-content-justification-center'), 'social link justification is present in rendered save markup');
$centeredSocialLinksCss = implode("\n", array_column($centeredSocialLinks['assets'] ?? array(), 'content'));
$assert(str_contains($centeredSocialLinksCss, '.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-content-justification-center{justify-content:center}'), 'social link justification renders without depending on theme block CSS');

$deduplicatedNestedNavigation = ( new HtmlTransformer() )->transform(
    '<main><section class="shell"><div class="desktop-wrap"><nav><a href="/">Home</a><a href="/services">Services</a></nav></div><div class="mobile-nav drawer"><div class="drawer-panel"><nav><a href="/">Home</a><a href="/services">Services</a></nav></div></div><article><h2>Services</h2><p>Copy</p></article></section></main>'
)->toArray();
$assert('pass' === ($deduplicatedNestedNavigation['source_reports']['wp_block_validity']['status'] ?? ''), 'nested wrapper navigation dedupe passes WordPress block validity');
$assertNoInnerContentChildCountMismatch($deduplicatedNestedNavigation, 'nested wrapper navigation dedupe does not report innerContent child-count mismatch');
$assertPlaceholderCountsMatchChildren($deduplicatedNestedNavigation['blocks'] ?? array());
$assert(str_contains((string) ($deduplicatedNestedNavigation['serialized_blocks'] ?? ''), '<!-- wp:heading'), 'nested wrapper navigation dedupe preserves non-navigation siblings');

$artifactNavAnchorCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><header class="site-header"><nav class="subnav"><a href="#one">One</a></nav></header></body></html>',
            'styles.css' => '.site-header .subnav a{color:#31251c;text-decoration:none;border-color:#31251c}.site-header .subnav a:hover{color:#8f5031;border-color:#8f5031}',
        ),
    )
)->toArray();
$artifactNavAnchorStaticCss = (string) ($artifactNavAnchorCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav.wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav .wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ' { color:#31251c;text-decoration:none;border-color:#31251c }'), 'artifact static CSS replays nested nav anchor color through specificity-neutral direct and descendant wrappers');
$assert(str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav.wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav .wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ':hover { color:#8f5031;border-color:#8f5031 }'), 'artifact static CSS replays nested nav anchor hover color through specificity-neutral wrappers');
$assert(! str_contains($artifactNavAnchorStaticCss, '.site-header.wp-block-navigation .subnav'), 'artifact static CSS does not attach core/navigation to the wrong ancestor selector');
$artifactNavAnchorRepairCss = (string) ($artifactNavAnchorCss['source_reports']['compiled_site']['visual_repair']['css'] ?? '');
$assert(str_contains($artifactNavAnchorRepairCss, ':where(.site-header .subnav.wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorRepairCss, ':where(.site-header .subnav .wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorRepairCss, ' { color:#31251c;text-decoration:none;border-color:#31251c }'), 'artifact visual repair CSS carries neutral nav anchor replay for downstream theme materializers');

$artifactNavStructureCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body class="menu-ready"><header><nav class="desktop-nav"><ul class="site-menu"><li><a href="#one">One</a></li></ul></nav></header></body></html>',
            'styles.css' => '.desktop-nav li{float:left}@media(max-width:700px){.site-menu{display:none!important}}@media screen and (min-width:1025px){body.menu-ready .desktop-nav ul.site-menu{visibility:hidden;opacity:0}body.menu-ready .desktop-nav ul.site-menu.visible{visibility:visible;opacity:1}body.menu-ready .desktop-nav/* menu, desktop */ ul.site-menu>li{display:flex;align-items:center;margin-right:30px}body.menu-ready .desktop-nav ul.site-menu>li a{font-family:Montserrat,sans-serif;font-size:16px;color:#000;text-transform:lowercase;padding-bottom:7px}.nav\\,alternate ul.site-menu>li{gap:4px}.desktop-nav ul.site-menu:has([data-kind="/* promoted */"])>li{order:2}}',
        ),
    )
)->toArray();
$artifactNavStructureMarkup = (string) ($artifactNavStructureCss['serialized_blocks'] ?? '');
$artifactNavStructureStaticCss = (string) ($artifactNavStructureCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(str_contains($artifactNavStructureMarkup, 'desktop-nav') && str_contains($artifactNavStructureMarkup, 'site-menu') && str_contains($artifactNavStructureMarkup, 'blocks-engine-list-navigation'), 'list navigation promotes source list classes onto the core navigation wrapper');
$assert(str_contains($artifactNavStructureStaticCss, '@media screen and (min-width:1025px)'), 'artifact navigation projection preserves its authored responsive condition');
preg_match('/blocks-engine-navigation-item-[a-f0-9]{12}-\d+/', $artifactNavStructureMarkup, $artifactNavItemSubject);
preg_match('/blocks-engine-navigation-anchor-[a-f0-9]{12}-\d+/', $artifactNavStructureMarkup, $artifactNavAnchorSubject);
// The item geometry rule's subject is the source list item, so the author
// projection carries it onto core's rendered item inside the authored stylesheet;
// the route-owned compat replay reads that projected stylesheet.
$artifactNavStructureAssetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactNavStructureCss['assets'] ?? array()));
$artifactNavStructureCompatOffset = strpos($artifactNavStructureStaticCss, 'wp-compat: replay source nav anchor selectors');
$artifactNavStructureCompatCss = false === $artifactNavStructureCompatOffset ? '' : substr($artifactNavStructureStaticCss, $artifactNavStructureCompatOffset);
$assert(str_contains($artifactNavStructureAssetCss, '.site-menu :where(.wp-block-navigation__container)>.wp-block-navigation-item:not(be-t-0)') && str_contains($artifactNavStructureAssetCss, 'display:flex;align-items:center') && str_contains($artifactNavStructureAssetCss, 'margin-right:30px') && ! str_contains($artifactNavStructureCompatCss, 'margin-right:30px'), 'artifact CSS projects source navigation item geometry without a second compatibility replay', $artifactNavStructureAssetCss);
$assert(isset($artifactNavAnchorSubject[0]) && 1 === preg_match('/blocks-engine-navigation-instance-[a-f0-9]{12}-\d+ \.wp-block-navigation__container>\.wp-block-navigation-item:nth-child\(\d+\) :where\(\.wp-block-navigation-item__content\)/', $artifactNavStructureAssetCss) && str_contains($artifactNavStructureAssetCss, '{font-family:Montserrat,sans-serif;font-size:16px;color:#000;text-transform:lowercase;padding-bottom:7px}'), 'artifact CSS projects source list anchor typography onto its distinct native anchor subject');
$assert(!str_contains($artifactNavStructureStaticCss, '.nav\\,alternate.site-menu.wp-block-navigation .wp-block-navigation__container>'), 'artifact navigation replay omits an escaped class absent from compiled markup');
$quotedNavigationCss = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\WordPressCompatCss())->css('.desktop-nav[data-kind="/* promoted */"] a{order:2}', array(), array());
$assert(str_contains($quotedNavigationCss, '[data-kind="/* promoted */"]') && str_contains($quotedNavigationCss, 'order:2'), 'navigation projection preserves comment-like text inside quoted selector values before semantic attribute projection');
$artifactNavStructureCompatOffset = strpos($artifactNavStructureStaticCss, 'wp-compat: replay source nav anchor selectors');
$artifactNavStructureCompatCss = false === $artifactNavStructureCompatOffset ? '' : substr($artifactNavStructureStaticCss, $artifactNavStructureCompatOffset);
$assert(str_contains($artifactNavStructureStaticCss, '.wp-block-navigation__container:has(') && ! str_contains($artifactNavStructureCompatCss, 'blocks-engine-source-li-'), 'artifact navigation projection replaces non-serialized source list markers with core navigation item selectors');
// A rule whose subject is the source list item itself is projected by the author
// stylesheet projector onto core's rendered item (the source-type marker never
// reaches it), so the compat layer no longer has a marker to map for it.
$assert(1 === preg_match('/\.desktop-nav \.wp-block-navigation-item:not\(be-t-0\)[^{]*\{float:left\}/', $artifactNavStructureAssetCss), 'artifact navigation projection moves a list-item subject onto the rendered core navigation item', $artifactNavStructureAssetCss);
$assert(! str_contains($artifactNavStructureCompatCss, '.wp-block-navigation-item { float:left }'), 'the compat layer does not restate the list-item rule the author projection already addresses', $artifactNavStructureCompatCss);
$assert(str_contains($artifactNavStructureMarkup, '"overlayMenu":"never"') && ! str_contains($artifactNavStructureAssetCss, 'blocks-engine-native-responsive-navigation{display:flex!important}'), 'list navigation without an authored responsive control preserves its mobile visibility contract', $artifactNavStructureAssetCss);
$assert(! str_contains($artifactNavStructureCompatCss, '.wp-block-navigation__container { visibility:hidden }'), 'artifact navigation projection leaves script-driven list container visibility to core navigation');
$assert(str_contains($artifactNavStructureCompatCss, '.menu-ready .desktop-nav.site-menu.wp-block-navigation .wp-block-navigation__container)') && str_contains($artifactNavStructureCompatCss, ' { visibility:visible;opacity:1 }'), 'artifact navigation projection materializes the source list stable visible state for core navigation', $artifactNavStructureCompatCss);

$artifactResponsiveRoot = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html'  => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body class="responsive"><main id="site-root">Content</main></body></html>',
            'styles.css' => ':root{--site-width:980px}body:not(.responsive) #site-root{width:100%;min-width:var(--site-width)}@media (min-width: 800px){body:not(.responsive) .desktop-root{min-width:980px}}@scope (body){@supports (display:grid){body:not(.responsive) .scoped-root{min-width:980px}}}body.responsive #site-root{width:100%}',
        ),
    )
)->toArray();
$artifactResponsiveRootCss = (string) ($artifactResponsiveRoot['source_reports']['compiled_site']['theme']['static_css'] ?? '');
$assert(!str_contains($artifactResponsiveRootCss, 'min-width:0!important') && !str_contains($artifactResponsiveRootCss, 'WordPress body does not retain'), 'route-owned body state makes responsive minimum-width compensation unnecessary', $artifactResponsiveRootCss);

$artifactMobileNavOverlay = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><nav class="desktop-nav"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><div class="mobile-nav"><nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></div></body></html>',
            'styles.css' => '.desktop-nav a{color:#fff}@media(max-width:700px){.desktop-nav{display:none}.mobile-nav{background:rgba(0,0,0,.9)}}',
        ),
    )
)->toArray();
$artifactMobileNavOverlayAssetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactMobileNavOverlay['assets'] ?? array()));
$assert(str_contains($artifactMobileNavOverlayAssetCss, '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation__responsive-container.is-menu-open{background:rgba(0,0,0,.9)!important}'), 'deduplicated mobile navigation projects its authored background authoritatively over the core overlay default', $artifactMobileNavOverlayAssetCss);
$assert(str_contains((string) ($artifactMobileNavOverlay['serialized_blocks'] ?? ''), 'blocks-engine-native-responsive-navigation') && str_contains((string) ($artifactMobileNavOverlay['serialized_blocks'] ?? ''), '"overlayMenu":"mobile"'), 'equivalent authored desktop/mobile navigations retain one native responsive overlay');

$artifactToggleNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<header><button aria-controls="menu" aria-expanded="false"><span></span><span></span></button><nav id="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></header>',
        ),
    )
)->toArray();
$artifactToggleNavigationMarkup = (string) ($artifactToggleNavigation['serialized_blocks'] ?? '');
$artifactToggleNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactToggleNavigation['assets'] ?? array()));
$assert(str_contains($artifactToggleNavigationMarkup, '"overlayMenu":"mobile"') && str_contains($artifactToggleNavigationMarkup, 'blocks-engine-native-responsive-navigation'), 'an authored hamburger control promotes its associated menu to native responsive navigation');
$assert(str_contains($artifactToggleNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation{display:flex!important}'), 'only authored responsive navigation receives the after-author visible-host bridge');

foreach (array('blur' => true, '' => false) as $headerClass => $expectsOverlayReset) {
    $overlayAncestorArtifact = $compiler->compile(array(
        'entry' => 'index.html',
        'files' => array('index.html' => '<style>@layer utilities{.blur{backdrop-filter:blur(8px)}.hidden{display:none}@media(min-width:768px){.md\\:flex{display:flex}.md\\:hidden{display:none}}}</style><header class="' . $headerClass . '"><a href="/">Brand</a><nav class="hidden md:flex"><a href="/a">A</a><a href="/b">B</a></nav><button class="md:hidden" aria-label="Open menu"></button></header><main><p>x</p></main>'),
    ))->toArray();
    $overlayAncestorMarkup = (string) ($overlayAncestorArtifact['serialized_blocks'] ?? '');
    $overlayAncestorCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $overlayAncestorArtifact['assets'] ?? array()));
    $hasOverlayReset = 1 === preg_match('/:root \\.([a-zA-Z0-9_-]+):has\\(\\.wp-block-navigation__responsive-container\\.is-menu-open\\)\\{backdrop-filter:none\\}/', $overlayAncestorCss, $overlayAncestorMatch);
    $headerHasMarker = $hasOverlayReset && 1 === preg_match('/<header\\b[^>]*class="[^"]*\\b' . preg_quote($overlayAncestorMatch[1], '/') . '\\b/', $overlayAncestorMarkup);
    // At the rule's start, no @layer block (or other grouping rule) may still be open.
    $rulePrefix = $hasOverlayReset ? substr($overlayAncestorCss, 0, (int) strpos($overlayAncestorCss, $overlayAncestorMatch[0])) : '';
    $unlayered = substr_count($rulePrefix, '{') === substr_count($rulePrefix, '}');
    $assert(str_contains($overlayAncestorMarkup, 'blocks-engine-native-responsive-navigation') && ($expectsOverlayReset ? $hasOverlayReset && $headerHasMarker && $unlayered : !str_contains($overlayAncestorCss, ':has(.wp-block-navigation__responsive-container.is-menu-open)')), 'native responsive overlays release only authored containing-block ancestors while open (' . ($headerClass ?: 'plain') . ')', $overlayAncestorCss);
}

$artifactSummaryToggleNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<header><nav class="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><nav><details><summary aria-label="Menu" style="box-sizing:border-box;width:40px;height:40px;padding:5px"><svg aria-hidden="true"></svg></summary></details></nav></header>',
        ),
    )
)->toArray();
$artifactSummaryToggleNavigationMarkup = (string) ($artifactSummaryToggleNavigation['serialized_blocks'] ?? '');
$artifactSummaryToggleNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactSummaryToggleNavigation['assets'] ?? array()));
$assert(str_contains($artifactSummaryToggleNavigationMarkup, '"overlayMenu":"mobile"') && str_contains($artifactSummaryToggleNavigationMarkup, 'blocks-engine-native-responsive-navigation'), 'a semantic details summary menu control promotes its associated menu to native responsive navigation');
$assert(! str_contains($artifactSummaryToggleNavigationMarkup, '<!-- wp:details') && ! str_contains($artifactSummaryToggleNavigationMarkup, '<summary'), 'native responsive navigation supersedes empty details summary menu chrome', $artifactSummaryToggleNavigationMarkup);
$assert(str_contains($artifactSummaryToggleNavigationMarkup, 'blocks-engine-native-navigation-toggle-') && str_contains($artifactSummaryToggleNavigationCss, '>.wp-block-navigation__responsive-container-open{') && str_contains($artifactSummaryToggleNavigationCss, 'width:40px!important') && str_contains($artifactSummaryToggleNavigationCss, 'padding:5px!important'), 'native responsive navigation projects source toggle geometry onto the core open control', $artifactSummaryToggleNavigationCss);

$artifactCheckboxLabelNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><input type="checkbox" id="menu-toggle"><div id="header-wrapper"><div class="actions"><div class="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></div><label class="hamburger" for="menu-toggle"></label></div></div></body></html>',
            'styles.css' => '#menu-toggle{position:absolute;opacity:0}.actions{text-align:right}.menu{display:inline-block}.menu a{color:#fff}@media(max-width:700px){.menu{display:none!important}}',
        ),
    )
)->toArray();
$artifactCheckboxLabelNavigationMarkup = (string) ($artifactCheckboxLabelNavigation['serialized_blocks'] ?? '');
$artifactCheckboxLabelNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactCheckboxLabelNavigation['assets'] ?? array()));
$assert(str_contains($artifactCheckboxLabelNavigationMarkup, '"overlayMenu":"mobile"') && str_contains($artifactCheckboxLabelNavigationMarkup, 'blocks-engine-native-responsive-navigation') && str_contains($artifactCheckboxLabelNavigationMarkup, 'blocks-engine-inline-navigation'), 'a checkbox-bound empty label associated with an inline menu promotes native responsive navigation while retaining inline layout');
$assert(! str_contains($artifactCheckboxLabelNavigationMarkup, 'menu-toggle') && str_contains($artifactCheckboxLabelNavigationCss, '.wp-block-navigation.blocks-engine-native-responsive-navigation.blocks-engine-inline-navigation{display:inline-flex!important}') && str_contains($artifactCheckboxLabelNavigationCss, '>.wp-block-navigation__responsive-container-open') && str_contains($artifactCheckboxLabelNavigationCss, '{color:#fff}'), 'native responsive navigation supersedes checkbox-label chrome and restores inline-level host alignment and toggle contrast after author CSS');

$artifactFormCheckboxLabel = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><form><input type="checkbox" id="terms"><label for="terms"></label></form>',
        ),
    )
)->toArray();
$assert(! str_contains((string) ($artifactFormCheckboxLabel['serialized_blocks'] ?? ''), 'blocks-engine-native-responsive-navigation'), 'an empty checkbox label inside a form does not promote unrelated navigation to a responsive overlay');

$artifactVisibleCheckboxLabel = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><input type="checkbox" id="setting"><label for="setting"></label>',
        ),
    )
)->toArray();
$artifactVisibleCheckboxLabelMarkup = (string) ($artifactVisibleCheckboxLabel['serialized_blocks'] ?? '');
$assert(str_contains($artifactVisibleCheckboxLabelMarkup, 'setting') && ! str_contains($artifactVisibleCheckboxLabelMarkup, 'blocks-engine-native-responsive-navigation'), 'a visible non-form checkbox and empty label remain content and do not promote unrelated navigation');

$artifactHiddenCheckboxLabel = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<style>#theme-toggle{position:absolute;opacity:0}</style><header><nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><input type="checkbox" id="theme-toggle"><label for="theme-toggle"></label></header>',
        ),
    )
)->toArray();
$artifactHiddenCheckboxLabelMarkup = (string) ($artifactHiddenCheckboxLabel['serialized_blocks'] ?? '');
$assert(str_contains($artifactHiddenCheckboxLabelMarkup, 'theme-toggle') && ! str_contains($artifactHiddenCheckboxLabelMarkup, 'blocks-engine-native-responsive-navigation'), 'an accessible-hidden theme toggle beside header navigation remains content and does not promote unrelated navigation');

$artifactNonResponsiveInlineNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<style>.menu{display:inline-block}@media(max-width:700px){.menu{display:none}}</style><nav class="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav>',
        ),
    )
)->toArray();
$artifactNonResponsiveInlineNavigationMarkup = (string) ($artifactNonResponsiveInlineNavigation['serialized_blocks'] ?? '');
$artifactNonResponsiveInlineNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactNonResponsiveInlineNavigation['assets'] ?? array()));
$assert(! str_contains($artifactNonResponsiveInlineNavigationMarkup, 'blocks-engine-inline-navigation') && ! str_contains($artifactNonResponsiveInlineNavigationCss, 'display:inline-flex!important'), 'a non-responsive inline menu retains its authored mobile display cascade without a native visibility override');

$artifactHeaderRuntimeCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><header><nav><ul><li id=selected><a href="/">Home</a></li></ul></nav><div class="site-utils"><span class="wsite-search"><form action="/apps/search" method="get"><input name="q" type="text"></form></span><button class="search-icon"><svg></svg></button></div></header></body></html>',
            'styles.css' => '@media (min-width:1px){.site-utils .search-icon{display:none;height:80px}}',
        ),
    )
)->toArray();
$artifactHeaderRuntimeStaticCss = (string) ($artifactHeaderRuntimeCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(!str_contains($artifactHeaderRuntimeStaticCss, '.blocks-engine-current-navigation-underline'), 'artifact CSS omits current-navigation underline support when no compiled subject carries it');
$assert(str_contains($artifactHeaderRuntimeStaticCss, '.wp-block-search__button.has-icon>.search-icon { display:block!important;height:1.25em!important }'), 'artifact CSS protects the core search SVG from colliding source search-icon hidden states');

$artifactNavContainerCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"><script src="startup.js"></script></head><body><header class="site-header"><nav class="desktop-nav"><a href="#one">One</a></nav><div class="collapsed-nav"><ul><li><a href="#one">One</a></li></ul></div></header></body></html>',
            'styles.css' => '.collapsed-nav,.drawer-panel{display:none;position:absolute}.collapsed-nav.visible{display:block!important}.desktop-nav{display:block}body.fade-in-nav .site-header{opacity:1!important}.collapsed-nav>ul{padding:2rem}@media(max-width:600px){.desktop-nav{display:none!important}}',
            'startup.js' => '$("body").addClass("fade-in-nav");',
        ),
    )
)->toArray();
$artifactNavContainerStaticCss = (string) ($artifactNavContainerCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(!str_contains($artifactNavContainerStaticCss, ':where(.collapsed-nav.wp-block-navigation)'), 'artifact static CSS omits replay for a removed duplicate navigation container');
$assert(!str_contains($artifactNavContainerStaticCss, ':where(.collapsed-nav.visible.wp-block-navigation)'), 'artifact static CSS omits visible-state replay for a removed duplicate navigation container');
$assert(! str_contains($artifactNavContainerStaticCss, '.desktop-nav.wp-block-navigation'), 'artifact static CSS leaves desktop navigation display rules under their authored responsive cascade');
$assert(! str_contains($artifactNavContainerStaticCss, '.drawer-panel.wp-block-navigation'), 'artifact navigation container replay does not rewrite unrelated drawer selectors');
$assert(! str_contains($artifactNavContainerStaticCss, '.collapsed-nav.wp-block-navigation>ul'), 'artifact navigation container replay does not rewrite descendant targets as containers');
$assert(str_contains($artifactNavContainerStaticCss, 'body .site-header { opacity:1!important }'), 'artifact static CSS materializes a stable root class added by source startup code');
$artifactNavContainerRepair = $artifactNavContainerCss['source_reports']['compiled_site']['visual_repair'] ?? array();
$artifactNavContainerRepairCss = (string) ($artifactNavContainerRepair['css'] ?? '');
$assert(!str_contains($artifactNavContainerRepairCss, ':where(.collapsed-nav.wp-block-navigation)') && str_contains($artifactNavContainerRepairCss, 'body .site-header { opacity:1!important }'), 'artifact visual repair carries neutral navigation cascade and stable startup state projections');
$assert(!str_contains((string) ($artifactNavContainerRepair['compat_css'] ?? ''), ':where(.collapsed-nav.wp-block-navigation)') && str_contains((string) ($artifactNavContainerRepair['compat_css'] ?? ''), 'body .site-header { opacity:1!important }'), 'artifact visual repair exposes self-contained WordPress compatibility CSS separately from legacy repair aggregation');
$artifactNavContainerCompatAssets = array_values(array_filter($artifactNavContainerCss['source_reports']['compiled_site']['assets'] ?? array(), static fn (array $asset): bool => 'wordpress-compat' === ($asset['source'] ?? '')));
$assert(1 === count($artifactNavContainerCompatAssets) && !str_contains((string) ($artifactNavContainerCompatAssets[0]['content'] ?? ''), ':where(.collapsed-nav.wp-block-navigation)') && str_contains((string) ($artifactNavContainerCompatAssets[0]['content'] ?? ''), 'body .site-header { opacity:1!important }'), 'artifact compiler emits self-contained WordPress compatibility CSS as an enqueued stylesheet asset');

fwrite(STDOUT, "navigation contract passed.\n");
