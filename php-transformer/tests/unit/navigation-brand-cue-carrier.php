<?php
declare(strict_types=1);

/**
 * A branding anchor that SAYS it is the brand must not get the worse shape.
 *
 * `hasDirectBrandingAnchorBesideListNavigation()` defers the whole container
 * whenever a direct-child anchor carries a brand cue from the class/id/rel
 * vocabulary. That guard predates `brandAnchorCarrier()`, which was written to
 * hold the brand beside a real `core/navigation` built from the link cluster
 * alone — exactly the outcome the deferral was avoiding by giving up.
 *
 * Because the deferral is consulted first, the two paths are inverted: an
 * anchor whose class is OUTSIDE the vocabulary (`class="mark"`) reaches the
 * carrier and becomes core/navigation, while the same markup with
 * `class="brand"` defers to a generic group + wp:list of raw anchors.
 *
 * That costs three things at once, all measured on silver-summit's real header:
 *
 *   - no core/navigation, so WordPress has no menu to mark the current page in;
 *   - `aria-current="page"` carried verbatim onto Home, on a template part every
 *     page shares, where it can never be right for more than one page;
 *   - destinations left as raw `href` in inner HTML rather than a
 *     navigation-link `url` attribute, where a later re-serialization
 *     regenerates them and discards resolved permalinks.
 *
 * The brand is still never absorbed as a menu item — that is what the carrier
 * guarantees structurally, and it is the property the deferral was protecting.
 *
 * Authored current-state classes are design-snapshot state and do not survive
 * on one permanently selected shared-header item. The transformer retains its
 * own current-source marker long enough to carry authored colour onto
 * WordPress/runtime `current-menu-item` and `aria-current` state.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$failures = 0;
$passes = 0;

$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html, array())->toArray();

// Compare the cascade on the source and the native dynamic-link proxy rather
// than asserting a retired compatibility selector or its generated LI resets.
$nativePresentation = static function (string $source, array $result, string $label, array $properties): array {
    $rows = array();
    foreach (array($source, StaticStyleParityRunner::candidateHtmlFromSerializedBlocks($result['serialized_blocks'])) as $index => $html) {
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors(); libxml_use_internal_errors($previous);
        $anchor = null;
        foreach ($dom->getElementsByTagName('a') as $candidate) if (trim($candidate->textContent ?? '') === $label) { $anchor = $candidate; break; }
        if (!$anchor instanceof DOMElement) throw new RuntimeException('Missing source/native anchor ' . $label);
        $css = 0 === $index ? '' : implode("\n", array_column($result['assets'] ?? array(), 'content'));
        $rows[] = (new StaticCssCascade($dom, $css))->resolve($anchor, $properties, array());
    }
    return $rows;
};
$sourceAnchorMarker = static function (array $result, string $class) use (&$findBlocks): string {
    foreach ($findBlocks($result['blocks'] ?? array(), 'core/navigation') as $navigation) {
        foreach ($navigation['innerBlocks'] ?? array() as $index => $link) {
            $classes = preg_split('/\s+/', trim((string) ($link['attrs']['metadata']['blocksEngineNavigationAnchor']['className'] ?? ''))) ?: array();
            if (in_array($class, $classes, true) && preg_match('/blocks-engine-navigation-instance-[a-f0-9]{12}-\d+/', $navigation['attrs']['className'] ?? '', $match)) {
                return $match[0] . ' .wp-block-navigation__container>.wp-block-navigation-item:nth-child(' . ($index + 1) . ')';
            }
        }
    }
    return '';
};

/** @param array<int, array<string, mixed>> $blocks */
$findBlocks = static function (array $blocks, string $name) use (&$findBlocks): array {
    $found = array();
    foreach ( $blocks as $block ) {
        if ( $name === ($block['blockName'] ?? '') ) {
            $found[] = $block;
        }
        $found = array_merge($found, $findBlocks(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array(), $name));
    }

    return $found;
};

// silver-summit's real header: a <nav> landmark, a lockup brand anchor, and a
// three-item menu list. Only the brand anchor's class differs between arms.
$header = static fn (string $brandClass): string =>
    '<style>header nav{display:flex;gap:20px;padding:22px}'
    . '.navlinks{list-style:none;display:flex;gap:16px;margin:0;padding:0}</style>'
    . '<header><nav aria-label="Primary">'
    . '<a class="' . $brandClass . '" href="#hero">Super Coaching<span>Plymouth, New Hampshire</span></a>'
    . '<ul class="navlinks">'
    . '<li><a class="is-current" href="#hero" aria-current="page">Home</a></li>'
    . '<li><a href="#hero">About &amp; Services</a></li>'
    . '<li><a href="#hero">Contact</a></li>'
    . '</ul></nav></header>';

$shape = static function (string $brandClass) use ($transform, $findBlocks, $header): array {
    $result = $transform($header($brandClass));
    $blocks = is_array($result['blocks'] ?? null) ? $result['blocks'] : array();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $css = implode("\n", array_map(
        static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
        is_array($result['assets'] ?? null) ? $result['assets'] : array()
    ));
    $navigations = $findBlocks($blocks, 'core/navigation');
    $carriers = array_values(array_filter(
        $findBlocks($blocks, 'core/group'),
        static fn (array $block): bool => 'nav' === (string) ($block['attrs']['tagName'] ?? '')
    ));

    $links = $findBlocks($blocks, 'core/navigation-link');
    $linksWithUrl = array_values(array_filter(
        $links,
        static fn (array $block): bool => '' !== trim((string) ($block['attrs']['url'] ?? ''))
    ));

    // Class tokens the DESIGN authored to name a current state, on any menu item.
    // The engine's own `blocks-engine-current-navigation-*` markers are excluded:
    // they are not what an authored rule keys on, and they carry resolved
    // decoration paint that has nowhere else to live.
    $currentTokens = array();
    foreach ( $links as $link ) {
        foreach ( preg_split('/\s+/', trim((string) ($link['attrs']['className'] ?? ''))) ?: array() as $token ) {
            if ( '' === $token || str_starts_with($token, 'blocks-engine-') ) {
                continue;
            }
            if ( preg_match('/(?:^|[^a-z])(?:current|active|selected)/i', $token) ) {
                $currentTokens[] = $token;
            }
        }
    }

    return array(
        'navigations' => count($navigations),
        'carriers' => array() === $navigations ? 0 : count($carriers),
        'carrierClassNames' => array_map(static fn (array $carrier): string => (string) ($carrier['attrs']['className'] ?? ''), $carriers),
        'links' => count($links),
        'linksWithUrl' => count($linksWithUrl),
        'lists' => count($findBlocks($blocks, 'core/list')),
        'ariaCurrent' => substr_count($markup, 'aria-current'),
        'rawHeroHrefs' => substr_count($markup, 'href="#hero"'),
        'currentTokens' => $currentTokens,
        'staticUnderline' => substr_count($markup, '"textDecoration":"underline"'),
        'carrierSizingRule' => (int) str_contains(
            $css,
            'nav.wp-block-group.blocks-engine-brand-navigation-carrier>.wp-block-navigation.blocks-engine-list-navigation{width:max-content'
        ),
    );
};

