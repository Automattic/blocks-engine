<?php
declare(strict_types=1);

/**
 * Unit coverage for the shared button signal classifier used by HTML transform
 * button promotion and visual parity probes.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ButtonsPattern;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\ButtonSignalClassifier;

$failures = 0;
$passes   = 0;

$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$element = static function (string $html): DOMElement {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    $body = $document->getElementsByTagName('body')->item(0);
    if ( ! $body instanceof DOMElement || ! $body->firstElementChild instanceof DOMElement ) {
        throw new RuntimeException('Unable to parse fixture element.');
    }

    return $body->firstElementChild;
};

$classifier = new ButtonSignalClassifier();
$wrappedButtons = new ButtonsPattern(new \Automattic\BlocksEngine\PhpTransformer\Tests\Support\SourceBlockCreatorFixture(static fn (string $name, array $attrs = array(), array $children = array()): array => array('blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => $children)));

$assert($classifier->hasClassSignal($element('<a class="hero-btn" href="#">Learn more</a>')), '1: class signal detects btn substring');
$assert($classifier->hasClassSignal($element('<a id="actionButton" href="#">Learn more</a>')), '2: id signal detects button substring');
$assert($classifier->hasTransformSignal($element('<a role="button" href="#">Learn more</a>')), '3: role=button is a transform signal');
$assert(! $classifier->hasTransformSignal($element('<a class="cta" href="#">Learn more</a>')), '4: CTA class alone is not a button surface');
$assert(! $classifier->hasTransformSignal($element('<a class="primary-action" href="#">Learn more</a>')), '5: action class alone is not a button surface');
$assert(! $classifier->hasTransformSignal($element('<a href="#">Buy now</a>')), '6: action text alone is not a button surface');
$assert($classifier->hasStyleSignal($element('<a style="padding:12px 18px;background:#135e96" href="#">Learn more</a>')), '7: padding plus filled background is a style signal');
$assert($classifier->hasStyleSignal($element('<a style="padding:12px 18px;border-radius:999px" href="#">Learn more</a>')), '8: padding plus radius is a style signal');
$assert(! $classifier->hasStyleSignal($element('<a style="padding:12px 18px;background:transparent" href="#">Learn more</a>')), '9: transparent background alone is not a style signal');
$assert(! $classifier->hasStyleSignal($element('<a style="padding-bottom:8px;border-bottom:1px solid currentColor" href="#">Learn more</a>')), '10: underline border and padding are not a button surface');
$assert(! $classifier->hasTransformSignal($element('<a href="#">Learn more</a>')), '11: plain link has no transform signal');
$assert(! $classifier->hasStyleSignal($element('<a style="padding:0;background:#135e96" href="#">Learn more</a>')), '12: zero reset padding plus a background is not a button surface');
$assert(! $classifier->hasStyleSignal($element('<a style="padding:0px 0rem 0%;border-radius:999px" href="#">Learn more</a>')), '13: zero unit padding plus rounding is not a button surface');
$assert($classifier->hasStyleSignal($element('<a style="padding:0 0 1px;background:#135e96" href="#">Learn more</a>')), '14: any non-zero shorthand padding retains the style signal');
$assert($classifier->hasStyleSignal($element('<a style="padding:var(--control-padding);background:#135e96" href="#">Learn more</a>')), '15: unresolved authored padding retains the style signal');
$assert($classifier->hasStyleSignal($element('<a class="action-button" style="padding:0;width:134px;height:45px;border-radius:10px" href="#">Learn more</a>')), '16: an explicitly sized and rounded anchor with a button class signal is a button surface');
$assert(! $classifier->hasStyleSignal($element('<a style="padding:0;width:134px;height:45px;border-radius:10px" href="#">Learn more</a>')), '17: explicit box dimensions without a button class signal do not promote an ordinary link');
$assert($classifier->hasStyleSignal($element('<a class="action-button" href="#">Learn more</a>'), 'position:absolute;min-width:100%;width:max-content;padding:0;border-radius:10px'), '18: a positioned button-class surface that fills its container permits zero padding');
$assert(! $classifier->hasStyleSignal($element('<a class="action-button" href="#">Learn more</a>'), 'position:absolute;width:max-content;padding:0;border-radius:10px'), '19: positioning without explicit container fill does not promote a zero-padded link');

$result = ( new HtmlTransformer() )->transform('<a style="padding:12px 18px;background:#135e96;color:#fff" href="/buy">Buy tickets</a>', array())->toArray();
$button = $result['blocks'][0]['innerBlocks'][0] ?? array();
$assert('core/buttons' === ($result['blocks'][0]['blockName'] ?? ''), '12: styled anchor is promoted to core/buttons', json_encode($result['blocks'] ?? array()));
$assert('core/button' === ($button['blockName'] ?? ''), '13: styled anchor inner block is core/button', json_encode($button));
$assert('/buy' === ($button['attrs']['url'] ?? ''), '14: styled anchor promotion preserves URL', json_encode($button['attrs'] ?? array()));

$stylesheetButton = ( new HtmlTransformer() )->transform('<style>.primary-control{padding:12px 18px;border:2px solid #135e96;border-radius:6px;color:#135e96}</style><a class="primary-control" href="/buy">Buy tickets</a>', array())->toArray();
$stylesheetButtonCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $stylesheetButton['assets'] ?? array()));
$assert('core/button' === ($stylesheetButton['blocks'][0]['innerBlocks'][0]['blockName'] ?? ''), '15: resolved author CSS with a visible surface promotes an anchor', json_encode($stylesheetButton['blocks'] ?? array()));
$assert(str_contains($stylesheetButtonCss, '> :where(.wp-block-button__link):not(be-t-0){padding:12px 18px') && str_contains($stylesheetButtonCss, 'border:2px solid #135e96'), '16: true button author selectors style the rendered inner anchor', $stylesheetButtonCss);
$assert('pass' === ($stylesheetButton['source_reports']['wp_block_validity']['status'] ?? ''), '17: true button conversion remains editor-valid', json_encode($stylesheetButton['source_reports']['wp_block_validity'] ?? array()));

$sizedButton = ( new HtmlTransformer() )->transform('<style>a{padding:0;border:0}.action-button{display:flex;width:134px;height:45px;border-top:1px solid #000;border-right:1px solid #000;border-bottom:1px solid #000;border-left:1px solid #000;border-radius:10px}</style><a class="action-button" href="/contact">Request appointment</a>', array())->toArray();
$sizedButtonCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $sizedButton['assets'] ?? array()));
$assert('core/button' === ($sizedButton['blocks'][0]['innerBlocks'][0]['blockName'] ?? '') && '/contact' === ($sizedButton['blocks'][0]['innerBlocks'][0]['attrs']['url'] ?? ''), '18: a zero-padded button-class anchor with an explicit control box becomes a native button', json_encode($sizedButton['blocks'] ?? array()));
$assert(str_contains($sizedButtonCss, 'border-top:1px solid #000!important') && ! str_contains($sizedButtonCss, 'border-style:none!important'), '19: explicit sized-button longhand borders reach the native link without reset neutralization', $sizedButtonCss);

$filledButton = ( new HtmlTransformer() )->transform('<style>.button-shell{height:45px}.button-surface{display:flex;position:absolute;min-width:100%;width:max-content;height:100%;padding:0;border-radius:10px;background:#fff}</style><div class="button-shell"><a class="button-surface" href="/contact">Request appointment</a></div>', array())->toArray();
$filledButtonCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $filledButton['assets'] ?? array()));
$assert('core/button' === ($filledButton['blocks'][0]['innerBlocks'][0]['innerBlocks'][0]['blockName'] ?? ''), '20: a zero-padded positioned button surface that fills its container becomes a native button', json_encode($filledButton['blocks'] ?? array()));
$assert(str_contains($filledButtonCss, '.wp-block-buttons{height:100%}') && str_contains($filledButtonCss, '.wp-block-button{height:100%}') && str_contains($filledButtonCss, 'height:100%!important'), '21: a positioned container-fill button projects its percentage height through both native wrappers', $filledButtonCss);

// A later section target keeps the authored link; main and its first child use core's skip link.
$skipLink = ( new HtmlTransformer() )->transform('<style>.skip-link{position:fixed;top:-200px;left:0;padding:12px 18px;background:#135e96;color:#fff;border-radius:999px}.skip-link:focus{top:0}</style><a class="skip-link" href="#content">Skip to content</a><main><h1>Title</h1><section id="content">Content</section></main>', array())->toArray();
$skipLinkMarkup = (string) ($skipLink['serialized_blocks'] ?? '');
$skipLinkCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $skipLink['assets'] ?? array()));
$assert('core/paragraph' === ($skipLink['blocks'][0]['blockName'] ?? '') && ! str_contains($skipLinkMarkup, '<!-- wp:button') && str_contains($skipLinkMarkup, '<a class="skip-link" href="#content">Skip to content</a>'), '18: fixed fragment skip links retain native anchor content instead of gaining button wrappers', $skipLinkMarkup);
$assert(str_contains($skipLinkMarkup, 'blocks-engine-positioned-fragment-link-carrier') && str_contains($skipLinkCss, ':where(.blocks-engine-positioned-fragment-link-carrier){display:contents!important}') && str_contains($skipLinkCss, '.skip-link:focus{top:0}'), '19: positioned fragment links use a zero-flow valid carrier while focus styling remains on the native anchor', $skipLinkMarkup . $skipLinkCss);
$assert('pass' === ($skipLink['source_reports']['wp_block_validity']['status'] ?? ''), '20: positioned fragment link serialization remains Gutenberg-valid', json_encode($skipLink['source_reports']['wp_block_validity'] ?? array()));

$fragmentCta = ( new HtmlTransformer() )->transform('<a class="primary-cta" href="#pricing" style="display:inline-flex;padding:12px 18px;background:#135e96;color:#fff">See pricing</a>', array())->toArray();
$assert('core/button' === ($fragmentCta['blocks'][0]['innerBlocks'][0]['blockName'] ?? '') && '#pricing' === ($fragmentCta['blocks'][0]['innerBlocks'][0]['attrs']['url'] ?? ''), '21: ordinary fragment CTAs retain native core/button conversion', json_encode($fragmentCta['blocks'] ?? array()));

$streamRow = ( new HtmlTransformer() )->transform('<style>.stream-btn{display:inline-flex;padding:10px 16px;background:#135e96;color:#fff;border-radius:4px}</style><div><a class="stream-btn" href="/listen">Listen live</a><a class="stream-btn" href="/schedule">View schedule</a></div>', array())->toArray();
$streamRowCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $streamRow['assets'] ?? array()));
$assert('core/buttons' === ($streamRow['blocks'][0]['blockName'] ?? '') && 2 === count($streamRow['blocks'][0]['innerBlocks'] ?? array()), '22: direct anchor CTA rows group explicit stylesheet surfaces as buttons', json_encode($streamRow['blocks'] ?? array()));
require_once dirname(__DIR__) . '/Support/expand-compacted-selectors.php';
$streamRowCss = expandCompactedSelectors($streamRowCss);
$assert(1 === substr_count($streamRowCss, '> :where(.wp-block-button__link)') && str_contains($streamRowCss, '{display:inline-flex;padding:10px 16px;background:#135e96'), '23: coalesced direct anchor CTA selectors address both links through one deduplicated marker', $streamRowCss);

$buttonResult = ( new HtmlTransformer() )->transform('<button style="padding:12px 18px;background:#135e96;color:#fff">Buy tickets</button>', array())->toArray();
$nativeButton = $buttonResult['blocks'][0]['innerBlocks'][0] ?? array();
$assert('core/buttons' === ($buttonResult['blocks'][0]['blockName'] ?? ''), '20: native button is dispatched to core/buttons', json_encode($buttonResult['blocks'] ?? array()));
$assert('core/button' === ($nativeButton['blockName'] ?? ''), '21: native button inner block is core/button', json_encode($nativeButton));
$assert('button' === ($nativeButton['attrs']['tagName'] ?? ''), '22: native button keeps button tagName', json_encode($nativeButton['attrs'] ?? array()));

$runtimeButton = ( new HtmlTransformer() )->transform('<button jsaction="click:providerToggle">Search</button>', array())->toArray();
$runtimeButtonMarkup = (string) ($runtimeButton['serialized_blocks'] ?? '');
$runtimeButtonFallbacks = array_values(array_filter($runtimeButton['fallbacks'] ?? array(), static fn (array $fallback): bool => 'interactive_control_behavior_lost' === ($fallback['diagnostic_code'] ?? null)));
$assert(! str_contains($runtimeButtonMarkup, '<!-- wp:button') && str_contains($runtimeButtonMarkup, 'jsaction="click:providerToggle"'), '22a: provider runtime buttons retain source markup instead of becoming dead core/button controls', $runtimeButtonMarkup);
$assert(1 === count($runtimeButtonFallbacks), '22b: provider runtime buttons report their unported interaction', json_encode($runtimeButton['fallbacks'] ?? array()));

$roleButton = ( new HtmlTransformer() )->transform('<a role="button" aria-label="Open player" href="/player">Play</a>', array())->toArray();
$roleButtonBlock = $roleButton['blocks'][0] ?? array();
$assert('custom/accessible-link' === ($roleButtonBlock['blockName'] ?? '') && 'Open player' === ($roleButtonBlock['attrs']['accessibleLabel'] ?? '') && 'Play' === ($roleButtonBlock['attrs']['content'] ?? '') && array() === ($roleButton['fallbacks'] ?? array()), '23: role=button with a materially different accessible name becomes an editable typed link', json_encode($roleButton['blocks'] ?? array()));

$plainLinkResult = ( new HtmlTransformer() )->transform('<a href="/about">About us</a>', array())->toArray();
$plainLink = $plainLinkResult['blocks'][0] ?? array();
$assert('core/paragraph' === ($plainLink['blockName'] ?? ''), '24: plain anchor stays paragraph rich text', json_encode($plainLinkResult['blocks'] ?? array()));
$assert(str_contains((string) ($plainLink['innerHTML'] ?? ''), 'href="/about"'), '25: plain anchor preserves href in content', json_encode($plainLink ?? array()));

$textualCta = ( new HtmlTransformer() )->transform('<style>.hero__cta{padding-bottom:8px;border-bottom:1px solid currentColor;color:#135e96}</style><section><a class="hero__cta" href="/explore">Explore the collection</a></section>', array())->toArray();
$textualMarkup = (string) ($textualCta['serialized_blocks'] ?? '');
$assert(! str_contains($textualMarkup, 'wp:button') && str_contains($textualMarkup, 'hero__cta') && str_contains($textualMarkup, 'href="/explore"'), '26: fixture-37 underlined hero CTA remains an authored text anchor', $textualMarkup);
$assert(! str_contains($textualMarkup, 'wp-block-buttons'), '27: fixture-37 textual CTA has no synthetic buttons wrapper or wrapper layout drift', $textualMarkup);

$legalLinks = ( new HtmlTransformer() )->transform('<footer><a class="legal-link" href="/impressum">Impressum</a><a class="legal-link" href="/privacy">Datenschutz</a><a class="legal-link" href="/terms">AGB</a></footer>', array())->toArray();
$legalMarkup = (string) ($legalLinks['serialized_blocks'] ?? '');
$assert(! str_contains($legalMarkup, 'wp:button') && ! str_contains($legalMarkup, 'wp-block-buttons') && str_contains($legalMarkup, 'href="/impressum"') && str_contains($legalMarkup, 'href="/privacy"') && str_contains($legalMarkup, 'href="/terms"'), '28: fixture-37 legal link rows retain anchor semantics rather than becoming buttons', $legalMarkup);

$linkedPhoto = ( new HtmlTransformer() )->transform('<style>*,*::before,*::after{padding:0}.photo{display:block;width:100%;aspect-ratio:21/9;background:#232224}</style><a href="/work" aria-label="View work"><div class="photo" role="img" aria-label="Work"><span>Installation view</span></div></a>', array())->toArray();
$linkedPhotoMarkup = (string) ($linkedPhoto['serialized_blocks'] ?? '');
$assert(! str_contains($linkedPhotoMarkup, 'wp:button') && str_contains($linkedPhotoMarkup, 'class="photo ') && str_contains($linkedPhotoMarkup, 'href="/work"'), '29: reset-padded linked visual media retains its authored surface and non-button link', $linkedPhotoMarkup);

$wrappedIconButton = ( new HtmlTransformer() )->transform('<style>.whatsapp-surface{display:inline-flex;min-height:44px;padding:0;background:#25d366;color:#fff;border-radius:6px}</style><a href="https://wa.me/123" target="_blank" rel="noreferrer" aria-label="Contactar por WhatsApp"><button class="whatsapp-surface"><svg aria-hidden="true" width="18" height="18"><path d="M0 0h18v18H0z"/></svg></button></a>', array())->toArray();
$wrappedIcon = $wrappedIconButton['blocks'][0] ?? array();
$wrappedIconMarkup = (string) ($wrappedIconButton['serialized_blocks'] ?? '');
$wrappedIconCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $wrappedIconButton['assets'] ?? array()));
$assert('custom/accessible-link' === ($wrappedIcon['blockName'] ?? ''), '30: classless anchor around a static styled icon button promotes to the editable accessible-link primitive', json_encode($wrappedIconButton['blocks'] ?? array()));
$assert('https://wa.me/123' === ($wrappedIcon['attrs']['href'] ?? '') && '_blank' === ($wrappedIcon['attrs']['linkTarget'] ?? '') && 'noreferrer' === ($wrappedIcon['attrs']['rel'] ?? '') && 'Contactar por WhatsApp' === ($wrappedIcon['attrs']['accessibleLabel'] ?? ''), '31: wrapped icon button retains outer navigation and accessible name', json_encode($wrappedIcon['attrs'] ?? array()));
$assert(str_contains($wrappedIconCss, '.whatsapp-surface{display:inline-flex') && str_contains($wrappedIconCss, 'background:#25d366') && str_contains($wrappedIconCss, 'min-height:44px') && str_contains($wrappedIconMarkup, '<button class="whatsapp-surface">'), '32: wrapped icon button retains its inner presentation surface and authored CSS', $wrappedIconMarkup . $wrappedIconCss);
$assert('pass' === ($wrappedIconButton['source_reports']['wp_block_validity']['status'] ?? ''), '33: wrapped icon button serialization remains Gutenberg-valid', json_encode($wrappedIconButton['source_reports']['wp_block_validity'] ?? array()));

$wrappedTextButton = ( new HtmlTransformer() )->transform('<style>.cta-surface{display:inline-flex;min-height:36px;padding:0 12px;background:oklch(0.24 0.058 250);color:#fff;border-radius:6px;font-size:14px}</style><a href="/publish"><button class="cta-surface">Publicar mi propiedad</button></a>', array())->toArray();
$wrappedText = $wrappedTextButton['blocks'][0]['innerBlocks'][0] ?? array();
$wrappedTextCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $wrappedTextButton['assets'] ?? array()));
$assert('core/button' === ($wrappedText['blockName'] ?? '') && '/publish' === ($wrappedText['attrs']['url'] ?? '') && 'Publicar mi propiedad' === strip_tags((string) ($wrappedText['attrs']['text'] ?? '')), '34: wrapped text CTA retains outer navigation and inner visible label', json_encode($wrappedText));
$assert(str_contains($wrappedTextCss, '> :where(.wp-block-button__link)') && str_contains($wrappedTextCss, 'background:oklch(0.24 0.058 250)') && str_contains($wrappedTextCss, 'padding:0 12px') && str_contains($wrappedTextCss, 'font-size:14px'), '35: wrapped text CTA projects inner-surface paint and metrics onto the native link', $wrappedTextCss);

$wrappedDifferentName = ( new HtmlTransformer() )->transform('<a href="/go" aria-label="Open account"><button class="cta" style="padding:8px;background:#135e96">Go</button></a>', array())->toArray();
$differentName = $wrappedDifferentName['blocks'][0] ?? array();
$assert('custom/accessible-link' === ($differentName['blockName'] ?? '') && 'Open account' === ($differentName['attrs']['accessibleLabel'] ?? '') && str_contains((string) ($differentName['attrs']['content'] ?? ''), '>Go<'), '36: wrapped text CTA with a distinct source name retains that name through the accessible-link companion', json_encode($differentName));

$wrappedDisabled = '<a href="/go"><button class="cta" disabled style="padding:8px;background:#135e96">Go</button></a>';
$assert(! $wrappedButtons->requiresWrappedButtonPreservation($element($wrappedDisabled)), '37-disabled: a disabled visual surface does not require HTML preservation');
$disabled = ( new HtmlTransformer() )->transform($wrappedDisabled, array())->toArray();
$disabledMarkup = (string) ($disabled['serialized_blocks'] ?? '');
$assert(str_contains($disabledMarkup, '<!-- wp:button ') && str_contains($disabledMarkup, 'href="/go"') && ! str_contains($disabledMarkup, '<button'), '37-disabled: the outer link remains and the disabled button is reduced to presentation', $disabledMarkup);

foreach ( array(
    'implicit-submit' => '<form><a href="/go"><button class="cta" style="padding:8px;background:#135e96">Go</button></a></form>',
    'form-action' => '<a href="/go"><button class="cta" type="button" formaction="/submit" formmethod="post" style="padding:8px;background:#135e96">Go</button></a>',
    'popover' => '<a href="/go"><button class="cta" type="button" popovertarget="menu" style="padding:8px;background:#135e96">Go</button></a>',
) as $semantics => $markup ) {
    if ( 'implicit-submit' !== $semantics ) {
        $assert($wrappedButtons->requiresWrappedButtonPreservation($element($markup)), '37-' . $semantics . 'a: semantic guard identifies the non-static wrapped button before conversion');
    }
    $preserved = ( new HtmlTransformer() )->transform($markup, array())->toArray();
    $serialized = (string) ($preserved['serialized_blocks'] ?? '');
    $assert(str_contains($serialized, '<!-- wp:html') && str_contains($serialized, $semantics === 'implicit-submit' ? '<form>' : 'href="/go"'), '37-' . $semantics . ': wrapped button semantics remain source HTML rather than becoming a dead promoted control', $serialized);
}

if ( $failures > 0 ) {
    fwrite(STDERR, "ButtonSignalClassifier unit tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}

fwrite(STDOUT, "ButtonSignalClassifier unit tests: {$passes} passed\n");
