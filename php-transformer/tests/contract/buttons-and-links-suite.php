<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;

// A row of button-styled links whose container merely carries a `links` token is
// a call-to-action button group, not site navigation. It must convert to
// core/buttons (preserving pill geometry) instead of being flattened into a
// core/navigation menu of half-height text links.
$ctaLinkRowResult = ( new HtmlTransformer() )->transform('<style>.stream-btn{display:inline-flex;padding:10px 16px;background:#135e96;color:#fff;border-radius:4px}</style><div class="stream-links"><a class="stream-btn" href="#">Spotify</a><a class="stream-btn" href="#">Bandcamp</a><a class="stream-btn" href="#">Apple Music</a></div>')->toArray();
$ctaSerialized = (string) ($ctaLinkRowResult['serialized_blocks'] ?? '');
$assert(str_contains($ctaSerialized, '<!-- wp:buttons'), 'button-styled link row converts to core/buttons instead of navigation');
$assert(! str_contains($ctaSerialized, '<!-- wp:navigation'), 'button-styled link row is not misclassified as core/navigation');
$assert(str_contains($ctaSerialized, 'stream-links'), 'the converted button group preserves the container class');

$canonicalLinkUrls = ( new HtmlTransformer() )->transform(
    '<main><p><a href="hello@richlynngroup.com&nbsp;">Entity whitespace</a><a href="hello@richlynngroup.com' . "\xC2\xA0" . '">Literal whitespace</a><a href="mailto:hello@richlynngroup.com?subject=Hello">Mail query</a><a href="martinguitar.com">Bare domain</a><a href="https://example.test/?x=&amp;copy;">Literal entity query</a><a href="&quot;quoted.local&quot;@example.test">Quoted mailbox</a><a href="δοκιμή@παράδειγμα.δοκιμή">Unicode mailbox</a><a href="members/hello@richlynngroup.com/profile">Relative path</a><a href="java&#x0A;script&#58;alert(1)">Obfuscated script</a><a href="data&#58;text/plain,unsafe">Data</a><a href="vbscript&#58;msgbox(1)">VBScript</a></p><nav><a href="hello@richlynngroup.com">Email</a></nav></main>'
)->toArray();
$canonicalLinkMarkup = (string) ($canonicalLinkUrls['serialized_blocks'] ?? '');
$canonicalNavigation = $canonicalLinkUrls['blocks'][0]['innerBlocks'][1]['innerBlocks'][0]['attrs']['url'] ?? null;
$quotedMailboxHref = '';
if ( 1 === preg_match('/href="([^"]+)">Quoted mailbox</', $canonicalLinkMarkup, $matches) ) {
    $quotedMailboxHref = rawurldecode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
$assert(2 === substr_count($canonicalLinkMarkup, 'href="mailto:hello@richlynngroup.com"') && str_contains($canonicalLinkMarkup, 'href="mailto:hello@richlynngroup.com?subject=Hello"') && str_contains($canonicalLinkMarkup, 'href="https://martinguitar.com"') && str_contains($canonicalLinkMarkup, 'href="https://example.test/?x=%C2%A9"') && 'mailto:"quoted.local"@example.test' === $quotedMailboxHref && str_contains($canonicalLinkMarkup, 'href="mailto:%CE%B4%CE%BF%CE%BA%CE%B9%CE%BC%CE%AE@%CF%80%CE%B1%CF%81%CE%AC%CE%B4%CE%B5%CE%B9%CE%B3%CE%BC%CE%B1.%CE%B4%CE%BF%CE%BA%CE%B9%CE%BC%CE%AE"') && str_contains($canonicalLinkMarkup, 'href="members/hello@richlynngroup.com/profile"') && ! str_contains($canonicalLinkMarkup, 'script:') && ! str_contains($canonicalLinkMarkup, 'data:') && ! str_contains($canonicalLinkMarkup, 'vbscript:'), 'link sanitization canonicalizes DOM-decoded NBSP-trimmed bare emails and web hosts, normalizes entity query text for Gutenberg and preserves relative @ paths, preserves quoted-mailbox URL semantics across HTML serializers, supports Unicode mailboxes, and rejects unsafe schemes');
$assert('mailto:hello@richlynngroup.com' === $canonicalNavigation, 'native navigation conversion shares bare-email link canonicalization');
$assert('https://example.test/?x=&copy;' === LinkUrlSanitizer::sanitize('https://example.test/?x=&copy;') && 'https://martinguitar.com' === LinkUrlSanitizer::sanitize('martinguitar.com') && 'guide.html' === LinkUrlSanitizer::sanitize('guide.html') && 'mailto:"quoted.local"@example.test' === LinkUrlSanitizer::sanitize('"quoted.local"@example.test') && 'mailto:δοκιμή@παράδειγμα.δοκιμή' === LinkUrlSanitizer::sanitize('δοκιμή@παράδειγμα.δοκιμή'), 'link sanitization recognizes bare web hosts without converting common relative file links and recognizes quoted and Unicode mailboxes without IDN conversion');
$safeLinkProtocols = array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' );
foreach ( $safeLinkProtocols as $protocol ) $assert($protocol . ':value' === LinkUrlSanitizer::sanitize($protocol . ':value'), 'link sanitization permits WordPress-safe explicit scheme ' . $protocol);
foreach ( array( '/relative/path', '../relative', '//example.test/path', '#fragment', '?query=value' ) as $relativeUrl ) $assert($relativeUrl === LinkUrlSanitizer::sanitize($relativeUrl), 'link sanitization preserves relative, protocol-relative, fragment, and query URLs');
foreach ( array( 'data:text/plain,unsafe', 'vbscript:msgbox(1)', 'javascript:alert(1)', 'unknown:value', "java\nscript:alert(1)" ) as $unsafeUrl ) $assert('' === LinkUrlSanitizer::sanitize($unsafeUrl), 'link sanitization rejects unsafe or unknown explicit schemes and scheme obfuscation');

$outlineButton = ( new HtmlTransformer() )->transform(
    '<main><a class="btn btn-secondary" style="display:inline-block;padding:1rem 2rem;border:1px solid #c4a070;background:transparent;color:#eee;text-transform:uppercase" href="/tickets"><span>Tickets</span></a></main>'
)->toArray();
$outlineButtonMarkup = (string) ($outlineButton['serialized_blocks'] ?? '');
$outlineButtonCss = implode("\n", array_column($outlineButton['assets'] ?? array(), 'content'));
$assert(str_contains($outlineButtonMarkup, '<!-- wp:button'), 'styled anchor with presentational span materializes as core/button');
$assert(str_contains($outlineButtonMarkup, 'background-color:transparent'), 'outline button carries transparent background to suppress default theme fill');
$assert(! str_contains($outlineButtonCss, 'border-radius:0'), 'outline button does not infer a square radius from its border declarations');
$assert(! str_contains($outlineButtonMarkup, '<div class="wp-block-button btn btn-secondary'), 'outline button with native styles avoids duplicating source button chrome on the outer wrapper');
$assert(! str_contains($outlineButtonMarkup, '<span>Tickets</span>'), 'button label unwraps presentational span to avoid nested default styling');
$squareDefaultAnchor = ( new HtmlTransformer() )->transform('<style>.btn{display:inline-flex;padding:1rem 2rem}.btn-fire{background:#d24a24;color:white}</style><a class="btn btn-fire" href="/menu">Menu</a>')->toArray();
$squareDefaultAnchorCss = implode("\n", array_column($squareDefaultAnchor['assets'] ?? array(), 'content'));
$assert(str_contains($squareDefaultAnchorCss, 'border-radius:0!important'), 'direct button-like anchors suppress native theme rounding when the source declares no radius');
$shorthandRadiusAnchor = ( new HtmlTransformer() )->transform('<style>#pill{--rd:100px 100px 100px 100px}.pill .cta{display:inline-flex;padding:1rem 2rem;background:#eec355;border-radius:var(--corvid-border-radius,var(--rd,0))}</style><div id="pill" class="pill"><a class="cta" href="/talk">Lets talk</a></div>')->toArray();
$shorthandRadiusCss = implode("\n", array_column($shorthandRadiusAnchor['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($shorthandRadiusAnchor['serialized_blocks'] ?? ''), 'style="border-radius:100px 100px 100px 100px;') && ! str_contains($shorthandRadiusCss, 'border-radius:0!important'), 'a source shorthand radius replaces the theme default instead of being squared off', $shorthandRadiusCss);

$descendantSurfaceButton = ( new HtmlTransformer() )->transform(
    '<style>.cta{display:inline-block;border:1px solid #000}.cta .cta-inner{display:inline-block;box-sizing:border-box;min-width:170px;padding:22px 26px;background:#fff;color:#000;font:700 16px/16px Montserrat}</style><div style="text-align:center"><a class="cta" href="/learn"><span class="cta-inner">Learn more</span></a></div>'
)->toArray();
$descendantSurfaceButtonMarkup = (string) ($descendantSurfaceButton['serialized_blocks'] ?? '');
$descendantSurfaceButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $descendantSurfaceButton['assets'] ?? array()));
$assert(str_contains($descendantSurfaceButtonMarkup, '<!-- wp:button') && str_contains($descendantSurfaceButtonMarkup, '"justifyContent":"center"'), 'composite button surfaces remain native and inherit source wrapper alignment');
$assert(str_contains($descendantSurfaceButtonCss, '> :where(.wp-block-button__link)') && str_contains($descendantSurfaceButtonCss, 'min-width:170px') && str_contains($descendantSurfaceButtonCss, 'padding:22px 26px'), 'composite button descendant selectors project their complete painted geometry onto the native link');
$assert('pass' === ($descendantSurfaceButton['source_reports']['wp_block_validity']['status'] ?? ''), 'composite button surface conversion remains editor-valid');

$flexAnchorButton = ( new HtmlTransformer() )->transform(
    '<style>.product-row{display:flex;align-items:center;gap:1rem;padding:1rem;background:#123456}.product-row__name{flex:1}</style><main><a class="product-row" href="/product"><span class="product-row__name">Product</span><span>$25</span></a></main>'
)->toArray();
$flexAnchorButtonAttrs = $flexAnchorButton['blocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$flexAnchorButtonMarkup = (string) ($flexAnchorButton['serialized_blocks'] ?? '');
$flexAnchorButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexAnchorButton['assets'] ?? array()));
$assert(str_contains((string) ($flexAnchorButtonAttrs['className'] ?? ''), 'blocks-engine-control-') && ! str_contains((string) ($flexAnchorButtonAttrs['className'] ?? ''), 'product-row'), 'styled anchor button uses a generated control marker instead of its source anchor class');
$assert(! str_contains($flexAnchorButtonMarkup, 'wp-block-button product-row') && ! str_contains($flexAnchorButtonMarkup, 'wp-element-button product-row'), 'styled anchor button keeps source anchor classes out of canonical core/button markup');
$assert(str_contains($flexAnchorButtonCss, '> :where(.wp-block-button__link):not(be-t-0){display:flex;align-items:center;gap:1rem') && str_contains($flexAnchorButtonCss, 'blocks-engine-richtext-marker') && str_contains($flexAnchorButtonCss, '{flex:1}'), 'styled anchor root and descendant selectors project through the generated marker with priority over core button defaults');
$assert(1 === preg_match('/class="product-row__name[ "]/', $flexAnchorButtonMarkup), 'styled anchor button preserves descendant classes in its RichText content');
$assert('pass' === ($flexAnchorButton['source_reports']['wp_block_validity']['status'] ?? ''), 'styled anchor button remains editor-valid with marker-projected source selectors');

$flexChainButton = ( new HtmlTransformer() )->transform(
    '<style>.stack{display:flex;flex-direction:column;gap:2rem}.row{display:flex;align-items:center;gap:1rem;padding:1rem;background:#123456}.row__name{flex:1}</style><main><div class="stack"><a class="row" href="/product"><span class="row__name">Product</span><span>$25</span></a></div></main>'
)->toArray();
$flexChainButtonMarkup = (string) ($flexChainButton['serialized_blocks'] ?? '');
$flexChainButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexChainButton['assets'] ?? array()));
$assert(str_contains($flexChainButtonMarkup, 'wp-block-buttons blocks-engine-control-') && str_contains($flexChainButtonMarkup, 'wp-block-button blocks-engine-control-'), 'direct flex-child anchor carries one generated marker across both synthetic wrappers');
$assert(str_contains($flexChainButtonCss, '.wp-block-buttons){width:auto!important}') && str_contains($flexChainButtonCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0;width:100%!important}') && str_contains($flexChainButtonCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'), 'direct column flex-child anchor follows parent sizing while only the synthetic inner wrapper has neutral margin');
$assert('pass' === ($flexChainButton['source_reports']['wp_block_validity']['status'] ?? ''), 'direct flex-child wrapper chain remains editor-valid');