$cued = $shape('brand');
$uncued = $shape('mark');

// The load-bearing assertion: the two arms differ only in a class name, so any
// difference in emitted SHAPE is the inversion itself. This cannot pass by
// accident — it fails the moment one arm takes a different path from the other.
$assert(
    $cued['navigations'] === $uncued['navigations']
        && $cued['links'] === $uncued['links']
        && $cued['lists'] === $uncued['lists'],
    'a brand cue in the vocabulary produces the same shape as one outside it',
    'cued=' . json_encode($cued) . ' uncued=' . json_encode($uncued)
);

$assert(
    1 === $cued['navigations'] && 1 === $cued['carriers'],
    'a cued brand beside a list yields one carrier holding one core/navigation',
    json_encode($cued)
);

$assert(
    str_contains((string) ($cued['carrierClassNames'][0] ?? ''), 'blocks-engine-brand-navigation-carrier'),
    'a brand carrier is explicitly marked so its intrinsic navigation sizing cannot affect other nav groups'
);

$assert(
    3 === $cued['links'] && 0 === $cued['lists'],
    'every menu item becomes a navigation-link, so destinations live in block attributes',
    json_encode($cued)
);

// Every MENU destination moves into a navigation-link `url` attribute, which is
// what survives re-serialization; a raw inner-HTML href does not. Exactly one
// raw href remains and it is the brand anchor's own link — the brand is its own
// block by design, and a consumer resolves it by lexical <nav> ancestry.
$assert(
    3 === $cued['linksWithUrl'] && 1 === $cued['rawHeroHrefs'],
    'menu destinations live in navigation-link url attributes, leaving only the brand anchor raw',
    json_encode($cued)
);

// The design's static "you are here" marker must not be baked onto one item of
// a template part every page shares; WordPress marks the current page itself.
$assert(
    0 === $cued['ariaCurrent'],
    'the design-time aria-current is not carried onto a shared navigation',
    json_encode($cued)
);


// Design parity for the carrier shape.
//
// The carrier renders <nav> and core/navigation renders another <nav> inside
// it, so the authored landmark rule now matches both. The inner block's auto
// flex-basis then resolves to the whole available width where the authored
// <ul> was content-sized, leaving `justify-content:space-between` nothing to
// distribute and squeezing the brand until it wraps.
//
// Measured on silver-summit at 1366px: brand 181x44 and menu 308 at x=962
// before, 155x82 and menu 1005 at x=265 after, restored exactly by sizing the
// block to its content. `max-width:100%` keeps it shrinkable so a narrow
// viewport still hands over to core's responsive overlay instead of overflowing.
$assert(
    1 === $cued['carrierSizingRule'],
    'the carrier emits a rule sizing its navigation block to its content',
    substr((string) json_encode($cued), 0, 220)
);

$sidebar = $transform(
    '<style>.rail{width:250px;background:#000}.menu{width:202px}.menu a{display:block;color:#fff}</style>'
        . '<nav class="rail"><a class="logo"><img src="logo.png" alt="Site home"></a><ul class="menu">'
        . '<li><a href="/">Home</a></li><li><a href="/work">My Work</a></li><li><a href="/contact">Contact</a></li>'
        . '</ul></nav>'
);
$sidebarCss = implode("\n", array_column($sidebar['assets'] ?? array(), 'content'));
$assert(
    str_contains($sidebarCss, '{width:202px}')
        && str_contains($sidebarCss, '.wp-block-navigation.blocks-engine-list-navigation>.wp-block-navigation__responsive-container>.wp-block-navigation__responsive-container-content>.wp-block-navigation__container{display:block!important}')
        && ! str_contains($sidebarCss, 'nav.wp-block-group>.wp-block-navigation.blocks-engine-list-navigation{width:max-content'),
    'a non-carrier navigation group keeps its authored full-width vertical menu and block list instead of forced intrinsic sizing',
    $sidebarCss
);

$imageBrandRail = $transform(
    '<style>.rail{position:fixed;width:250px}.logo{display:block;height:96px}.menu{display:block}.menu a{display:block;color:#fff}</style>'
        . '<nav class="rail"><a class="logo" href="/"><img src="logo.png" alt="Site home"></a><ul class="menu">'
        . '<li><a href="/">Home</a></li><li><a href="/work">Work</a></li></ul></nav>'
);
$imageBrandBlocks = is_array($imageBrandRail['blocks'] ?? null) ? $imageBrandRail['blocks'] : array();
$imageBrandNavigations = $findBlocks($imageBrandBlocks, 'core/navigation');
$imageBrandImages = $findBlocks($imageBrandBlocks, 'core/image');
$assert(
    1 === count(array_values(array_filter(
        $findBlocks($imageBrandBlocks, 'core/group'),
        static fn (array $block): bool => 'nav' === ($block['attrs']['tagName'] ?? null)
    )))
        && 1 === count($imageBrandNavigations)
        && 'vertical' === ($imageBrandNavigations[0]['attrs']['layout']['orientation'] ?? null)
        && 1 === count($imageBrandImages)
        && '/' === ($imageBrandImages[0]['attrs']['href'] ?? null)
        && 'Site home' === ($imageBrandImages[0]['attrs']['alt'] ?? null),
    'an image-only accessible brand remains beside a fixed rail navigation',
    json_encode($imageBrandBlocks)
);

// A logo beside the site name in one brand link keeps both: lowering only the
// image to a linked core/image would drop the visible site name.
$logoNameBrand = $transform(
    '<nav><a href="/"><img src="logo.png" alt="Mascot"> Northwind Goods</a>'
        . '<ul><li><a href="#a">Alpha</a></li><li><a href="#b">Beta</a></li></ul></nav>'
);
$logoNameBlocks = is_array($logoNameBrand['blocks'] ?? null) ? $logoNameBrand['blocks'] : array();
$logoNameCarriers = array_values(array_filter(
    $findBlocks($logoNameBlocks, 'core/group'),
    static fn (array $block): bool => str_contains((string) ($block['attrs']['className'] ?? ''), 'blocks-engine-brand-navigation-carrier')
));
$logoNameMarkup = (string) ($logoNameBrand['serialized_blocks'] ?? '');
$assert(
    1 === count($logoNameCarriers)
        && 1 === count($findBlocks($logoNameBlocks, 'core/navigation'))
        && 1 === preg_match('/<a href="\/"><img [^>]*alt="Mascot"[^>]*> Northwind Goods<\/a>/', $logoNameMarkup)
        && ! str_contains($logoNameMarkup, '<!-- wp:html'),
    'a brand link holding a logo and the site name keeps both inside one link beside the navigation',
    $logoNameMarkup
);

