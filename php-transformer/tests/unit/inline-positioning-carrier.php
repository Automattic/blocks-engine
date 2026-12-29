<?php
declare(strict_types=1);

/**
 * Contract for inline layout positioning on the generated geometry carrier.
 *
 * The carrier preserved box sizing (`width`, `height`, margin) but dropped the
 * declarations that place a box: `float`, `position`, the insets and `overflow`.
 * That split positioned constructs in half. A percentage-padding aspect-ratio
 * box kept its spacer and lost the absolutely positioned child meant to fill it,
 * so the source painted an empty gap and stacked the child below it; a float row
 * kept each cell's percentage width and lost `float`, so the cells stacked into
 * a single column.
 *
 * Positioning is preserved, never synthesized: only an element whose own inline
 * style declares it is carried, and `absolute` additionally requires a
 * proven positioned ancestor — an inline declaration or an authored class
 * rule resolved through the static cascade (see
 * class-positioned-containing-block.php).
 *
 * Offsets (`left`/`top`/`right`/`bottom`, plus `inset`/`z-index`) are different:
 * they only place a box when the used `position` is not `static`, and that
 * position is often class-owned (Tailwind `absolute`) while the insets are
 * per-element inline. Dropping the insets collapses every positioned sibling
 * onto the same default offset.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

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

$cssOf = static function (array $result): string {
    return implode("\n", array_map(
        static fn (array $asset): string => (string) ($asset['content'] ?? ''),
        array_values(is_array($result['assets'] ?? null) ? $result['assets'] : array())
    ));
};

/** Every generated carrier rule body in the result, joined. */
$carrierRules = static function (array $result) use ($cssOf): string {
    $css = $cssOf($result);
    if ( ! preg_match_all('/(?<![\w-])\.(be-inline-geometry-[a-f0-9-]+)\{([^}]*)\}/', $css, $matches, PREG_SET_ORDER) ) {
        return '';
    }

    return implode("\n", array_map(static fn (array $match): string => $match[2], $matches));
};

// -- A float row keeps its cells beside one another.
$floatRow = $transform(
    '<div class="row">'
    . '<div style="float:left;width:33.28%;margin:0"><p>One</p></div>'
    . '<div style="float:left;width:33.28%;margin:0"><p>Two</p></div>'
    . '<div style="float:left;width:33.28%;margin:0"><p>Three</p></div>'
    . '</div>'
);
$floatRules = $carrierRules($floatRow);

$sizedFloatRules = array_values(array_filter(
    explode("\n", $floatRules),
    static fn (string $rule): bool => str_contains($rule, 'width:33.28%')
));
// The three identical cells share one carrier: one rule, carried by each cell.
preg_match('/\\.(be-inline-geometry-[a-f0-9]{16})\\b[^{]*\\{[^}]*width:33\\.28%/', $cssOf($floatRow), $floatCarrier);
$floatMarkup = (string) ($floatRow['serialized_blocks'] ?? '');
$assert(
    1 === count($sizedFloatRules)
        && isset($floatCarrier[1])
        && 3 === preg_match_all('/class="[^"]*\\b' . ($floatCarrier[1] ?? 'none') . '\\b/', $floatMarkup),
    'each floated cell still carries the width the carrier already supported',
    $floatRules . "\n" . $floatMarkup
);
$assert(
    $sizedFloatRules === array_values(array_filter($sizedFloatRules, static fn (string $rule): bool => str_contains($rule, 'float:left'))),
    'every rule that sizes a floated cell also carries the float that keeps it in the row',
    $floatRules
);

// -- A percentage-padding aspect box keeps its absolutely positioned child.
$aspectBox = $transform(
    '<div style="position:relative;width:100%;padding:0 0 75%;overflow:hidden">'
    . '<div><a href="/full.jpg"><img src="/thumb.jpg" class="tile" _width="800" _height="600"'
    . ' style="position:absolute;border:0;width:100%;top:0;left:0">'
    . '<div class="caption"><div class="caption-inner"><div class="caption-text">Overlay</div></div></div>'
    . '</a></div>'
    . '</div>'
);
$aspectRules = $carrierRules($aspectBox);

$assert(
    str_contains($aspectRules, 'position:relative'),
    'the aspect-ratio box keeps the positioning that makes it a containing block',
    $aspectRules
);
$assert(
    str_contains($aspectRules, 'overflow:hidden'),
    'the aspect-ratio box keeps the clipping that bounds its positioned child',
    $aspectRules
);
$assert(
    str_contains($aspectRules, 'position:absolute'),
    'the child fills the reserved box instead of returning to flow beneath it',
    $aspectRules
);
$assert(
    str_contains($aspectRules, 'top:0') && str_contains($aspectRules, 'left:0'),
    'the positioned child keeps the insets that place it inside the reserved box',
    $aspectRules
);
$assert(
    str_contains(json_encode($aspectBox['blocks'] ?? array()), '75%'),
    'the reserving half of the construct is still preserved',
    $aspectRules
);

