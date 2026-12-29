<?php
declare(strict_types=1);

/**
 * Unit tests for accordion trigger presentation.
 *
 * Plain-PHP test script — no PHPUnit. core/accordion-heading saves its own
 * `<button class="wp-block-accordion-heading__toggle">` with no other
 * attributes, so a source trigger's classes are dropped and every author rule
 * addressing them is left with nothing to match. A trigger that stated its own
 * vertical padding would collapse onto the destination theme's defaults and
 * every row in the accordion would lose that height. The box is restated as
 * generated CSS keyed on a marker the heading carries, because adding
 * attributes to the toggle would diverge from core's save shape.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$passes   = 0;

$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) { ++$passes; return; }
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html)->toArray();
$supportCss = static function (array $result): string {
    $css = '';
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ( $asset['kind'] ?? '' ) ) $css .= "\n" . (string) ( $asset['content'] ?? '' );
    }
    return $css;
};

$item = static fn (string $label, string $answer): string =>
    '<div class="border-b"><h3 class="flex"><button type="button" class="trigger" aria-expanded="false">' . $label
    . '<svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></button></h3><div><p>' . $answer . '</p></div></div>';

$padded = $transform(
    '<style>.trigger{display:flex;align-items:center;justify-content:space-between;padding-top:1rem;padding-bottom:1rem}</style>'
    . '<main><div class="w-full">' . $item('Question one', 'Answer one') . $item('Question two', 'Answer two') . '</div></main>'
);
$blocks = (string) ( $padded['serialized_blocks'] ?? '' );
$css    = $supportCss($padded);

$assert(str_contains($blocks, 'wp:accordion-heading'), 'the source disclosure list still converts to core/accordion', $blocks);
$assert(
    1 === preg_match('/"className":"(blocks-engine-accordion-toggle-[0-9a-f]{12})"/', $blocks, $marker),
    'the accordion heading carries a toggle presentation marker',
    $blocks
);
$markerClass = $marker[1] ?? '';

$assert(
    str_contains($blocks, '<button type="button" class="wp-block-accordion-heading__toggle">'),
    'the saved toggle keeps core\'s exact save shape',
    $blocks
);
$assert(
    '' !== $markerClass && ! str_contains($blocks, 'class="wp-block-accordion-heading__toggle ' . $markerClass),
    'the marker is not added to the toggle button itself'
);
$assert(
    '' !== $markerClass && str_contains($css, '.wp-block-accordion-heading.' . $markerClass . '>.wp-block-accordion-heading__toggle{'),
    'generated CSS targets the saved toggle through the heading marker',
    $css
);
$assert(
    str_contains($css, 'padding-top:1rem') && str_contains($css, 'padding-bottom:1rem'),
    'the source trigger\'s vertical padding is restated, so rows keep their height',
    $css
);

// Two triggers resolving to the same box share one marker and one rule.
$assert(
    '' !== $markerClass && 2 === substr_count($blocks, '"className":"' . $markerClass . '"'),
    'both headings reuse the marker their identical triggers resolve to'
);
$assert(
    '' !== $markerClass && 1 === substr_count($css, '.wp-block-accordion-heading.' . $markerClass . '>'),
    'an identical trigger box emits one shared rule'
);

// A trigger with nothing of its own to carry stays unmarked.
$provedIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="source-icon" data-blocks-engine-capture-disclosure-closed-class="source-icon" data-blocks-engine-capture-disclosure-open-class="source-icon source-open"><path d="m6 9 6 6 6-6"/></svg>';
$icons = $transform('<style>.source-icon{color:#345;transition-property:transform;transition-duration:150ms}main button .source-open{transform:rotate(135deg)}</style><main><div>'
    . '<div><button aria-expanded="false" aria-controls="one">One' . $provedIcon . '</button><div role="region" id="one" hidden><p>A</p></div></div>'
    . '<div><button aria-expanded="false" aria-controls="two">Two' . $provedIcon . '</button><div role="region" id="two" hidden><p>B</p></div></div>'
    . '</div></main>');
$iconCss = $supportCss($icons);
$assert(str_contains($iconCss, 'data:image/svg+xml,'), 'a source-proved vector occupies the native icon slot through CSS, not invalid extra markup', $iconCss);
preg_match('/data:image\/svg\+xml,([^"\)]+)/', $iconCss, $vectorUrl);
$vectorDocument = new DOMDocument();
$assert(@$vectorDocument->loadXML(rawurldecode($vectorUrl[1] ?? '')), 'the standalone native vector is well-formed XML with one SVG namespace');
$assert(str_contains($iconCss, 'width:18px') && str_contains($iconCss, 'height:18px'), 'the source icon box replaces the larger core default', $iconCss);
$assert(1 === preg_match('/\[aria-expanded="true"\]>\.wp-block-accordion-heading__toggle-icon:not\(:has\(>svg\)\)\{[^}]*transform:rotate\(135deg\)/', $iconCss), 'open presentation comes from the observed class state on the actual native slot, not an unused author rule or rotation guess', $iconCss);
$assert(str_contains($iconCss, 'transition-property:transform;transition-duration:150ms'), 'observed transition presentation survives on the native slot');
$assert('pass' === ($icons['source_reports']['wp_block_validity']['status'] ?? null), '135-degree source state keeps canonical Core block validity');
$assert(!str_contains($icons['serialized_blocks'], '<svg') && str_contains($icons['serialized_blocks'], 'aria-hidden="true">+</span>'), 'core accordion save markup remains canonical', $icons['serialized_blocks']);

$responsive = $transform(
    '<style>body{font-family:Arial,sans-serif;line-height:1.6}button{font-family:inherit;line-height:inherit}.trigger{padding:20px}.label{font-size:16px;line-height:24px}'
    . '@media(min-width:768px){.trigger{padding:24px}}</style><main><div>'
    . $item('<span class="label">Responsive one</span>', 'A') . $item('<span class="label">Responsive two</span>', 'B')
    . '</div></main>'
);
$responsiveCss = $supportCss($responsive);
$assert(1 === preg_match('/wp-block-accordion-heading__toggle\{[^}]*font-family:Arial,sans-serif/', $responsiveCss), 'the toggle keeps source inherited body typography rather than destination heading typography', $responsiveCss);
$assert(1 === preg_match('/wp-block-accordion-heading__toggle\{[^}]*line-height:1.6/', $responsiveCss), 'an authored inherited line height crosses the generated heading wrapper', $responsiveCss);
$assert(1 === preg_match('/wp-block-accordion-heading__toggle-title\{[^}]*font-size:16px;line-height:24px/', $responsiveCss), 'the generated title wrapper keeps the source label line box instead of enlarging each row', $responsiveCss);
$assert(1 === preg_match('/@media\s*\(min-width:768px\)\{[^}]*wp-block-accordion-heading__toggle\{[^}]*padding:24px/', $responsiveCss), 'responsive toggle padding travels with its source breakpoint', $responsiveCss);

$bare = $transform(
    '<main><div class="w-full">'
    . '<div><h3><button type="button" aria-expanded="false">Plain one</button></h3><div><p>A</p></div></div>'
    . '<div><h3><button type="button" aria-expanded="false">Plain two</button></h3><div><p>B</p></div></div>'
    . '</div></main>'
);
// A trigger with no box of its own still states its padding: core pads the
// toggle through the destination theme's spacing preset, which the source
// never had. Its native button line box is normal, not theme heading type.
preg_match('/"className":"(blocks-engine-accordion-toggle-[0-9a-f]{12})"/', (string) ( $bare['serialized_blocks'] ?? '' ), $bareMarker);
$assert(
    isset($bareMarker[1]) && 1 === preg_match('/\.' . preg_quote($bareMarker[1], '/') . '>\.wp-block-accordion-heading__toggle\{padding:0;line-height:normal\}/', $supportCss($bare)),
    'a bare button carries zero toggle padding and its native normal line box',
    $supportCss($bare)
);

// A button-driven disclosure list whose header row ends in its own SVG icon,
// with item padding and a divider, and a variant where the item row is its own
// toggle and the answer is hidden by a class (#2861).
$endIconSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="24" height="24"><path d="M5 12h14M12 5v14" stroke="currentColor" fill="none"/></svg>';
$endIconStyle = '<style>body{font-family:Arial,sans-serif}.list>.entry{padding:24px 0;border-bottom:1px solid #0d2123}'
    . '.header{display:block;width:100%;border:0;background:none;text-align:left;font:inherit;cursor:pointer}'
    . '.row{display:flex;justify-content:space-between;align-items:center;gap:16px}.title{margin:0;font-size:20px}'
    . '.mark{width:24px;height:24px;flex-shrink:0}.collapsed{display:none}</style>';
$endIconVariants = array(
    'button header' => static fn (string $n): string => '<div class="entry"><button class="header" aria-expanded="false" aria-controls="p' . $n . '">'
        . '<div class="row"><h3 class="title">Question ' . $n . '?</h3><div class="mark" aria-hidden="true">' . $endIconSvg . '</div></div></button>'
        . '<div id="p' . $n . '" role="region" hidden><p>Answer ' . $n . '</p></div></div>',
    'item-level class-hidden' => static fn (string $n): string => '<div class="entry" aria-expanded="false" aria-controls="c' . $n . '">'
        . '<div class="row"><h3 class="title">Question ' . $n . '?</h3><div class="mark" aria-hidden="true">' . $endIconSvg . '</div></div>'
        . '<div id="c' . $n . '" class="answer collapsed" data-blocks-engine-capture-disclosure-closed-class="answer collapsed" data-blocks-engine-capture-disclosure-open-class="answer"><p>Answer ' . $n . '</p></div></div>',
);
foreach ( $endIconVariants as $variant => $endIconItem ) {
    $endIcon = $transform($endIconStyle . '<main><div class="list">' . $endIconItem('1') . $endIconItem('2') . '</div></main>');
    $endBlocks = (string) ( $endIcon['serialized_blocks'] ?? '' );
    $endCss = $supportCss($endIcon);
    $assert(2 === substr_count($endBlocks, '<!-- wp:accordion-heading'), $variant . ': the disclosure list converts to core/accordion', $endBlocks);
    preg_match('/<!-- wp:accordion-heading (\{.*?\}) -->/', $endBlocks, $endHeading);
    $endHeadingAttrs = json_decode($endHeading[1] ?? 'null', true);
    $endMarker = preg_match('/blocks-engine-accordion-toggle-[0-9a-f]{12}/', (string) ( $endHeadingAttrs['className'] ?? '' ), $endMarkerMatch) ? $endMarkerMatch[0] : '';
    $assert(str_contains((string) ( $endHeadingAttrs['metadata']['blocksEngineIcon'] ?? '' ), 'M5 12h14M12 5v14'), $variant . ': the source end icon is carried as the heading icon', $endBlocks);
    $assert(str_contains(rawurldecode($endCss), 'M5 12h14M12 5v14') && str_contains($endCss, 'toggle-icon{width:24px;height:24px'), $variant . ': the icon slot shows the source artwork at the source size', $endCss);
    preg_match('/\.wp-block-accordion-heading\.' . preg_quote($endMarker, '/') . '>\.wp-block-accordion-heading__toggle\{([^}]*)\}/', $endCss, $toggleRule);
    $toggleDeclarations = $toggleRule[1] ?? '';
    $assert('' !== $endMarker && 1 === preg_match('/(?:^|;)padding:0(?:;|$)/', $toggleDeclarations) && 1 === preg_match_all('/(?:^|;)padding/', $toggleDeclarations), $variant . ': the toggle padding is the source header\'s 0, not the theme spacing preset', $toggleDeclarations);
    $assert(! str_contains($toggleDeclarations, 'display:'), $variant . ': core\'s flex toggle display is not overridden', $toggleDeclarations);
    $assert(str_contains($toggleDeclarations, 'column-gap:16px'), $variant . ': the icon follows the source row gap at the inline end', $toggleDeclarations);
    preg_match('/<!-- wp:accordion-item (\{.*?\}) -->/', $endBlocks, $endItem);
    $endItemStyle = json_decode($endItem[1] ?? 'null', true)['style'] ?? array();
    $assert(
        array('top' => '24px', 'right' => '0', 'bottom' => '24px', 'left' => '0') === ( $endItemStyle['spacing']['padding'] ?? null )
        && array('width' => '1px', 'style' => 'solid', 'color' => '#0d2123') === ( $endItemStyle['border']['bottom'] ?? null ),
        $variant . ': the source item padding and divider land on core/accordion-item',
        $endItem[1] ?? $endBlocks
    );
    $assert(str_contains($endBlocks, 'style="border-bottom-color:#0d2123;border-bottom-style:solid;border-bottom-width:1px;padding-top:24px'), $variant . ': the item box is saved on the item wrapper', $endBlocks);
    $assert('pass' === ( $endIcon['source_reports']['wp_block_validity']['status'] ?? null ), $variant . ': the accordion keeps canonical Core block validity');
}

$iconItem = static fn (string $label): string => '<article><button type="button" aria-expanded="false">'
    . $label . '<svg xmlns="http://www.w3.org/2000/svg" class="resting-mark" data-blocks-engine-capture-disclosure-open-class="expanded-mark" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg></button><div role="region" hidden><p>Answer</p></div></article>';
$iconResult = $transform('<style>.resting-mark,.expanded-mark{color:#345678}.resting-mark{rotate:0deg}.expanded-mark{rotate:180deg}</style><main><section>'
    . $iconItem('Neutral one') . $iconItem('Neutral two') . '</section></main>');
$iconCss = $supportCss($iconResult);
$assert(str_contains($iconCss, 'background-image:url("data:image/svg+xml,'), 'native icon CSS retains source SVG artwork', $iconCss);
$assert(1 === substr_count(rawurldecode($iconCss), 'xmlns="http://www.w3.org/2000/svg"'), 'standalone artwork has one namespace declaration and remains decodable', $iconCss);
$hasAsset = 1 === preg_match('/background-image:url\("data:image\/svg\+xml,([^"\)]+)"\)/', $iconCss, $encodedIcon);
$svgDocument = new DOMDocument();
$previousErrors = libxml_use_internal_errors(true);
$validSvg = $hasAsset && $svgDocument->loadXML(rawurldecode($encodedIcon[1]), LIBXML_NONET);
libxml_clear_errors(); libxml_use_internal_errors($previousErrors);
$assert($validSvg, 'emitted source icon asset is a well-formed standalone SVG document');
$assert(str_contains(rawurldecode($iconCss), 'm6 9 6 6 6-6'), 'retained icon uses observed shape rather than a guessed icon family');
$assert(str_contains(rawurldecode($iconCss), 'color:#345678'), 'standalone currentColor artwork retains authored source paint', rawurldecode($iconCss));
$assert(str_contains($iconCss, 'width:18px;height:18px'), 'native icon uses source dimensions');
$assert(str_contains($iconCss, '[aria-expanded="true"]>.wp-block-accordion-heading__toggle-icon:not(:has(>svg)){transform:none;rotate:180deg}'), 'expanded rotation comes from observed source classes', $iconCss);
$assert(str_contains((string) $iconResult['serialized_blocks'], '<span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span>'), 'core icon save markup remains valid and unchanged');
preg_match('/<!-- wp:accordion-heading (\{.*?\}) -->/', (string) $iconResult['serialized_blocks'], $headingComment);
$headingAttrs = json_decode($headingComment[1] ?? 'null', true);
$renderedIcon = (string) ($headingAttrs['metadata']['blocksEngineIcon'] ?? '');
$assert(str_starts_with($renderedIcon, '<svg') && str_contains($renderedIcon, 'm6 9 6 6 6-6'), 'the observed vector rides in block metadata for the theme to render into core\'s slot', (string) $iconResult['serialized_blocks']);
$assert(! str_contains($renderedIcon, 'data-blocks-engine-capture-') && ! str_contains($renderedIcon, 'rotate'), 'rendered artwork carries neither capture annotations nor a baked state transform', $renderedIcon);
$assert(str_contains($iconCss, '[aria-expanded]>.wp-block-accordion-heading__toggle-icon:has(>svg){transform:none') && str_contains($iconCss, '__toggle-icon:not(:has(>svg)){background-image:url('), 'the background artwork paints only a slot without a rendered vector, and the slot stops transforming', $iconCss);
$assert(str_contains($iconCss, '[aria-expanded="true"]>.wp-block-accordion-heading__toggle-icon>svg{transform:none;rotate:180deg}'), 'the rendered vector owns the observed expanded transform', $iconCss);
$assert('pass' === ($iconResult['source_reports']['wp_block_validity']['status'] ?? null), 'icon metadata keeps canonical Core block validity');
$assert(str_contains(Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::ACCORDION_ICON_RENDERER, "render_block_core/accordion-heading") && str_contains(Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap::ACCORDION_ICON_RENDERER, 'wp_kses('), 'the theme renders metadata artwork only through sanitized passive SVG');

$variableIcon = $transform('<style>.scope{--shift:0px;--angle:0deg}.expanded-mark{--angle:180deg;transform:translateX(var(--shift)) rotate(var(--angle))}</style><main class="scope"><section>'
    . $iconItem('Scoped one') . $iconItem('Scoped two') . '</section></main>');
$variableCss = $supportCss($variableIcon);
$assert(str_contains($variableCss, '[aria-expanded="true"]>.wp-block-accordion-heading__toggle-icon:not(:has(>svg)){transform:translateX(0px) rotate(180deg);rotate:none}'), 'expanded transform resolves state-local and ancestor custom properties before source classes disappear', $variableCss);

// A grid summary whose own text is the question, beside an index prefix and
// an aria-hidden `<i>+</i>` icon in their own tracks (#7869).
$faqItem = static fn (string $index, string $question): string =>
    '<details><summary><span>' . $index . '</span>' . $question . '<i aria-hidden="true">+</i></summary><p>Answer.</p></details>';
$faq = $transform('<style>.faq summary{display:grid;grid-template-columns:32px 1fr 24px;align-items:center;gap:13px;padding:20px 5px;color:#121210;font:600 20px/1.2 Georgia,serif;list-style:none}'
    . '.faq summary>span{color:#b99a5a;font:500 9px/1 Arial,sans-serif}.faq summary i{width:22px;height:22px;color:#b99a5a;font:20px/1 Arial,sans-serif}</style>'
    . '<main><div class="faq">' . $faqItem('01', 'First question?') . $faqItem('02', 'Second question?') . '</div></main>');
$faqCss = $supportCss($faq);
$faqTitle = '/>\.wp-block-accordion-heading__toggle-title\{([^}]*)\}/';
preg_match($faqTitle, $faqCss, $faqTitleRule);
$assert(! str_contains($faqTitleRule[1] ?? '', 'font-size:9px') && ! str_contains($faqTitleRule[1] ?? '', 'color:#b99a5a'), 'an index prefix beside the summary\'s own question text does not restyle the whole title', $faqCss);
$assert(1 === preg_match('/>\.wp-block-accordion-heading__toggle\{[^}]*display:grid[^}]*grid-template-columns:32px 1fr 24px/', $faqCss), 'a grid summary keeps its source tracks on the toggle', $faqCss);
$assert(str_contains($faqTitleRule[1] ?? '', 'display:contents'), 'core\'s title span yields the prefix and question to their own grid tracks', $faqCss);
$assert(! str_contains($faqCss, '>.wp-block-accordion-heading__toggle-icon{display:none}'), 'an aria-hidden `<i>+</i>` icon keeps core\'s icon slot visible', $faqCss);
$assert(1 === preg_match('/>\.wp-block-accordion-heading__toggle-icon\{[^}]*width:22px;height:22px;color:#b99a5a/', $faqCss), 'the native icon slot carries the source glyph box and paint', $faqCss);
$faqBlocks = (string) ( $faq['serialized_blocks'] ?? '' );
$assert(1 === preg_match('/<span [^>]*data-blocks-engine-richtext-marker="(blocks-engine-richtext-[0-9a-f]+-\d+)"[^>]*>01<\/span>/', $faqBlocks, $indexMarker), 'the grid summary\'s index prefix stays an addressable RichText run in the title', $faqBlocks);
$assert(1 === preg_match('/,\[data-blocks-engine-richtext-marker="' . preg_quote($indexMarker[1] ?? 'missing', '/') . '"\][^{]*\{color:#b99a5a;font:500 9px\/1 Arial,sans-serif\}/', $faqCss), 'the author rule for the index prefix reaches that run, not a carrier paragraph that is never emitted', $faqCss);

// Core saves an `<hN>` around every toggle. A source toggle in a plain box had
// no heading margins; one in a real heading keeps what its own rules give it.
$boxed = $transform('<main><div class="w-full">' . str_replace(array( '<h3 class="flex">', '</h3>' ), array( '<div class="flex">', '</div>' ), $item('Question one', 'Answer one') . $item('Question two', 'Answer two')) . '</div></main>');
$reset = '.wp-block-accordion-heading.blocks-engine-synthetic-heading{margin:0}';
$assert(2 === substr_count((string) $boxed['serialized_blocks'], '<!-- wp:accordion-heading ') && 1 === substr_count($supportCss($boxed), $reset), 'a synthesized accordion heading adds no margins', (string) $boxed['serialized_blocks']);
$assert(! str_contains($css, $reset), 'a source heading around the toggle gets no margin reset', $css);

// Core pads its toggle on every side, so a side the source leaves out is zero.
foreach ( array(
    'one side'          => array( 'padding-right:28px', 'padding:0;padding-right:28px' ),
    'one axis, logical' => array( 'padding-inline:12px', 'padding:0;padding-left:12px;padding-right:12px' ),
    'every side'        => array( 'padding:4px 28px 4px 0', 'padding:4px 28px 4px 0' ),
    'no side'           => array( 'color:#234', 'padding:0' ),
) as $name => list( $declared, $expected ) ) {
    $partial = $transform('<style>.questions summary{' . $declared . '}</style><main><div class="faq questions">'
        . '<details><summary>First question?</summary><p>Answer.</p></details><details><summary>Second question?</summary><p>Answer.</p></details></div></main>');
    preg_match('/>\.wp-block-accordion-heading__toggle\{([^}]*)\}/', $supportCss($partial), $toggleRule);
    $padding = implode(';', array_filter(explode(';', $toggleRule[1] ?? ''), static fn (string $declaration): bool => str_starts_with($declaration, 'padding')));
    $assert($expected === $padding, 'a summary that pads ' . $name . ' keeps core\'s padding off the rest', $padding);
}

if ( $failures > 0 ) {
    fwrite(STDERR, "Accordion toggle presentation: {$failures} failed, {$passes} passed\n");
    exit(1);
}

fwrite(STDOUT, "Accordion toggle presentation passed: {$passes} assertions\n");