$fixedRail = $transform(
    '<style>.rail{position:fixed;inset:0 auto 0 0;width:250px;transform:translateY(0)}.menu{display:block;width:202px}.menu a{color:#fff}</style>'
        . '<nav class="rail"><ul class="menu"><li><a href="/">Home</a></li></ul></nav>'
);
$fixedRailCss = implode("\n", array_column($fixedRail['assets'] ?? array(), 'content'));
$fixedRailBlocks = is_array($fixedRail['blocks'] ?? null) ? $fixedRail['blocks'] : array();
$fixedRailCarriers = array_values(array_filter(
    $findBlocks($fixedRailBlocks, 'core/group'),
    static fn (array $block): bool => 'nav' === (string) ($block['attrs']['tagName'] ?? '')
));
$fixedRailNavigations = $findBlocks($fixedRailBlocks, 'core/navigation');
$assert(
    1 === count($fixedRailCarriers)
        && str_contains((string) ($fixedRailCarriers[0]['attrs']['className'] ?? ''), 'rail')
        && 1 === count($fixedRailNavigations)
        && ! str_contains((string) ($fixedRailNavigations[0]['attrs']['className'] ?? ''), 'rail')
        && str_contains((string) ($fixedRailNavigations[0]['attrs']['className'] ?? ''), 'menu')
        && 'vertical' === ($fixedRailNavigations[0]['attrs']['layout']['orientation'] ?? null)
        && str_contains($fixedRailCss, '.wp-block-navigation.blocks-engine-list-navigation>.wp-block-navigation__responsive-container>.wp-block-navigation__responsive-container-content>.wp-block-navigation__container{display:block!important}')
        && ! str_contains($fixedRailCss, 'position:static!important;inset:auto!important;transform:none!important'),
    'a positioned rail stays on its landmark carrier while the native navigation restores the semantic block list stack',
    json_encode(array('carriers' => $fixedRailCarriers, 'navigations' => $fixedRailNavigations, 'css' => $fixedRailCss))
);

// The list remains the layout source even though core/navigation replaces it.
// Keep both authored gap axes: collapsing the two-value winner to `0px` removes
// swift-grove's horizontal menu spacing.
$geometryHeader =
    '<style>header nav{display:flex;padding:.75rem clamp(1rem,4vw,2.5rem)}'
    . '.navlinks{list-style:none;display:flex;gap:.6rem clamp(.9rem,2vw,1.75rem);padding:0}</style>'
    . '<header><nav aria-label="Main">'
    . '<a class="brand" href="#hero">Super <span>Coaching</span></a>'
    . '<ul class="navlinks">'
    . '<li><a href="#hero">Home</a></li>'
    . '<li><a href="#services">Services</a></li>'
    . '</ul></nav></header>';

$geometryResult = $transform($geometryHeader);
$geometryNavigations = $findBlocks(
    is_array($geometryResult['blocks'] ?? null) ? $geometryResult['blocks'] : array(),
    'core/navigation'
);
$geometryAttrs = is_array($geometryNavigations[0]['attrs'] ?? null) ? $geometryNavigations[0]['attrs'] : array();
$geometryCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        && 'after-author' === ($asset['stylesheet_placement'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($geometryResult['assets'] ?? null) ? $geometryResult['assets'] : array()
));

$assert(
    '.6rem clamp(.9rem,2vw,1.75rem)' === ($geometryAttrs['style']['spacing']['blockGap'] ?? null),
    'a list-navigation carries the exact resolved two-axis gap winner',
    json_encode($geometryAttrs)
);

// The carrier renders the authored outer nav plus a generated inner nav. When
// the authored outer nav owns padding, its selector also hits that new inner
// nav. The source list's resolved padding is the exact replacement geometry.
$assert(! isset($geometryAttrs['style']['spacing']['padding']), 'a generated nested navigation keeps source list padding out of unsupported native attributes', json_encode($geometryAttrs));

$assert(
    str_contains(
        $geometryCss,
        'nav.wp-block-group>.wp-block-navigation.blocks-engine-list-navigation'
            . '{padding-top:0;padding-right:0;padding-bottom:0;padding-left:0}'
    )
        && ! str_contains($geometryCss, 'blocks-engine-list-navigation{padding-top:0!important'),
    'the exact source-list padding reaches the rendered nested nav without important',
    'css=' . substr($geometryCss, -500)
);

// A shared fallback selector is safe only when every promoted list navigation
// has the same padding contract. A padding-free second menu must participate in
// agreement; otherwise the first menu's reset leaks into it.
$mixedPaddingHeader =
    '<style>.first-shell{display:flex;padding:20px}.first{display:flex;padding:0}'
    . '.second-shell{display:flex}.second{display:flex;padding:12px}</style>'
    . '<header>'
    . '<nav class="first-shell"><a class="brand" href="#one">One <span>Brand</span></a>'
    . '<ul class="first"><li><a href="#a">A</a></li><li><a href="#b">B</a></li></ul></nav>'
    . '<nav class="second-shell"><a class="brand" href="#two">Two <span>Brand</span></a>'
    . '<ul class="second"><li><a href="#c">C</a></li><li><a href="#d">D</a></li></ul></nav>'
    . '</header>';
$mixedPaddingResult = $transform($mixedPaddingHeader);
$mixedPaddingCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        && 'after-author' === ($asset['stylesheet_placement'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($mixedPaddingResult['assets'] ?? null) ? $mixedPaddingResult['assets'] : array()
));
$assert(
    ! str_contains(
        $mixedPaddingCss,
        'nav.wp-block-group>.wp-block-navigation.blocks-engine-list-navigation{padding-'
    ),
    'different list-navigation padding contracts suppress the shared fallback rule',
    'css=' . substr($mixedPaddingCss, -700)
);

// --- sunny-ember: a CTA styled through the ANCHOR, inside the menu list.
//
// `render_block_core_navigation_link()` hard-codes the anchor's class, so the
// authored class lands on the <li>. An anchor-scoped rule like
// `.navlinks a.nav-cta{...}` selects nothing — sunny-ember's yellow pill
// rendered as plain text. A compat rule re-points that authored selector at the
// element core actually gives the class-bearing item.
$ctaHeader =
    '<style>header nav{display:flex;gap:20px;padding:22px}'
    . '.navlinks{list-style:none;display:flex;gap:16px;margin:0;padding:0}'
    . '.navlinks a.nav-cta{background:#FFD400;color:#1B1033;padding:.5rem 1.05rem}'
    . '.navlinks a.nav-cta:hover{background:#fff;color:#224466}</style>'
    . '<header><nav aria-label="Main">'
    . '<a class="brand" href="#hero">Super <span>Coaching</span></a>'
    . '<ul class="navlinks">'
    . '<li><a href="#hero">Home</a></li>'
    . '<li><a href="#services">Services</a></li>'
    . '<li><a class="nav-cta" href="#contact">Book a session</a></li>'
    . '</ul></nav></header>';

