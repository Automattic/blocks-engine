<?php
declare(strict_types=1);

/**
 * When the transformer drops a source menu toggle for core/navigation's
 * native overlay control, core's open button renders inside the nav host,
 * which the generated toggle host rule pins `position:relative` and sizes to
 * the button. A source toggle the author placed absolutely at the collapsed
 * viewport (`.bar button{position:absolute;right:0;top:50%;
 * transform:translateY(-50%)}` under a max-width query) therefore lost its
 * placement: the open button stayed in the header's flex flow at the nav's
 * slot, over the logo, and the collapsed panel's border landed on the host
 * around it.
 *
 * The toggle's collapsed-viewport placement (position, offsets, transform,
 * margins, stacking) is now restated on core's open button, the host becomes
 * `position:static` so the same ancestor is the containing block as in the
 * source, and the host drops the panel's border. The transform stays on the
 * button only: a transformed host would become the containing block of
 * core's fixed overlay. All of it sits inside the collapsed-viewport media
 * block, so desktop output is unchanged. A toggle with no author placement,
 * and one whose containing block differs from the navigation's, are left as
 * before.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $ok, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $ok ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ( '' !== $detail ? ' - ' . $detail : '' ) . PHP_EOL);
};

$baseCss = '.bar{display:flex;align-items:center;position:relative;min-height:72px}'
    . '.bar nav{display:flex;align-items:center;gap:22px}'
    . '.bar nav a{font-size:18px;font-weight:700;text-decoration:none;color:rgba(255,255,255,.86)}'
    . '.bar button{display:none;border:0;background:none;font-size:27px;color:#fff}';
$collapsedPanel = '.bar nav{display:none;position:absolute;left:0;right:0;top:100%;transform:none;background:#061b38;padding:20px;flex-direction:column;border:1px solid rgba(255,255,255,.14);z-index:50}'
    . '.bar nav.open{display:flex}';
// The comment before `@media` is deliberate: real stylesheets label their
// breakpoints, and the author analysis keeps that comment in the at-rule
// condition it records.
$placedToggleCss = $baseCss
    . "/* =====\n   TABLET\n   ===== */\n\n@media(max-width:1000px){"
    . '.bar button{position:absolute;right:0;top:50%;transform:translateY(-50%);margin:0;padding:8px;display:flex;align-items:center;justify-content:center}'
    . $collapsedPanel
    . '}';
$flowToggleCss = $baseCss
    . '@media(max-width:1000px){'
    . '.bar button{display:flex;padding:8px}'
    . $collapsedPanel
    . '}';
$toggle = '<button aria-controls="site-menu" aria-expanded="false" aria-label="Menu"><svg viewBox="0 0 24 24" width="24" height="24"><path d="M3 6h18M3 12h18M3 18h18"/></svg></button>';
$nav = '<nav id="site-menu"><a href="#home">Home</a><a href="#about">About</a><a href="#work">Work</a><a href="#news">News</a><a href="#contact">Contact</a><a href="/fr.html">FR</a></nav>';
$header = static fn (string $controls): string => '<header><div class="bar"><a class="brand" href="#home">Brand</a>' . $controls . '</div></header>';

/** @return array{0: string, 1: string} serialized blocks, every generated CSS asset */
$transform = static function (string $css, string $body): array {
    $result = ( new HtmlTransformer() )->transform(
        '<style>' . $css . '</style>' . $body . '<main><section id="home"><h1>Hello</h1></section></main>',
        array()
    )->toArray();
    $generatedCss = '';
    foreach ( ($result['assets'] ?? array()) as $asset ) {
        $path = (string) ($asset['path'] ?? '');
        if ( 'css' === ($asset['kind'] ?? '') || str_ends_with($path, '.css') || str_starts_with($path, 'inline-style') ) {
            $generatedCss .= (string) ($asset['content'] ?? '') . "\n";
        }
    }

    return array( (string) ($result['serialized_blocks'] ?? ''), $generatedCss );
};

/**
 * Every style rule in the CSS as [media stack, selector, body], with the
 * conditional at-rules it sits inside.
 *
 * @return list<array{0: list<string>, 1: string, 2: string}>
 */
$rules = static function (string $css): array {
    $out = array();
    $stack = array();
    $buffer = '';
    $length = strlen($css);
    for ( $i = 0; $i < $length; ++$i ) {
        $char = $css[$i];
        if ( '{' === $char ) {
            $prelude = trim($buffer);
            $buffer = '';
            if ( 1 === preg_match('/^@(media|supports|layer|container)\b/i', $prelude) ) {
                $stack[] = $prelude;
                continue;
            }
            $end = strpos($css, '}', $i);
            if ( false === $end ) {
                break;
            }
            $out[] = array( $stack, $prelude, trim(substr($css, $i + 1, $end - $i - 1)) );
            $i = $end;
            continue;
        }
        if ( '}' === $char ) {
            array_pop($stack);
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }

    return $out;
};
$toggleMarker = static function (string $blocks): string {
    return preg_match('/blocks-engine-native-navigation-toggle-[0-9a-f]+/', $blocks, $match) ? $match[0] : '';
};
// While a dropped-down panel is open, its close button stands in for the
// opener and the panel itself is placed; the resting button is not.
$isOpenPanel = static fn (string $selector): bool => str_contains($selector, ':has(.is-menu-open)')
    || 1 === preg_match('/\.is-menu-open\S* \.wp-block-navigation__responsive-container-(?:close|content)$/', $selector);
$declares = static fn (string $body, string $declaration): bool => str_contains(str_replace(' ', '', $body), $declaration);
// Any upper-bounded width query: the marker's own `max-width` block, or the
// range block the source-breakpoint fix emits between core's 600px and it.
$isCollapsedMedia = static fn (array $stack): bool => array() !== $stack && 1 === preg_match('/^@media\b.*max-width/i', (string) end($stack));

// --- Absolutely placed toggle: the placement moves onto core's open button. ---

[ $blocks, $css ] = $transform($placedToggleCss, $header($toggle . $nav));
$assert(str_contains($blocks, '"overlayMenu":"mobile"'), 'placed toggle: navigation emits the native mobile overlay', $blocks);
$marker = $toggleMarker($blocks);
$assert('' !== $marker, 'placed toggle: the navigation carries a toggle marker', $blocks);
$hostRules = array();
$openRules = array();
$otherMarkerRules = array();
foreach ( $rules($css) as [ $stack, $selector, $body ] ) {
    if ( ! str_contains($selector, $marker) || $isOpenPanel($selector) ) {
        continue;
    }
    if ( str_ends_with($selector, '.' . $marker) ) {
        $hostRules[] = array( $stack, $body );
    } elseif ( str_ends_with($selector, '>.wp-block-navigation__responsive-container-open') ) {
        $openRules[] = array( $stack, $body );
    } else {
        $otherMarkerRules[] = array( $stack, $selector, $body );
    }
}
$assert(array() !== $openRules, 'placed toggle: an open-button rule is generated', $css);
$placementSeen = false;
foreach ( $openRules as [ $stack, $body ] ) {
    if ( ! $declares($body, 'position:absolute!important') ) {
        continue;
    }
    $placementSeen = true;
    $assert($isCollapsedMedia($stack), 'placed toggle: the placement rule sits inside the collapsed-viewport media block', implode(' / ', $stack) . ' ' . $body);
    foreach ( array( 'right:0!important', 'top:50%!important', 'transform:translateY(-50%)!important', 'margin:0!important' ) as $declaration ) {
        $assert($declares($body, $declaration), 'placed toggle: the open button restates ' . $declaration, $body);
    }
    // The panel's offsets belong to the host's source nav, never to the button.
    $assert(! $declares($body, 'left:0!important') && ! $declares($body, 'top:100%!important'), 'placed toggle: the collapsed panel\'s own placement is not mistaken for the toggle\'s', $body);
}
$assert($placementSeen, 'placed toggle: core\'s open button is positioned absolutely like the source toggle', $css);
$assert(array() !== $hostRules, 'placed toggle: a host rule is generated', $css);
// The marker's host rule states the host's position; a range rule the
// source-breakpoint fix emits between 600px and the boundary only restates
// `display`, so the position is asserted across the set, not per rule.
$hostStatic = false;
$hostBorderReset = false;
foreach ( $hostRules as [ $stack, $body ] ) {
    $assert($isCollapsedMedia($stack), 'placed toggle: the host rule sits inside a collapsed-viewport media block', implode(' / ', $stack) . ' ' . $body);
    $hostStatic = $hostStatic || $declares($body, 'position:static!important');
    $hostBorderReset = $hostBorderReset || $declares($body, 'border:0!important');
    $assert(! $declares($body, 'position:relative'), 'placed toggle: the host is no longer its own containing block', $body);
    $assert(1 !== preg_match('/(?:^|;)\s*(transform|translate|rotate|scale|filter|perspective|will-change|contain)\s*:\s*(?!none\b)/', $body), 'placed toggle: the host carries no transform that would trap core\'s fixed overlay', $body);
}
$assert($hostStatic, 'placed toggle: the host is static so the source containing block places the open button', $css);
$assert($hostBorderReset, 'placed toggle: the host drops the collapsed panel\'s border', $css);
// The block editor gives every block wrapper `position:relative`, so the
// placement is undone there and the canvas keeps its in-flow button.
$editorReset = array_values(array_filter(
    $rules($css),
    static fn (array $rule): bool => str_starts_with($rule[1], ':root .editor-styles-wrapper ') && str_contains($rule[1], $marker) && str_ends_with($rule[1], '>.wp-block-navigation__responsive-container-open')
));
$assert(1 === count($editorReset), 'placed toggle: one editor-scoped reset rule is emitted for the open button', $css);
foreach ( $editorReset as [ $stack, $selector, $body ] ) {
    $assert($isCollapsedMedia($stack), 'placed toggle: the editor reset sits in the collapsed-viewport media block', implode(' / ', $stack));
    foreach ( array( 'position:static!important', 'inset:auto!important', 'transform:none!important', 'margin:0!important' ) as $declaration ) {
        $assert($declares($body, $declaration), 'placed toggle: the editor reset restates ' . $declaration, $body);
    }
}
foreach ( $otherMarkerRules as [ $stack, $selector, $body ] ) {
    if ( str_contains($selector, 'responsive-container-open') ) {
        continue;
    }
    $assert(! $declares($body, 'position:absolute') && 1 !== preg_match('/(?:^|;)\s*(transform|translate)\s*:\s*(?!none\b)/', $body), 'placed toggle: no other generated rule under the marker moves or transforms an overlay ancestor', $selector . '{' . $body . '}');
}
// The host itself is only restated inside collapsed-viewport media blocks,
// so desktop output is unchanged. (Descendant rules under the marker, such as
// the inner-list placement reset, are other mechanisms.)
foreach ( $rules($css) as [ $stack, $selector, $body ] ) {
    if ( str_ends_with($selector, '.' . $marker) ) {
        $assert($isCollapsedMedia($stack), 'placed toggle: every host rule under the marker is viewport-conditional', implode(' / ', $stack) . ' ' . $selector);
    }
}
// The author's own toggle rule still goes nowhere (the never-present marker from the type-rule fix).
$assert(! preg_match('/(?:^|[,{}])\s*\.bar button\s*(?:\{|,)/', $css), 'placed toggle: no bare `.bar button` selector survives', $css);

// --- Toggle in flow: nothing is placed, the host keeps its containing block. ---

[ $blocks, $css ] = $transform($flowToggleCss, $header($toggle . $nav));
$assert(str_contains($blocks, '"overlayMenu":"mobile"'), 'flow toggle: navigation emits the native mobile overlay', $blocks);
$marker = $toggleMarker($blocks);
$assert('' !== $marker, 'flow toggle: the navigation carries a toggle marker', $blocks);
$hostRelative = false;
foreach ( $rules($css) as [ $stack, $selector, $body ] ) {
    if ( ! str_contains($selector, $marker) || $isOpenPanel($selector) ) {
        continue;
    }
    if ( str_ends_with($selector, '>.wp-block-navigation__responsive-container-open') ) {
        $assert(! str_contains($body, 'position:') && ! str_contains($body, 'transform:') && ! str_contains($body, 'right:'), 'flow toggle: the open button gets no placement', $body);
        $assert(! str_starts_with($selector, ':root .editor-styles-wrapper'), 'flow toggle: no editor reset is emitted when nothing is placed', $selector);
    } elseif ( str_ends_with($selector, '.' . $marker) ) {
        $hostRelative = $hostRelative || $declares($body, 'position:relative!important');
        $assert(! $declares($body, 'position:static'), 'flow toggle: the host is not made static', $body);
    }
}
$assert($hostRelative, 'flow toggle: the host stays its own containing block', $css);

// --- Toggle whose containing block is not the navigation's: left as before. ---

$separateContainingBlockCss = $baseCss
    . '.controls{position:relative;margin-left:auto}'
    . '@media(max-width:1000px){'
    . '.bar button{position:absolute;right:0;top:50%;transform:translateY(-50%);display:flex;padding:8px}'
    . $collapsedPanel
    . '}';
[ $blocks, $css ] = $transform($separateContainingBlockCss, $header('<div class="controls">' . $toggle . '</div>' . $nav));
$marker = $toggleMarker($blocks);
$assert(str_contains($blocks, '"overlayMenu":"mobile"') && '' !== $marker, 'separate containing block: the fixture is still a dropped toggle', $blocks);
$hostRelative = false;
foreach ( $rules($css) as [ $stack, $selector, $body ] ) {
    if ( ! str_contains($selector, $marker) || $isOpenPanel($selector) ) {
        continue;
    }
    if ( str_ends_with($selector, '>.wp-block-navigation__responsive-container-open') ) {
        $assert(! str_contains($body, 'position:absolute'), 'separate containing block: the placement is not carried onto the open button', $body);
    } elseif ( str_ends_with($selector, '.' . $marker) ) {
        $hostRelative = $hostRelative || $declares($body, 'position:relative!important');
        $assert(! $declares($body, 'position:static'), 'separate containing block: the host is not made static', $body);
    }
}
$assert($hostRelative, 'separate containing block: the host keeps position:relative', $css);

// --- No toggle: author rules are left alone. ---

[ $blocks, $css ] = $transform($placedToggleCss, $header($nav));
$assert('' === $toggleMarker($blocks), 'no toggle: no toggle marker is generated', $blocks);
$assert(str_contains($css, '.bar button{'), 'no toggle: the bare `.bar button` rule survives unchanged', $css);

// --- Header-bound panel: a relative host's offset belongs on the burger. ---

$relativeHeader = '<header class="header-grid"><a href="#home">Brand</a><nav id="menu">'
    . '<button aria-label="Menu" aria-expanded="false"><span></span><span></span><span></span></button>'
    . '<ul><li><a href="#home">Home</a></li><li><a href="#about">About</a></li></ul>'
    . '</nav></header>';
$relativeCss = '.header-grid{display:grid;position:relative;grid-template-columns:1fr;height:78px}'
    . '#menu{position:relative}#menu button{width:40px;height:40px}'
    . '#menu button span{display:block;width:24px;height:2px;background:black}'
    . '@media(max-width:600px){#menu ul{display:none}}'
    . '@media(min-width:601px){#menu{display:none}}';
[ $plainBlocks, $plainCss ] = $transform($relativeCss, $relativeHeader);
[ $relativeBlocks, $offsetCss ] = $transform($relativeCss . '@media(max-width:600px){#menu{left:200px}}', $relativeHeader);
$relativeMarker = $toggleMarker($relativeBlocks);
$assert('' !== $relativeMarker, 'relative host: native toggle is projected', $relativeBlocks);
$relativeOpenRules = array();
$relativeHostStatic = false;
$boundPanel = false;
foreach ( $rules($offsetCss) as [ $stack, $selector, $body ] ) {
    if ( ! str_contains($selector, $relativeMarker) ) {
        continue;
    }
    if ( str_ends_with($selector, '.' . $relativeMarker) ) {
        $relativeHostStatic = $relativeHostStatic || $declares($body, 'position:static!important');
    }
    if ( str_ends_with($selector, '>.wp-block-navigation__responsive-container-open') ) {
        $relativeOpenRules[] = $body;
    }
    $boundPanel = $boundPanel || ( str_contains($selector, '.is-menu-open') && $declares($body, 'inset:100%0auto!important') );
}
$assert($relativeHostStatic && $boundPanel, 'relative host: the panel remains bound to the header', $offsetCss);
$assert(1 === count(array_filter($relativeOpenRules, static fn (string $body): bool => $declares($body, 'position:relative!important'))), 'relative host: placement is merged into one open-button rule', implode(' / ', $relativeOpenRules));
$assert(1 === count(array_filter($relativeOpenRules, static fn (string $body): bool => $declares($body, 'position:relative!important') && $declares($body, 'left:200px!important'))), 'relative host: the open button carries the authored mobile offset', implode(' / ', $relativeOpenRules));
// An explicit auto offset is inert and must not even change the marker hash.
[ $autoBlocks, $autoCss ] = $transform($relativeCss . '#menu{left:auto}', $relativeHeader);
$plainMarker = $toggleMarker($plainBlocks);
$autoMarker = $toggleMarker($autoBlocks);
$markerRules = static function (string $css, string $marker) use ($rules): array {
    return array_values(array_filter($rules($css), static fn (array $rule): bool => str_contains($rule[1], $marker)));
};
$assert('' !== $plainMarker && $plainMarker === $autoMarker && $markerRules($plainCss, $plainMarker) === $markerRules($autoCss, $autoMarker), 'relative host: without relative offsets generated toggle CSS is byte-identical');

// A toggle inside a fixed drawer is anchored to the viewport,
// not to the replacement nav's in-flow box (issue #4141).
$drawerCss = '.cs-menu-button{display:none}.cs-menu a{display:block}'
    . '@media only screen and (max-width:767px){.cs-section .cs-menu{position:fixed;top:0;right:0;bottom:0;z-index:3}'
    . '.cs-menu ul{display:none}.cs-menu.open ul{display:block}'
    . '.cs-menu-button{display:block;position:absolute;top:0;right:0;width:56px;height:56px}}';
$drawerHtml = '<header class="cs-section"><a href="/">Logo</a><nav class="cs-menu" id="drawer-menu"><button class="cs-menu-button" aria-controls="drawer-menu" aria-expanded="false" aria-label="Menu">Menu</button><ul><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></nav></header>';
$checkboxCss = '.cs-menu .cs-menu-button{display:none;padding:17px}.cs-menu-items{list-style:none;display:flex}'
    . '.cs-ico-menu,.cs-ico-menu-close{width:22px;height:22px;fill:#f79122}.cs-ico-menu-close{display:none}'
    . '.cs-menu-overlay{background:rgba(0,0,0,.5)}'
    . '@media only screen and (max-width:767px){'
    . '.cs-section .cs-menu{position:fixed;top:0;right:0;bottom:0;z-index:3}'
    . '.cs-section .cs-menu .cs-menu-button{z-index:2;background:#fff;cursor:pointer;display:block;height:56px;width:56px;position:absolute;top:0;right:0;transform:translate(0,0)}'
    . '.cs-section .cs-menu .cs-menu-items{width:250px;background:rgba(255,255,255,.9);transform:translateX(250px);will-change:transform}'
    . '.cs-menu input:checked~.cs-menu-button{transform:translate(-250px,0)}}';
$checkboxHtml = '<section class="cs-section"><div class="cs-box"><div class="cs-widgets"><div class="cs-widget cs-menu-widget">'
    . '<nav class="cs-menu cs-menu-theme-9 cs-menu-horizontal cs-menu-center" role="navigation" aria-label="Menu">'
    . '<input type="checkbox" name="cs-menu-control" id="cs-menu-control" aria-label="Menu">'
    . '<label for="cs-menu-control" class="cs-menu-button"><svg viewBox="0 0 24 24" class="cs-ico-menu"><title>Menu</title><path d="M2 2h20v2H2z"/></svg><svg class="cs-ico-menu-close" viewBox="0 0 24 24"><title>Close</title><path d="M0 0L24 24"/></svg></label>'
    . '<label for="cs-menu-control" class="cs-menu-overlay"></label>'
    . '<ul class="cs-menu-items" role="menubar"><li><a href="/index.html">SOBRE</a></li><li><a href="/servicos/index.html">SERVIÇOS</a></li><li><a href="/contato/index.html">CONTATO</a></li></ul>'
    . '</nav></div></div></div></section>';
foreach ( array(
    'fixed navigation' => array($drawerCss, $drawerHtml),
    'checkbox drawer ancestor' => array($checkboxCss, $checkboxHtml),
) as $case => [ $sourceCss, $sourceHtml ] ) {
[ $drawerBlocks, $drawerOutput ] = $transform($sourceCss, $sourceHtml);
$drawerMarker = $toggleMarker($drawerBlocks);
$assert('' !== $drawerMarker, $case . ': native toggle is projected', $drawerBlocks);
$drawerFixed = false;
$drawerEmpty = false;
foreach ( $rules($drawerOutput) as [ $stack, $selector, $body ] ) {
    if ( '' === $drawerMarker || ! str_contains($selector, $drawerMarker) || str_contains($selector, 'editor-styles-wrapper') ) {
        continue;
    }
    if ( str_ends_with($selector, '>.wp-block-navigation__responsive-container-open') ) {
        if ( $declares($body, 'position:fixed!important') ) {
            $drawerFixed = $declares($body, 'top:0px!important') && $declares($body, 'right:0px!important') && $declares($body, 'z-index:3!important');
            $assert($isCollapsedMedia($stack), $case . ': fixed placement is inside max-width media', $body);
        }
    } elseif ( str_ends_with($selector, $drawerMarker) || str_ends_with($selector, $drawerMarker . ':not(.wp-block-navigation__container)') ) {
        $assert($isCollapsedMedia($stack), $case . ': host changes are collapsed-only', $body);
        if ( $declares($body, 'position:absolute!important') ) {
            // Core repeats host classes on the inner list; it keeps its box in the open overlay.
            $assert(str_ends_with($selector, ':not(.wp-block-navigation__container)'), $case . ': out-of-flow host rule spares the inner list', $selector);
        }
        $drawerEmpty = $drawerEmpty || ($declares($body, 'position:absolute!important') && $declares($body, 'height:0!important') && $declares($body, 'width:0!important'));
    }
}
if ('checkbox drawer ancestor' === $case) {
    $assert(str_contains($drawerBlocks, 'blocksEngineNavigationOpener') && str_contains($drawerBlocks, 'M2 2h20v2H2z'), 'checkbox drawer: titled resting SVG becomes native artwork', $drawerBlocks);
    $assert(!str_contains($drawerBlocks, 'M0 0L24 24'), 'checkbox drawer: hidden close artwork is not used for opener', $drawerBlocks);
    $seenDrawer = false;
    foreach ($rules($drawerOutput) as [$stack, $selector, $body]) {
        if (!str_contains($selector, $drawerMarker) || str_contains($selector, 'editor-styles-wrapper')) continue;
        if (str_ends_with($selector, '>.wp-block-navigation__responsive-container-open>svg')) {
            $assert(str_contains($body, '22px') || str_contains($body, '#f79122'), 'checkbox drawer: source icon sizing or paint is carried', $body);
            $assert($isCollapsedMedia($stack), 'checkbox drawer: icon styles remain collapsed-only');
        }
        if (str_contains($selector, '.is-menu-open') && str_ends_with($selector, '.wp-block-navigation__responsive-dialog')) {
            $seenDrawer = true;
            foreach (array('width:250px!important', 'right:0!important', 'background:rgba(255,255,255,.9)!important') as $declaration) {
                $assert($declares($body, $declaration), 'checkbox drawer: open dialog retains ' . $declaration, $body);
            }
            $assert($isCollapsedMedia($stack), 'checkbox drawer: open geometry remains collapsed-only');
        }
    }
    $assert($seenDrawer, 'checkbox drawer: native open dialog gets source side-drawer geometry', $drawerOutput);
    $assert(str_contains($drawerOutput, 'background:rgba(0,0,0,.5)!important'), 'checkbox drawer: source dimming backdrop is retained', $drawerOutput);
    $assert(str_contains($drawerOutput, 'flex-direction:column!important'), 'checkbox drawer: open links stack vertically', $drawerOutput);
    // An unsized SVG fills its definite-width control, as in the source.
    [ $unsizedBlocks, $unsizedOutput ] = $transform(str_replace('.cs-ico-menu,.cs-ico-menu-close{width:22px;height:22px;fill:#f79122}', '.cs-ico-menu,.cs-ico-menu-close{fill:#f79122}', $checkboxCss), $checkboxHtml);
    $assert(str_contains($unsizedBlocks, 'blocksEngineNavigationOpener') && str_contains($unsizedOutput, 'width:100%!important;height:auto!important'), 'checkbox drawer: unsized SVG fills the source control', $unsizedOutput);
}
$assert($drawerFixed, $case . ': native opener retains viewport edge placement and drawer stacking', $drawerOutput);
$assert($drawerEmpty, $case . ': collapsed host adds no layout row', $drawerOutput);
$assert(str_contains($drawerOutput, '{transform:none!important;translate:none!important;will-change:auto!important}'), $case . ': drawer transform reset survives', $drawerOutput);
}

// --- A toggle outside the menu it opens: the menu's offset places it in its own panel, not the burger. ---

$panelPage = '<header id="head" class="grid"><a id="logo" href="/">Brand</a>'
    . '<div id="burger" role="button" aria-haspopup="dialog" aria-label="Open the menu" tabindex="0"><div class="frame"><div class="bars"><span class="bar first"></span><span class="bar middle"></span><span class="bar last"></span></div></div></div>'
    . '<div id="panel" role="dialog" aria-modal="true" tabindex="-1"><div class="grid"><nav id="menu" aria-label="Site"><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/contact/">Contact</a></li></ul></nav></div></div></header>';
$panelCss = '.grid{display:grid;grid-template-columns:100%}#head{position:relative;min-height:90px}'
    . '#logo{grid-area:1/1/2/2}#burger{position:relative;left:274px;margin:24px 0 40px;grid-area:1/1/2/2;justify-self:start;align-self:start;width:26px;height:26px;cursor:pointer}'
    . '.frame{display:flex;align-items:center;justify-content:center;width:100%;height:100%}'
    . '.bars{position:relative;width:22px;height:20px;margin:auto}.bar{position:absolute;left:0;width:100%;height:2px;background-color:#04f}'
    . '.first{top:0}.middle{margin:auto;top:0;bottom:0}.last{bottom:0}'
    . '#panel{position:fixed;inset:0;display:none;background:#fff}#menu{position:relative;left:66px;margin:12px 0 0;grid-area:2/1/3/2;width:188px}';
[ $panelBlocks, $panelOut ] = $transform($panelCss, $panelPage);
$openerLefts = array();
foreach ( $rules($panelOut) as [ , $selector, $body ] ) {
    if ( str_ends_with($selector, '>.wp-block-navigation__responsive-container-open') && preg_match('/(?:^|;)left:([^;!]+)/', $body, $left) ) {
        $openerLefts[] = $left[1];
    }
}
$assert(array( '274px' ) === $openerLefts, 'separate panel: the open button keeps the source toggle offset', implode(' / ', $openerLefts) . $panelBlocks . $panelOut);
preg_match_all('/rect x=\\\\u00220px\\\\u0022 y=\\\\u0022([\d.]+)px/', $panelBlocks, $bars);
$assert(array( '0', '9', '18' ) === $bars[1], 'separate panel: a bar centred by auto margins stays in the middle', implode(',', $bars[1]));

// A real burger: absolute, centred by its line, nudged up by a negative
// margin. It takes no room in the row, so neither may its margin.
[, $nudgedCss] = $transform(str_replace('margin:0;', 'margin-top:-8px;', $placedToggleCss), $header($toggle . $nav));
preg_match_all('/([^{}]*blocks-engine-native-navigation-toggle-[0-9a-f]+)(>\.wp-block-navigation__responsive-container-open)?\{([^{}]*margin-top:-8px[^{}]*)\}/', $nudgedCss, $nudged);
$assert(array( '>.wp-block-navigation__responsive-container-open' ) === array_values(array_unique($nudged[2])), 'only the open button carries the margin of an absolutely placed toggle', json_encode($nudged[2]) ?: '');

if ( 0 < $failures ) {
    fwrite(STDERR, "navigation open button source placement FAILED: {$passes} passed, {$failures} failed\n");
    exit(1);
}
echo "navigation open button source placement passed: {$passes} assertions\n";