// -- Positioning is preserved, not synthesized.
$staticFlow = $transform('<div class="plain" style="width:50%;margin:0"><p>Copy</p></div>');
$staticRules = $carrierRules($staticFlow);
$assert(
    '' !== $staticRules && ! str_contains($staticRules, 'position:') && ! str_contains($staticRules, 'float:'),
    'an element the source left in flow gains no positioning',
    $staticRules
);

// -- `absolute` without a provable containing block stays in flow.
$unanchored = $transform(
    '<section class="hero"><h1>Wave hero</h1>'
    . '<div class="layer" style="position:absolute;left:0;right:0;bottom:0;opacity:.7"></div>'
    . '<p>Copy</p></section>'
);
$assert(
    ! str_contains($carrierRules($unanchored), 'position:absolute'),
    'an absolutely positioned decorative layer with no carried containing block is not handed to the document',
    $carrierRules($unanchored)
);

// -- Viewport-fixed layers retain their source box, with editor-only accommodation.
$fixedOverlay = $transform(
    '<section class="hero"><h1>Atmospheric hero</h1>'
    . '<div class="grain" style="position:fixed;inset:0;pointer-events:none;opacity:.14"></div>'
    . '</section>'
);
$assert(
    str_contains($carrierRules($fixedOverlay), 'position:fixed') && str_contains($carrierRules($fixedOverlay), 'inset:0'),
    'viewport-fixed layers retain positioning and insets together on the frontend',
    $carrierRules($fixedOverlay)
);
$assert(
    1 === preg_match('/:root \.editor-styles-wrapper \.be-inline-geometry-[a-f0-9-]+\{position:relative !important;inset:auto !important;z-index:auto !important\}/', $cssOf($fixedOverlay)),
    'viewport-fixed layers are accommodated in editor flow without changing frontend positioning',
    $cssOf($fixedOverlay)
);

// -- A canvas builder's fixed full-screen layer scrolls the page inside an
// absolute box that fills it. The editor keeps the layer in flow, so the fill
// has to join the flow there too, or the layer collapses to its min-height and
// the page scrolls inside a short clipped box.
$canvasFill = '/:root \.editor-styles-wrapper \.be-inline-geometry-[a-f0-9-]+\{position:relative !important;inset:auto !important;height:auto !important;overflow:visible !important\}/';
$fixedCanvas = $transform(
    '<div class="canvas" style="position:fixed;top:0;right:0;bottom:0;left:0;width:100%;height:100%;overflow:hidden">'
    . '<div class="canvas-scroller" style="position:absolute;top:0;right:0;bottom:0;left:0;width:100%;height:100%;overflow:auto">'
    . '<div class="canvas-page" style="position:relative;width:960px;height:1200px;margin:50px auto 0"><p>Awards</p></div>'
    . '</div></div>'
);
$assert(
    str_contains($carrierRules($fixedCanvas), 'position:absolute') && str_contains($carrierRules($fixedCanvas), 'overflow:auto'),
    'the fill of a fixed canvas keeps its source scroll box on the frontend',
    $carrierRules($fixedCanvas)
);
$assert(
    1 === preg_match($canvasFill, $cssOf($fixedCanvas)),
    'the fill of a fixed canvas is laid out in editor flow so the page is not clipped to a scroll box',
    $cssOf($fixedCanvas)
);
$relativeFill = $transform(
    '<div class="frame" style="position:relative;height:300px">'
    . '<div class="cover" style="position:absolute;top:0;right:0;bottom:0;left:0;overflow:auto"><p>Awards</p></div>'
    . '</div>'
);
$assert(
    0 === preg_match($canvasFill, $cssOf($relativeFill)),
    'an absolute fill of an in-flow box keeps its editor positioning',
    $cssOf($relativeFill)
);

// -- `position:relative` needs no containing block of its own.
$relativeOnly = $transform('<div class="shift" style="position:relative;margin:5px"><p>Copy</p></div>');
$assert(
    str_contains($carrierRules($relativeOnly), 'position:relative'),
    'relative positioning stays in flow and is carried without an ancestor requirement',
    $carrierRules($relativeOnly)
);