$ctaResult = $transform($ctaHeader);
$ctaCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($ctaResult['assets'] ?? null) ? $ctaResult['assets'] : array()
));

$ctaMarker = $sourceAnchorMarker($ctaResult, 'nav-cta');
$contentSelector = '';
if (preg_match('/(:root \.wp-block-navigation\.' . preg_quote($ctaMarker, '/') . '[^{]+)\{background:#FFD400/', $ctaCss, $match)) $contentSelector = $match[1];

$assert(
    str_contains($ctaCss, $contentSelector . '{'),
    'an anchor-scoped item rule is re-pointed at the rendered navigation-link content',
    substr($ctaCss, -400)
);

// Read the body of the mapped rule itself. Asserting on the whole stylesheet
// would pass on the author's own carried copy of the rule and prove nothing.
$ctaBody = '';
if ( preg_match('/' . preg_quote($contentSelector, '/') . '\{([^}]*)\}/', $ctaCss, $ctaMatch) ) {
    $ctaBody = $ctaMatch[1];
}
$assert(
    str_contains($ctaBody, 'background:#FFD400') && str_contains($ctaBody, 'padding:.5rem 1.05rem'),
    'the authored pill paint and padding travel into the mapped rule',
    'body=' . $ctaBody
);

// No !important. The adaptive-header chrome used to force
// `color: var(--header-foreground) !important` over every header link, which
// left this pill with white text on yellow; that rule is no longer forced, so
// the mapped declaration wins on ordinary cascade and needs no escalation.
$assert(
    str_contains($ctaBody, 'color:#1B1033') && ! str_contains($ctaBody, '!important'),
    'the mapped rule carries the authored colour without escalating to !important',
    'body=' . $ctaBody
);

// Interaction rules that depend on the anchor-owned class need the same
// re-pointing. The class moves to the navigation item, so the source selector
// cannot match core's rendered anchor by itself.
$assert(
    1 === preg_match('/' . preg_quote($ctaMarker, '/') . '[^{]*:hover\{background:#fff;color:#224466\}/', $ctaCss),
    'navigation subject projection retains the complete authored hover surface',
    substr($ctaCss, -300)
);

// Re-pointing a state rule increases its specificity. Prove the authored rule
// won before giving it that extra cascade power: `.menu li a:hover` beats
// `a.item:hover` on the source anchor even though both match the same state.
$losingStateResult = $transform(
    '<style>.menu li a:hover{color:#112233}a.item:hover{color:#ddeeff}'
        . '.menu li a:focus{color:#223344}.item-parent>a:focus{color:#eeccdd}</style>'
        . '<nav class="menu"><ul><li><a class="item" href="/book">Book</a></li>'
        . '<li class="item-parent"><a href="/focus">Focus</a></li>'
        . '<li><a href="/about">About</a></li></ul></nav>'
);
$losingStateSupportCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        && 'after-author' === ($asset['stylesheet_placement'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($losingStateResult['assets'] ?? null) ? $losingStateResult['assets'] : array()
));
$losingStateSelector = '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.item>.wp-block-navigation-item__content:hover';
$assert(
    ! str_contains($losingStateSupportCss, $losingStateSelector . '{color:#ddeeff}'),
    'a mapped navigation state rule drops a colour that loses on the authored source anchor',
    'css=' . substr($losingStateSupportCss, -700)
);
$losingItemStateSelector = '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.item-parent>.wp-block-navigation-item__content:focus';
$assert(
    ! str_contains($losingStateSupportCss, $losingItemStateSelector . '{color:#eeccdd}'),
    'an item-owned navigation state rule drops a colour that loses on its source anchor',
    'css=' . substr($losingStateSupportCss, -700)
);
// A conditional candidate cannot be judged in isolation from unconditional
// author rules that still participate when the condition matches.
$conditionalLosingStateResult = $transform(
    '<style>.menu li a:hover{color:#112233}'
        . '@media (min-width:1px){a.item:hover{color:#ddeeff}}</style>'
        . '<nav class="menu"><ul><li><a class="item" href="/book">Book</a></li>'
        . '<li><a href="/about">About</a></li></ul></nav>'
);
$conditionalLosingStateSupportCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        && 'after-author' === ($asset['stylesheet_placement'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($conditionalLosingStateResult['assets'] ?? null) ? $conditionalLosingStateResult['assets'] : array()
));
$assert(
    ! str_contains(
        $conditionalLosingStateSupportCss,
        '@media (min-width:1px){' . $losingStateSelector . '{color:#ddeeff}}'
    ),
    'a conditional navigation state rule is not promoted over an unconditional source winner',
    'css=' . substr($conditionalLosingStateSupportCss, -700)
);

// An unconditional candidate is still unsafe when a matching conditional rule
// can beat it whenever that condition becomes active.
$unconditionalLosingStateResult = $transform(
    '<style>a.item:hover{color:#ddeeff}'
        . '@media (min-width:1px){.menu li a:hover{color:#112233}}</style>'
        . '<nav class="menu"><ul><li><a class="item" href="/book">Book</a></li>'
        . '<li><a href="/about">About</a></li></ul></nav>'
);
$unconditionalLosingStateSupportCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        && 'after-author' === ($asset['stylesheet_placement'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($unconditionalLosingStateResult['assets'] ?? null) ? $unconditionalLosingStateResult['assets'] : array()
));
$assert(
    ! str_contains($unconditionalLosingStateSupportCss, $losingStateSelector . '{color:#ddeeff}'),
    'an unconditional navigation state rule is not promoted over a conditional source winner',
    'css=' . substr($unconditionalLosingStateSupportCss, -700)
);

// The brand anchor is NOT a menu item, so its own rules must not be dragged in.
$assert(
    ! str_contains($ctaCss, '.wp-block-navigation-item.brand'),
    'only classes that actually ride a navigation-link are re-pointed',
    substr($ctaCss, -400)
);

