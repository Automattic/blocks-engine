<?php
declare(strict_types=1);

/**
 * RichTextMaterializer::contentWithInlineSafeButtonsLowered() lowers a safe
 * inline `<button>` into a `<mark>` RichText carrier instead of leaving the
 * literal `<button>` tag in a paragraph's RichText content. The two failure
 * modes this guards against are the original bug (PR #1992) and the
 * regression that reverted it (PR #1993):
 *
 *  - Before any fix: `RichTextMaterializer::requiresHtmlFallback()` rejects
 *    any `<button>` by tag name, so the whole paragraph degrades to
 *    core/html.
 *  - #1992's fix: the fallback *check* stopped tripping, but the *content*
 *    still carried the literal `<button class="...">` tag into RichText,
 *    which `Contract\EditabilityPolicy`'s zero-tolerance
 *    `structural_rich_text_attribute_count` threshold rejects — a
 *    materialization-aborting regression caught only by a real end-to-end
 *    import, not by any parity fixture.
 *
 * This suite exercises the fix through `HtmlTransformer` end to end and
 * asserts the engine's own `EditabilityPolicy` — not just the parity
 * fixture's markup expectations — accepts the result.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;

$assertions = 0;
$failures   = array();
$assert     = static function (bool $condition, string $label, string $detail = '') use (&$assertions, &$failures): void {
    ++$assertions;
    if ( ! $condition ) {
        $failures[] = 'FAIL [' . $label . ']' . ('' !== $detail ? ': ' . $detail : '');
    }
};

$transform = static fn (string $html, string $css = ''): array =>
    ( new HtmlTransformer() )->transform($html, '' === $css ? array() : array( 'static_css' => $css ))->toArray();

$editabilityStatus = static function (array $result): string {
    $report = ( new EditabilityReport() )->fromBlocks(
        is_array($result['blocks'] ?? null) ? $result['blocks'] : array(),
        'inline-button-richtext-lowering',
        (string) ($result['serialized_blocks'] ?? '')
    );
    return (string) ( ( new EditabilityPolicy() )->evaluate($report)['status'] ?? '' );
};

// The exact regression shape (posts/page-sellerregister.post_content): a
// plain typeless button labelling an inline control, no form ancestor, no
// wired behavior, and a class the source stylesheet resolves to a real color.
$result = $transform(
    '<main><p class="text-center text-xs text-muted-foreground mt-4">Already a seller? <button class="text-primary hover:underline">Sign in</button></p></main>',
    '.text-primary { color: #0a5b3d; }'
);
$serialized = (string) ($result['serialized_blocks'] ?? '');

$assert('success' === ($result['status'] ?? ''), 'transform-succeeds');
$assert(0 === substr_count($serialized, 'wp:html'), 'no-core-html-fallback');
$assert(0 === substr_count($serialized, '<button'), 'no-literal-button-tag-survives');
$assert(1 === substr_count($serialized, '<mark '), 'button-lowers-to-one-mark-carrier');
$assert(str_contains($serialized, 'Already a seller?') && str_contains($serialized, '>Sign in</mark>'), 'paragraph-text-preserved-exactly');
$assert(str_contains($serialized, 'role="button"') && str_contains($serialized, 'tabindex="0"'), 'mark-carrier-stays-labelled-and-keyboard-reachable');
$assert(str_contains($serialized, 'color:#0a5b3d'), 'buttons-resolved-author-color-is-baked-into-the-mark-style-attribute');
$assert(! str_contains($serialized, 'text-primary'), 'buttons-utility-class-is-not-carried-onto-the-inline-element');
$assert('passed' === $editabilityStatus($result), 'editability-policy-accepts-the-lowered-mark-carrier');

// A button whose class resolves to no author declarations at all still lowers
// cleanly, defaulting to a transparent/inherited mark so no accidental
// highlight box appears.
$plainResult = $transform('<main><p>Already a seller? <button class="text-primary hover:underline">Sign in</button></p></main>');
$plainSerialized = (string) ($plainResult['serialized_blocks'] ?? '');
$assert(str_contains($plainSerialized, '<mark style="background-color:transparent;color:inherit" role="button" tabindex="0">Sign in</mark>'), 'unresolved-class-defaults-to-transparent-inherit-mark');
$assert('passed' === $editabilityStatus($plainResult), 'editability-policy-accepts-the-default-mark-carrier');

// Negative guards mirrored from the parity fixtures: unsafe buttons still
// force core/html, and the engine's own policy has nothing to reject because
// no RichText content is produced for them at all.
foreach ( array(
    'form-submit-semantics' => '<main><p>Get updates from us. <button class="cta">Subscribe</button></p></main>',
    'runtime-handler'       => '<main><p>Toggle menu <button aria-expanded="false" aria-controls="menu">Menu</button></p></main>',
) as $label => $html ) {
    $unsafe = $transform($html);
    $unsafeSerialized = (string) ($unsafe['serialized_blocks'] ?? '');
    $assert(str_contains($unsafeSerialized, '<!-- wp:html -->'), 'unsafe-button-' . $label . '-still-falls-back-to-html');
    $assert(1 === substr_count($unsafeSerialized, '<button'), 'unsafe-button-' . $label . '-keeps-literal-button-tag');
}

// A standalone button (no enclosing paragraph) is untouched by this lowering
// and still dispatches through the native button converter.
$standalone = $transform('<main><button class="text-primary hover:underline">Sign in</button></main>');
$standaloneSerialized = (string) ($standalone['serialized_blocks'] ?? '');
$assert(str_contains($standaloneSerialized, 'wp:buttons'), 'standalone-button-still-becomes-core-buttons');
$assert(0 === substr_count($standaloneSerialized, '<mark'), 'standalone-button-is-never-lowered-to-mark');

// The reduced page keeps a standalone paragraph button native and editable.
$page = file_get_contents(dirname(__DIR__) . '/fixtures/button-in-paragraph.html');
$compiledPage = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array('website/index.html' => $page),
))->toArray();
$pageMarkup = (string) ($compiledPage['serialized_blocks'] ?? '');
$assert('success' === ($compiledPage['status'] ?? ''), 'button-page-compiles');
$assert(str_contains($pageMarkup, 'wp:buttons') && str_contains($pageMarkup, 'wp:button '), 'button-page-native-buttons');
$assert(str_contains($pageMarkup, '"tagName":"button"'), 'button-page-native-tag');
$assert(! str_contains($pageMarkup, '<mark') && ! str_contains($pageMarkup, 'wp:html'), 'button-page-no-mark-or-html');
foreach (array('background-color:#b9276b', 'color:#fff', 'padding-top:8px', 'padding-right:24px', 'border-radius:6px') as $style) {
    $assert(str_contains($pageMarkup, $style), 'button-page-' . $style, $pageMarkup);
}
$assert(! str_contains($pageMarkup, 'background-color:transparent'), 'button-page-no-transparent-override');
$assert(str_contains($pageMarkup, 'Fill in the form below.') && str_contains($pageMarkup, 'Show the form'), 'button-page-content');

// A sole paragraph button must keep its UA line box under WordPress global
// button styles, without replacing an explicit author line-height.
// The font shorthand also authors line-height: font:inherit and an explicit
// /line-height keep the author's line box; a plain font shorthand resets to normal.
foreach (array('' => 'normal', 'line-height:1.2;' => '1.2', 'line-height:inherit;' => 'inherit', 'font:600 1rem sans-serif;' => 'normal') as $authorLeading => $expectedLeading) {
    $fixture = '<style>body{font:16px/1.65 sans-serif} .btn{font-family:inherit;font-size:1rem;padding:8px 24px;border:0;border-radius:8px;background:#b9276b;color:#fff;' . $authorLeading . '}</style>'
        . '<main><p><button type="button" class="btn">Show the form</button></p></main>';
    $compiled = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'website/index.html',
        'files' => array('website/index.html' => $fixture),
    ))->toArray();
    $markup = (string) ($compiled['serialized_blocks'] ?? '');
    preg_match('/<!-- wp:button (\{.*?\}) -->/', $markup, $buttonMatch);
    $buttonAttrs = json_decode($buttonMatch[1] ?? '{}', true);
    $assert('button' === ($buttonAttrs['tagName'] ?? ''), 'ua-leading-native-button-' . $expectedLeading);
    $assert($expectedLeading === ($buttonAttrs['style']['typography']['lineHeight'] ?? ''), 'ua-leading-' . $expectedLeading, $markup);
    $assert(str_contains($markup, 'line-height:' . $expectedLeading), 'ua-leading-serialized-' . $expectedLeading);
}
foreach (array('font:inherit;', 'font:16px/1.4 sans-serif;') as $authorFont) {
    $fixture = '<style>body{font:16px/1.65 sans-serif} button{' . $authorFont . 'padding:8px 24px}</style><main><p><button type="button">Show the form</button></p></main>';
    $markup = (string) (( new ArtifactCompiler() )->compile(array('entrypoint' => 'website/index.html', 'files' => array('website/index.html' => $fixture)))->toArray()['serialized_blocks'] ?? '');
    preg_match('/<!-- wp:button (\{.*?\}) -->/', $markup, $buttonMatch);
    $buttonAttrs = json_decode($buttonMatch[1] ?? '{}', true);
    $assert('normal' !== ($buttonAttrs['style']['typography']['lineHeight'] ?? ''), 'font-shorthand-authored-leading-' . $authorFont, $markup);
}

// Mixed text still uses a mark, without cancelling authored shorthand paint.
$paintedInline = $transform('<main><p>Next: <button type="button" style="background:#b9276b;color:#fff">Show the form</button></p></main>');
$paintedMarkup = (string) ($paintedInline['serialized_blocks'] ?? '');
$assert(str_contains($paintedMarkup, '<mark') && str_contains($paintedMarkup, 'background:#b9276b'), 'inline-shorthand-preserved');
$assert(! str_contains($paintedMarkup, 'background-color:transparent'), 'inline-shorthand-not-overridden');

// A button the source hides at rest (an `sr-only` rule gated on
// `:not(:focus):not(:active)`, the usual focus-revealed control) paints
// nothing and takes no space beside its text. The lowered mark has no
// behavior and cannot reveal itself on focus, so it stays a visually hidden
// carrier: no painted box, no line of its own, and no invisible tab stop.
$hiddenPage = (string) file_get_contents(dirname(__DIR__) . '/fixtures/focus-revealed-inline-button.html');
$hiddenResult = $transform($hiddenPage);
$hiddenMarkup = (string) ($hiddenResult['serialized_blocks'] ?? '');
$assert('passed' === $editabilityStatus($hiddenResult), 'focus-revealed-button-editable', $hiddenMarkup);
$assert(str_contains($hiddenMarkup, 'NEWS • WEATHER • SPORTS'), 'focus-revealed-button-text-kept', $hiddenMarkup);
$assert(! str_contains($hiddenMarkup, '<button') && ! str_contains($hiddenMarkup, 'wp:html'), 'focus-revealed-button-lowered-inline', $hiddenMarkup);
preg_match_all('/<mark\b[^>]*>/', $hiddenMarkup, $hiddenMarks);
$hiddenCarrier = array_values(array_filter($hiddenMarks[0], static fn (string $mark): bool => ! str_contains($mark, 'ticker-text')));
$assert(1 === count($hiddenCarrier), 'focus-revealed-button-one-carrier', $hiddenMarkup);
$carrier = (string) ($hiddenCarrier[0] ?? '');
$assert(str_contains($carrier, 'position:absolute') && str_contains($carrier, 'clip:rect(0,0,0,0)') && str_contains($carrier, 'overflow:hidden'), 'focus-revealed-button-carrier-is-visually-hidden', $carrier);
$assert(! str_contains($carrier, 'display:flex') && ! str_contains($carrier, 'width:24px') && ! str_contains($carrier, 'background-color:#fff'), 'focus-revealed-button-carrier-paints-no-box', $carrier);
$assert(! str_contains($carrier, 'tabindex'), 'focus-revealed-button-carrier-is-no-invisible-tab-stop', $carrier);
// The same button painted at rest keeps its painted, reachable mark.
$shownMarkup = (string) ($transform(str_replace(' sr-only"', '"', $hiddenPage))['serialized_blocks'] ?? '');
$assert(str_contains($shownMarkup, 'role="button"') && str_contains($shownMarkup, 'tabindex="0"') && str_contains($shownMarkup, 'blocks-engine-inline-button-box'), 'painted-inline-button-keeps-its-mark', $shownMarkup);
$assert(! str_contains($shownMarkup, 'clip:rect(0,0,0,0)'), 'painted-inline-button-is-not-hidden', $shownMarkup);

// Inline wrappers must use the same lowering as paragraph rich text, including
// when a button contains an icon and a formatted label.
foreach ( array(
    'direct' => '<div><button type="button">Label</button></div>',
    'paragraph' => '<div><p><button type="button">Label</button></p></div>',
    'span' => '<div><span><button type="button">Label</button></span></div>',
    'strong' => '<div><strong><button type="button">Label</button></strong></div>',
    'adjacent-text' => '<div><span>Hi <button type="button">Label</button></span></div>',
    'multiple' => '<div><span><button type="button">A</button><button type="button">B</button></span></div>',
    'share-bar' => '<div><span class="share"><button type="button" title="Share"><span><svg viewBox="0 0 10 10"><path d="M0 0h10v10z"></path></svg></span><em>Network</em></button></span></div>',
    // RichText cannot carry a button holding flow content (an icon div), so
    // the inline wrapper becomes a box and the button lowers natively.
    'block-content-button' => '<div class="popover relative"><span class="inline-flex"><button type="button" class="header-pill-button"><div class="r-icon flex" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg></div> Compartir</button></span></div>',
) as $label => $html ) {
    $wrapped = $transform($html);
    $markup = (string) ($wrapped['serialized_blocks'] ?? '');
    $assert(! str_contains($markup, 'wp:html'), $label . '-no-html-fallback');
    $assert('passed' === $editabilityStatus($wrapped), $label . '-editable');
    if (in_array($label, array('direct', 'paragraph', 'block-content-button'), true)) {
        $assert(str_contains($markup, 'wp:buttons') && str_contains($markup, 'wp:button '), $label . '-native-buttons', $markup);
    } else {
        $assert(str_contains($markup, 'role="button"') && str_contains($markup, 'tabindex="0"'), $label . '-inline-lowered');
        $assert(! str_contains($markup, '<button'), $label . '-no-literal-button');
    }
    if ('share-bar' === $label) {
        $assert(str_contains($markup, 'share'), $label . '-wrapper-class');
        $assert(str_contains($markup, '<em>Network</em>'), $label . '-formatted-label');
        $assert(str_contains($markup, '<img ') && str_contains($markup, 'materialized-svg/'), $label . '-svg-icon');
    } elseif ('block-content-button' === $label) {
        $assert(1 === preg_match('/<!-- wp:button [^>]*-->.*Compartir.*<!-- \/wp:button -->/s', $markup), $label . '-label-in-button', $markup);
        $assert(str_contains($markup, 'inline-flex') && str_contains($markup, 'r-icon'), $label . '-wrapper-and-icon-classes', $markup);
        $assert(str_contains($markup, '<img ') && str_contains($markup, 'materialized-svg/'), $label . '-svg-icon', $markup);
    } elseif ('multiple' === $label) {
        $assert(str_contains($markup, '>A</mark>') && str_contains($markup, '>B</mark>'), $label . '-labels');
    } else {
        $assert(str_contains($markup, 'Label'), $label . '-label');
        if ('strong' === $label) $assert(str_contains($markup, '<strong>'), $label . '-formatting');
        if ('adjacent-text' === $label) $assert(str_contains($markup, 'Hi '), $label . '-text');
    }
}

// Author styles must be applied by ArtifactCompiler before exercising these
// neighbouring shapes. Text-only spans intentionally have no icon to materialize.
$icon = '<svg viewBox="0 0 10 10"><path d="M0 0h10v10z"/></svg>';
$iconButton = '<button type="button"><span class="w">' . $icon . '</span>N</button>';
foreach ( array( 'width', 'height', 'line-height' ) as $property ) {
    $css = '.w{' . $property . ':32px}';
    foreach ( array(
        'styled-icon-wrapper' => array( '<div><span class="s">' . $iconButton . '</span></div>', $css, true ),
        'unstyled-icon-wrapper' => array( '<div><span class="s">' . $iconButton . '</span></div>', '', true ),
        'paragraph-icon' => array( '<div><p>' . $iconButton . '</p></div>', $css, true ),
        'link-icon' => array( '<div><span class="s"><a href="/x"><span class="w">' . $icon . '</span>N</a></span></div>', $css, true ),
        'styled-text-wrapper' => array( '<div><span class="s"><button type="button"><span class="w">X</span>N</button></span></div>', $css, false ),
        'direct-icon' => array( '<div>' . $iconButton . '</div>', $css, true ),
    ) as $label => list( $html, $authorCss, $hasIcon ) ) {
        $compiled = ( new ArtifactCompiler() )->compile(array(
            'entrypoint' => 'website/index.html',
            'files' => array( 'website/index.html' => '<html><head><style>' . $authorCss . '</style></head><body>' . $html . '</body></html>' ),
        ))->toArray();
        $markup = (string) ($compiled['serialized_blocks'] ?? '');
        $case = $property . '-' . $label;
        $assert('success' === ($compiled['status'] ?? ''), $case . '-compiles');
        $assert(! str_contains($markup, 'wp:html'), $case . '-no-html-fallback', $markup);
        $assert(str_contains(strip_tags($markup), 'N'), $case . '-label');
        if ($hasIcon) {
            $assert(str_contains($markup, '<img ') && str_contains($markup, 'materialized-svg/'), $case . '-svg-image');
            $assert(! str_contains($markup, '<svg'), $case . '-no-raw-svg');
        } else {
            $assert(str_contains(strip_tags($markup), 'X'), $case . '-span-text');
        }
    }
}

// A standalone item uses a real button; a box embedded in prose uses a
// RichText carrier. Neither representation invents a form or an action.
foreach (array(
    'grid items' => array((string) file_get_contents(dirname(__DIR__) . '/fixtures/inline-control-box.html'), array('wp:custom/authored-button', 'aria-label="Remove one"', '<span>0</span>', 'aria-label="Add one"')),
    'flex items' => array('<span style="display:flex"><button aria-label="Add one">+</button>0</span>', array('wp:custom/authored-button', 'aria-label="Add one"', '>0</p>')),
    'flex paragraph' => array('<p style="display:flex"><button type="button" aria-label="Add one">+</button><span>0</span></p>', array('wp:custom/authored-button', 'aria-label="Add one"', '<span>0</span>')),
    'inline flex icon' => array('<span style="display:inline-flex"><button type="button" aria-label="Menu">' . $icon . '</button><span>Menu</span></span>', array('wp:custom/authored-button', 'aria-label="Menu"', '<svg', '>Menu</span>')),
    'running text' => array('<p>Before <button style="width:40px" aria-label="Add one">+</button> after</p>', array('Before ', 'width:40px', 'blocks-engine-inline-button-box', 'aria-label="Add one">+</mark> after')),
    'boxed inline label' => array('<span>Before <label style="padding:4px">Size</label> after</span>', array('Before ', 'padding:4px', '>Size</mark> after')),
    'flex select item' => array('<span style="display:flex"><select style="width:40px" aria-label="Size"><option>A</option></select><span>units</span></span>', array('wp:custom/authored-select', '<select aria-label="Size" style="width:40px">', '</select>', '>units</span>')),
    'inline select' => array('<span>Before <select style="width:40px"><option>A</option><option selected>B</option></select> after</span>', array('Before ', '<select style="width:40px">', '<option>A</option>', '<option selected>B</option>', '</select> after')),
    'recovered print action' => array('<main><button type="button" data-blocks-engine-capture-action="print">Print</button></main>', array('<!-- wp:custom/copy-to-clipboard {"ariaLabel":"Print","label":"Print","buttonAction":"print"} --><button type="button" aria-label="Print" data-blocks-engine-button-action="print">Print</button><!-- /wp:custom/copy-to-clipboard -->')),
    'recovered action in prose' => array('<p>Text <button type="button" data-blocks-engine-capture-action="print" style="width:40px" aria-label="Print">+</button> here</p>', array('<p>Text <mark style="width:40px;background-color:transparent;color:inherit" role="button" tabindex="0">+</mark> here</p>')),
) as $case => [$html, $parts]) {
    $converted = $transform($html);
    $markup = (string) ($converted['serialized_blocks'] ?? '');
    $offset = 0;
    foreach ($parts as $part) {
        $position = strpos($markup, $part, $offset);
        $assert(false !== $position, $case . ' keeps ' . $part . ' in order', $markup);
        if (false !== $position) $offset = $position + strlen($part);
    }
    $assert(! str_contains($markup, '<form') && ! str_contains($markup, 'onclick='), $case . ' no invented behavior');
    $assert('passed' === $editabilityStatus($converted), $case . ' editability', $markup);
}

// A state colour of an inline control belongs to its carrier. The box around
// the line still has its own text colour as a block setting, unless the box
// itself changes colour.
$boxColor = static function (string $line, string $css) use ($assert): array {
    $compiled = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>body{color:#222}.note{color:#0a5b3d;padding:12px}.line{display:inline-block}'
        . '.note .more{padding:4px 8px;color:#b9276b}.note .more:hover{color:#7a1745}' . $css . '</style><main><h1>Workshop</h1><div class="note">' . $line . '</div></main>')))->toArray();
    $page = $compiled['source_reports']['wordpress_site_plan']['pages'][0] ?? array();
    $markup = (string) ($page['canonical_block_markup'] ?? $page['block_markup'] ?? '');
    preg_match('/<!-- wp:group (\{"className":"note\b[^>]*\}) -->/', $markup, $group);
    return array((string) (json_decode($group[1] ?? '{}', true)['textColor'] ?? ''), $markup);
};
$words = '<span>Made</span> <span>by</span> <span>hand.</span>';
[$plainBoxColor] = $boxColor('<span class="line">' . $words . '</span>', '');
$assert('' !== $plainBoxColor, 'box-without-control-has-its-text-colour');
foreach ( array(
    'button' => '<span class="line">' . $words . ' <button type="button" class="more"><span>Read more</span></button></span>',
    'button in a paragraph' => '<p>Made by hand. <button type="button" class="more">Read more</button></p>',
    'label' => '<span class="line">' . $words . ' <label class="more">Size</label></span>',
) as $case => $line ) {
    [$color, $markup] = $boxColor($line, '');
    $assert($plainBoxColor === $color, $case . ' leaves the box its text colour', $markup);
    $assert(1 === substr_count($markup, '<!-- wp:paragraph') && str_contains($markup, 'blocks-engine-inline-'), $case . ' stays in one paragraph', $markup);
    $assert('' === $boxColor($line, '.note:hover{color:#111}')[0], $case . ' leaves a changing box colour in the stylesheet');
}

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Inline button RichText lowering tests: ' . $assertions . " passed\n";