// A column flex parent with a keyword `align-items` (not the stretch default)
// does not stretch its children on the cross axis, so a content-sized source
// anchor must keep hugging its label instead of filling the row (issue: a
// centered hero CTA rendered 6.7x too wide -- 209px source vs 1392px import).
$flexChainButtonCentered = ( new HtmlTransformer() )->transform(
    '<style>.stack{display:flex;flex-direction:column;align-items:center;gap:2rem}.cta{border:1px solid #111;padding:12px 32px;text-transform:uppercase}</style><main><div class="stack"><a class="cta" href="/listen">Listen on Spotify</a></div></main>'
)->toArray();
$flexChainButtonCenteredMarkup = (string) ($flexChainButtonCentered['serialized_blocks'] ?? '');
$flexChainButtonCenteredCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexChainButtonCentered['assets'] ?? array()));
$assert(
    str_contains($flexChainButtonCenteredMarkup, 'wp-block-buttons blocks-engine-control-')
        && 1 === preg_match('/wp-block-button\b[^"]*\bblocks-engine-control-/', $flexChainButtonCenteredMarkup),
    'centered column flex-child anchor still carries one generated marker across both synthetic wrappers',
    $flexChainButtonCenteredMarkup
);
$assert(
    str_contains($flexChainButtonCenteredCss, '.wp-block-buttons){display:block!important;gap:0!important}')
        && str_contains($flexChainButtonCenteredCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0}')
        && str_contains($flexChainButtonCenteredCss, '.wp-block-button__link){box-sizing:border-box}')
        && ! preg_match('/\.wp-block-buttons\)\{[^}]*width:100%!important/', $flexChainButtonCenteredCss)
        && ! str_contains($flexChainButtonCenteredCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'),
    'a centered column flex parent does not stretch a content-sized source anchor to fill the row',
    $flexChainButtonCenteredCss
);
$assert('pass' === ($flexChainButtonCentered['source_reports']['wp_block_validity']['status'] ?? ''), 'centered direct flex-child wrapper chain remains editor-valid');

$flexAnchorAutoMargin = ( new HtmlTransformer() )->transform(
    '<style>.nav{display:flex;align-items:center;gap:1rem}.nav__brand{font-weight:700}.nav__cta{display:inline-flex;padding:.5rem 1rem;background:#123456;color:#fff;margin-right:auto}.nav__action{display:inline-flex;padding:.5rem 1rem;background:#456789;color:#fff}</style><main><nav class="nav"><a class="nav__brand" href="/">Brand</a><a class="nav__cta" href="/start">Start</a><button class="nav__action" type="button">Menu</button></nav></main>'
)->toArray();
$flexAnchorAutoMarginMarkup = (string) ($flexAnchorAutoMargin['serialized_blocks'] ?? '');
$flexAnchorAutoMarginCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexAnchorAutoMargin['assets'] ?? array()));
$assert(preg_match('/\.wp-block-buttons\.blocks-engine-control-[^{]+\{margin-right:auto\}/', $flexAnchorAutoMarginCss) && 2 === substr_count($flexAnchorAutoMarginMarkup, 'wp-block-buttons'), 'direct flex anchor preserves its authored auto margin on the lowered source flex-item wrapper beside navigation and button siblings');
$assert(str_contains($flexAnchorAutoMarginCss, '.wp-block-buttons){display:block!important;gap:0!important}') && ! str_contains($flexAnchorAutoMarginCss, '.wp-block-buttons){display:block!important;gap:0!important;margin:0!important}') && str_contains($flexAnchorAutoMarginCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0}'), 'direct flex bridge leaves source wrapper margins intact while neutralizing only the synthetic inner wrapper');
$assert('pass' === ($flexAnchorAutoMargin['source_reports']['wp_block_validity']['status'] ?? ''), 'direct flex anchor with auto margin remains editor-valid beside navigation and button siblings');

$anchorButtonMarginCases = array(
    'directional' => array(
        'source'   => 'margin-left:2rem;margin-right:3rem',
        'expected' => array( 'right' => '3rem', 'left' => '2rem' ),
        'css'      => 'margin-left:2rem;margin-right:3rem',
    ),
    'shorthand' => array(
        'source'   => 'margin:1rem 2rem 3rem 4rem',
        'expected' => array( 'top' => '1rem', 'right' => '2rem', 'bottom' => '3rem', 'left' => '4rem' ),
        'css'      => 'margin:1rem 2rem 3rem 4rem',
    ),
);
foreach ( $anchorButtonMarginCases as $marginCase => $margin ) {
    $directFlexMarginButton = ( new HtmlTransformer() )->transform(
        '<style>.stack{display:flex;flex-direction:column}.cta{display:inline-flex;padding:1rem;background:#123456;' . $margin['source'] . '}</style><main><div class="stack"><a class="cta" href="/start">Start</a></div></main>'
    )->toArray();
    $directFlexMarginWrapper = $directFlexMarginButton['blocks'][0]['innerBlocks'][0] ?? array();
    $directFlexMarginInner = $directFlexMarginWrapper['innerBlocks'][0] ?? array();
    $directFlexMarginCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $directFlexMarginButton['assets'] ?? array()));
    $assert(! isset($directFlexMarginInner['attrs']['style']['spacing']['margin']) && str_contains($directFlexMarginCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0;width:100%!important}'), 'direct-flex ' . $marginCase . ' anchor keeps the synthetic inner core/button margin-neutral');
    $assert(str_contains($directFlexMarginCss, $margin['css']) && preg_match('/\.wp-block-buttons\.blocks-engine-control-[^{]+\{margin-right:' . preg_quote($margin['expected']['right'], '/') . ';margin-left:' . preg_quote($margin['expected']['left'], '/') . '\}/', $directFlexMarginCss), 'direct-flex ' . $marginCase . ' anchor preserves authored outer margin priority without !important');

    $fullWidthMarginButton = ( new HtmlTransformer() )->transform(
        '<style>.cta{display:inline-flex;padding:1rem;background:#123456;width:100%;' . $margin['source'] . '}</style><main><section><a class="cta" href="/start">Start</a></section></main>'
    )->toArray();
    $fullWidthMarginWrapper = $fullWidthMarginButton['blocks'][0] ?? array();
    $fullWidthMarginInner = $fullWidthMarginWrapper['innerBlocks'][0] ?? array();
    $fullWidthMarginCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fullWidthMarginButton['assets'] ?? array()));
    $assert(! isset($fullWidthMarginInner['attrs']['style']['spacing']['margin']) && str_contains($fullWidthMarginCss, '.wp-block-button){display:block!important;margin:0!important;width:100%!important}'), 'full-width ' . $marginCase . ' anchor keeps the synthetic inner core/button margin-neutral');
    $assert(str_contains($fullWidthMarginCss, $margin['css']) && preg_match('/\.wp-block-buttons\.blocks-engine-control-[^{]+\{margin-right:' . preg_quote($margin['expected']['right'], '/') . ';margin-left:' . preg_quote($margin['expected']['left'], '/') . '\}/', $fullWidthMarginCss), 'full-width ' . $marginCase . ' anchor preserves authored outer margin priority without !important');
}