// A menu's authored default colour belongs on core/navigation, because dynamic
// core/navigation-link output does not render its own style.color.text. One
// current item or CTA may deliberately override that default, so unanimity is
// too strict: carry only a unique strict majority and abstain on a tie.
$majorityColour = $transform(
    '<style>.primary-menu a{color:#5c7c99}.primary-menu a.current{color:#dde6ef}.primary-menu a.nav-cta{color:#071018}</style>'
        . '<nav class="primary-menu"><a class="current" href="/">Home</a><a href="/services">Services</a>'
        . '<a href="/about">About</a><a class="nav-cta" href="/book">Book</a><a href="/contact">Contact</a></nav>'
);
$majorityNavigation = $findBlocks($majorityColour['blocks'] ?? array(), 'core/navigation')[0] ?? array();
$majorityCss = implode("\n", array_column($majorityColour['assets'] ?? array(), 'content'));
$majorityDefaultCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', '#5c7c99' . "\0" . '0');
$majorityCurrentCarrier = 'blocks-engine-navigation-current-color-' . hash('sha256', '#dde6ef' . "\0" . '0');
$majorityCtaCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', '#071018' . "\0" . '0');
$assert(
    '#5c7c99' === ($majorityNavigation['attrs']['customTextColor'] ?? null)
        && ! isset($majorityNavigation['attrs']['style']['color']['text'])
        && str_contains($majorityCss, '.' . $majorityDefaultCarrier . '>.wp-block-navigation-item__content{color:#5c7c99}'),
    'a strict-majority link colour is owned by the navigation and kept in the exact per-link carrier',
    json_encode($majorityNavigation['attrs'] ?? array())
);
$assert(
    ! isset($majorityNavigation['innerBlocks'][0]['attrs']['style']['color']['text'])
        && ! isset($majorityNavigation['innerBlocks'][3]['attrs']['style']['color']['text'])
        && ! str_contains((string) ($majorityNavigation['attrs']['className'] ?? ''), $majorityCurrentCarrier)
        && 1 === preg_match('/blocks-engine-navigation-instance-[0-9a-f]{12}-\d+/', (string) ($majorityNavigation['attrs']['className'] ?? ''), $majorityScope)
        && str_contains($majorityCss, '.wp-block-navigation.' . $majorityScope[0] . '.' . $majorityScope[0] . ' .wp-block-navigation__container>.wp-block-navigation-item.current-menu-item>.wp-block-navigation-item__content')
        && str_contains($majorityCss, '{color:#dde6ef}')
        && str_contains($majorityCss, '.' . $majorityCtaCarrier . '>.wp-block-navigation-item__content{color:#071018}'),
    'current and CTA link colour exceptions remain in their own scoped CSS carriers',
    json_encode($majorityNavigation['innerBlocks'] ?? array())
);

// Source order breaks ties; it does not let a later single class beat an
// earlier descendant selector. zesty-canyon relies on this exact cascade: its
// menu-wide anchor colour remains the CTA text colour because `.nav-cta` is
// less specific than `.navlinks a`.
$specificityColour = $transform(
    '<style>.specific-menu a{color:#5c7c99}.nav-cta{color:#071018}</style>'
        . '<nav class="specific-menu"><a href="/">Home</a><a href="/services">Services</a>'
        . '<a class="nav-cta" href="/book">Book</a></nav>'
);
$specificityNavigation = $findBlocks($specificityColour['blocks'] ?? array(), 'core/navigation')[0] ?? array();
$specificityCss = implode("\n", array_column($specificityColour['assets'] ?? array(), 'content'));
$specificityCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', '#5c7c99' . "\0" . '0');
$assert(
    ! isset($specificityNavigation['innerBlocks'][2]['attrs']['style']['color']['text'])
        && str_contains((string) ($specificityNavigation['innerBlocks'][2]['attrs']['className'] ?? ''), $specificityCarrier)
        && str_contains($specificityCss, '.' . $specificityCarrier . '>.wp-block-navigation-item__content{color:#5c7c99}'),
    'navigation link colour resolution keeps the specificity winner in its CSS carrier',
    json_encode($specificityNavigation['innerBlocks'][2]['attrs'] ?? array())
);

$alphaColour = $transform(
    '<style>.alpha-menu a{color:rgba(255,255,255,0.82)}.alpha-menu a.active{color:rgb(255,255,255)}</style>'
        . '<nav class="alpha-menu"><a class="active" href="/">Home</a><a href="/work">Work</a><a href="/about">About</a></nav>'
);
$alphaNavigation = $findBlocks($alphaColour['blocks'] ?? array(), 'core/navigation')[0] ?? array();
$assert(
    'rgba(255,255,255,0.82)' === ($alphaNavigation['attrs']['customTextColor'] ?? null)
        && ! isset($alphaNavigation['attrs']['style']['color']['text']),
    'strict-majority promotion keeps the authored alpha bytes on the navigation',
    json_encode($alphaNavigation['attrs'] ?? array())
);

// Core renders navigation-link dynamically and does not consume its
// style.color.text attribute. Each authored resting colour therefore needs a
// class-scoped companion rule on the anchor core actually renders. This also
// outranks adaptive header defaults that target that anchor directly.
$alphaCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($alphaColour['assets'] ?? null) ? $alphaColour['assets'] : array()
));
$alphaLinks = $alphaNavigation['innerBlocks'] ?? array();
$alphaCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', 'rgba(255,255,255,0.82)' . "\0" . '0');
$activeCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', 'rgb(255,255,255)' . "\0" . '0');
$currentCarrier = 'blocks-engine-navigation-current-color-' . hash('sha256', 'rgb(255,255,255)' . "\0" . '0');
$assert(
    str_contains((string) ($alphaLinks[1]['attrs']['className'] ?? ''), $alphaCarrier)
        && str_contains((string) ($alphaLinks[2]['attrs']['className'] ?? ''), $alphaCarrier)
        && ! str_contains((string) ($alphaLinks[0]['attrs']['className'] ?? ''), $activeCarrier),
    'resting links carry deterministic colour classes without baking the design-time current item',
    json_encode($alphaLinks)
);
$assert(
    str_contains($alphaCss, '.' . $alphaCarrier . '>.wp-block-navigation-item__content{color:rgba(255,255,255,0.82)}')
        && str_contains($alphaCss, '{color:rgba(255,255,255,0.82)}')
        && ! str_contains($alphaCss, '.' . $alphaCarrier . '>.wp-block-navigation-item__content:not(')
        && ! str_contains($alphaCss, 'color:rgba(255,255,255,0.82)!important'),
    'a resting colour with no authored interaction replacement survives every interaction state',
    substr($alphaCss, -900)
);
$assert(
    ! str_contains((string) ($alphaNavigation['attrs']['className'] ?? ''), $currentCarrier)
        && 1 === preg_match('/blocks-engine-navigation-instance-[0-9a-f]{12}-\d+/', (string) ($alphaNavigation['attrs']['className'] ?? ''), $alphaScope)
        && str_contains($alphaCss, '.wp-block-navigation.' . $alphaScope[0] . '.' . $alphaScope[0] . ' .wp-block-navigation__container>.wp-block-navigation-item.current-menu-item>.wp-block-navigation-item__content,'
            . '.wp-block-navigation.' . $alphaScope[0] . '.' . $alphaScope[0] . ' .wp-block-navigation__container>.wp-block-navigation-item>.wp-block-navigation-item__content[aria-current="page"]{color:rgb(255,255,255)}'),
    'authored current colour follows the WordPress runtime current item within its navigation',
    'attrs=' . json_encode($alphaNavigation['attrs'] ?? array()) . ' css=' . substr($alphaCss, -1200)
);