// -- Class-owned position keeps distinct inline offsets on converted siblings.
$orbital = $transform(
    '<style>.stage{position:relative;height:20rem;width:20rem}.absolute{position:absolute}</style>'
    . '<div class="stage">'
    . '<button class="absolute" type="button" style="left:50%;top:6%;border-radius:0">North</button>'
    . '<button class="absolute" type="button" style="left:93%;top:50%;border-radius:0">East</button>'
    . '<button class="absolute" type="button" style="left:7%;top:50%;border-radius:0">West</button>'
    . '</div>'
);
$orbitalCss = $cssOf($orbital);
$orbitalMarkup = (string) ($orbital['serialized_blocks'] ?? '');
$assert(
    str_contains($orbitalMarkup, '<!-- wp:button'),
    'positioned controls still convert to core/button',
    $orbitalMarkup
);

$orbitalRules = array();
if ( preg_match_all('/(?<![\w-])\.(be-inline-geometry-[a-f0-9-]+)\{([^}]*)\}/', $orbitalCss, $orbitalMatches, PREG_SET_ORDER) ) {
    foreach ( $orbitalMatches as $match ) {
        $orbitalRules[ $match[1] ] = $match[2];
    }
}

$offsetPairs = array(
    array( 'left:50%', 'top:6%' ),
    array( 'left:93%', 'top:50%' ),
    array( 'left:7%', 'top:50%' ),
);
$matchedCarriers = array();
foreach ( $offsetPairs as $pair ) {
    $carrier = '';
    foreach ( $orbitalRules as $className => $body ) {
        if ( str_contains($body, $pair[0]) && str_contains($body, $pair[1]) ) {
            $carrier = $className;
            break;
        }
    }
    $assert(
        '' !== $carrier,
        'a generated carrier emits the source offset pair ' . $pair[0] . ';' . $pair[1],
        $orbitalCss
    );
    $matchedCarriers[] = $carrier;
}
$assert(
    3 === count(array_unique($matchedCarriers)),
    'distinct positioned siblings keep distinct offset carriers instead of stacking',
    implode(',', $matchedCarriers)
);

$staticOffsets = $transform(
    '<div class="plain" style="left:12%;top:8%;width:4rem"><p>Copy</p></div>'
);
$staticOffsetRules = $carrierRules($staticOffsets);
$assert(
    str_contains($staticOffsetRules, 'width:4rem')
        && ! str_contains($staticOffsetRules, 'left:12%')
        && ! str_contains($staticOffsetRules, 'top:8%'),
    'a static-flow box does not carry leftover positional offsets',
    $staticOffsetRules
);

$nestedInline = $transform('<style>.is-positioned{position:relative;top:2px}</style><div>' . str_repeat('<span>', 60)
    . '<span class="is-positioned">Nested copy</span>' . str_repeat('</span>', 60) . '</div>');
$assert(str_contains($nestedInline['serialized_blocks'], 'Nested copy'), 'Deep inline positioning analysis preserves the innermost content.');

// -- A stacked span with no offsets stays in the line it sits in: its text and
// link remain one run, and the author rule still positions it.
$stackedSpan = $transform(
    '<style>.byline{position:relative;z-index:3;font:400 12px Arial}</style>'
    . '<div class="line"><span class="byline">on <a href="/soup">2 January</a></span></div>'
);
$stackedMarkup = (string) ($stackedSpan['serialized_blocks'] ?? '');
$assert(
    1 === substr_count($stackedMarkup, '<!-- wp:paragraph') && 1 === preg_match('/<mark [^>]*>on <a href="\/soup">2 January<\/a><\/mark>/', $stackedMarkup),
    'a relative span with only a z-index stays inline in its line',
    $stackedMarkup
);
$assert(
    1 === preg_match('/blocks-engine-role-richtext[^{]*\{position:relative;z-index:3/', $cssOf($stackedSpan)),
    'the inline span keeps its position and z-index',
    $cssOf($stackedSpan)
);

// -- A lone inline span that states the colour it would inherit anyway keeps it
// on its mark: its class rule still paints there, so the paragraph's own colour
// control could not reach the text.
$sameColour = (string) ($transform(
    '<style>body{color:#fff}.byline{position:relative;z-index:3;color:#fff}</style><div class="line"><span class="byline">on 2 January</span></div>'
)['serialized_blocks'] ?? '');
$assert(
    1 === preg_match('/<mark [^>]*style="[^"]*(?<!-)color:#fff[^>]*>on 2 January<\/mark>/', $sameColour),
    'a lone inline span keeps a colour equal to the inherited one',
    $sameColour
);

if ( 0 < $failures ) {
    fwrite(STDERR, sprintf('inline positioning carrier contract FAILED: %d passed, %d failed%s', $passes, $failures, PHP_EOL));
    exit(1);
}

echo sprintf('Inline positioning carrier contract passed: %d assertions%s', $passes, PHP_EOL);