$fullWidthAnchorButton = ( new HtmlTransformer() )->transform(
    '<style>.btn{display:inline-flex;align-items:center;padding:1rem;background:#123456}.btn--full{width:100%}</style><main><section><a class="btn btn--full selector-submit" href="/submit">Submit</a></section></main>'
)->toArray();
$fullWidthAnchorButtonMarkup = (string) ($fullWidthAnchorButton['serialized_blocks'] ?? '');
$fullWidthAnchorButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fullWidthAnchorButton['assets'] ?? array()));
$assert(! str_contains($fullWidthAnchorButtonMarkup, 'has-custom-width') && ! str_contains($fullWidthAnchorButtonMarkup, 'wp-block-button__width-100') && str_contains($fullWidthAnchorButtonMarkup, 'blocks-engine-control-'), 'styled full-width anchor uses the WordPress 7.1 core/button save shape and its generated marker');
$assert(! str_contains($fullWidthAnchorButtonMarkup, 'wp-block-button selector-submit') && ! str_contains($fullWidthAnchorButtonMarkup, 'wp-element-button selector-submit'), 'styled full-width anchor without descendants keeps authored root classes out of canonical button markup');
$assert(str_contains($fullWidthAnchorButtonCss, '.wp-block-buttons){display:block!important;gap:0!important;width:100%!important}') && str_contains($fullWidthAnchorButtonCss, '.wp-block-button){display:block!important;margin:0!important;width:100%!important}') && str_contains($fullWidthAnchorButtonCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'), 'styled full-width anchor bridges width through every synthetic wrapper while preserving source wrapper margins');
$assert('pass' === ($fullWidthAnchorButton['source_reports']['wp_block_validity']['status'] ?? ''), 'styled full-width anchor wrapper chain remains editor-valid');

$fullWidthNativeButton = ( new HtmlTransformer() )->transform(
    '<style>button{background:none;border:none}.btn{display:inline-flex;align-items:center;padding:1rem;background:#123456}.btn--full{width:100%}</style><main><section><button class="btn btn--full selector-submit" type="button">Submit</button></section></main>'
)->toArray();
$fullWidthNativeButtonMarkup = (string) ($fullWidthNativeButton['serialized_blocks'] ?? '');
$fullWidthNativeButtonAttrs = $fullWidthNativeButton['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$fullWidthNativeButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fullWidthNativeButton['assets'] ?? array()));
$assert(! isset($fullWidthNativeButtonAttrs['width']) && str_contains((string) ($fullWidthNativeButtonAttrs['className'] ?? ''), 'blocks-engine-control-') && ! str_contains((string) ($fullWidthNativeButtonAttrs['className'] ?? ''), 'selector-submit'), 'styled full-width native button omits the legacy width attribute and uses a generated marker instead of source root classes');
$assert(! str_contains($fullWidthNativeButtonMarkup, 'wp-block-button selector-submit') && ! str_contains($fullWidthNativeButtonMarkup, 'wp-element-button selector-submit'), 'styled full-width native button keeps source root classes out of canonical markup');
$assert(! str_contains((string) ($fullWidthNativeButtonAttrs['className'] ?? ''), 'is-style-outline') && '#123456' === ($fullWidthNativeButtonAttrs['style']['color']['background'] ?? null) && str_contains($fullWidthNativeButtonMarkup, 'border-radius:0px;background-color:#123456;') && str_contains($fullWidthNativeButtonCss, ':not([style*="background"]){background:none}'), 'a filled button variant carries its fill after an earlier native-button background reset without becoming an outline control');
$assert(str_contains($fullWidthNativeButtonMarkup, 'class="wp-block-button__link has-background wp-element-button"') && str_contains($fullWidthNativeButtonMarkup, 'background-color:#123456'), 'a filled button variant serializes its fill on the link, as core/button save() does');
$assert(str_contains($fullWidthNativeButtonCss, '.wp-block-buttons){display:block!important;gap:0!important;width:100%!important}') && str_contains($fullWidthNativeButtonCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'), 'styled full-width native button projects root geometry through the wrapper chain without overriding source wrapper margins');
$assert('pass' === ($fullWidthNativeButton['source_reports']['wp_block_validity']['status'] ?? ''), 'styled full-width native button wrapper chain remains editor-valid');

$responsiveFullWidthButton = ( new HtmlTransformer() )->transform(
    '<style>.row{display:flex}.btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:12px 20px;background:#fc0}@media(min-width:992px){.btn{width:auto;padding:8px 16px}}</style><main><div class="row"><a class="btn" href="/signup"><svg viewBox="0 0 24 24"><path d="M0 0"/></svg><span>Sign Up</span></a></div></main>'
)->toArray();
$responsiveFullWidthButtonMarkup = (string) ($responsiveFullWidthButton['serialized_blocks'] ?? '');
$responsiveFullWidthButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $responsiveFullWidthButton['assets'] ?? array()));
$responsiveFullWidthButtonMarker = preg_match('/\bblocks-engine-control-[^\s"]+/', $responsiveFullWidthButtonMarkup, $matches) ? $matches[0] : '';
$assert(str_contains($responsiveFullWidthButtonCss, '@media(min-width:992px)') && str_contains($responsiveFullWidthButtonCss, 'width:auto'), 'responsive full-width button retains its desktop intrinsic-width author rule');
$assert(str_contains($responsiveFullWidthButtonMarkup, '<img src="assets/materialized-svg/') && str_contains($responsiveFullWidthButtonMarkup, '<span>Sign Up</span>'), 'responsive full-width button retains nested icon and label content');
$assert(str_contains($responsiveFullWidthButtonCss, 'display:flex;align-items:center;justify-content:center;gap:8px') && str_contains($responsiveFullWidthButtonCss, '@media(min-width:992px)') && str_contains($responsiveFullWidthButtonCss, 'padding:8px 16px') && ! str_contains($responsiveFullWidthButtonCss, 'padding:8px 16px!important') && ! str_contains($responsiveFullWidthButtonCss, 'padding-top:12px!important'), 'responsive icon button keeps its authored flex row and stylesheet-owned desktop padding without overriding editor padding');
$assert('' !== $responsiveFullWidthButtonMarker && ! str_contains($responsiveFullWidthButtonCss, ':where(.' . $responsiveFullWidthButtonMarker . '.wp-block-buttons){display:block!important;gap:0!important;width:100%!important}'), 'responsive full-width button does not emit an unconditional generated full-width wrapper bridge');
$assert(str_contains($responsiveFullWidthButtonMarkup, 'wp-block-buttons blocks-engine-control-') && str_contains($responsiveFullWidthButtonMarkup, 'wp-block-button blocks-engine-control-') && 'pass' === ($responsiveFullWidthButton['source_reports']['wp_block_validity']['status'] ?? ''), 'responsive full-width button keeps the canonical wrapper save shape and validity');

$contextualSurfaceButton = ( new HtmlTransformer() )->transform(
    '<style>.cta{display:inline-block;border:1px solid #000}.cta .cta-inner{display:inline-block;min-width:170px;padding:22px 26px;border-radius:0;background-color:#00ff8e;color:#000;font-size:16px;line-height:1;font-weight:700}.highlight .cta-inner{background:#fff;color:#000}</style><div style="text-align:center"><a class="cta highlight" href="/learn"><span class="cta-inner">Learn more</span></a></div>'
)->toArray();
$contextualSurfaceButtonAttrs = $contextualSurfaceButton['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$contextualSurfaceButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $contextualSurfaceButton['assets'] ?? array()));
$assert('#fff' === ($contextualSurfaceButtonAttrs['style']['color']['background'] ?? null) && 1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*background-color:#fff[;"]/', (string) ($contextualSurfaceButton['serialized_blocks'] ?? '')), 'later contextual background shorthand carries over an earlier descendant background color');
$assert('0' === ($contextualSurfaceButtonAttrs['style']['border']['radius'] ?? null) && 1 === preg_match('/<a class="wp-block-button__link[^"]*" style="border-radius:0;/', (string) ($contextualSurfaceButton['serialized_blocks'] ?? '')), 'authored square button borders carry the suppression of rounded theme defaults');
$assert(! str_contains((string) ($contextualSurfaceButtonAttrs['className'] ?? ''), 'cta-inner'), 'descendant presentation classes do not paint the structural core button wrapper');
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*color:#000;background-color:#fff[;"]/', (string) ($contextualSurfaceButton['serialized_blocks'] ?? '')), 'native button carries resolved source paint inline, where it outranks theme defaults and stays owner-editable');

$roundedOutlineButton = ( new HtmlTransformer() )->transform(
    '<main><a class="btn btn-secondary" style="display:inline-block;padding:1rem 2rem;border:1px solid #c4a070;border-radius:12px;background:transparent;color:#eee" href="/tickets">Tickets</a></main>'
)->toArray();
$roundedOutlineButtonMarkup = (string) ($roundedOutlineButton['serialized_blocks'] ?? '');
$roundedOutlineButtonCss = implode("\n", array_column($roundedOutlineButton['assets'] ?? array(), 'content'));
$assert(str_contains($roundedOutlineButtonMarkup, 'border-radius:12px'), 'outline button carries an explicit source border radius');
$assert(! str_contains($roundedOutlineButtonCss, 'border-radius:0!important'), 'outline button does not override an explicit source border radius');

$wrapperOwnedButton = ( new HtmlTransformer() )->transform(
    '<main><div class="hero-cta" role="button" style="display:inline-flex;align-items:center;padding:14px 24px;border-radius:999px;background:#2563eb;color:#ffffff;font-weight:700"><a href="/start"><span>Start free</span></a></div></main>'
)->toArray();
$wrapperOwnedButtonMarkup = (string) ($wrapperOwnedButton['serialized_blocks'] ?? '');
$wrapperOwnedButtonCss = implode("\n", array_column($wrapperOwnedButton['assets'] ?? array(), 'content'));
$assert(str_contains($wrapperOwnedButtonMarkup, '<!-- wp:button'), 'button-like wrapper with a single simple anchor materializes as core/button');
$assert(str_contains($wrapperOwnedButtonMarkup, 'href="/start"'), 'button-like wrapper preserves the nested anchor URL on the native button');
$assert(str_contains($wrapperOwnedButtonMarkup, 'Start free'), 'button-like wrapper preserves the nested anchor label');
$assert(str_contains($wrapperOwnedButtonMarkup, 'background-color:#2563eb'), 'button-like wrapper carries wrapper-owned fill color to the native button chrome');
$assert(str_contains($wrapperOwnedButtonMarkup, 'color:#ffffff'), 'button-like wrapper carries wrapper-owned text color to the native button chrome');
$assert(str_contains($wrapperOwnedButtonMarkup, 'border-radius:999px'), 'button-like wrapper carries wrapper-owned radius to the native button chrome');
$assert(str_contains($wrapperOwnedButtonMarkup, 'padding-top:14px'), 'button-like wrapper carries wrapper-owned padding to the native button chrome');
$assert('pass' === ($wrapperOwnedButton['source_reports']['wp_block_validity']['status'] ?? ''), 'button-like wrapper conversion emits valid native button markup');

$fullWidthButton = ( new HtmlTransformer() )->transform(
    '<main><a class="btn tier-cta" style="display:inline-flex;width:100%;justify-content:center;padding:10px 18px;background:#111827;color:#ffffff" href="/pricing">Start free</a></main>'
)->toArray();
$fullWidthButtonMarkup = (string) ($fullWidthButton['serialized_blocks'] ?? '');
$assert(! isset($fullWidthButton['blocks'][0]['innerBlocks'][0]['attrs']['width']), '100% source button width omits the legacy core/button width attribute');
$assert(str_contains($fullWidthButtonMarkup, '<div class="wp-block-button btn tier-cta blocks-engine-native-button-') && ! str_contains($fullWidthButtonMarkup, 'has-custom-width') && ! str_contains($fullWidthButtonMarkup, 'wp-block-button__width-100'), '100% source button width emits the WordPress 7.1 wrapper shape plus its scoped native style marker');
$assert('pass' === ($fullWidthButton['source_reports']['wp_block_validity']['status'] ?? ''), 'full-width button serialization passes generated WordPress block validity checks');

$cssVariableButton = ( new HtmlTransformer() )->transform(
    '<style>:root{--amber:#f0ac22;--ink:#050d1a;--radius:6px}.btn-primary{padding:9px 20px;border-radius:var(--radius);background:var(--amber);color:var(--ink)}</style><main><a class="btn btn-primary" href="/start">Start free</a></main>'
)->toArray();
$cssVariableButtonMarkup = (string) ($cssVariableButton['serialized_blocks'] ?? '');
$cssVariableButtonCss = implode("\n", array_column($cssVariableButton['assets'] ?? array(), 'content'));
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*background-color:#f0ac22[;"]/', $cssVariableButtonMarkup), 'button CSS variable fill resolves to a concrete carried background color');
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*(?<![-a-z])color:#050d1a[;"]/', $cssVariableButtonMarkup), 'button CSS variable text color resolves to a concrete carried text color');
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*border-radius:6px[;"]/', $cssVariableButtonMarkup), 'button CSS variable radius resolves to a concrete carried radius');
$assert(! str_contains($cssVariableButtonMarkup, 'var(--amber)'), 'button fill avoids leaking source-local CSS custom properties into standalone block markup');
$assert('pass' === ($cssVariableButton['source_reports']['wp_block_validity']['status'] ?? ''), 'CSS-variable button serialization passes generated WordPress block validity checks');

$ancestorVariableButton = ( new HtmlTransformer() )->transform(
    '<style>.hero{--fill:#fefefe;--edge:#111111;--curve:10px}.hero .cta{display:block;background:var(--fill);border:1px solid var(--edge);border-radius:var(--curve);color:#111;padding:8px 16px}</style><main class="hero"><a class="cta" href="/contact">Contact</a></main>'
)->toArray();
$ancestorVariableButtonMarkup = (string) ($ancestorVariableButton['serialized_blocks'] ?? '');
$ancestorVariableButtonCss = implode("\n", array_column($ancestorVariableButton['assets'] ?? array(), 'content'));
$assert(! str_contains($ancestorVariableButtonMarkup, 'var(--fill)') && 1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*border-radius:10px;[^"]*background-color:#fefefe[;"]|<a class="wp-block-button__link[^"]*" style="[^"]*background-color:#fefefe;[^"]*border-radius:10px[;"]/', $ancestorVariableButtonMarkup), 'button native presentation resolves custom properties from its source ancestor cascade', $ancestorVariableButtonMarkup . "\nCSS:\n" . $ancestorVariableButtonCss);
$assert('pass' === ($ancestorVariableButton['source_reports']['wp_block_validity']['status'] ?? ''), 'ancestor-variable button serialization passes generated WordPress block validity checks');

$borderWidthVariableCta = ( new HtmlTransformer() )->transform(
    '<style>:root{--corvid-border-width:var(--brw,0)}.cta{display:inline-block;width:142px;height:40px;background:#1684d6;color:#fff;border-color:var(--corvid-border-width,var(--brw,0))}</style><a class="cta" href="/more">Meer info</a>'
)->toArray();
$borderWidthVariableCtaMarkup = (string) ($borderWidthVariableCta['serialized_blocks'] ?? '');
$borderWidthVariableCtaCss = implode("\n", array_column($borderWidthVariableCta['assets'] ?? array(), 'content'));
$assert(! isset($borderWidthVariableCta['blocks'][0]['attrs']['style']['border']['color']) && ! str_contains($borderWidthVariableCtaMarkup, 'has-border-color'), 'dimension-valued custom properties do not activate Gutenberg border color support');
$assert(str_contains($borderWidthVariableCtaMarkup, 'Meer info') && str_contains($borderWidthVariableCtaCss, 'width:142px;height:40px;background:#1684d6') && str_contains($borderWidthVariableCtaCss, 'border-color:var(--corvid-border-width,var(--brw,0))'), 'rejected CTA border color remains in authored CSS with its label, source fill, and dimensions');
$assert('pass' === ($borderWidthVariableCta['source_reports']['wp_block_validity']['status'] ?? ''), 'dimension-valued CTA border variable preserves valid Gutenberg serialization');

$plainWrappedLink = ( new HtmlTransformer() )->transform('<main><div class="card-link"><a href="/docs">Read docs</a></div></main>')->toArray();
$assert(! str_contains((string) ($plainWrappedLink['serialized_blocks'] ?? ''), '<!-- wp:button'), 'plain single-anchor wrappers without button signals do not become buttons');

$buttonResult = ( new HtmlTransformer() )->transform(
    '<main><a class="primary-button" href="#" style="padding:10px 16px;background:#135e96"><h3>Reserve now</h3><span aria-hidden="true"></span></a><button><strong>Call us</strong></button></main>'
)->toArray();
$buttonBlocks = $buttonResult['blocks'][0]['innerBlocks'] ?? array();
$assert('core/buttons' === ($buttonBlocks[0]['blockName'] ?? ''), 'anchor-owned painted single-label control remains native buttons');
$assert('core/button' === ($buttonBlocks[0]['innerBlocks'][0]['blockName'] ?? ''), 'heading used solely as a control label lowers to a button');
$assert(str_contains($buttonBlocks[0]['innerBlocks'][0]['attrs']['className'] ?? '', 'primary-button'), 'painted label retains its source button class');
$assert(str_contains((string) ($buttonBlocks[1]['innerBlocks'][0]['attrs']['text'] ?? ''), 'Call us'), 'button text preserves visible label');
$assert(! str_contains((string) $buttonResult['serialized_blocks'], '\\u003c'), 'button serialization avoids escaped nested HTML attrs');
$assert(! str_contains((string) $buttonResult['serialized_blocks'], '<h3') && str_contains((string) $buttonResult['serialized_blocks'], 'Reserve now'), 'native button flattens its single heading label');
$assert('pass' === ($buttonResult['source_reports']['wp_block_validity']['status'] ?? ''), 'HTML transform exposes passing WordPress block validity report for generated buttons');

$buttonCustomFontSizeResult = ( new HtmlTransformer() )->transform(
    '<main><a class="artist-button" href="/music" style="padding:10px 16px;font-size:1rem;color:#fdf0d5;border:1px solid #fdf0d5">Listen now</a></main>'
)->toArray();
$buttonCustomFontSizeMarkup = (string) ($buttonCustomFontSizeResult['serialized_blocks'] ?? '');
$buttonCustomFontSizeCss = implode("\n", array_column($buttonCustomFontSizeResult['assets'] ?? array(), 'content'));
$assert(str_contains($buttonCustomFontSizeMarkup, 'has-custom-font-size'), 'button custom font-size emits the WordPress support class core/button save() puts on its link');
$assert(str_contains($buttonCustomFontSizeMarkup, 'font-size:1rem'), 'button custom font-size serializes inline on the link, where unlayered Global Styles cannot outrank it');
$assert(! str_contains($buttonCustomFontSizeCss, 'font-size:1rem !important'), 'button custom font-size is not duplicated on the wrapper carrier');
$assert('pass' === ($buttonCustomFontSizeResult['source_reports']['wp_block_validity']['status'] ?? ''), 'button custom font-size serialization passes generated WordPress block validity checks');

fwrite(STDOUT, "buttons-and-links contract passed.\n");