$uncolouredNavigationResult = $transform(
    '<nav class="plain-menu"><a href="/">Home</a><a href="/about">About</a></nav>'
);
$assert(
    ! str_contains((string) ($uncolouredNavigationResult['serialized_blocks'] ?? ''), 'blocks-engine-navigation-link-color-'),
    'uncoloured navigation links remain under theme colour ownership',
    (string) ($uncolouredNavigationResult['serialized_blocks'] ?? '')
);

$submenuColour = $transform(
    '<style>.submenu-colour a{color:#345678}</style><nav class="submenu-colour"><ul>'
        . '<li><a href="/services">Services</a><ul><li><a href="/design">Design</a></li></ul></li>'
        . '<li><a href="/about">About</a></li></ul></nav>'
);
$submenuBlocks = $findBlocks($submenuColour['blocks'] ?? array(), 'core/navigation-submenu');
$submenuCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($submenuColour['assets'] ?? null) ? $submenuColour['assets'] : array()
));
$submenuCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', '#345678' . "\0" . '0');
$assert(
    1 === count($submenuBlocks)
        && str_contains((string) ($submenuBlocks[0]['attrs']['className'] ?? ''), $submenuCarrier)
        && str_contains($submenuCss, '.' . $submenuCarrier . '>.wp-block-navigation-item__content{color:#345678}'),
    'a coloured navigation-submenu owner receives the same rendered-anchor carrier',
    'blocks=' . json_encode($submenuBlocks) . ' css=' . substr($submenuCss, -700)
);

$clippedSubmenu = $transform(
    '<style>#header-wrapper .container{display:table;overflow:hidden;position:relative}</style>'
        . '<header id="header-wrapper"><div class="container"><nav><ul>'
        . '<li><a href="/services">Services</a><ul><li><a href="/design">Design</a></li></ul></li>'
        . '<li><a href="/about">About</a></li></ul></nav></div></header>'
);
$clippedSubmenuCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($clippedSubmenu['assets'] ?? null) ? $clippedSubmenu['assets'] : array()
));
$assert(
    str_contains(
        $clippedSubmenuCss,
        ':where(.wp-block-group:not(:has(main)):not(dialog *):has(.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-submenu)){overflow:visible!important}'
    )
        && ! str_contains($clippedSubmenuCss, '.wp-block-navigation.blocks-engine-list-navigation{overflow:visible')
        && ! str_contains($clippedSubmenuCss, '.wp-block-navigation__responsive-container{overflow:visible'),
    'a native submenu releases its menu shell, but not a page wrapper around <main>, from source overflow clipping',
    substr($clippedSubmenuCss, -900)
);

$inlineColour = $transform(
    '<nav><a href="/" style="color:#aa1100">Home</a><a href="/about" style="color:#aa1100">About</a></nav>'
);
$inlineCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($inlineColour['assets'] ?? null) ? $inlineColour['assets'] : array()
));
$inlineCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', '#aa1100' . "\0" . '0');
$assert(
    str_contains($inlineCss, '.' . $inlineCarrier . '>.wp-block-navigation-item__content{color:#aa1100}')
        && ! str_contains($inlineCss, '.' . $inlineCarrier . '>.wp-block-navigation-item__content:not('),
    'direct inline navigation colour remains authored during hover focus and active states',
    substr($inlineCss, -700)
);

$hoverColour = $transform(
    '<style>.hover-menu a{color:#112233}.hover-menu a:hover{color:#ddeeff}</style>'
        . '<nav class="hover-menu"><a href="/">Home</a><a href="/about">About</a></nav>'
);
$hoverCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($hoverColour['assets'] ?? null) ? $hoverColour['assets'] : array()
));
$hoverCarrier = 'blocks-engine-navigation-link-color-' . hash('sha256', '#112233' . "\0" . '1');
$assert(
    str_contains($hoverCss, '.' . $hoverCarrier . '>.wp-block-navigation-item__content:not(:hover){color:#112233}')
        && ! str_contains($hoverCss, '.' . $hoverCarrier . '>.wp-block-navigation-item__content:not(:hover):not(:focus)'),
    'resting carrier yields only the interaction state with an authored colour replacement',
    substr($hoverCss, -800)
);

$utilityHover = $transform(
    '<style>@keyframes paint{to{opacity:1}}.animated{animation:paint 1s}'
        . '@layer utilities{.text-muted-foreground{color:#777}.hover\\:text-foreground:focus{color:#111}.transition-colors{transition:color 150ms}}'
        . '@media (hover:hover){@layer utilities{.hover\\:text-foreground:hover{color:#111}}}</style>'
        . '<nav><ul><li><a class="text-muted-foreground hover:text-foreground transition-colors" href="/">Home</a></li></ul></nav>'
);
$utilityHoverCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($utilityHover['assets'] ?? null) ? $utilityHover['assets'] : array()
));
$assert(
    str_contains($utilityHoverCss, '@media (hover:hover){@layer utilities{')
        && 1 === preg_match('/' . preg_quote($sourceAnchorMarker($utilityHover, 'hover:text-foreground'), '/') . '[^{]*:hover\{color:#111\}/', $utilityHoverCss)
        && 1 === preg_match('/' . preg_quote($sourceAnchorMarker($utilityHover, 'text-muted-foreground'), '/') . '[^{]*\{color:#777\}/', $utilityHoverCss)
        && str_contains($utilityHoverCss, 'transition:color 150ms'),
    'escaped utility hover paint reaches the native anchor without freezing its resting color or dropping its transition',
    substr($utilityHoverCss, -1100)
);
$editorStaticStateCss = implode("\n", array_map(
    static fn (array $asset): string => 'editor-static-state' === ($asset['source'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($utilityHover['assets'] ?? null) ? $utilityHover['assets'] : array()
));
$assert(
    str_contains($editorStaticStateCss, 'animation-play-state:running!important')
        && ! str_contains($editorStaticStateCss, 'transition:none!important'),
    'editor animation settling does not cancel authored navigation transitions',
    $editorStaticStateCss
);

$dynamicCurrentList = $transform(
    '<style>.current-menu a{color:#223344}.current-menu .current>a{color:#aa1100}'
        . '.current-menu .current>a:hover{color:#00cc44}</style>'
        . '<nav class="current-menu"><ul><li class="current"><a aria-current="page" href="/">Home</a></li>'
        . '<li><a href="/about">About</a></li><li><a href="/contact">Contact</a></li></ul></nav>'
);
$dynamicCurrentNavigation = $findBlocks($dynamicCurrentList['blocks'] ?? array(), 'core/navigation')[0] ?? array();
$dynamicCurrentLinks = $dynamicCurrentNavigation['innerBlocks'] ?? array();
$dynamicCurrentCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($dynamicCurrentList['assets'] ?? null) ? $dynamicCurrentList['assets'] : array()
));
$staticCurrentSelector = '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.current>.wp-block-navigation-item__content';
// The current item has its resting peers' shape; its current-only colour
// follows the served route's aria-current, never this snapshot's item.
preg_match_all('/([^{}]*)\{color:#aa1100\}/', $dynamicCurrentCss, $dynamicCurrentRules);
$assert(
    ! str_contains((string) ($dynamicCurrentLinks[0]['attrs']['className'] ?? ''), ' current')
        && ! str_contains((string) ($dynamicCurrentLinks[0]['attrs']['anchorClassName'] ?? ''), 'current')
        && ! str_contains($dynamicCurrentCss, $staticCurrentSelector)
        && str_contains((string) ($dynamicCurrentLinks[0]['attrs']['className'] ?? ''), 'blocks-engine-navigation-anchor-')
        && array() !== $dynamicCurrentRules[1]
        && array() === array_filter($dynamicCurrentRules[1], static fn (string $selector): bool => ! str_contains($selector, '[aria-current="page"]'))
        && str_contains($dynamicCurrentCss, '.wp-block-navigation.current-menu'
            . ' .wp-block-navigation-item.current-menu-item>.wp-block-navigation-item__content:hover')
        && str_contains($dynamicCurrentCss, '{color:#00cc44}'),
    'list-shaped current and interaction colours follow runtime current state without retaining the static source marker',
    'attrs=' . json_encode($dynamicCurrentNavigation) . ' css=' . substr($dynamicCurrentCss, -1800)
);

$interactionOnlyCurrent = $transform(
    '<style>.state-menu a.current:hover{color:#00aaff;background:#eeeeee}</style>'
        . '<nav class="state-menu"><a class="current" aria-current="page" href="/">Home</a>'
        . '<a href="/about">About</a></nav>'
);
$interactionOnlyNavigation = $findBlocks($interactionOnlyCurrent['blocks'] ?? array(), 'core/navigation')[0] ?? array();
$interactionOnlyCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '',
    is_array($interactionOnlyCurrent['assets'] ?? null) ? $interactionOnlyCurrent['assets'] : array()
));
$interactionOnlySelector = '.wp-block-navigation.state-menu'
    . ' .wp-block-navigation-item.current-menu-item>.wp-block-navigation-item__content:hover';
$assert(
    ! str_contains((string) ($interactionOnlyNavigation['innerBlocks'][0]['attrs']['className'] ?? ''), ' current')
        && str_contains($interactionOnlyCss, $interactionOnlySelector . ',')
        && str_contains($interactionOnlyCss, '{color:#00aaff}')
        && ! str_contains($interactionOnlyCss, $interactionOnlySelector . '{background:'),
    'current-only interaction colour follows runtime state without requiring a resting current colour',
    'attrs=' . json_encode($interactionOnlyNavigation) . ' css=' . substr($interactionOnlyCss, -1200)
);

$tiedColour = $transform(
    '<style>.mixed-menu a.warm{color:#a34d35}.mixed-menu a.cool{color:#356ea3}</style>'
        . '<nav class="mixed-menu"><a class="warm" href="/one">One</a><a class="cool" href="/two">Two</a></nav>'
);
$tiedNavigation = $findBlocks($tiedColour['blocks'] ?? array(), 'core/navigation')[0] ?? array();
$assert(
    ! isset($tiedNavigation['attrs']['customTextColor']) && ! isset($tiedNavigation['attrs']['textColor']),
    'a tied mixed-colour menu keeps no invented parent colour',
    json_encode($tiedNavigation['attrs'] ?? array())
);

// --- zesty-canyon: anchor ownership, not selector spelling, triggers mapping.
//
// Both CTA classes sit on source anchors. One rule names the anchor explicitly;
// the other is a bare class selector. core/navigation-link moves both classes to
// its <li>, so both authored rules must be re-pointed to the rendered anchor.
// A third bare class starts on the source <li>; it legitimately stays item-owned
// and must not be re-pointed merely because it appears in `className` too.
$surfaceHeader =
    '<style>.navlinks{list-style:none;display:flex}'
    . '.bare-cta{background:#22E1FF;color:#13202A;padding:.6rem 1.05rem;border:2px solid #22E1FF}'
    . '.navlinks a.scoped-cta{background:#22E1FF;color:#13202A;padding:.6rem 1.05rem;border:2px solid #22E1FF}'
    . '.li-only{background:#F00}</style>'
    . '<header><nav aria-label="Main">'
    . '<a class="brand" href="#hero">Super <span>Coaching</span></a>'
    . '<ul class="navlinks">'
    . '<li><a href="#hero">Home</a></li>'
    . '<li><a class="bare-cta" href="#bare">Bare CTA</a></li>'
    . '<li><a class="scoped-cta" href="#scoped">Scoped CTA</a></li>'
    . '<li class="li-only"><a href="#item">Item surface</a></li>'
    . '</ul></nav></header>';

$surfaceResult = $transform($surfaceHeader);
$surfaceSupportCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($surfaceResult['assets'] ?? null) ? $surfaceResult['assets'] : array()
));

$mappedBody = static function (string $css, string $class) use ($sourceAnchorMarker, $surfaceResult): string {
    $marker = $sourceAnchorMarker($surfaceResult, $class);
    if ( '' !== $marker && preg_match('/' . preg_quote($marker, '/') . '[^{]*\{([^}]*)\}/', $css, $match) ) {
        return $match[1];
    }
    return '';
};
$mappedItemBody = static function (string $css, string $class): string {
    $selector = '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.' . $class;
    if ( preg_match('/' . preg_quote($selector, '/') . '\\{([^}]*)\\}/', $css, $match) ) {
        return $match[1];
    }
    return '';
};

$bareBody = $mappedBody($surfaceSupportCss, 'bare-cta');
$scopedBody = $mappedBody($surfaceSupportCss, 'scoped-cta');
$liBody = $mappedBody($surfaceSupportCss, 'li-only');

$assert(
    '' !== $bareBody && $bareBody === $scopedBody,
    'a bare rule on an anchor-carried class maps exactly like an explicit anchor rule',
    'bare=' . $bareBody . ' scoped=' . $scopedBody
);

$bareItemBody = $mappedItemBody($surfaceSupportCss, 'bare-cta');
$assert(
    '' === $bareItemBody && array() === array_filter($findBlocks($surfaceResult['blocks'], 'core/navigation-link'), static fn(array $link): bool => 1 === preg_match('/(?:^|\s)bare-cta(?:\s|$)/', $link['attrs']['className'] ?? '')),
    'a bare anchor class does not paint a second generated item box',
    'body=' . $bareItemBody
);

$surfaceLinks = $findBlocks(
    is_array($surfaceResult['blocks'] ?? null) ? $surfaceResult['blocks'] : array(),
    'core/navigation-link'
);
$itemSurfaceLinks = array_values(array_filter(
    $surfaceLinks,
    static fn (array $block): bool => 'Item surface' === ($block['attrs']['label'] ?? '')
));
$itemSurfaceAttrs = is_array($itemSurfaceLinks[0]['attrs'] ?? null) ? $itemSurfaceLinks[0]['attrs'] : array();

$assert(
    str_contains((string) ($itemSurfaceAttrs['className'] ?? ''), 'li-only')
        && ! str_contains((string) ($itemSurfaceAttrs['anchorClassName'] ?? ''), 'li-only')
        && '' === $liBody,
    'a bare class authored on the source li stays item-owned and is not re-pointed',
    'attrs=' . json_encode($itemSurfaceAttrs) . ' body=' . $liBody
);

// A mapped rule must not gain cascade power it lacked in the authored design.
// zesty-canyon's bare CTA rule owns the pill surface, but its text geometry and
// padding lose to the more-specific `.navlinks a` rule on that same anchor.
$losingHeader =
    '<style>.navlinks{list-style:none;display:flex}'
    . '.navlinks a{font-family:Inter;font-weight:600;font-size:.78rem;letter-spacing:.16em;text-transform:uppercase;color:#fff;padding:.35rem 0;border-bottom:2px solid transparent}'
    . '.nav-cta{font-family:Space Grotesk;font-weight:700;font-size:.9rem;letter-spacing:.12em;text-transform:none;color:#13202A;background:#22E1FF;padding:.6rem 1.05rem;border:2px solid #22E1FF}</style>'
    . '<header><nav aria-label="Main">'
    . '<a class="brand" href="#hero">Super <span>Coaching</span></a>'
    . '<ul class="navlinks">'
    . '<li><a href="#hero">Home</a></li>'
    . '<li><a href="#about">About</a></li>'
    . '<li><a class="nav-cta" href="#contact">Book a Session</a></li>'
    . '</ul></nav></header>';

$losingResult = $transform($losingHeader);
$losingSupportCss = implode("\n", array_map(
    static fn (array $asset): string => 'css' === ($asset['kind'] ?? '')
        ? (string) ($asset['content'] ?? '')
        : '',
    is_array($losingResult['assets'] ?? null) ? $losingResult['assets'] : array()
));
$losingStyles = $nativePresentation($losingHeader, $losingResult, 'Book a Session', array('background', 'border', 'border-bottom', 'font-family', 'font-weight', 'font-size', 'letter-spacing', 'text-transform', 'color', 'padding'));
$losingBody = json_encode($losingStyles[1]);

$assert(
    $losingStyles[0] === $losingStyles[1] && '2px solid #22E1FF' === ($losingStyles[1]['border'] ?? '') && '2px solid transparent' === ($losingStyles[1]['border-bottom'] ?? ''),
    'the native anchor keeps the complete source cascade including independently winning border sides',
    'body=' . $losingBody
);

$assert(
    'Inter' === ($losingStyles[1]['font-family'] ?? '') && '#fff' === ($losingStyles[1]['color'] ?? '') && '.35rem 0' === ($losingStyles[1]['padding'] ?? ''),
    'source specificity wins over later losing anchor declarations',
    'body=' . $losingBody
);

$losingItemSelector = '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.nav-cta';
$losingItemBody = '';
if ( preg_match('/' . preg_quote($losingItemSelector, '/') . '\\{([^}]*)\\}/', $losingSupportCss, $losingItemMatch) ) {
    $losingItemBody = $losingItemMatch[1];
}
$assert(
    '' === $losingItemBody && array() === array_filter($findBlocks($losingResult['blocks'], 'core/navigation-link'), static fn(array $link): bool => 1 === preg_match('/(?:^|\s)nav-cta(?:\s|$)/', $link['attrs']['className'] ?? '')),
    'a bare anchor class restores the generated item to the source li box',
    'body=' . $losingItemBody
);

$assert(
    '#22E1FF' === ($losingStyles[1]['background'] ?? '') && '2px solid #22E1FF' === ($losingStyles[1]['border'] ?? ''),
    'item reset leaves winning CTA surface declarations projected onto the anchor',
    'body=' . $losingItemBody
);


$descendantClassResult = $transform(
    '<style>.site .header .menu{display:flex}.menu a{padding:13px 20px}'
        . '.site .header .menu .menu-link{padding-left:4px;padding-right:4px}'
        . '.secondary .menu-link{padding-left:12px}'
        . '.footer .menu-link{padding-left:99px}</style>'
        . '<div class="site"><header class="header"><nav class="menu"><ul>'
        . '<li><a class="menu-link" href="/">Home</a></li>'
        . '<li><a class="menu-link" href="/services">Services</a></li>'
        . '</ul></nav></header>'
        . '<nav class="secondary"><ul><li><a class="menu-link" href="/help">Help</a></li></ul></nav></div>'
);
$descendantClassCss = implode("\n", array_column($descendantClassResult['assets'] ?? array(), 'content'));
$descendantItemSelector = '.site .header .menu .wp-block-navigation-item.menu-link';
$descendantSource = '<style>.site .header .menu{display:flex}.menu a{padding:13px 20px}.site .header .menu .menu-link{padding-left:4px;padding-right:4px}.secondary .menu-link{padding-left:12px}.footer .menu-link{padding-left:99px}</style><div class="site"><header class="header"><nav class="menu"><ul><li><a class="menu-link" href="/">Home</a></li><li><a class="menu-link" href="/services">Services</a></li></ul></nav></header><nav class="secondary"><ul><li><a class="menu-link" href="/help">Help</a></li></ul></nav></div>';
$homePadding = $nativePresentation($descendantSource, $descendantClassResult, 'Home', array('padding-top', 'padding-left', 'padding-right'));
$helpPadding = $nativePresentation($descendantSource, $descendantClassResult, 'Help', array('padding-left'));
$assert(
    $homePadding[0] === $homePadding[1] && '4px' === ($homePadding[1]['padding-left'] ?? '') && '4px' === ($homePadding[1]['padding-right'] ?? ''),
    'a scoped class rule retains link padding on the native anchor without adding padding to its new item wrapper',
    $descendantClassCss
);
$assert(
    $helpPadding[0] === $helpPadding[1] && '12px' === ($helpPadding[1]['padding-left'] ?? '')
        && 'pass' === ($descendantClassResult['source_reports']['wp_block_validity']['status'] ?? ''),
    'scoped anchor projection keeps unrelated source contexts out and preserves valid native navigation'
);
$structuralDescendantResult = $transform(
    '<style>.menu{display:flex}.menu li .menu-link{padding-left:4px}</style>'
        . '<nav class="menu"><ul><li><a class="menu-link" href="/">Home</a></li></ul></nav>'
);
$structuralDescendantCss = implode("\n", array_column($structuralDescendantResult['assets'] ?? array(), 'content'));
$assert(
    ! str_contains($structuralDescendantCss, '.menu li .wp-block-navigation-item.menu-link'),
    'scoped anchor projection does not retain source list structure that core replaces'
);

if ( $failures > 0 ) {
    fwrite(STDERR, "Navigation brand cue carrier contract: {$failures} failed, {$passes} passed\n");
    exit(1);
}

fwrite(STDOUT, "Navigation brand cue carrier contract passed: {$passes} assertions\n");
