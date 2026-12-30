<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\RichText\RichTextMarkerSelector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

$failures = 0;
$passes = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }
    ++$failures;
    fwrite(STDERR, "FAIL: {$message}\n");
};
$transform = static fn (string $html): array => ( new HtmlTransformer() )->transform($html)->toArray();
$css = static function (array $result): string {
    $parts = array();
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( 'css' === ($asset['kind'] ?? '') ) {
            $parts[] = (string) ($asset['content'] ?? '');
        }
    }
    return implode("\n", $parts);
};

// Static predicates must survive both canonical blocks and lowered containers.
foreach (array(array('h3', 'hide'), array('p', 'hide'), array('div', 'hide'), array('h3', 'data-hide')) as [$tag, $attribute]) {
    $source = '<style>.title[' . $attribute . '=true]{display:none}</style><main>';
    foreach (array('true', 'false', null) as $value) {
        $source .= '<' . $tag . ' class="title"' . (null === $value ? '' : ' ' . $attribute . '="' . $value . '"') . '>Title ' . ($value ?? 'absent') . '</' . $tag . '>';
    }
    $result = $transform($source . '<p>Shown</p></main>');
    $candidate = \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner::candidateHtmlFromSerializedBlocks((string) $result['serialized_blocks']);
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $candidate);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $cascade = new \Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticCssCascade($dom, $css($result));
    $subjects = (new DOMXPath($dom))->query('//*[contains(concat(" ", normalize-space(@class), " "), " title ")]');
    $assert(3 === $subjects->length, $tag . '[' . $attribute . '] retains all three source subjects');
    foreach ($subjects as $index => $subject) {
        $display = $cascade->resolve($subject, array('display'), array());
        $assert((0 === $index) === ('none' === ($display['display'] ?? '')), $tag . '[' . $attribute . '] hides exactly the source match, subject ' . $index);
    }
}

$nestedMargins = $transform('<style>@layer components{.shell{max-width:1280px;margin-inline:auto;padding-inline:24px;@media (width >=768px){padding-inline:48px;margin-inline:32px;@supports (display:grid){margin-inline:40px}}margin-inline:12px}.row{display:flex;justify-content:center;gap:24px}.label{padding-inline:16px}}</style><div class="shell"><div class="row"><p class="label">One</p><p class="label">Two</p></div></div>');
$nestedMarginRules = array();
(new CssStylesheetTransformer())->visitStyleRules($css($nestedMargins), static function (string $selector, string $body, array $conditions) use (&$nestedMarginRules): void {
    $nestedMarginRules[] = array('selector' => trim($selector), 'body' => trim($body), 'conditions' => $conditions);
});
$nestedMarginRows = array_values(array_filter($nestedMarginRules, static fn (array $rule): bool => '.row' === $rule['selector']));
$assert(
    1 === count($nestedMarginRows)
        && array('@layer components') === $nestedMarginRows[0]['conditions']
        && str_contains($nestedMarginRows[0]['body'], 'display:flex'),
    'margin projection keeps later sibling rules outside nested style-rule bodies'
);
$nestedMarginDeclarations = array_values(array_filter($nestedMarginRules, static fn (array $rule): bool => str_starts_with($rule['selector'], '.shell:not(') && str_starts_with($rule['body'], 'margin-inline:')));
$assert(
    array('margin-inline:auto', 'margin-inline:32px', 'margin-inline:40px', 'margin-inline:12px') === array_column($nestedMarginDeclarations, 'body')
        && array(
            array('@layer components'),
            array('@layer components', '@media (width >=768px)'),
            array('@layer components', '@media (width >=768px)', '@supports (display:grid)'),
            array('@layer components'),
        ) === array_column($nestedMarginDeclarations, 'conditions'),
    'margin declarations before, inside, and after nested conditions retain source order, scope, and wrapper priority'
);
$trailingNestedMargin = $transform('<style>.shell{margin-inline:auto;padding-inline:24px;@media (width >=768px){padding-inline:48px;}@media (width >=1280px){padding-inline:24px;}}.after{display:flex;gap:12px}</style><div class="shell"><p>Before</p></div><div class="after"><p>One</p><p>Two</p></div>');
$trailingNestedSibling = false;
(new CssStylesheetTransformer())->visitStyleRules($css($trailingNestedMargin), static function (string $selector, string $body, array $conditions) use (&$trailingNestedSibling): void {
    if ( '.after' === trim($selector) && array() === $conditions && str_contains($body, 'display:flex') ) {
        $trailingNestedSibling = true;
    }
});
$assert($trailingNestedSibling, 'a trailing nested media rule cannot consume the closing brace and later sibling selector');
$relativeNestedMargin = $transform('<style>.shell{margin-left:0;&:not(.missing){margin-left:24px}margin-left:12px}</style><div class="shell"><p>Label</p></div>');
$assert(
    (bool) preg_match('/\.shell\{&:not\(\.missing\):not\(\.be-c-[^)]+\)\{margin-left:24px\}\}/', $css($relativeNestedMargin)),
    'relative nested selectors retain their host and receive the same margin priority as later parent declarations'
);
$behaviorStyledImage = $transform(
    '<style>.photo-frame{height:240px}.js-photo-wrapper{height:100%;position:relative}.photo-fill{position:absolute;inset:0}.photo-fill img{width:100%;height:100%;object-fit:cover}@media(max-width:600px){.js-mobile-only{color:red}}</style>'
    . '<div class="photo-frame"><div class="js-photo-wrapper js-unused"><div class="photo-fill"><img src="photo.jpg" alt="Photo"></div></div></div><p class="js-mobile-only">Caption</p>'
);
$behaviorStyledMarkup = (string) ($behaviorStyledImage['serialized_blocks'] ?? '');
$assert(str_contains($behaviorStyledMarkup, 'js-photo-wrapper'), 'a behavior-hook class that owns authored image containing-block styles survives conversion');
$assert(str_contains($behaviorStyledMarkup, 'js-mobile-only'), 'behavior-hook classes referenced only by responsive author rules survive conversion');
$assert(! str_contains($behaviorStyledMarkup, 'js-unused'), 'behavior-only hooks without authored CSS remain excluded');

$behaviorSelectors = $transform(
    '<style>.js\\:escaped{color:red}.js-decoration::before{content:"Photo"}p:not(.js-excluded){color:blue}.js-shorter{color:green}[data-label=".js-attribute-value"]{color:purple}</style>'
    . '<p class="js:escaped js-decoration js-excluded js-short js-attribute-value">Caption</p>'
);
$behaviorSelectorMarkup = (string) ($behaviorSelectors['serialized_blocks'] ?? '');
$assert(str_contains($behaviorSelectorMarkup, 'js:escaped') && str_contains($behaviorSelectorMarkup, 'js-decoration') && str_contains($behaviorSelectorMarkup, 'js-excluded'), 'escaped, generated-content, and negated class selectors preserve their source classes');
$assert(! str_contains($behaviorSelectorMarkup, 'js-short') && ! str_contains($behaviorSelectorMarkup, 'js-attribute-value'), 'class prefixes and attribute values do not count as authored class selectors');

$candidateDom = new DOMDocument();
$candidateDom->loadHTML('<!doctype html><body><div data-color="1"></div><p data-color="1"></p><p></p><p></p><span></span><span id="dual"></span><span class="dual-mobile"></span></body>');
$candidateBody = $candidateDom->getElementsByTagName('body')->item(0);
if (! $candidateBody instanceof DOMElement) {
    throw new RuntimeException('Attribute candidate fixture did not produce a body element.');
}
$candidateAnalysis = new AuthorStyleAnalysis('', '', array(), $candidateBody);
set_error_handler(static function (int $severity, string $message): bool {
    if ( E_DEPRECATED === $severity ) {
        throw new ErrorException($message, 0, $severity);
    }
    return false;
});
try {
    $emptyCompoundCandidates = $candidateAnalysis->selectorCandidates(array('compounds' => array()));
} finally {
    restore_error_handler();
}
$assert(is_array($emptyCompoundCandidates), 'selectors without compounds return candidates without deprecation');
$attributeCandidates = $candidateAnalysis->selectorCandidates(CssSelectorMatcher::parse('[data-color="1"]'));
$typedAttributeCandidates = $candidateAnalysis->selectorCandidates(CssSelectorMatcher::parse('p[data-color="1"]'));
$assert(
    2 === count($attributeCandidates)
        && 2 === count($typedAttributeCandidates)
        && array_reduce($attributeCandidates, static fn (bool $matched, DOMElement $element): bool => $matched && $element->hasAttribute('data-color'), true),
    'rightmost attributes lazily narrow selector candidates instead of scanning the full source document'
);
$candidateCount = static fn (string $selector): int => count($candidateAnalysis->selectorCandidates(CssSelectorMatcher::parse($selector)));
$sourceElementCount = $candidateCount('*');
foreach ( array(
    ':is(#dual,.dual-mobile)' => 2,
    'div :where(#dual,span)' => 3,
    ':is(#dual,*)' => $sourceElementCount,
) as $selector => $expected ) {
    $assert($expected === $candidateCount($selector), "an :is()/:where() subject narrows candidates to its alternatives' keys, once each: {$selector}");
}

$paragraph = $transform('<style>p{color:red}span{color:blue}</style><span>Loose text</span><p>Paragraph</p>');
$paragraphClass = (string) ($paragraph['blocks'][1]['attrs']['className'] ?? '');
$assert('' !== $paragraphClass && str_contains($css($paragraph), ':where(.' . $paragraphClass . '):not(be-t-') && ! str_contains($paragraph['serialized_blocks'], 'core/html'), 'p type selectors retain provenance and type specificity only on canonical p serialization');

$navigationShell = $transform('<style>nav{height:60px;padding:0 28px}.nav-links{display:flex}</style><header><nav><a class="nav-logo" href="/">Logo</a><ul class="nav-links"><li><a href="#one">One</a></li></ul></nav></header>');
$navigationShellCss = $css($navigationShell);
$navigationShellBlock = $navigationShell['blocks'][0] ?? array();
$navigationMenuBlock = $navigationShellBlock['innerBlocks'][1] ?? array();
$navigationShellClass = (string) ($navigationShellBlock['attrs']['className'] ?? '');
preg_match('/blocks-engine-source-nav-[^\s]+/', $navigationShellClass, $navigationShellMarker);
$assert(isset($navigationShellMarker[0]) && ! str_contains((string) ($navigationMenuBlock['attrs']['className'] ?? ''), 'blocks-engine-source-nav-') && str_contains($navigationShellCss, ':where(.' . $navigationShellMarker[0] . '):not(be-t-') && ! preg_match('/(^|[},])nav\s*\{/', $navigationShellCss), 'nav type selectors stay scoped to the canonical source navigation shell instead of matching nested core navigation markup');

$responsiveDirectNavigation = $transform('<style>@layer utilities{.hidden{display:none}@media (min-width:1024px){.lg\\:flex{display:flex}}}</style><nav class="hidden lg:flex"><a href="#one">One</a></nav>');
$responsiveDirectNavigationCss = $css($responsiveDirectNavigation);
$assert(
    str_contains($responsiveDirectNavigationCss, ':root .wp-block-navigation.hidden{display:none}')
        && str_contains($responsiveDirectNavigationCss, '@media (min-width:1024px){.lg\\:flex{display:flex}:root .wp-block-navigation.lg\\:flex{display:flex}}'),
    'direct navigation retains source-owned hidden and responsive display states against core navigation layout CSS'
);

// A builder link run lowers to core/navigation from a div, and keeps the same display states.
$responsiveRunCss = $css($transform('<style>.menus{display:none}.menus.drawer{display:none}@media (min-width:1280px){.menus{display:flex}}</style><div class="bar"><div class="left"><a class="brand" href="/"><img src="logo.png" alt="Brand"></a></div><div class="right"><div class="menus drawer"><a class="menu-link w--current" aria-current="page" href="/a/">About</a><a class="menu-link" href="/s/">Services</a><a class="menu-link" href="/c/">Contact</a></div><a class="cta btn" href="/a/">Learn more</a></div></div><main><h1>Title</h1></main>'));
$assert(
    str_contains($responsiveRunCss, ':root .wp-block-navigation.menus{display:none}') && str_contains($responsiveRunCss, ':root .wp-block-navigation.menus{display:flex}')
        && str_contains($responsiveRunCss, ':root .wp-block-navigation.menus.drawer{display:none}'),
    'a current-page link run lowered to navigation retains its hidden, compound and responsive display states'
);

$controls = $transform('<style>a.cta:hover{padding:1rem}button.cta:focus{padding:2rem}</style><a class="cta" href="/go" style="padding:1px;background:#000">Go</a><button class="cta" style="padding:1px;background:#000">Send</button>');
$controlCss = $css($controls);
$assert(3 === substr_count($controlCss, '> :where(.wp-block-button__link)') && str_contains($controlCss, ':hover') && str_contains($controlCss, ':focus:not([style*="padding"]){padding:2rem}'), 'promoted anchors and native buttons project dynamic selectors while native source ownership remains authoritative');

$layeredNativeButton = $transform('<style>@layer utilities{@media (max-width:600px){button.cta{background:#135e96;padding:8px 16px;font-size:12px;font-weight:700}}}</style><button class="cta">Buy</button>');
$layeredNativeButtonCss = $css($layeredNativeButton);
$assert(
    str_contains($layeredNativeButtonCss, '@layer utilities{@media (max-width:600px){')
        && str_contains($layeredNativeButtonCss, ':not([style*="background"]){background:#135e96')
        && preg_match('/blocks-engine-control-[a-f0-9]+-\d+\.blocks-engine-control-[a-f0-9]+-\d+/', $layeredNativeButtonCss)
        && str_contains($layeredNativeButtonCss, 'background:#135e96')
        && str_contains($layeredNativeButtonCss, 'padding:8px 16px')
        && str_contains($layeredNativeButtonCss, 'font-size:12px')
        && str_contains($layeredNativeButtonCss, 'font-weight:700'),
    'layered native button presentation projects onto the core button link with source ownership priority'
);

$nestedNativeCta = $transform('<style>@layer utilities{.bg-primary{background-color:var(--primary);color:var(--primary-foreground);padding:0 12px;font-size:14px;font-weight:600}}</style><a href="#valuation"><button class="bg-primary">Publicar mi propiedad</button></a>');
$nestedNativeCtaCss = $css($nestedNativeCta);
$assert(
    str_contains($nestedNativeCtaCss, 'background-color:var(--primary)')
        && str_contains($nestedNativeCtaCss, 'padding:0 12px')
        && str_contains($nestedNativeCtaCss, 'font-weight:600'),
    'nested anchor native CTA retains layered paint through its exact lowered button target'
);

$mixedNativeButtonTargets = $transform('<style>button.cta,button.icon{background:#135e96;padding:8px 16px;font-size:12px}</style><button class="cta">Buy</button><button class="icon"><svg><path d="M0 0h1v1z"/></svg></button>');
$mixedNativeButtonTargetsCss = $css($mixedNativeButtonTargets);
preg_match('/(?:^|})([^{}]+)\{background:#135e96}/', $mixedNativeButtonTargetsCss, $mixedNativeButtonPriorityRule);
$assert(
    2 <= substr_count($mixedNativeButtonTargetsCss, 'background:#135e96')
        && 2 <= substr_count($mixedNativeButtonTargetsCss, 'padding:8px 16px')
        && isset($mixedNativeButtonPriorityRule[1])
        && ! str_contains($mixedNativeButtonPriorityRule[1], ','),
    'mixed ordinary and icon native button matches scope source ownership to the ordinary control'
);

$sharedReset = $transform('<style>div,a,button{padding:0}.box{padding-left:24px}</style><div class="box"><a class="cta" href="/go" style="padding:1px;background:#000">Go</a></div>');
$sharedResetCss = $css($sharedReset);
$assert(
    ! str_contains($sharedResetCss, 'padding:0!important')
        && str_contains($sharedResetCss, 'padding-left:24px')
        && 1 === preg_match('/wp-block-button__link\)[^{]*\{[^}]*padding:0[;}]/', $sharedResetCss)
        && str_contains((string) ($sharedReset['serialized_blocks'] ?? ''), 'padding-top:1px;padding-right:1px;padding-bottom:1px;padding-left:1px'),
    'an unconditional shared padding reset reaches the native link without outranking its own inline padding'
);

$dormantAncestorState = $transform('<style>.nav.scrolled .nav-logo{color:#211}.nav.scrolled .nav-logo:hover{color:#a42}</style><main class="nav"><button class="nav-logo" style="padding:1px;background:#eee">Brand</button><p>Copy</p></main>');
$dormantAncestorStateCss = $css($dormantAncestorState);
// The context-free leaf (`.nav-logo`) reaches its control carrier through the
// carrier's role and subject classes rather than a per-element marker.
$assert(1 === preg_match('/\.nav\.scrolled :where\(\.blocks-engine-role-control\.blocks-engine-subject\.blocks-engine-subject-class-[a-f0-9]{12}\)/', $dormantAncestorStateCss) && 2 === substr_count($dormantAncestorStateCss, '> :where(.wp-block-button__link)') && str_contains($dormantAncestorStateCss, ':hover'), 'dormant ancestor-state selectors retain their runtime state while projecting native control leaves');

$order = $transform('<style>a.cta:hover{color:red}a.cta:hover{color:blue}</style><a class="cta" href="/go" style="padding:1px;background:#000">Go</a>');
$orderCss = $css($order);
$assert(strpos($orderCss, 'color:red') < strpos($orderCss, 'color:blue'), 'projected selectors preserve authored rule order for cascade precedence');

$specificity = $transform('<style>a.cta{color:red}.cta{color:blue}p{color:red}*{color:blue}.copy{color:green}</style><a class="cta" href="/go" style="padding:1px;background:#000">Go</a><p class="copy">Paragraph</p>');
$specificityCss = $css($specificity);
$specificityAuthorCss = strstr($specificityCss, "\n\n.blocks-engine-control-", true) ?: $specificityCss;
$assert(str_contains($specificityAuthorCss, ':not(be-t-') && strrpos($specificityAuthorCss, 'color:red') < strrpos($specificityAuthorCss, 'color:blue') && strrpos($specificityAuthorCss, 'color:blue') < strrpos($specificityAuthorCss, 'color:green'), 'type-specificity shims preserve the authored a.cta and p cascade ordering against later class and universal rules');

$layoutMargins = $transform('<style>.container {max-width:60rem;margin:0 auto}.hero-inner {margin-top:52px}.section-head p {margin-bottom:16px}</style><main class="container"><div class="hero-inner"><div class="section-head"><p>Copy</p></div></div></main>');
$layoutMarginCss = $css($layoutMargins);
$assert(
    preg_match('/\.container:not\(\.be-c-[^)]+\)\{margin:0 auto\}/', $layoutMarginCss) === 1
        && preg_match('/\.hero-inner:not\(\.be-c-[^)]+\)\{margin-top:52px\}/', $layoutMarginCss) === 1
        && preg_match('/\.container\s*\{max-width:60rem\}/', $layoutMarginCss) === 1,
    'authored margin carriers outrank later WordPress flow-layout resets without increasing unrelated declaration specificity'
);

$important = $transform('<style>a.cta:hover{padding:1rem!important}.cta:hover{padding:2rem}</style><a class="cta" href="/go" style="padding:1px;background:#000">Go</a>');
$assert(str_contains($css($important), '> :where(.wp-block-button__link):not(be-t-0):hover{padding:1rem!important}') && strpos($css($important), 'padding:1rem!important') < strpos($css($important), 'padding:2rem'), 'projected selectors preserve !important declarations and authored cascade order');

$shared = $transform('<style>.shared{margin:1px}p.shared{color:green}*{color:blue}</style><a class="shared cta" href="/go" style="padding:1px;background:#000">Go</a><button class="shared" style="padding:1px;background:#000">Send</button><p class="shared wp-block-button">Other</p>');
$sharedCss = $css($shared);
// Controls carry their kind's shared role class, so the exclusion arm is one
// constant-size class per kind instead of a per-element enumeration.
$assert(! str_contains($sharedCss, ':not(.wp-block-button)') && str_contains($sharedCss, '.shared:not(:where(.blocks-engine-role-control))') && 1 === substr_count($sharedCss, '{margin:1px}') && str_contains($sharedCss, ':not(be-t-') && str_contains($sharedCss, '*:not(:where('), 'shared selectors exclude only matched control markers without changing specificity or excluding authored wp-block-button classes');

$relations = $transform('<style>p{margin:0}p + a.cta{color:red}p ~ button.cta{color:blue}main > p + a.cta{padding:1rem}</style><main><p>Before</p><a class="cta" href="/go" style="padding:1px;background:#000">Go</a><button class="cta" style="padding:1px;background:#000">Send</button></main>');
$relationCss = $css($relations);
$assert(str_contains($relationCss, ':where(.blocks-engine-source-p-') && 4 === substr_count($relationCss, '> :where(.wp-block-button__link)') && str_contains($relationCss, 'color:blue') && ! str_contains($relationCss, 'p + a.cta'), 'child and sibling source matches project through exact controls while independent p selectors retain provenance');

$base = '<style>.blocks-engine-source-p-deadbeef-0{display:block}p{color:red}</style><p>Collision</p>';
$baseCss = $css($transform($base));
preg_match_all('/blocks-engine-source-p-([a-f0-9]+)-(\d+)/', $baseCss, $matches);
$match = array( end($matches[0]) ?: '', end($matches[1]) ?: '', (int) (end($matches[2]) ?: -1) );
$collision = '<style>.' . ($match[0] ?? 'missing') . '{display:block}p{color:red}</style><p>Collision</p>';
$collisionResult = $transform($collision);
$assert('' !== $match[0] && str_contains($css($collisionResult), 'blocks-engine-source-p-' . $match[1] . '-' . ($match[2] + 1)), 'marker collisions select the deterministic next candidate');

$nested = $transform('<style>@media (min-width:1px){@supports (display:grid){p + a.cta:hover{padding:1rem}}}</style><p>Before</p><a class="cta" href="/go" style="padding:1px;background:#000">Go</a>');
$assert(str_contains($css($nested), '@media') && str_contains($css($nested), '@supports') && str_contains($css($nested), '> :where(.wp-block-button__link):not(be-t-0):hover'), 'nested media and supports rules preserve declarations while projecting selectors');

$rootChildren = $transform('<style>body > *{position:relative;z-index:1}section{color:red}</style><section id="hero"><h1>Hero</h1></section><section id="features"><h2>Features</h2></section>');
$rootChildrenMarkup = (string) ($rootChildren['serialized_blocks'] ?? '');
$rootChildrenCss = $css($rootChildren);
preg_match_all('/blocks-engine-root-child-[a-f0-9]+-\d+/', $rootChildrenMarkup . "\n" . $rootChildrenCss, $rootChildMarkers);
$assert(2 === count(array_unique($rootChildMarkers[0] ?? array())) && str_contains($rootChildrenCss, ':where(.blocks-engine-root-child-') && str_contains($rootChildrenCss, 'section{color:red}') && 'pass' === ($rootChildren['source_reports']['wp_block_validity']['status'] ?? ''), 'root-child selectors project through isolated markers without rewriting unrelated selectors for the same elements');

$documentRoot = $transform('<style>body{font-family:Lora,Georgia,serif;color:#123;font-size:17px;line-height:1.65;background:url(texture.png);padding:24px}@media (max-width:600px){body{font-size:15px}}</style><main><p>Document typography</p></main>');
$documentRootCss = $css($documentRoot);
$documentRootEditorRule = '';
if ( preg_match('/:root body\.editor-styles-wrapper\{([^}]*)\}/', $documentRootCss, $documentRootEditorMatch) ) {
    $documentRootEditorRule = $documentRootEditorMatch[1];
}
$assert(
    str_contains($documentRootCss, 'body{font-family:Lora,Georgia,serif;color:#123;font-size:17px;line-height:1.65;background:url(texture.png);padding:24px}:root body.editor-styles-wrapper{font-family:Lora,Georgia,serif;color:#123;font-size:17px;line-height:1.65}')
        && ! str_contains($documentRootEditorRule, 'background')
        && ! str_contains($documentRootEditorRule, 'padding')
        && str_contains($documentRootCss, '@media (max-width:600px){body{font-size:15px}:root body.editor-styles-wrapper{font-size:15px}}'),
    'inherited document presentation targets the Gutenberg canvas root without duplicating body paint, geometry, assets, or responsive rules'
);

$rootShells = $transform('<style>body > *{position:relative;z-index:1}</style><header><p>Header</p></header><main><p>Body</p></main><footer><p>Footer</p></footer>');
$rootShellCss = $css($rootShells);
$assert(!str_contains($rootShellCss, 'header.wp-block-template-part') && !str_contains($rootShellCss, ':has(> header)') && str_contains($rootShellCss, ':root .editor-styles-wrapper :where(.wp-block-template-part) > header') && str_contains($rootShellCss, ':root .editor-styles-wrapper :where(.wp-block-template-part) > footer') && 6 === substr_count($rootShellCss, ':where(.blocks-engine-root-child-') && str_contains($rootShellCss, ':root .editor-styles-wrapper :where(.blocks-engine-root-child-'), 'root-child selectors keep their projection on shell landmark groups, reach them through the editor transport wrapper, and retain isolated marker identities');

$nonTerminalFooterGrid = $transform('<style>body{display:grid;grid-template-columns:20px 1fr 20px;grid-template-rows:10px 20px 30px}body > footer{grid-column:2 / 3;grid-row:2 / 3}</style><header>Header</header><main>Body</main><footer>Footer</footer>');
$nonTerminalFooterGridCss = $css($nonTerminalFooterGrid);
$assert(str_contains($nonTerminalFooterGridCss, ':root .editor-styles-wrapper :where(.wp-block-template-part) > footer') && str_contains($nonTerminalFooterGridCss, ':where(.blocks-engine-root-child-') && str_contains($nonTerminalFooterGridCss, 'grid-column:2 / 3;grid-row:2 / 3'), 'authored non-terminal, non-full-width footer grid placement projects unchanged onto the footer landmark group');

$attributes = $transform('<style>[data-cta]:focus{color:red}[aria-label]{padding:1rem}[data-kind^="primary"]{margin:1rem}#cta-id.cta{border-width:1px}</style><a id="cta-id" class="cta" data-cta aria-label="Start" data-kind="primary-action" href="/go" style="padding:1px;background:#000">Go</a>');
$attributeCss = $css($attributes);
$attributeBlock = $attributes['blocks'][0] ?? array();
$assert('custom/accessible-link' === ($attributeBlock['blockName'] ?? '') && 'Start' === ($attributeBlock['attrs']['accessibleLabel'] ?? '') && 'Go' === ($attributeBlock['attrs']['content'] ?? '') && 'button' !== ($attributeBlock['attrs']['sourceAttributes']['role'] ?? '') && '' === ($attributeBlock['attrs']['sourceAttributes']['data-cta'] ?? null) && 'primary-action' === ($attributeBlock['attrs']['sourceAttributes']['data-kind'] ?? '') && array() === ($attributes['fallbacks'] ?? array()), 'a materially different anchor accessible name becomes a typed editable link that retains selector attributes rather than an invalid native button or HTML fallback');

$attributeProjection = $transform('<style>.form-shell{display:flex}.form-shell [data-role="label"]{flex-grow:1}.animated:not([data-state="settled"]){animation:fade 1s backwards paused}</style><div class="form-shell"><div data-role="label">Label</div></div><div class="animated" data-state="settled">Visible</div>');
$attributeProjectionMarkup = (string) ($attributeProjection['serialized_blocks'] ?? '');
$attributeProjectionCss = $css($attributeProjection);
preg_match_all('/blocks-engine-attribute-[a-f0-9]+-\d+/', $attributeProjectionMarkup, $attributeMarkers);
preg_match('/blocks-engine-attribute-state-[a-f0-9]+-\d+/', $attributeProjectionMarkup, $attributeStateMarker);
$assert(
    array() !== ($attributeMarkers[0] ?? array())
    && str_contains($attributeProjectionCss, ':where(.blocks-engine-attribute-')
    && str_contains($attributeProjectionCss, 'flex-grow:1')
    && isset($attributeStateMarker[0])
    && str_contains($attributeProjectionCss, ':not(.' . $attributeStateMarker[0] . ')')
    && ! str_contains($attributeProjectionMarkup, 'data-role=')
    && ! str_contains($attributeProjectionMarkup, 'data-state=')
    && 'pass' === ($attributeProjection['source_reports']['wp_block_validity']['status'] ?? ''),
    'rightmost data-attribute flex-grow and settled negated state selectors project through valid synthetic markers without source attributes'
);

$scopedAttributePredicates = $transform('<style>.a .item[data-state="on"]{display:grid;--tone:red}.b .item[data-state="on"]{display:grid;--tone:blue}</style><section class="a"><div class="item" data-state="on"><p>First</p></div></section><section class="b"><div class="item" data-state="on"><p>Second</p></div></section>');
$scopedAttributeMarkup = (string) ($scopedAttributePredicates['serialized_blocks'] ?? '');
$scopedAttributeCss = $css($scopedAttributePredicates);
preg_match_all('/blocks-engine-attribute-[a-f0-9]+-\d+/', $scopedAttributeMarkup, $scopedAttributeMarkers);
$scopedMarkers = array_values(array_unique($scopedAttributeMarkers[0] ?? array()));
$assert(
    2 === count($scopedMarkers)
        && str_contains($scopedAttributeCss, ':where(.' . $scopedMarkers[0] . '.item)')
        && str_contains($scopedAttributeCss, ':where(.' . $scopedMarkers[1] . '.item)')
        && str_contains($scopedAttributeCss, '--tone:red')
        && str_contains($scopedAttributeCss, '--tone:blue')
        && 'pass' === ($scopedAttributePredicates['source_reports']['wp_block_validity']['status'] ?? ''),
    'attribute projection markers identify full source predicates so identical local attributes in different ancestor scopes keep distinct cascade bindings'
);

$emptyFunctionalGrid = $transform('<section style="display:flex;flex-direction:column;min-height:297px;padding-top:242px"><div class="content-wrapper" style="display:flex;flex-direction:column;padding:29.7px 0"><div data-runtime-grid-container="1"><style>.neutral-fluid-grid{display:grid;grid-template-rows:repeat(2,minmax(36px,auto))}</style><div class="neutral-fluid-grid"></div></div></div></section>');
$emptyFunctionalGridMarkup = (string) ($emptyFunctionalGrid['serialized_blocks'] ?? '');
$emptyFunctionalGridCss = $css($emptyFunctionalGrid);
$assert(
    str_contains($emptyFunctionalGridMarkup, 'neutral-fluid-grid blocks-engine-empty-visual-group')
        && str_contains($emptyFunctionalGridCss, '.neutral-fluid-grid{display:grid;grid-template-rows:repeat(2,minmax(36px,auto))}')
        && 'pass' === ($emptyFunctionalGrid['source_reports']['wp_block_validity']['status'] ?? ''),
    'empty nested grid tracks stay represented beneath a source-owned visual wrapper'
);

$functionalAttributeProjection = $transform('<style>@media (min-width:700px){:is(#neutral-specificity,[data-runtime-clearance="1"]){display:grid;padding-top:242px!important}}@media (max-width:699px){:is(#neutral-specificity,[data-runtime-clearance="1"]){padding-top:36px!important}}</style><section data-runtime-clearance="1"><p>Clearance owner</p></section><section><p>Unaffected sibling</p></section>');
$functionalAttributeMarkup = (string) ($functionalAttributeProjection['serialized_blocks'] ?? '');
$functionalAttributeCss = $css($functionalAttributeProjection);
preg_match_all('/blocks-engine-attribute-[a-f0-9]+-\d+/', $functionalAttributeMarkup, $functionalAttributeMarkers);
$functionalAttributeMarkers = array_values(array_unique($functionalAttributeMarkers[0] ?? array()));
$assert(
    1 === count($functionalAttributeMarkers)
        && ! str_contains($functionalAttributeMarkup, 'data-runtime-clearance=')
        && str_contains($functionalAttributeCss, ':where(.' . $functionalAttributeMarkers[0] . ')')
        && str_contains($functionalAttributeCss, 'padding-top:242px!important')
        && str_contains($functionalAttributeCss, 'padding-top:36px!important')
        && str_contains($functionalAttributeCss, 'be-i-')
        && 'pass' === ($functionalAttributeProjection['source_reports']['wp_block_validity']['status'] ?? ''),
    'functional :is() data-attribute predicates project onto only the matching block with preserved specificity and responsive declarations'
);

$functionalAttributeState = $transform('<style>@media(prefers-reduced-motion:no-preference){:is(#hero :where(.artwork),[id^="artwork-"]):not([data-motion-enter="done"]){opacity:0;animation:reveal 1s backwards}}</style><main id="hero"><div class="artwork" data-motion-enter="done">Visible</div></main>');
$functionalAttributeStateMarkup = (string) ($functionalAttributeState['serialized_blocks'] ?? '');
$functionalAttributeStateCss = $css($functionalAttributeState);
preg_match('/blocks-engine-attribute-state-[a-f0-9]+-\d+/', $functionalAttributeStateMarkup, $functionalAttributeStateMarker);
$assert(
    isset($functionalAttributeStateMarker[0])
    && str_contains($functionalAttributeStateCss, ':not(.' . $functionalAttributeStateMarker[0] . ')')
    && ! str_contains($functionalAttributeStateCss, 'data-motion-enter'),
    'negated captured state projects through markers even when a functional selector list is outside the conservative matcher subset'
);

$scopedAttributeState = $transform('<style>.first:not([data-state="done"]){animation:first 1s}.second:not([data-state="done"]){animation:second 1s}</style><div class="first" data-state="done">First</div><div class="second" data-state="done">Second</div><div data-state="done">Unrelated</div>');
$scopedAttributeStateMarkup = (string) ($scopedAttributeState['serialized_blocks'] ?? '');
preg_match('/class="[^"]*first[^"]*"/', $scopedAttributeStateMarkup, $firstStateClass);
preg_match('/class="[^"]*second[^"]*"/', $scopedAttributeStateMarkup, $secondStateClass);
$unrelatedStateClass = (string) ($scopedAttributeState['blocks'][2]['attrs']['className'] ?? '');
$assert(
    1 === preg_match_all('/blocks-engine-attribute-state-[a-f0-9]+-\d+/', $firstStateClass[0] ?? '')
        && 1 === preg_match_all('/blocks-engine-attribute-state-[a-f0-9]+-\d+/', $secondStateClass[0] ?? '')
        && ! str_contains($unrelatedStateClass, 'blocks-engine-attribute-state-'),
    'negated state markers attach only to the settled targets of their owning selectors'
);

$descendantAttributeState = $transform('<style>.media-frame:not([data-ratio="original"]) .media-image{position:absolute}</style><div class="media-frame" data-ratio="original"><div class="media-image"><img src="frame.jpg" alt="Frame"></div></div>');
$descendantAttributeStateMarkup = (string) ($descendantAttributeState['serialized_blocks'] ?? '');
$descendantAttributeStateCss = $css($descendantAttributeState);
preg_match('/class="([^"]*media-frame[^"]*)"/', $descendantAttributeStateMarkup, $mediaFrameClass);
preg_match('/blocks-engine-attribute-state-[a-f0-9]+-\d+/', $mediaFrameClass[1] ?? '', $mediaFrameStateMarker);
$assert(
    isset($mediaFrameStateMarker[0])
        && str_contains($descendantAttributeStateCss, '.media-frame:not(.' . $mediaFrameStateMarker[0] . ') .media-image{position:absolute}')
        && ! str_contains($descendantAttributeStateMarkup, 'data-ratio=')
        && 'pass' === ($descendantAttributeState['source_reports']['wp_block_validity']['status'] ?? ''),
    'a negated data-state marker on an ancestor is attached to that attribute owner instead of the rightmost matched descendant'
);

$sourceCardGrid = $transform('<style>.user-items-list-item-container:not([data-num-columns="1"]) .list-item{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}@media(min-width:768px){.user-items-list-item-container:not([data-num-columns="1"]) .list-item{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(min-width:1100px){.user-items-list-item-container:not([data-num-columns="1"]) .list-item{grid-template-columns:repeat(4,minmax(0,1fr))}}.list-item-media-inner:not([data-aspect-ratio="original"]) .list-image{position:absolute}</style><ul class="user-items-list-item-container user-items-list-simple" data-num-columns="4"><li class="list-item"><div class="list-item-media"><div class="list-item-media-inner" data-aspect-ratio="original"><img class="list-image" src="service.png" alt="Service"></div></div><div class="list-item-content"><h2>Service</h2><p>Details</p></div></li></ul>');
$sourceCardMarkup = (string) ($sourceCardGrid['serialized_blocks'] ?? '');
$sourceCardCss = $css($sourceCardGrid);
$assert(
    ! str_contains($sourceCardMarkup, 'data-num-columns=')
        && str_contains($sourceCardMarkup, 'blocks-engine-attribute-state-')
        && str_contains($sourceCardCss, ':not(.blocks-engine-attribute-state-')
        && ! str_contains($sourceCardCss, '.user-items-list-item-container:not([data-num-columns="1"])')
        && str_contains($sourceCardCss, 'grid-template-columns:repeat(3,minmax(0,1fr))')
        && str_contains($sourceCardCss, 'grid-template-columns:repeat(4,minmax(0,1fr))')
        && str_contains($sourceCardCss, '@media(min-width:768px)')
        && str_contains($sourceCardCss, '@media(min-width:1100px)')
        && 'pass' === ($sourceCardGrid['source_reports']['wp_block_validity']['status'] ?? ''),
    'source-shaped card grids retain negated data-column truth across responsive rules and image-wrapper selector identity in valid emitted blocks'
);

$zeroWidthControl = $transform('<style>.skip{position:absolute;left:50%;width:0;height:0;padding:0 24px}</style><button class="skip">Skip</button>');
$zeroWidthControlCss = $css($zeroWidthControl);
$assert(str_contains($zeroWidthControlCss, ':where(.wp-block-buttons){position:absolute;left:50%;width:0;height:0}') && str_contains($zeroWidthControlCss, '> :where(.wp-block-button__link):not(be-t-0){padding:0 24px}'), 'control dimensions and positioning stay on the native wrapper while inner paint remains on the button link');

$heroLayers = $transform('<style>.hero{position:relative;min-height:46rem}.hero-image,.hero-overlay{position:absolute;inset:0}.hero-copy{position:relative}</style><section class="hero"><img class="hero-image" src="hero.jpg" alt="Hero"><div class="hero-overlay"></div><div class="hero-copy"><h1>Visible hero copy</h1></div></section>');
$heroLayersCss = $css($heroLayers);
$assert(
    str_contains($heroLayersCss, ':root .editor-styles-wrapper :is(.hero-image,.hero-overlay){position:absolute}')
        && ! str_contains($heroLayersCss, 'block-editor-block-list__block:has(> .hero-image)')
        && str_contains($heroLayersCss, ':root .editor-styles-wrapper .hero-copy{position:relative}'),
    'editor canvas keeps authored absolute layers above Core block-root positioning without collapsing their source parent'
);
$stickyHeader = $transform('<style>.site-header{position:fixed;top:0;left:0;right:0;z-index:50}.hero-image,.hero-overlay{position:absolute;inset:0}</style><header class="site-header">Brand</header><section class="hero"><img class="hero-image" src="hero.jpg" alt="Hero"><div class="hero-overlay"></div></section>');
$stickyHeaderCss = $css($stickyHeader);
$assert(
    ! str_contains($stickyHeaderCss, ':root .editor-styles-wrapper .site-header{position:fixed')
        && str_contains($stickyHeaderCss, ':root .editor-styles-wrapper :is(.hero-image,.hero-overlay){position:absolute}'),
    'editor canvas does not re-force position:fixed site chrome over the document while absolute hero layers still outrank Core positioning through the shared editor scope prefix'
);

$wrapper = $transform('<style>.wrap a.cta:hover{padding:1rem}.wrap a.cta:focus{color:red}</style><div class="wrap" role="button"><a class="cta" href="/go">Go</a></div>');
$wrapperCss = $css($wrapper);
$wrapperButton = $wrapper['blocks'][0]['innerBlocks'][0] ?? array();
$assert('core/button' === ($wrapperButton['blockName'] ?? '') && str_contains((string) ($wrapperButton['attrs']['className'] ?? ''), 'blocks-engine-control-') && 2 === substr_count($wrapperCss, '> :where(.wp-block-button__link)') && str_contains($wrapperCss, ':hover') && str_contains($wrapperCss, ':focus') && 'pass' === ($wrapper['source_reports']['wp_block_validity']['status'] ?? ''), 'wrapper-driven role=button promotion retains logical anchor selectors, presentation wrapper attributes, and valid blocks');

$nestedControl = $transform('<style>.action-shell{display:inline-flex;align-items:center;gap:8px;margin-top:1rem;padding:12px 20px;min-width:14rem;border:2px solid #123456;border-radius:999px;background:#123456;color:#fff;font-weight:700}.action-shell:hover{background:#234567}.action-shell:focus{outline:2px solid #fff}</style><div class="action-shell" role="button"><a href="/go"><span>Go now</span></a></div>');
$nestedControlMarkup = (string) ($nestedControl['serialized_blocks'] ?? '');
$nestedControlCss = $css($nestedControl);
$assert(! str_contains($nestedControlMarkup, '<a href="/go"><a') && str_contains($nestedControlCss, 'margin-top:1rem') && str_contains($nestedControlCss, '.action-shell{display:inline-flex;align-items:center;gap:8px;padding:12px 20px;min-width:14rem;border:2px solid #123456;border-radius:999px;background:#123456;color:#fff;font-weight:700}') && str_contains($nestedControlCss, '.action-shell:hover{background:#234567}') && str_contains($nestedControlCss, '.action-shell:focus{outline:2px solid #fff}') && 'pass' === ($nestedControl['source_reports']['wp_block_validity']['status'] ?? ''), 'nested button wrappers retain authored layout and states while the carrier preserves external margin');

$layoutOnlyControl = $transform('<style>.layout-action{display:inline-flex;align-items:center;gap:8px;margin-top:1rem}</style><div class="layout-action" role="button"><a href="/go">Go now</a></div>');
$layoutOnlyCss = $css($layoutOnlyControl);
$assert(str_contains((string) ($layoutOnlyControl['serialized_blocks'] ?? ''), '<div class="wp-block-buttons" style="margin-top:1rem"') && str_contains($layoutOnlyCss, '.layout-action{display:inline-flex;align-items:center;gap:8px}') && ! str_contains($layoutOnlyCss, '> :where(.wp-block-button__link)'), 'layout-only source control rules remain on the canonical wrapper while external margin uses native spacing');

$directControl = $transform('<style>.control-cluster{display:flex;gap:8px}.action-control{display:inline-flex;align-items:center;gap:8px;padding:12px 20px;min-width:14rem;border:2px solid #123456;border-radius:999px;background:#123456;color:#fff;font-weight:700}.action-control:hover{background:#234567}.action-control:focus{outline:2px solid #fff}</style><div class="control-cluster"><a class="action-control" href="/go">Go now</a></div>');
$directControlMarkup = (string) ($directControl['serialized_blocks'] ?? '');
$directControlCss = $css($directControl);
preg_match('/(blocks-engine-control-[a-f0-9]+-\d+)/', $directControlMarkup, $directControlMarker);
$assert(str_contains($directControlMarkup, 'control-cluster') && str_contains($directControlMarkup, 'href="/go"') && ! str_contains($directControlMarkup, 'wp-block-blocks-engine-author-layout'), 'direct source controls retain native link content without a companion block');

$navCta = $transform('<style>a.btn.btn-primary.nav-cta{display:inline-flex;align-items:center;gap:8px;font-family:monospace;font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;padding:9px 20px;border-radius:6px;background:#e8a020;color:#050d1a}.nav-cta:hover{background:#f0ac22}.nav-cta:focus{outline:2px solid #fff}</style><main><a class="btn btn-primary nav-cta" href="#cta">Get Early Access</a></main>');
$navCtaMarkup = (string) ($navCta['serialized_blocks'] ?? '');
$navCtaCss = $css($navCta);
$assert(str_contains($navCtaMarkup, 'blocks-engine-control-') && str_contains($navCtaCss, '> :where(.wp-block-button__link):not(be-t-0){display:inline-flex') && str_contains($navCtaCss, 'font-family:monospace') && str_contains($navCtaCss, 'padding:9px 20px') && str_contains($navCtaCss, 'background:#e8a020') && str_contains($navCtaCss, ':hover{background:#f0ac22}') && str_contains($navCtaCss, ':focus{outline:2px solid #fff}') && 'pass' === ($navCta['source_reports']['wp_block_validity']['status'] ?? ''), 'class-bearing source anchors project compound, typography, paint, and pseudo-state selectors onto valid core/button links');

$nestedLabelButton = $transform('<style>.contact{display:inline-flex;padding:9px 20px;border-radius:999px;background:#001b2e;color:#000}.contact-label{background-color:transparent;color:#eeffff;font:400 15.75px/1 helvetica}</style><a class="contact" href="#contact"><span class="contact-label">Contacts</span></a>');
$nestedLabelButtonCss = $css($nestedLabelButton);
$nestedLabelButtonMarkup = (string) ($nestedLabelButton['serialized_blocks'] ?? '');
$assert(str_contains($nestedLabelButtonMarkup, '<mark ') && str_contains($nestedLabelButtonMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($nestedLabelButtonCss, ':where(.blocks-engine-role-richtext.blocks-engine-subject.blocks-engine-subject-class-') && str_contains($nestedLabelButtonCss, 'background-color:transparent') && ! str_contains($nestedLabelButtonCss, '> :where(.wp-block-button__link):not(be-t-0){background-color:transparent') && ! str_contains($nestedLabelButtonCss, 'color:#000!important') && 'pass' === ($nestedLabelButton['source_reports']['wp_block_validity']['status'] ?? ''), 'button label typography and paint stay on its RichText carrier instead of repainting the native control');

$controlMargin = $transform('<style>.nav-cta{margin-left:24px;font-family:monospace}</style><main><a class="nav-cta" href="#cta" style="display:inline-flex;padding:9px 20px;background:#e8a020">Get Early Access</a></main>');
$controlMarginCss = $css($controlMargin);
$controlMarginOuterClass = (string) ($controlMargin['blocks'][0]['attrs']['className'] ?? '');
$assert(! isset($controlMargin['blocks'][0]['attrs']['style']['spacing']['margin']['left']) && str_contains($controlMarginOuterClass, 'blocks-engine-control-') && str_contains($controlMarginCss, '> :where(.wp-block-button__link):not(be-t-0){font-family:monospace}') && str_contains($controlMarginCss, 'margin-left:24px') && ! str_contains($controlMarginCss, '> :where(.wp-block-button__link):not(be-t-0){margin-left:24px'), 'control margins use the carrier while typography remains on its link');

$textLockupLogo = $transform('<style>.brand{font-size:19.2px;font-weight:400;letter-spacing:.02em;text-transform:uppercase;text-decoration:none;line-height:1;display:inline-flex;align-items:center;gap:.5rem;white-space:nowrap}.brand .mark{display:inline-grid;place-items:center;width:1.9em;height:1.9em;border-radius:50%;background:#f15a36;color:#fff;font-size:.72em;letter-spacing:.02em}.brand .word span{color:#f8d849}</style><a class="brand" href="#hero"><span class="mark">SC</span><span class="word">SUPER<span>COACHING</span></span></a>');
$textLockupLogoMarkup = (string) ($textLockupLogo['serialized_blocks'] ?? '');
$textLockupLogoBlock = $textLockupLogo['blocks'][0] ?? array();
$assert(
    'core/paragraph' === ($textLockupLogoBlock['blockName'] ?? '')
    && ! str_contains($textLockupLogoMarkup, '<!-- wp:buttons')
    && ! str_contains($textLockupLogoMarkup, '<!-- wp:button')
    && str_contains($textLockupLogoMarkup, '<a class="brand" href="#hero">')
    && str_contains($textLockupLogoMarkup, 'SC')
    && str_contains($textLockupLogoMarkup, 'SUPER')
    && str_contains($textLockupLogoMarkup, 'COACHING')
    && str_contains($textLockupLogoMarkup, 'display:inline-grid')
    && str_contains($textLockupLogoMarkup, 'width:1.9em')
    && str_contains($textLockupLogoMarkup, 'height:1.9em')
    && str_contains($textLockupLogoMarkup, 'border-radius:50%')
    && str_contains($textLockupLogoMarkup, 'background:#f15a36')
    && str_contains($textLockupLogoMarkup, 'color:#fff')
    && str_contains($textLockupLogoMarkup, 'color:#f8d849')
    // The link keeps `.brand`, so its own rule sets its type; the host
    // paragraph does not restate it a second time.
    && ! isset($textLockupLogoBlock['attrs']['style']['typography']['fontSize'])
    && ! isset($textLockupLogoBlock['attrs']['style']['typography']['fontWeight'])
    && ! str_contains((string) ($textLockupLogoBlock['attrs']['className'] ?? ''), 'brand')
    && 'pass' === ($textLockupLogo['source_reports']['wp_block_validity']['status'] ?? ''),
    'classed-span text lockups use paragraphs and preserve the partial RichText-safe styling bound',
    $textLockupLogoMarkup
);

$decorativeMarkLogo = $transform('<style>.brand{display:inline-flex;align-items:center;gap:.7rem;font-size:.94rem;font-weight:750}.brand-mark{display:grid;place-items:center;width:30px;height:30px;border-radius:7px;background:#c9f27b}</style><a class="brand" href="#top" aria-label="Architecture home"><span class="brand-mark" aria-hidden="true">S</span><span>Architecture</span></a>');
$decorativeMarkLogoMarkup = (string) ($decorativeMarkLogo['serialized_blocks'] ?? '');
$decorativeMarkLogoCss = $css($decorativeMarkLogo);
$assert(
    'core/paragraph' === ($decorativeMarkLogo['blocks'][0]['blockName'] ?? '')
        && 1 === preg_match('/<span class="brand-mark[ "][^>]*aria-hidden="true"/', $decorativeMarkLogoMarkup)
        && ! str_contains($decorativeMarkLogoMarkup, 'wp-element-button')
        && ! str_contains($decorativeMarkLogoCss, 'border-radius:0 !important')
        && 'pass' === ($decorativeMarkLogo['source_reports']['wp_block_validity']['status'] ?? ''),
    'logo anchors with direct decorative marks retain a non-button link',
    $decorativeMarkLogoMarkup
);

// Structured media/text links retain their descendants, even when discovery
// predicted independent semantic blocks or inline-layout carriers for them.
$structuredBrand = $transform(
    '<style>#scope .brand{display:inline-flex;gap:12px}'
    . '#scope .logo{width:clamp(88px,23vw,104px);height:104px}'
    . '#scope .title{display:block;font-size:clamp(24px,3vw,38px)}'
    . '@media (width>=1024px){#scope .logo{width:72px;height:72px}#scope .title{font-size:38px}}</style>'
    . '<header id="scope"><a class="brand" href="/"><span class="logo"><img src="mark.png" width="602" height="602"></span>'
    . '<span class="identity"><span class="wordmark"><span class="title">Studio</span><span class="baseline">Notes</span></span></span></a></header>'
);
$structuredBrandDom = new DOMDocument();
$structuredBrandDom->loadHTML('<!doctype html><body>' . $structuredBrand['serialized_blocks'] . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
$structuredBrandRules = array();
$structuredBrandCss = implode("\n", array_column(array_filter($structuredBrand['assets'] ?? array(), static fn (array $asset): bool => 'author-css' === ($asset['source'] ?? '')), 'content'));
(new CssStylesheetTransformer())->visitStyleRules($structuredBrandCss, static function (string $selector, string $body, array $conditions) use (&$structuredBrandRules, $structuredBrandDom, $assert): void {
    $target = str_contains($body, 'display:inline-flex') ? 'a' : (str_contains($body, 'font-size:') ? '.title' : '.logo');
    $matches = false;
    foreach ( CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm ) {
        foreach ( $structuredBrandDom->getElementsByTagName('*') as $element ) {
            if ( (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($target))['matches'] ?? false)
                && (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($arm))['matches'] ?? false) ) {
                $matches = true;
            }
        }
    }
    $structuredBrandRules[] = array('body' => $body, 'conditions' => $conditions);
    $assert($matches, 'structured link author rule reaches its emitted source element: ' . $selector);
});
$assert(5 === count($structuredBrandRules) && 2 === count(array_filter($structuredBrandRules, static fn (array $rule): bool => array('@media (width>=1024px)') === $rule['conditions'])), 'structured link retains all base rules and both media overrides');
$assert(str_contains($structuredBrand['serialized_blocks'], '<img src="mark.png" width="602" height="602">'), 'structured link retains intrinsic image dimensions while author sizing remains addressable');

$nestedDecorativeMarkLogo = $transform('<a class="brand" href="#top"><span class="word">Architecture<span class="spark" aria-hidden="true">*</span></span></a>');
$assert(
    'core/paragraph' === ($nestedDecorativeMarkLogo['blocks'][0]['blockName'] ?? ''),
    'nested decorative text does not make a visible text lockup structured button chrome',
    (string) ($nestedDecorativeMarkLogo['serialized_blocks'] ?? '')
);

// Header lockups become synthetic paragraphs. Their inner anchor must retain
// only source-proven winners; otherwise flex semantics sit on the generated
// paragraph while the inner anchor loses them.
$headerLockup = $transform(
    '<style>header{color:#fff}a{color:inherit}'
        . '.brand.lockup{display:inline-flex;align-items:center;gap:.5rem}.brand{column-gap:9rem}'
        . '.brand .mark{display:inline-grid;place-items:center;box-shadow:0 0 0 2px #fff}'
        . '.mark{place-items:end;box-shadow:none}</style>'
        . '<header><a class="brand lockup" href="/"><span class="mark">SC</span><span>SUPER</span></a></header>'
);
$headerLockupMarkup = (string) ($headerLockup['serialized_blocks'] ?? '');
$headerLockupCss = $css($headerLockup);
preg_match('/blocks-engine-synthetic-header-anchor-[a-f0-9]+/', $headerLockupMarkup, $headerAnchorMarker);
$headerAnchorClass = $headerAnchorMarker[0] ?? '';
$headerAnchorRule = '';
if ( '' !== $headerAnchorClass && preg_match('/p\.' . preg_quote($headerAnchorClass, '/') . '>a\{([^}]*)\}/', $headerLockupCss, $headerAnchorRuleMatch) ) {
    $headerAnchorRule = $headerAnchorRuleMatch[1];
}
$assert(
    '' !== $headerAnchorClass
        && str_contains($headerAnchorRule, 'color:inherit')
        && str_contains($headerLockupCss, 'p.' . $headerAnchorClass . ':not(.has-text-color){color:inherit!important}')
        && str_contains($headerAnchorRule, 'display:inline-flex')
        && str_contains($headerAnchorRule, 'align-items:center')
        && str_contains($headerAnchorRule, 'row-gap:.5rem')
        && str_contains($headerAnchorRule, 'column-gap:.5rem'),
    'header synthetic anchor paragraph passes on the header colour; its anchor inherits it and carries authored layout winners'
);
preg_match('/--blocks-engine-richtext-marker:([^;" ]+)/', $headerLockupMarkup, $headerRichTextMarker);
$headerRichTextRule = '';
if ( isset($headerRichTextMarker[1])
    && preg_match(
        '/mark\[style\*="--blocks-engine-richtext-marker:' . preg_quote($headerRichTextMarker[1], '/') . ';"\],mark\[style\$="--blocks-engine-richtext-marker:' . preg_quote($headerRichTextMarker[1], '/') . '"\],\[data-blocks-engine-richtext-marker="' . preg_quote($headerRichTextMarker[1], '/') . '"\]\{([^}]*)\}/',
        $headerLockupCss,
        $headerRichTextRuleMatch
    )
) {
    $headerRichTextRule = $headerRichTextRuleMatch[1];
}
$assert(
    str_contains($headerRichTextRule, 'place-items:center')
        && str_contains($headerRichTextRule, 'box-shadow:0 0 0 2px #fff')
        && ! str_contains($headerRichTextRule, 'place-items:end')
        && ! str_contains($headerRichTextRule, 'box-shadow:none'),
    'header RichText marker carries specificity winners for place-items and box-shadow'
);

$uncoloredHeaderLockup = $transform(
    '<style>.brand{display:inline-flex;align-items:center;gap:8px}</style>'
        . '<header><a class="brand" href="/"><span>Brand</span></a></header>'
);
$uncoloredHeaderCss = $css($uncoloredHeaderLockup);
preg_match('/p\.(blocks-engine-synthetic-header-anchor-[a-f0-9]+)>a\{([^}]*)\}/', $uncoloredHeaderCss, $uncoloredHeaderRule);
$assert(
    isset($uncoloredHeaderRule[2])
        && ! str_contains((string) $uncoloredHeaderRule[2], 'color:inherit'),
    'synthetic header anchor stays uncoloured when source does not state inherit'
);

$inheritedHeaderTypography = $transform(
    '<style>.label{font-family:Georgia;font-size:18px;font-style:italic;letter-spacing:.05em;line-height:1.4;text-transform:uppercase;white-space:nowrap}.brand{display:inline-flex}</style>'
        . '<header><div class="label"><a class="brand" href="/">Brand</a></div></header>'
);
$inheritedHeaderTypographyMarkup = (string) ($inheritedHeaderTypography['serialized_blocks'] ?? '');
$inheritedHeaderTypographyCss = $css($inheritedHeaderTypography);
preg_match('/p\.(blocks-engine-synthetic-header-anchor-[a-f0-9]+)>a\{([^}]*)\}/', $inheritedHeaderTypographyCss, $inheritedHeaderTypographyRule);
$inheritedHeaderTypographyCarrier = (string) ($inheritedHeaderTypographyRule[2] ?? '');
$assert(
    str_contains($inheritedHeaderTypographyMarkup, 'wp-block-group label')
        && str_contains($inheritedHeaderTypographyCss, '.label{font-family:Georgia;font-size:18px')
        && str_contains($inheritedHeaderTypographyCarrier, 'display:inline-flex')
        && ! preg_match('/(?:font-family|font-size|font-style|letter-spacing|line-height|text-transform|white-space):/', $inheritedHeaderTypographyCarrier),
    'header anchor carrier leaves typography to the reconstructed ancestor chain while retaining non-inherited layout'
);

$mediaLogo = $transform('<a id="brand" href="/"><picture><img src="logo.png" alt=""></picture><span>Brand</span></a>');
$mediaLogoMarkup = (string) ($mediaLogo['serialized_blocks'] ?? '');
$assert(
    'core/group' === ($mediaLogo['blocks'][0]['blockName'] ?? '')
    && 'core/image' === ($mediaLogo['blocks'][0]['innerBlocks'][0]['blockName'] ?? '')
    && str_contains($mediaLogoMarkup, 'anchor":"brand"')
    && str_contains($mediaLogoMarkup, '<a href="/"><img src="logo.png" alt=""/></a>')
    && str_contains($mediaLogoMarkup, '<a href="/"><span>Brand</span></a>')
    && ! str_contains($mediaLogoMarkup, '<picture>'),
    'ID-signaled picture logos lower to a link-wrapper row group with a linked image and linked label',
    $mediaLogoMarkup
);

$buttonRichTextMarker = $transform('<style>.brand-control{display:inline-flex;padding:8px 12px;background:#173e30;color:#f8fff9}.brand-mark{display:grid;place-items:center;width:30px;height:30px;border-radius:7px;background:#c9f27b;color:#17231d}</style><a class="brand-control" href="/"><span class="brand-mark">S</span><span>Static Site Importer</span></a>');
$buttonRichTextMarkerMarkup = (string) ($buttonRichTextMarker['serialized_blocks'] ?? '');
$buttonRichTextMarkerCss = $css($buttonRichTextMarker);
preg_match('/data-blocks-engine-richtext-marker="([^"]+)"/', $buttonRichTextMarkerMarkup, $buttonRichTextMarkerMatch);
$buttonRichTextMarkerValue = $buttonRichTextMarkerMatch[1] ?? '';
$assert(str_contains($buttonRichTextMarkerMarkup, '<!-- wp:button') && '' !== $buttonRichTextMarkerValue && 1 === preg_match('/<span class="brand-mark blocks-engine-role-richtext blocks-engine-subject [^"]*" data-blocks-engine-richtext-marker="' . preg_quote($buttonRichTextMarkerValue, '/') . '"/', $buttonRichTextMarkerMarkup) && str_contains($buttonRichTextMarkerCss, ':where(.blocks-engine-role-richtext.blocks-engine-subject.blocks-engine-subject-class-') && ! str_contains($buttonRichTextMarkerCss, $buttonRichTextMarkerValue) && str_contains($buttonRichTextMarkerCss, 'display:grid;place-items:center;width:30px;height:30px') && ! str_contains($buttonRichTextMarkerMarkup, 'blocks-engine-semantic-') && ! str_contains($buttonRichTextMarkerMarkup, '<!-- wp:html') && 'pass' === ($buttonRichTextMarker['source_reports']['wp_block_validity']['status'] ?? ''), 'CSS-addressed display-grid spans inside promoted control RichText retain matching marker carriers and valid nested span topology');

$svgLogo = $transform('<style>.logo{display:inline-flex;align-items:center;gap:.6rem}.logo-mark{width:38px;height:38px;display:grid;place-items:center;flex:none}.logo-mark svg{width:22px;height:22px}</style><header><a class="logo" href="/" aria-label="Home"><span class="logo-mark"><svg viewBox="0 0 38 38" aria-hidden="true"><circle cx="19" cy="19" r="18"/></svg></span><span class="logo-text">Block Party</span></a></header>');
$svgLogoMarkup = (string) ($svgLogo['serialized_blocks'] ?? '');
$assert(str_contains($svgLogoMarkup, 'class="logo-mark') && str_contains($css($svgLogo), 'width:38px;height:38px;display:grid;place-items:center') && str_contains($svgLogoMarkup, '<img src="assets/materialized-svg/') && str_contains($svgLogoMarkup, '<span class="logo-text">Block Party</span>') && 1 === count(array_filter($svgLogo['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? ''))) && 'pass' === ($svgLogo['source_reports']['wp_block_validity']['status'] ?? ''), 'structured text logos preserve passive inline SVG artwork and native RichText-safe container geometry');

$gridTextControl = $transform('<style>.grid-cta{padding:8px 12px;background:#123456;color:#fff}.grid-cta .grid-label{width:30px;height:30px;display:grid;place-items:center}</style><a class="grid-cta" href="/go"><span class="grid-label">Go</span></a>');
$gridTextControlCss = $css($gridTextControl);
$assert('core/button' === ($gridTextControl['blocks'][0]['innerBlocks'][0]['blockName'] ?? '') && str_contains($gridTextControlCss, 'width:30px;height:30px;display:grid;place-items:center') && ! str_contains((string) ($gridTextControl['serialized_blocks'] ?? ''), 'core/html') && 'pass' === ($gridTextControl['source_reports']['wp_block_validity']['status'] ?? ''), 'text-bearing grid descendants retain place-items projection inside promoted native controls');

$plainSvgLogo = $transform('<style>.nav-logo{display:flex;align-items:center;gap:10px;margin-right:auto}</style><header><a class="nav-logo" href="/" aria-label="Home"><svg width="28" height="28" viewBox="0 0 28 28" aria-hidden="true"><circle cx="14" cy="14" r="13"/></svg>Relay Atlas</a></header>');
$plainSvgLogoMarkup = (string) ($plainSvgLogo['serialized_blocks'] ?? '');
$plainSvgLogoCss = $css($plainSvgLogo);
$assert(str_contains($plainSvgLogoCss, 'margin-right:auto') && str_contains($plainSvgLogoMarkup, '<img src="assets/materialized-svg/') && str_contains($plainSvgLogoMarkup, 'Relay Atlas') && ! str_contains($plainSvgLogoMarkup, '<!-- wp:html') && 'pass' === ($plainSvgLogo['source_reports']['wp_block_validity']['status'] ?? ''), 'linked text logos preserve unclassed inline artwork and external spacing in block-valid structured chrome');

$iconOnlyButton = $transform('<style>.toolbar .icon-cta{width:42px;height:42px;padding:8px;border:2px solid #111;border-radius:50%;background:#f4c542}.toolbar .icon-cta:hover{background:#111}.toolbar .icon-cta:focus{outline:3px solid #d14}</style><div class="toolbar"><button class="icon-cta" aria-label="Open filters" style="width:42px;height:42px"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M3 6h18M6 12h12M9 18h6"/></svg></button></div>');
$iconOnlyMarkup = (string) ($iconOnlyButton['serialized_blocks'] ?? '');
$iconOnlyCss = $css($iconOnlyButton);
$assert(! str_contains($iconOnlyMarkup, '/authored-button') && str_contains($iconOnlyMarkup, '"blocksEngineControlBox":{"class":"icon-cta","aria-label":"Open filters","style":"width:42px;height:42px","type":"submit"},"blocksEngineControlTagName":"button"') && str_contains($iconOnlyMarkup, '"blocksEngineInlineSvg":{"svg":"\\u003csvg aria-hidden=\\u0022true\\u0022') && ! str_contains($iconOnlyMarkup, '>Open filters</button>') && str_contains($iconOnlyCss, '.toolbar .icon-cta{width:42px;height:42px;padding:8px') && str_contains($iconOnlyCss, ':hover{background:#111}') && str_contains($iconOnlyCss, ':focus{outline:3px solid #d14}') && 'pass' === ($iconOnlyButton['source_reports']['wp_block_validity']['status'] ?? ''), 'direct icon-only buttons are a core control box that publishes the named native button around its inline SVG image, with source geometry and valid blocks');

$labeledIconButton = $transform('<style>.ins-block span{font-size:.68rem;font-weight:600}</style><button class="ins-block"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3h18v18H3z"/></svg><span>Paragraph</span></button>');
$labeledIconButtonMarkup = (string) ($labeledIconButton['serialized_blocks'] ?? '');
$assert(str_contains($labeledIconButtonMarkup, '<img src="assets/materialized-svg/') && str_contains($labeledIconButtonMarkup, 'font-size:.68rem') && str_contains($labeledIconButtonMarkup, 'font-weight:600') && str_contains($labeledIconButtonMarkup, '--blocks-engine-richtext-marker:') && str_contains($labeledIconButtonMarkup, '>Paragraph</mark>') && 1 === count(array_filter($labeledIconButton['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? ''))) && 'pass' === ($labeledIconButton['source_reports']['wp_block_validity']['status'] ?? ''), 'labeled controls preserve passive inline SVG artwork and descendant typography beside their visible RichText label');

$wrappedPercentageIconButton = $transform('<button><span>WhatsApp</span><div class="icon-wrap" data-source-visual-width="34.75898" data-source-visual-height="34.916664"><svg viewBox="0 0 34.759 34.917" width="100%" height="100%" data-figma-vector="true" aria-hidden="true"><path d="M0 0h34.759v34.917z"/></svg></div></button>');
$wrappedPercentageIconMarkup = (string) ($wrappedPercentageIconButton['serialized_blocks'] ?? '');
$assert(str_contains($wrappedPercentageIconMarkup, '<img src="assets/materialized-svg/') && str_contains($wrappedPercentageIconMarkup, 'style="width:34.759px;height:34.9167px"') && ! str_contains($wrappedPercentageIconMarkup, '<!-- wp:html') && 'pass' === ($wrappedPercentageIconButton['source_reports']['wp_block_validity']['status'] ?? ''), 'percentage-sized SVG artwork retains its concrete wrapper dimensions when promoted into native control RichText');

$gridButton = $transform('<style>.controls{display:grid;grid-template-columns:repeat(3,1fr)}</style><div class="controls"><button>One</button><button>Two</button></div>');
$assert(2 === substr_count((string) ($gridButton['serialized_blocks'] ?? ''), 'tagName":"button"'), 'direct grid buttons retain direct editable button representation');

$inlineLeaves = $transform('<style>.meta{display:flex;gap:10px}.eyebrow{display:flex;gap:10px}.meta span{font:10px monospace;border:1px solid #999;padding:2px 8px}.eyebrow span{font-size:11px;letter-spacing:.1em}</style><div class="eyebrow"><span>Beta</span></div><div class="meta"><span>One</span><span>Two</span></div>');
$inlineMarkup = (string) ($inlineLeaves['serialized_blocks'] ?? '');
$inlineCss = $css($inlineLeaves);
$assert(! str_contains($inlineMarkup, 'wp-block-blocks-engine-author-layout') && ! str_contains($inlineMarkup, 'blocks-engine-inline-layout-carrier') && 3 === preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-paragraph\b[^"]*\bblocks-engine-semantic-[^"]*"[^>]*>(?:Beta|One|Two)<\/p>/', $inlineMarkup) && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{,]*\{font-size:11px;letter-spacing:\.1em\}/', $inlineCss) && 'pass' === ($inlineLeaves['source_reports']['wp_block_validity']['status'] ?? ''), 'typography-only direct structural spans are their own paragraphs, addressed by their selector paths, without a companion block');

$listInlineLeaves = $transform('<style>.maintenance-loop li{display:grid;grid-template-columns:42px 1fr}.maintenance-loop li > span{display:grid;place-items:center;width:30px;height:30px;border-radius:50%;background:#c9f27b}</style><ol class="maintenance-loop"><li><span>1</span><div><strong>Observe</strong><p>Copy</p></div></li><li><span>2</span><div><strong>Replay</strong></div><ul><li><span>N</span><div>Nested</div></li></ul></li></ol>');
$listInlineMarkup = (string) ($listInlineLeaves['serialized_blocks'] ?? '');
$listInlineCss = $css($listInlineLeaves);
$assert(! str_contains($listInlineMarkup, '<!-- wp:html') && 2 === substr_count($listInlineMarkup, 'tagName":"ol"') + substr_count($listInlineMarkup, 'tagName":"ul"') && 3 === substr_count($listInlineMarkup, 'tagName":"li"') && str_contains($listInlineCss, ':where(.blocks-engine-semantic-') && str_contains($listInlineMarkup, 'blocks-engine-source-li-') && str_contains($listInlineCss, 'display:grid;place-items:center;width:30px;height:30px;border-radius:50%;background:#c9f27b') && 3 === preg_match_all('/<p class="has-text-color blocks-engine-synthetic-paragraph" style="color:inherit;font-family:inherit;font-size:inherit;font-weight:inherit;line-height:inherit">(?:1|2|N)<\/p>/', $listInlineMarkup) && str_contains($listInlineMarkup, '<p class="blocks-engine-lowered-paragraph">Nested</p>') && 'pass' === ($listInlineLeaves['source_reports']['wp_block_validity']['status'] ?? ''), 'structural lists retain semantic list topology, editable native children, and projected source selectors');

$coexistingInlineFlows = $transform('<style>.card-grid{display:grid}.fallback-card > strong{display:block;margin:12px 0 4.8px}.maintenance-loop li{display:grid;grid-template-columns:42px 1fr}.maintenance-loop li > span{display:grid;place-items:center;width:30px;height:30px}</style><div class="card-grid"><div class="fallback-card"><strong>index.html</strong></div></div><ol class="maintenance-loop"><li><span>1</span><div>Observe</div></li></ol>');
$coexistingInlineFlowsMarkup = (string) ($coexistingInlineFlows['serialized_blocks'] ?? '');
$coexistingInlineFlowsCss = $css($coexistingInlineFlows);
$assert(str_contains($coexistingInlineFlowsMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>index.html</strong></p>') && str_contains($coexistingInlineFlowsCss, '.fallback-card > :where(p.blocks-engine-inline-layout-carrier) > strong{display:block}') && str_contains($coexistingInlineFlowsMarkup, 'tagName":"ol"') && str_contains($coexistingInlineFlowsMarkup, 'blocks-engine-source-li-') && str_contains($coexistingInlineFlowsCss, ':where(.blocks-engine-semantic-') && str_contains($coexistingInlineFlowsCss, 'place-items:center;width:30px;height:30px') && ! str_contains($coexistingInlineFlowsMarkup, '<!-- wp:html') && 'pass' === ($coexistingInlineFlows['source_reports']['wp_block_validity']['status'] ?? ''), 'standalone layout carriers coexist with native structural-list decomposition and projected selector markers');

$groupInlineLeaves = $transform('<style>.stage-output{display:grid}.stage-output span{font-size:13px;display:inline-block;margin:2px}.stage-output strong{font-size:15px;display:block;margin:4px}</style><div class="stage-output"><span>Label</span><strong>Value</strong></div>');
$groupInlineMarkup = (string) ($groupInlineLeaves['serialized_blocks'] ?? '');
$groupInlineCss = $css($groupInlineLeaves);
$assert(str_contains($groupInlineMarkup, '<div class="wp-block-group stage-output') && 1 === preg_match('/<p class="[^"]*\bblocks-engine-synthetic-paragraph\b[^"]*\bblocks-engine-semantic-[^"]*"[^>]*>Label<\/p>/', $groupInlineMarkup) && str_contains($groupInlineMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>Value</strong></p>') && preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{,]*\{font-size:13px;display:inline-block\}/', $groupInlineCss) === 1 && preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)(?::not\([^)]+\))*:not\(\.be-c-[^)]+\)\{margin:2px\}/', $groupInlineCss) === 1 && str_contains($groupInlineCss, '.stage-output :where(p.blocks-engine-inline-layout-carrier) > strong{font-size:15px;display:block}') && preg_match('/\.stage-output :where\(p\.blocks-engine-inline-layout-carrier\) > strong:not\(\.be-c-[^)]+\)\{margin:4px\}/', $groupInlineCss) === 1, 'native Group inline leaves retain projected typography, display, and reset-resistant margin declarations through their valid paragraph carriers');

$typographyOnlyStructuralLeaves = $transform('<style>.typography-grid{display:grid}.typography-flex{display:flex}.typography-grid > strong{font-size:13px;font-weight:600;letter-spacing:.08em}.typography-flex > strong{font-size:15px;line-height:1.2}.maintenance-loop li > span{display:grid;place-items:center;width:30px;height:30px}</style><div class="typography-grid"><strong>Grid label</strong></div><div class="typography-flex"><strong>Flex label</strong></div><ol class="maintenance-loop"><li><span>1</span><div>Observe</div></li></ol><p>Ordinary <strong>prose</strong>.</p>');
$typographyOnlyStructuralMarkup = (string) ($typographyOnlyStructuralLeaves['serialized_blocks'] ?? '');
$typographyOnlyStructuralCss = $css($typographyOnlyStructuralLeaves);
$typographyOnlyStructuralBlocks = $typographyOnlyStructuralLeaves['blocks'] ?? array();
$assert(
    'core/group' === ($typographyOnlyStructuralBlocks[0]['blockName'] ?? '')
    && 'core/paragraph' === ($typographyOnlyStructuralBlocks[0]['innerBlocks'][0]['blockName'] ?? '')
    && 'core/group' === ($typographyOnlyStructuralBlocks[1]['blockName'] ?? '')
    && 'core/paragraph' === ($typographyOnlyStructuralBlocks[1]['innerBlocks'][0]['blockName'] ?? '')
    && str_contains($typographyOnlyStructuralMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>Grid label</strong></p>')
    && str_contains($typographyOnlyStructuralMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>Flex label</strong></p>')
    && str_contains($typographyOnlyStructuralCss, '.typography-grid > :where(p.blocks-engine-inline-layout-carrier) > strong{font-size:13px;font-weight:600;letter-spacing:.08em}')
    && str_contains($typographyOnlyStructuralCss, '.typography-flex > :where(p.blocks-engine-inline-layout-carrier) > strong{font-size:15px;line-height:1.2}')
    && str_contains($typographyOnlyStructuralMarkup, 'typography-grid blocks-engine-css-owned-layout')
    && str_contains($typographyOnlyStructuralMarkup, 'typography-flex blocks-engine-css-owned-layout')
    && str_contains($typographyOnlyStructuralMarkup, 'tagName":"ol"')
    && str_contains($typographyOnlyStructuralMarkup, 'blocks-engine-source-li-')
    && str_contains($typographyOnlyStructuralCss, ':where(.blocks-engine-semantic-')
    && ! str_contains($typographyOnlyStructuralMarkup, '<!-- wp:html')
    && str_contains($typographyOnlyStructuralMarkup, '<p>Ordinary <strong>prose</strong>.</p>')
    && 'pass' === ($typographyOnlyStructuralLeaves['source_reports']['wp_block_validity']['status'] ?? ''),
    'direct Grid and Flex typography-only strong leaves retain valid standalone carriers while native structural lists preserve selector addressability and ordinary prose stays RichText'
);

$listInlineLeaves = $transform('<style>.maintenance-loop{display:grid}.maintenance-loop li > span{display:inline-block;width:10px;height:10px;border-radius:50%;background:#e8a020}</style><ul class="maintenance-loop"><li><span>Build</span></li><li><span>Verify</span><ul><li><span>Nested</span></li></ul></li></ul>');
$listInlineMarkup = (string) ($listInlineLeaves['serialized_blocks'] ?? '');
$listInlineCss = $css($listInlineLeaves);
$assert(3 === substr_count($listInlineMarkup, '--blocks-engine-richtext-marker:') && str_contains($listInlineCss, 'width:10px;height:10px;border-radius:50%;background:#e8a020') && 2 === substr_count($listInlineCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($listInlineMarkup, '>Build</mark>') && str_contains($listInlineMarkup, '>Verify</mark><!-- wp:list -->') && str_contains($listInlineMarkup, '>Nested</mark>') && 'pass' === ($listInlineLeaves['source_reports']['wp_block_validity']['status'] ?? ''), 'native List/Grid direct span circles retain projected selector markers while nested list content stays in its own list item');

$repeatedParents = $transform('<style>.row{display:flex}.row .pill{padding:2px 8px;border:1px solid #999}.other .pill{color:red}</style><div class="row"><span class="pill">First</span></div><div class="row"><span class="pill">Second</span></div><div class="other"><span class="pill">Third</span></div>');
$repeatedMarkup = (string) ($repeatedParents['serialized_blocks'] ?? '');
$repeatedCss = $css($repeatedParents);
$assert(2 === preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-paragraph\b[^"]*\bblocks-engine-semantic-[^"]*"[^>]*>(?:First|Second)<\/p>/', $repeatedMarkup) && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{,]*\{padding:2px 8px;border:1px solid #999\}/', $repeatedCss) && str_contains($repeatedMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($repeatedCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-'), 'repeated structural leaves share selector projection without leaking their box styles into an unrelated inline sibling');

$richTextPill = $transform('<style>p .pill{padding:2px 8px;border:1px solid #999}</style><p>Read <span class="pill">more</span>.</p>');
$richTextPillMarkup = (string) ($richTextPill['serialized_blocks'] ?? '');
$richTextPillCss = $css($richTextPill);
$assert(str_contains($richTextPillMarkup, '<mark class="pill blocks-engine-role-richtext ') && str_contains($richTextPillMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($richTextPillCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-') && 'pass' === ($richTextPill['source_reports']['wp_block_validity']['status'] ?? ''), 'RichText-contained selector hooks survive through valid mark formatting and projected CSS');

$standaloneInlineLeaves = $transform('<strong class="metric-value">+150</strong><span class="metric-label">Properties</span>');
$standaloneInlineLeavesMarkup = (string) ($standaloneInlineLeaves['serialized_blocks'] ?? '');
$standaloneInlineLeavesCss = $css($standaloneInlineLeaves);
$assert(2 === substr_count($standaloneInlineLeavesMarkup, '<p class="blocks-engine-synthetic-paragraph">') && str_contains($standaloneInlineLeavesCss, ':root :where(.blocks-engine-synthetic-paragraph){margin-top:0;margin-bottom:0}') && 'pass' === ($standaloneInlineLeaves['source_reports']['wp_block_validity']['status'] ?? ''), 'standalone inline leaves receive margin-neutral native paragraph carriers');
$authoredParagraph = $transform('<style>p{margin:13px 0 7px}</style><p>Authored copy</p>');
$authoredParagraphMarkup = (string) ($authoredParagraph['serialized_blocks'] ?? '');
$authoredParagraphCss = $css($authoredParagraph);
$assert(! str_contains($authoredParagraphMarkup, 'blocks-engine-synthetic-paragraph') && str_contains($authoredParagraphCss, 'margin:13px 0 7px') && 'pass' === ($authoredParagraph['source_reports']['wp_block_validity']['status'] ?? ''), 'authored paragraphs retain their source-owned margins');


$richTextColor = $transform('<style>:root{--amber:#e8a020}.quote-mark{font-size:4rem;color:var(--amber)}</style><p><span class="quote-mark">&quot;</span>Testimonial</p>');
$richTextColorMarkup = (string) ($richTextColor['serialized_blocks'] ?? '');
$richTextColorCss = $css($richTextColor);
$assert(str_contains($richTextColorMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && ! str_contains($richTextColorMarkup, 'color:inherit') && ! str_contains($richTextColorMarkup, 'background-color:transparent') && str_contains($richTextColorCss, 'html mark:where([style*="--blocks-engine-richtext-marker:"]){background-color:transparent;color:inherit}') && str_contains($richTextColorCss, '{font-size:4rem;color:var(--amber)}') && strpos($richTextColorCss, 'color:inherit') < strpos($richTextColorCss, 'color:var(--amber)'), 'RichText marker defers transparent background to the preceding reset CSS while explicit author color remains authoritative');

// The reset undoes user-agent <mark> paint on the marker that replaced a
// source span. Resolve the real cascade over the emitted reset: an author rule
// that selects `mark` by tag alone (Bootstrap's reboot) never matched the span,
// so it must not paint the marker even though it loads later; an author class
// rule must win even when a captured document keeps it in its own <head>,
// ahead of the before-author reset.
preg_match('/[^{}]*--blocks-engine-richtext-marker:[^{}]*\{background-color:transparent;color:inherit\}/', $richTextColorCss, $markerResetRule);
$markerReset = $markerResetRule[0] ?? '';
$markerDocument = new DOMDocument();
$markerDocument->loadHTML('<!doctype html><html><body><div data-blocks-engine-capture-device-document="desktop"><h2><mark class="color_11" style="--blocks-engine-richtext-marker:blocks-engine-richtext-x-1" role="none">Get in Touch</mark></h2></div></body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
$marker = $markerDocument->getElementsByTagName('mark')->item(0);
$markerPaint = static function (array $sheets) use ($marker): array {
    $analysis = ( new \Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer() )->analyze(array_map(static fn (string $content): array => array( 'content' => $content ), $sheets), '', array( 'color', 'background-color' ), 1000000, 1000, 1000, 4);
    $facts = array();
    foreach ( $analysis['rules'] as $rule ) {
        $match = CssSelectorMatcher::matches($marker, $rule['parsed_selector']);
        if ( ! $match['supported'] || ! $match['matches'] ) {
            continue;
        }
        foreach ( $rule['declarations'] as $declarationOrder => $declaration ) {
            \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade::apply($facts, $declaration['name'], array( 'value' => $declaration['value'], 'order' => $rule['order'], 'declaration_order' => $declarationOrder, 'specificity' => $rule['specificity'], 'important' => false, 'layer' => null ));
        }
    }
    return array_map(static fn (array $fact): string => (string) $fact['value'], $facts);
};
$bootstrapMark = $markerPaint(array( $markerReset, 'mark,.mark{padding:.2em;background-color:#fcf8e3}', 'mark{background-color:#ff0;color:#000}' ));
$assert('' !== $markerReset && 'transparent' === ( $bootstrapMark['background-color'] ?? '' ) && 'inherit' === ( $bootstrapMark['color'] ?? '' ), 'RichText marker reset beats later author rules that select mark by tag alone', json_encode($bootstrapMark));
$headOrderedClass = $markerPaint(array( ':where([data-blocks-engine-capture-device-document="desktop"]) .color_11{color:rgb(255,255,255)}', $markerReset ));
$assert('rgb(255,255,255)' === ( $headOrderedClass['color'] ?? '' ), 'an author class rule that loads before the RichText marker reset still paints the marker', json_encode($headOrderedClass));

$markerPrefixDocument = new DOMDocument();
$markerPrefixDocument->loadHTML('<!doctype html><body><mark id="terminal" style="--blocks-engine-richtext-marker:marker-19">Terminal</mark><mark id="middle" style="--blocks-engine-richtext-marker:marker-19;color:red">Middle</mark><mark id="long" style="--blocks-engine-richtext-marker:marker-1928">Long</mark></body>', LIBXML_NOERROR | LIBXML_NOWARNING);
$terminalMarker = $markerPrefixDocument->getElementById('terminal');
$middleMarker = $markerPrefixDocument->getElementById('middle');
$longMarker = $markerPrefixDocument->getElementById('long');
$markerSelectors = RichTextMarkerSelector::markSelectors('marker-19');
$matchesAny = static function (DOMElement $element) use ($markerSelectors): bool {
    foreach ($markerSelectors as $selector) {
        if (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector))['matches']) {
            return true;
        }
    }
    return false;
};
$assert(
    $terminalMarker instanceof DOMElement
        && $middleMarker instanceof DOMElement
        && $longMarker instanceof DOMElement
        && $matchesAny($terminalMarker)
        && $matchesAny($middleMarker)
        && ! $matchesAny($longMarker),
    'RichText marker selectors match terminal and middle declarations without treating marker 19 as a prefix of marker 1928'
);

$markStaticLonghand = $transform('<style>.hl{background-color:gold}</style><p><span class="hl">Static longhand</span></p>');
$markStaticLonghandMarkup = (string) ($markStaticLonghand['serialized_blocks'] ?? '');
$assert(str_contains($markStaticLonghandMarkup, '<mark class="hl blocks-engine-role-richtext ') && str_contains($markStaticLonghandMarkup, 'background-color:gold') && ! str_contains($markStaticLonghandMarkup, 'background-color:transparent'), 'authored static longhand background survives RichText mark projection');

$markStaticShorthand = $transform('<style>.hl{background:gold}</style><p><span class="hl">Static shorthand</span></p>');
$markStaticShorthandMarkup = (string) ($markStaticShorthand['serialized_blocks'] ?? '');
$assert(str_contains($markStaticShorthandMarkup, '<mark class="hl blocks-engine-role-richtext ') && str_contains($markStaticShorthandMarkup, 'background:gold') && ! str_contains($markStaticShorthandMarkup, 'background-color:transparent'), 'authored static shorthand background survives RichText mark projection');

$markConditionalLonghand = $transform('<style>@media(min-width:1px){.hl{background-color:gold}}</style><p><span class="hl">Conditional longhand</span></p>');
$markConditionalLonghandMarkup = (string) ($markConditionalLonghand['serialized_blocks'] ?? '');
$markConditionalLonghandCss = $css($markConditionalLonghand);
$assert(str_contains($markConditionalLonghandMarkup, '<mark class="hl blocks-engine-role-richtext ') && str_contains($markConditionalLonghandCss, '@media(min-width:1px)') && str_contains($markConditionalLonghandCss, 'background-color:gold') && ! str_contains($markConditionalLonghandMarkup, 'background-color:transparent'), 'authored conditional longhand background survives RichText mark projection');

$markInlineLonghand = $transform('<p><span class="hl" style="background-color:gold">Inline longhand</span></p>');
$markInlineLonghandMarkup = (string) ($markInlineLonghand['serialized_blocks'] ?? '');
$assert(str_contains($markInlineLonghandMarkup, '<mark class="hl"') && str_contains($markInlineLonghandMarkup, 'background-color:gold') && ! str_contains($markInlineLonghandMarkup, 'background-color:transparent'), 'authored inline longhand background survives RichText mark projection');

$richTextPunctuation = $transform('<style>.quote-mark{font-size:4rem}</style><p><span class="quote-mark">"</span>The team\'s launch</p>');
$richTextPunctuationMarkup = (string) ($richTextPunctuation['serialized_blocks'] ?? '');
$assert(str_contains($richTextPunctuationMarkup, '&quot;') && str_contains($richTextPunctuationMarkup, 'team&#039;s') && 'pass' === ($richTextPunctuation['source_reports']['wp_block_validity']['status'] ?? ''), 'RichText straight punctuation uses entities that retain source glyphs through WordPress texturization');

$standaloneBadge = $transform('<style>.card .badge{display:inline-block;margin-top:1rem;padding:.25rem .7rem;border:1px solid #999;border-radius:999px;background:#eee;color:#6040cc}</style><article class="card"><h2>Feature</h2><span class="badge">Stable</span></article>');
$standaloneBadgeMarkup = (string) ($standaloneBadge['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<mark (?:class="blocks-engine-role-richtext [^"]*" )?style="/', $standaloneBadgeMarkup) && str_contains($standaloneBadgeMarkup, 'display:inline-block') && str_contains($standaloneBadgeMarkup, 'padding:.25rem .7rem') && str_contains($standaloneBadgeMarkup, 'border-radius:999px') && str_contains($standaloneBadgeMarkup, 'background:#eee') && 'pass' === ($standaloneBadge['source_reports']['wp_block_validity']['status'] ?? ''), 'standalone RichText styling hooks carry static visual declarations without depending on runtime selector markers');

$inlineStat = $transform('<style>.stat-num{font-size:4rem}.stat-num .suffix{font-size:2rem;color:#6040cc}</style><div class="stat-num"><span data-count="43">43</span><span class="suffix">%</span></div>');
$inlineStatMarkup = (string) ($inlineStat['serialized_blocks'] ?? '');
$assert(1 === substr_count($inlineStatMarkup, '<!-- wp:paragraph') && str_contains($inlineStatMarkup, '>43</span><mark class="suffix blocks-engine-role-richtext ') && str_contains($inlineStatMarkup, 'font-size:2rem') && str_contains($inlineStatMarkup, '>%</mark>'), 'non-structural inline metrics and suffixes remain in one styled RichText line');

$gradientText = $transform('<style>:root{--hero:linear-gradient(90deg,#26f,#f56)}h1 .grad{background:var(--hero);background-clip:text;-webkit-background-clip:text;-webkit-text-fill-color:transparent}</style><h1>Open <span class="grad">forever</span></h1>');
$gradientTextMarkup = (string) ($gradientText['serialized_blocks'] ?? '');
$assert(str_contains($gradientTextMarkup, 'background:var(--hero)') && str_contains($gradientTextMarkup, 'background-clip:text') && str_contains($gradientTextMarkup, '-webkit-text-fill-color:transparent') && str_contains($gradientTextMarkup, 'color:transparent'), 'gradient RichText carries its clipped background and transparent text fallback inline');

$richTextStates = $transform('<style>p .pill:hover{color:red}p .pill:focus{color:blue}p .pill:active{color:green}p .pill:visited{color:purple}</style><p>Read <span class="pill">more</span>.</p>');
$richTextStatesMarkup = (string) ($richTextStates['serialized_blocks'] ?? '');
$richTextStatesCss = $css($richTextStates);
$assert(str_contains($richTextStatesMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && 4 === substr_count($richTextStatesCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($richTextStatesCss, ':hover{color:red}') && str_contains($richTextStatesCss, ':focus{color:blue}') && str_contains($richTextStatesCss, ':active{color:green}') && str_contains($richTextStatesCss, ':visited{color:purple}') && ! str_contains($richTextStatesMarkup, ':hover') && ! str_contains($richTextStatesMarkup, ':focus') && ! str_contains($richTextStatesMarkup, ':active') && ! str_contains($richTextStatesMarkup, ':visited'), 'RichText marker projections retain dynamic pseudo-state suffixes without inlining a permanent state');

$nestedLeaf = $transform('<style>.meta{display:flex}.pill{padding:2px 8px;border:1px solid #999}.meta > .item .pill{color:red}</style><div class="meta"><div class="item"><span class="pill">Nested</span></div></div>');
$nestedLeafMarkup = (string) ($nestedLeaf['serialized_blocks'] ?? '');
$nestedLeafCss = $css($nestedLeaf);
$assert(! str_contains($nestedLeafMarkup, 'blocks-engine-semantic-') && str_contains($nestedLeafMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($nestedLeafCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-') && 'pass' === ($nestedLeaf['source_reports']['wp_block_validity']['status'] ?? ''), 'nested selector-addressable leaves retain a valid inline marker instead of becoming a structural group');

$proseBadge = $transform('<style>.card{display:flex}.badge{padding:2px 8px;border:1px solid #999}.card .badge{color:red}</style><div class="card"><div class="copy">Read <span class="badge">new</span> notes.</div></div>');
$proseBadgeMarkup = (string) ($proseBadge['serialized_blocks'] ?? '');
$proseBadgeCss = $css($proseBadge);
$assert(! str_contains($proseBadgeMarkup, 'blocks-engine-semantic-') && str_contains($proseBadgeMarkup, '--blocks-engine-richtext-marker:blocks-engine-richtext-') && str_contains($proseBadgeCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-') && 'pass' === ($proseBadge['source_reports']['wp_block_validity']['status'] ?? ''), 'a padded badge inside prose in a flex card remains an inline RichText marker');

$ordinaryInline = $transform('<style>span{color:red}</style><p>Read <span>this</span> now.</p>');
$ordinaryInlineMarkup = (string) ($ordinaryInline['serialized_blocks'] ?? '');
$assert(! str_contains($ordinaryInlineMarkup, 'blocks-engine-semantic-') && 'core/paragraph' === ($ordinaryInline['blocks'][0]['blockName'] ?? '') && 'pass' === ($ordinaryInline['source_reports']['wp_block_validity']['status'] ?? ''), 'ordinary inline span styling remains RichText flow rather than becoming a group wrapper');

$gridRichText = $transform('<style>.artifact-card{display:grid;grid-template-columns:1fr auto}.artifact-card > span:not(.card-label){grid-column:2}.artifact-card .card-label{grid-column:1 / -1}</style><div class="artifact-card"><span class="card-label">Input</span><strong>index.html</strong><span>styles.css</span><span>assets/</span></div>');
$gridRichTextMarkup = (string) ($gridRichText['serialized_blocks'] ?? '');
$gridRichTextCss = $css($gridRichText);
$assert(str_contains($gridRichTextMarkup, '<!-- wp:group {"className":"artifact-card blocks-engine-css-owned-layout blocks-engine-css-owned-grid"}') && ! str_contains($gridRichTextMarkup, 'wp-block-blocks-engine-author-layout') && str_contains($gridRichTextCss, 'grid-template-columns:1fr auto') && str_contains($gridRichTextCss, 'grid-column:1 / -1') && 'pass' === ($gridRichText['source_reports']['wp_block_validity']['status'] ?? ''), 'grid cards retain selector-addressable source CSS through core/group');

$selectorIdentity = $transform('<style>.roster-card .stamp{color:#6040cc}.roster-card .stamp:hover{color:#123456}.roster-card a.view{display:inline-flex;align-items:center;gap:6px}.roster-card a.view:hover{color:#123456}</style><div class="roster-card"><p><span class="stamp" id="release-stamp" data-kind="release">New</span></p><a class="view" id="view-release" data-kind="release-link" href="/release" target="_blank" rel="noopener">View release</a><a href="/plain">Plain link</a></div>');
$selectorIdentityMarkup = (string) ($selectorIdentity['serialized_blocks'] ?? '');
$selectorIdentityCss = $css($selectorIdentity);
$assert(1 === preg_match('/<mark class="stamp blocks-engine-role-richtext[^"]*" id="release-stamp" data-kind="release"/', $selectorIdentityMarkup) && str_contains($selectorIdentityMarkup, '--blocks-engine-richtext-marker:') && str_contains($selectorIdentityCss, ':hover{color:#123456}') && 'pass' === ($selectorIdentity['source_reports']['wp_block_validity']['status'] ?? ''), 'selector-addressable RichText spans retain safe class, id, and data identity on their valid mark carrier through pseudo-state projection');
$assert(str_contains($selectorIdentityMarkup, '<a class="view" id="view-release" data-kind="release-link" href="/release" target="_blank" rel="noopener">View release</a>') && str_contains($selectorIdentityMarkup, '<p class="blocks-engine-synthetic-paragraph">') && ! str_contains($selectorIdentityMarkup, '<p class="view') && ! str_contains($selectorIdentityMarkup, '<p id="view-release"') && str_contains($selectorIdentityCss, '.roster-card a.view{display:inline-flex;align-items:center;gap:6px}') && str_contains($selectorIdentityCss, '.roster-card a.view:hover{color:#123456}'), 'non-button anchor class, id, and data identity belong only to the inner link while its synthetic paragraph retains independent presentation');

$linkedRichTextMarker = ( new HtmlTransformer() )->transform('<style>.shell .label{font-size:25px;color:#222}</style><div class="shell"><a href="/"><span class="label">Brand</span></a></div>')->toArray();
$linkedRichTextMarkerMarkup = (string) ($linkedRichTextMarker['serialized_blocks'] ?? '');
$linkedRichTextMarkerCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $linkedRichTextMarker['assets'] ?? array()));
$assert(1 === preg_match('/<a href="\/"><mark class="label blocks-engine-role-richtext[^"]*" style="--blocks-engine-richtext-marker:blocks-engine-richtext-/', $linkedRichTextMarkerMarkup) && str_contains($linkedRichTextMarkerCss, 'mark[style*="--blocks-engine-richtext-marker:blocks-engine-richtext-') && 'pass' === ($linkedRichTextMarker['source_reports']['wp_block_validity']['status'] ?? ''), 'selector-addressed spans nested in non-button links retain valid RichText marker carriers');

$resetRoleButton = ( new HtmlTransformer() )->transform('<style>a{background:0 0;border:0}.label{font-size:25px}</style><a role="button"><span class="label">Contact</span></a>')->toArray();
$resetRoleButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $resetRoleButton['assets'] ?? array()));
$assert(str_contains($resetRoleButtonCss, 'background-color:transparent!important') && str_contains($resetRoleButtonCss, 'border-style:none!important') && str_contains($resetRoleButtonCss, 'border-width:0!important') && str_contains($resetRoleButtonCss, 'border-radius:0!important'), 'native button protection suppresses theme paint absent from the source anchor');
$assert(str_contains($selectorIdentityMarkup, '<a href="/plain">Plain link</a>') && ! str_contains($selectorIdentityMarkup, '<a class="" href="/plain"'), 'plain links remain native links without invented source identity');
$emptyAccessibleLink = $transform('<a class="logo-link" id="site-logo" data-kind="brand" href="/" aria-label="Home"></a>');
$emptyAccessibleLinkMarkup = (string) ($emptyAccessibleLink['serialized_blocks'] ?? '');
$assert(str_contains($emptyAccessibleLinkMarkup, '<p class="blocks-engine-synthetic-paragraph"><a class="logo-link" id="site-logo" data-kind="brand" href="/" aria-label="Home"></a></p>') && ! str_contains($emptyAccessibleLinkMarkup, '<p class="logo-link') && ! str_contains($emptyAccessibleLinkMarkup, '<p id="site-logo"'), 'empty accessible links retain class, id, and data identity only on their inner anchor without duplicate wrapper IDs');

$semanticInline = $transform('<style>*{margin:0;padding:0}em,i{font-style:italic;font-weight:inherit}</style><p>Read <em>this</em> now.</p>');
$semanticInlineMarkup = (string) ($semanticInline['serialized_blocks'] ?? '');
$assert(str_contains($semanticInlineMarkup, '<em>this</em>') && ! str_contains($semanticInlineMarkup, '<mark') && str_contains($css($semanticInline), 'em,i{font-style:italic;font-weight:inherit}') && 'pass' === ($semanticInline['source_reports']['wp_block_validity']['status'] ?? ''), 'attribute-free semantic RichText keeps its native tag and author selector without a redundant mark wrapper');

$layeredUniversalReset = $transform('<style>@layer base{@media (min-width:1px){*,:after,:before,::backdrop{margin:0;padding:0}}}</style><h1>Reset heading</h1>');
$layeredUniversalResetCss = $css($layeredUniversalReset);
$assert(
    str_contains($layeredUniversalResetCss, '@layer base{@media (min-width:1px){')
        && 1 === preg_match('/:not\(\.be-c-[^)]+\):after/', $layeredUniversalResetCss)
        && 1 === preg_match('/:not\(\.be-c-[^)]+\):before/', $layeredUniversalResetCss)
        && 1 === preg_match('/:not\(\.be-c-[^)]+\)::backdrop/', $layeredUniversalResetCss)
        && str_contains($layeredUniversalResetCss, '{margin:0}')
        && ! str_contains($layeredUniversalResetCss, ':after:not(.be-c-')
        && ! str_contains($layeredUniversalResetCss, ':before:not(.be-c-'),
    'layered conditional universal margin resets retain valid legacy and double-colon pseudo-element selectors'
);

$structural = $transform('<style>.product-layout{display:grid;grid-template-columns:1fr 20rem;gap:3rem}.product-layout > .detail-pane{min-width:0}</style><div class="product-layout"><div>Primary</div><aside class="detail-pane">Secondary</aside></div>');
$structuralMarkup = (string) ($structural['serialized_blocks'] ?? '');
$assert(str_contains($structuralMarkup, 'product-layout') && str_contains($structuralMarkup, 'detail-pane') && str_contains($css($structural), '.product-layout > .detail-pane') && 'pass' === ($structural['source_reports']['wp_block_validity']['status'] ?? ''), 'CSS-significant structural group and child classes survive native grid materialization');

$authorGrid = $transform('<style>.ex-row{display:grid;grid-template-columns:repeat(5,1fr);gap:1rem}@media (max-width:600px){.ex-row{grid-template-columns:1fr}}</style><section id="gallery" class="ex-row" aria-label="Gallery" data-kind="exhibition"><div>One</div><div>Two</div><div>Three</div><div>Four</div><div>Five</div></section>');
$authorGridMarkup = (string) ($authorGrid['serialized_blocks'] ?? '');
$authorGridBlock = $authorGrid['blocks'][0] ?? array();
$assert('core/group' === ($authorGridBlock['blockName'] ?? '') && 5 === count($authorGridBlock['innerBlocks'] ?? array()) && str_contains($authorGridMarkup, '<section id="gallery" class="wp-block-group') && str_contains($authorGridMarkup, 'ex-row') && str_contains($authorGridMarkup, 'blocks-engine-css-owned-layout') && ! str_contains($authorGridMarkup, 'wp-block-blocks-engine-author-layout') && str_contains($css($authorGrid), 'margin-block-start:0'), 'author grids retain their semantic core/group save shape with scoped flow neutralization');
$assert(array() === ($authorGrid['source_reports']['generated_blocks'] ?? array()), 'CSS-owned layouts add no companion block dependency');

$cardGrid = $transform('<style>.card{display:grid;grid-template-columns:1fr auto}.card > span{grid-column:2}.card > strong{grid-column:1}</style><div class="card"><span>Label</span><strong>Title</strong><span>Detail</span></div>');
$cardGridChildren = $cardGrid['blocks'][0]['innerBlocks'] ?? array();
$assert(
    'core/group' === ($cardGrid['blocks'][0]['blockName'] ?? '')
    && 3 === count($cardGridChildren)
    && str_contains((string) ($cardGrid['serialized_blocks'] ?? ''), 'wp-block-group')
    && array() === ($cardGrid['source_reports']['conversion_report']['gutenberg_incompatibilities']['author_layout_topology'] ?? array()),
    'author grid cards retain direct child order and placement selectors through core/group'
);
$nestedGridItem = $transform('<style>.grid{display:grid}.card{display:grid}.card > span{grid-column:2}</style><div class="grid"><div class="card"><span>Label</span><span>Value</span></div></div>');
$nestedGridItemBlock = $nestedGridItem['blocks'][0] ?? array();
$nestedGridItemChildren = $nestedGridItemBlock['innerBlocks'] ?? array();
$nestedGridItemCss = $css($nestedGridItem);
$assert(
    'core/group' === ($nestedGridItemBlock['blockName'] ?? '')
    && 2 === count($nestedGridItemChildren)
    && 'core/paragraph' === ($nestedGridItemChildren[0]['blockName'] ?? '')
    && str_contains((string) ($nestedGridItemBlock['attrs']['className'] ?? ''), 'grid')
    && str_contains((string) ($nestedGridItemBlock['attrs']['className'] ?? ''), 'card')
    && str_contains((string) ($nestedGridItemChildren[0]['attrs']['className'] ?? ''), 'blocks-engine-synthetic-paragraph')
    && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{]*\{grid-column:2\}/', $nestedGridItemCss)
    && ! str_contains((string) ($nestedGridItem['serialized_blocks'] ?? ''), 'blocks-engine-css-owned-layout-item')
    && 'pass' === ($nestedGridItem['source_reports']['wp_block_validity']['status'] ?? ''),
    'selector-addressed text layout items are one valid paragraph instead of a redundant Group wrapper'
);

$boxedLayoutLeaves = $transform('<style>.marquee{display:flex}.marquee > span{display:inline-flex;align-items:center;padding:0 3rem;color:#68625a}.tags{display:flex}.tags > span{padding:.4rem .9rem;border:1px solid #6a5628;background:#0c0b09;color:#c4a35a}</style><div class="marquee"><span>Vessel Beauty</span><span>Nomad Hotels</span></div><div class="tags"><span>Brand Systems</span><span>Editorial</span></div>');
$boxedLayoutMarkup = (string) ($boxedLayoutLeaves['serialized_blocks'] ?? '');
$boxedLayoutCss = $css($boxedLayoutLeaves);
$boxedLayoutMetrics = $boxedLayoutLeaves['source_reports']['editability_report']['metrics'] ?? array();
$assert(
    2 === ($boxedLayoutMetrics['wrapper_block_count'] ?? -1)
    && 4 === substr_count($boxedLayoutMarkup, '<!-- wp:paragraph')
    && 4 === preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-paragraph\b[^"]*\bblocks-engine-semantic-[^"]*"[^>]*>(?:Vessel Beauty|Nomad Hotels|Brand Systems|Editorial)<\/p>/', $boxedLayoutMarkup)
    && ! str_contains($boxedLayoutMarkup, 'blocks-engine-inline-layout-carrier')
    && ! str_contains($boxedLayoutMarkup, 'blocks-engine-css-owned-layout-item')
    && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{]*\{display:inline-flex;align-items:center;padding:0 3rem;color:#68625a\}/', $boxedLayoutCss)
    && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{]*\{padding:\.4rem \.9rem;border:1px solid #6a5628;background:#0c0b09;color:#c4a35a\}/', $boxedLayoutCss)
    && 'pass' === ($boxedLayoutLeaves['source_reports']['wp_block_validity']['status'] ?? ''),
    'boxed direct flex text leaves retain author CSS and editor validity without one Group per leaf'
);

$textOnlyLayoutItems = $transform('<style>.grid{display:grid;grid-template-columns:repeat(2,1fr)}</style><div class="grid"><div>One</div><div>Two</div></div>');
$assert(array() === ($textOnlyLayoutItems['source_reports']['html']['author_layout_topology'] ?? array()), 'text-only author-layout leaves do not report an element-topology change');

$mediaLayout = $transform('<style>@media (min-width:700px){@supports (display:grid){.responsive-row{display:grid;gap:2rem}}}</style><div class="responsive-row"><div>One</div><div>Two</div></div>');
$flowLayout = $transform('<style>.flow-row{display:flex}@media (max-width:700px){.flow-row{display:block}}</style><div class="flow-row"><div>One</div><div>Two</div></div>');
$assert('core/group' === ($mediaLayout['blocks'][0]['blockName'] ?? '') && 'core/group' === ($flowLayout['blocks'][0]['blockName'] ?? ''), 'media-only, nested-condition, and flow-reverting CSS layouts retain core/group');

$responsiveMinHeight = $transform('<style>.responsive-section{display:flex;min-height:1000px}@media(max-width:1600px){.responsive-section{min-height:0}}</style><section class="responsive-section"><p>Copy</p></section>');
$responsiveMinHeightMarkup = (string) ($responsiveMinHeight['serialized_blocks'] ?? '');
$responsiveMinHeightCss = $css($responsiveMinHeight);
$assert(
    ! str_contains($responsiveMinHeightMarkup, 'be-inline-geometry-')
    && str_contains($responsiveMinHeightCss, '.responsive-section{display:flex;min-height:1000px}')
    && str_contains($responsiveMinHeightCss, '@media(max-width:1600px){.responsive-section{min-height:0}}'),
    'class-owned min-height with a responsive variant remains under author stylesheet ownership'
);
$inlineResponsiveMinHeight = $transform('<style>.responsive-section{display:flex}@media(max-width:1600px){.responsive-section{min-height:0}}</style><section class="responsive-section" style="min-height:1000px"><p>Copy</p></section>');
$assert(
    str_contains($css($inlineResponsiveMinHeight), 'min-height:1000px !important'),
    'source inline min-height retains inline priority over a normal responsive author rule'
);

$articleLayout = $transform('<style>.article-row{display:flex}</style><div class="article-row"><article>One</article><article>Two</article></div>');
$assert('core/group' === ($articleLayout['blocks'][0]['blockName'] ?? '') && 2 === substr_count((string) ($articleLayout['serialized_blocks'] ?? ''), '<article '), 'CSS-owned groups preserve div to article direct-child topology');

$ordinaryFlow = $transform('<div><p>One</p><p>Two</p></div>');
$assert('core/group' === ($ordinaryFlow['blocks'][0]['blockName'] ?? '') && array() === ($ordinaryFlow['source_reports']['generated_blocks'] ?? array()), 'ordinary flow containers remain core blocks without companion generation');

$unclassedLayout = $transform('<style>header > nav{display:flex;align-items:center;max-width:60rem;margin:0 auto}</style><header><nav><a href="/">Home</a><div>Actions</div></nav></header>');
$unclassedLayoutMarkup = (string) ($unclassedLayout['serialized_blocks'] ?? '');
$unclassedLayoutCss = $css($unclassedLayout);
$assert(preg_match('/<nav class="[^"]*(blocks-engine-source-nav-[^\s"]+)/', $unclassedLayoutMarkup, $unclassedLayoutMarker) === 1 && str_contains($unclassedLayoutCss, ':where(.' . $unclassedLayoutMarker[1] . ')') && str_contains($unclassedLayoutCss, 'display:flex;align-items:center;max-width:60rem'), 'unclassed CSS-owned groups retain selector-projection provenance hooks');

$directControls = $transform('<style>.row{display:flex}</style><div class="row" role="list"><a class="item" href="/one" target="_blank" rel="noopener" role="listitem" data-key="one">One</a><button class="item" type="button" role="listitem" aria-label="Two">Two</button></div>');
$directControlsMarkup = (string) ($directControls['serialized_blocks'] ?? '');
$assert(str_contains($directControlsMarkup, 'wp-block-group row blocks-engine-css-owned-layout') && str_contains($directControlsMarkup, 'href="/one"') && str_contains($directControlsMarkup, 'type="button"') && ! str_contains($directControlsMarkup, 'wp-block-blocks-engine-author-layout'), 'CSS-owned controls retain valid native block content without a companion block');
$assert(array() === ($directControls['source_reports']['generated_blocks'] ?? array()), 'simple direct controls do not generate a companion block dependency');

$logoControl = $transform('<style>.logo-row{display:flex}.logo > svg{width:24px;height:18px}</style><div class="logo-row"><a class="logo" href="/"><svg viewBox="0 0 10 10" aria-hidden="true"><circle cx="5" cy="5" r="4"/></svg><span>Logo</span></a></div>');
$logoMarkup = (string) ($logoControl['serialized_blocks'] ?? '');
$logoAssetCount = count(array_filter($logoControl['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? '')));
$assert(str_contains($logoMarkup, 'assets/materialized-svg/') && 1 === $logoAssetCount && ! str_contains($logoMarkup, '<svg') && ! str_contains($logoMarkup, 'wp-block-blocks-engine-author-layout'), 'passive SVG logo controls retain materialized assets without a companion block');
$assert(array() === ($logoControl['source_reports']['conversion_report']['gutenberg_incompatibilities']['author_layout_topology'] ?? array()), 'SVG-to-image materialization preserves author-layout topology without a false wrapper-change diagnostic');

$inlineSvgOnlyLogo = $transform('<style>.brand-logo{width:228px;height:35px}</style><a class="site-link" href="/"><div class="brand-logo"><svg viewBox="0 0 228 30" width="100%" height="100%" role="img" aria-label="Brand logo"><path d="M0 0h228v30H0z"/></svg></div></a>');
$inlineSvgOnlyLogoMarkup = (string) ($inlineSvgOnlyLogo['serialized_blocks'] ?? '');
$inlineSvgOnlyLogoAssets = array_filter($inlineSvgOnlyLogo['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? ''));
$assert(str_contains($inlineSvgOnlyLogoMarkup, 'brand-logo') && str_contains($inlineSvgOnlyLogoMarkup, 'assets/materialized-svg/') && 1 === preg_match('/>a\{(?=[^}]*display:block)(?=[^}]*width:100%)[^}]*\}/', $css($inlineSvgOnlyLogo)) && 1 === count($inlineSvgOnlyLogoAssets) && ! str_contains($inlineSvgOnlyLogoMarkup, '<svg'), 'an SVG-only logo materializes as a full-width linked image instead of being omitted for lacking text content');

$structuredAnchor = $transform('<style>.row{display:flex}</style><div class="row"><a class="card" href="/"><span>Copy</span><div>Structured</div></a></div>');
$structuredAnchorBlock = $structuredAnchor['blocks'][0] ?? array();
$assert(! str_contains((string) ($structuredAnchor['serialized_blocks'] ?? ''), 'wp-block-blocks-engine-author-layout') && 'core/group' === ($structuredAnchorBlock['blockName'] ?? '') && 'core/group' === ($structuredAnchorBlock['innerBlocks'][0]['blockName'] ?? '') && 2 === count($structuredAnchorBlock['innerBlocks'][0]['innerBlocks'] ?? array()), 'block-structured anchor descendants retain native blocks without a companion block');

$instance = new HtmlTransformer();
$first = $instance->transform('<style>p{color:red}</style><p>First</p>')->toArray();
$second = $instance->transform('<style>.cta:hover{padding:1rem}</style><a class="cta" href="/go" style="padding:1px;background:#000">Go</a>')->toArray();
$assert(! str_contains($css($second), 'blocks-engine-source-p-') && 1 === substr_count($css($second), '> :where(.wp-block-button__link)') && ! str_contains($second['serialized_blocks'], 'core/html'), 'repeated transformer instances reset selector marker state and remain canonical');
$third = $instance->transform('<style>.cta:hover{color:red}</style><p>Read <span class="cta">this</span>.</p>')->toArray();
$assert(str_contains($css($third), 'blocks-engine-richtext-') && ! str_contains($css($third), '> :where(.wp-block-button__link)'), 'repeated selector text resolves against each transform source DOM');

$applicabilityCompilation = new HtmlCompilation();
$applicabilityCompilation->transform('<style>.absent *{color:red}.present,.missing{padding:1rem}</style><div class="present">Present</div>');
$applicabilitySession = (new ReflectionClass($applicabilityCompilation))->getProperty('session')->getValue($applicabilityCompilation);
$applicableRules = $applicabilitySession->authorStyleAnalysis()->styleRules();
$applicableSelectors = array_column(array_merge(...array_column($applicableRules, 'selectors')), 'selector');
$assert(array('.present') === $applicableSelectors, 'the installed page-matching graph omits selectors whose required source signals are absent');

$unmatchableCompilation = new HtmlCompilation();
$unmatchableCompilation->transform('<style>.card:before{content:""}.card::after{content:""}.card p::before{content:""}.card{color:red}</style><div class="card"><p>Copy</p></div>');
$unmatchableSession = (new ReflectionClass($unmatchableCompilation))->getProperty('session')->getValue($unmatchableCompilation);
$unmatchableIndex = $unmatchableSession->authorStyleAnalysis()->styleRuleCandidateIndex();
$indexedAuthorSelectors = array();
foreach ( array( 'universal', 'ids', 'classes', 'tags', 'attributes' ) as $bucket ) {
    $entries = 'universal' === $bucket ? $unmatchableIndex[$bucket] : array_merge(...array_values($unmatchableIndex[$bucket] ?: array(array())));
    foreach ( $entries as $entry ) {
        $indexedAuthorSelectors[(string) ($entry['rule']['selector'] ?? '')] = true;
    }
}
$assert(
    isset($indexedAuthorSelectors['.card'])
        && isset($indexedAuthorSelectors['.card p::before'])
        && ! isset($indexedAuthorSelectors['.card:before']),
    'author candidate index omits selectors this matcher cannot evaluate while retaining direct-child pseudo-element forms'
);

$indexedSelectors = array();
foreach ( $applicabilitySession->sourceStyleResolutionState()->ruleCandidateIndexes as $index ) {
    foreach ( array( 'universal', 'ids', 'classes', 'tags', 'attributes' ) as $bucket ) {
        $entries = 'universal' === $bucket ? $index[$bucket] : array_merge(...array_values($index[$bucket] ?: array(array())));
        foreach ( $entries as $entry ) {
            $indexedSelectors[(string) ($entry['rule']['selector'] ?? '')] = true;
        }
    }
}
$assert(
    array() !== $indexedSelectors && ! isset($indexedSelectors['.absent *']) && ! isset($indexedSelectors['.missing']),
    'source-style candidate indexes omit selectors whose required source signals are absent'
);

$customPropertyCards = $transform('<style>.tour-card{background:linear-gradient(135deg,var(--tone),#fff)}</style><div class="tour-card" style="width:344px;height:430px;--tone:#f06;--unused:discard">First</div><div class="tour-card" style="width:344px;height:430px;--tone:#0af;--unused:discard">Second</div>');
$customPropertyCardsMarkup = (string) ($customPropertyCards['serialized_blocks'] ?? '');
$assert(! str_contains($customPropertyCardsMarkup, '--tone:') && ! str_contains($customPropertyCardsMarkup, '--unused:discard') && str_contains($css($customPropertyCards), '--tone:#f06 !important') && str_contains($css($customPropertyCards), '--tone:#0af !important') && str_contains($css($customPropertyCards), 'background:linear-gradient(135deg,var(--tone),#fff)'), 'author-CSS-consumed card custom properties retain distinct gradient values in generated carrier CSS without unused-property or cross-card leakage');

$customPropertyBackground = (new HtmlTransformer())->transform(
    '<style>.scene{background-image:var(--scene-image);background-size:cover;min-height:280px}@media(max-width:600px){.scene{background-image:var(--mobile-image)}}</style>'
    . '<section class="scene" style="--scene-image:url(/media/hero.jpg?variant=wide#crop);--mobile-image:url(/media/mobile.jpg);--unused:url(/media/unused.jpg)"><h2>Welcome</h2></section>',
    array('asset_metadata' => array(
        '/media/hero.jpg' => array('url' => '/theme/assets/hero.jpg'),
        '/media/mobile.jpg' => array('url' => '/theme/assets/mobile.jpg'),
    ))
)->toArray();
$customPropertyBackgroundCss = $css($customPropertyBackground);
$assert(
    str_contains($customPropertyBackgroundCss, '--scene-image:url(/theme/assets/hero.jpg?variant=wide#crop) !important')
    && str_contains($customPropertyBackgroundCss, '--mobile-image:url(/theme/assets/mobile.jpg) !important')
    && str_contains($customPropertyBackgroundCss, 'background-image:var(--scene-image)')
    && str_contains($customPropertyBackgroundCss, 'background-image:var(--mobile-image)')
    && ! str_contains($customPropertyBackgroundCss, 'unused.jpg'),
    'consumed inline background-image custom properties retain localized URLs and conditional image selection without carrying unused URLs'
);
$assert(
    'core/group' === ($customPropertyBackground['blocks'][0]['blockName'] ?? '')
    && ! str_contains((string) $customPropertyBackground['serialized_blocks'], '--scene-image:')
    && 'pass' === ($customPropertyBackground['source_reports']['wp_block_validity']['status'] ?? ''),
    'custom-property backgrounds retain native Group serialization with CSS-owned responsive paint'
);

foreach (array('url(javascript:alert(1))', 'expression(alert(1))') as $unsafeValue) {
    $unsafeCustomPropertyBackground = $transform('<style>.scene{background-image:var(--scene-image)}</style><section class="scene" style="--scene-image:' . $unsafeValue . '"><h2>Welcome</h2></section>');
    $assert(
        ! str_contains($css($unsafeCustomPropertyBackground), $unsafeValue),
        'URL custom-property carriers retain the existing unsafe-value rejection'
    );
}

$pseudoCustomProperty = $transform('<style>.tour-card::before{content:"";background:var(--accent)}</style><div class="tour-card" style="width:344px;height:430px;--accent:#fc0;--unused:discard">Card</div>');
$pseudoCustomPropertyMarkup = (string) ($pseudoCustomProperty['serialized_blocks'] ?? '');
$assert(! str_contains($pseudoCustomPropertyMarkup, '--accent:') && ! str_contains($pseudoCustomPropertyMarkup, '--unused:discard') && str_contains($css($pseudoCustomProperty), '--accent:#fc0 !important') && str_contains($css($pseudoCustomProperty), '::before{content:"";background:var(--accent)}'), 'pseudo-element author rules retain only their consumed custom properties in generated carrier CSS');

$inheritedConditionalCustomProperty = $transform('<style>@media (prefers-reduced-motion:no-preference){.scene .visual{margin-bottom:calc(100lvh - max(100lvh,var(--motion-comp-height,100%)))}}</style><div class="scene" style="--motion-comp-height:742px;--unused:discard"><div class="visual">Visual</div></div>');
$inheritedConditionalCustomPropertyMarkup = (string) ($inheritedConditionalCustomProperty['serialized_blocks'] ?? '');
$inheritedConditionalCustomPropertyCss = $css($inheritedConditionalCustomProperty);
$assert(
    ! str_contains($inheritedConditionalCustomPropertyMarkup, '--motion-comp-height:')
    && str_contains($inheritedConditionalCustomPropertyCss, '--motion-comp-height:742px !important')
    && ! str_contains($inheritedConditionalCustomPropertyCss, '--unused:'),
    'inherited inline custom properties consumed by conditional descendant rules retain a generated carrier'
);

$geometryCustomProperty = $transform('<div style="width:var(--card-width);height:430px;--card-width:344px;--unused:discard">Card</div>');
$geometryCustomPropertyMarkup = (string) ($geometryCustomProperty['serialized_blocks'] ?? '');
$assert(! str_contains($geometryCustomPropertyMarkup, '--card-width:') && ! str_contains($geometryCustomPropertyMarkup, '--unused:discard') && str_contains($css($geometryCustomProperty), '--card-width:344px !important'), 'inline geometry retains only its referenced custom property in generated carrier CSS');

$customPropertyRoundTrip = $transform('<style>.tour-card{background:linear-gradient(135deg,var(--tone),var(--accent))}</style><div class="tour-card" style="--tone:#315b74;border-color:var(--line);border-width:1px;border-style:solid;border-radius:var(--radius);padding:1.2rem;min-height:430px;--accent:#d9b86c">Card</div>');
$customPropertyRoundTripMarkup = (string) ($customPropertyRoundTrip['serialized_blocks'] ?? '');
$assert(
    str_contains($customPropertyRoundTripMarkup, 'style="border-style:solid;border-width:1px;border-radius:var(--radius);padding-top:1.2rem;padding-right:1.2rem;padding-bottom:1.2rem;padding-left:1.2rem"')
    && ! str_contains($customPropertyRoundTripMarkup, 'has-border-color')
    && ! str_contains($customPropertyRoundTripMarkup, 'min-height:430px')
    && ! str_contains($customPropertyRoundTripMarkup, '--accent:')
    && str_contains($css($customPropertyRoundTrip), '--tone:#315b74 !important')
    && str_contains($css($customPropertyRoundTrip), '--accent:#d9b86c !important')
    && str_contains($css($customPropertyRoundTrip), 'border-color:var(--line)')
    && str_contains($css($customPropertyRoundTrip), 'min-height:430px !important')
    && 'pass' === ($customPropertyRoundTrip['source_reports']['wp_block_validity']['status'] ?? ''),
    'unresolved color variables, custom properties, and dimensions move to generated carrier CSS while supported styles retain a valid core block round trip',
    $customPropertyRoundTripMarkup
);

$neutralSingleGroup = $transform('<style>.outer .copy{color:red}</style><div class="outer"><div class="content"><p class="copy">Copy</p></div></div>');
$neutralSingleGroupMarkup = (string) ($neutralSingleGroup['serialized_blocks'] ?? '');
$assert(1 === substr_count($neutralSingleGroupMarkup, '<!-- wp:group') && str_contains($neutralSingleGroupMarkup, 'outer content') && str_contains($css($neutralSingleGroup), '.outer .copy{color:red}'), 'neutral single-Group wrappers coalesce while retaining their descendant selector hook on the child Group');

$selectorEdgeGroup = $transform('<style>.outer > .content{color:red}</style><div class="outer"><div class="content"><p>Copy</p></div></div>');
$assert(1 === preg_match('~<div class="wp-block-group outer"><!-- wp:group \{"className":"content"[^>]*\} --><div class="wp-block-group [^"]*\bcontent\b~', (string) ($selectorEdgeGroup['serialized_blocks'] ?? '')) && ! str_contains((string) ($selectorEdgeGroup['serialized_blocks'] ?? ''), 'layout-shell') && str_contains($css($selectorEdgeGroup), '.outer > .content{color:red}'), 'native Group nesting retains the exact parent-child edge required by author selectors');

$geometryEdgeGroup = $transform('<style>.content{margin:10px}</style><div class="outer"><div class="content"><p>Copy</p></div></div>');
$assert(2 === substr_count((string) ($geometryEdgeGroup['serialized_blocks'] ?? ''), '<!-- wp:group') && ! str_contains((string) ($geometryEdgeGroup['serialized_blocks'] ?? ''), 'layout-shell') && str_contains($css($geometryEdgeGroup), 'margin:10px'), 'native Group nesting retains the child containing block required by author geometry');

$neutralSameSourceGroupChain = $transform('<div class="outer"><div class="middle"><div class="content"><p>Copy</p></div></div></div>');
$neutralSameSourceGroupChainMarkup = (string) ($neutralSameSourceGroupChain['serialized_blocks'] ?? '');
$assert(1 === substr_count($neutralSameSourceGroupChainMarkup, '<!-- wp:group') && str_contains($neutralSameSourceGroupChainMarkup, 'outer middle content'), 'neutral same-source Group chains coalesce to their source-provenance leaf');

$commentAnnotatedGroupChain = $transform('<div class="outer"><!-- export annotation --><div class="content"><p>Copy</p></div></div>');
$commentAnnotatedGroupChainMarkup = (string) ($commentAnnotatedGroupChain['serialized_blocks'] ?? '');
$assert(1 === substr_count($commentAnnotatedGroupChainMarkup, '<!-- wp:group') && str_contains($commentAnnotatedGroupChainMarkup, 'outer content'), 'comment-annotated neutral Group wrappers coalesce because comments are semantically transparent');

$sameSourceGroupChainSelectorEdge = $transform('<style>.outer > .middle{color:red}</style><div class="outer"><div class="middle"><div class="content"><p>Copy</p></div></div></div>');
$assert(str_contains((string) ($sameSourceGroupChainSelectorEdge['serialized_blocks'] ?? ''), '<div class="wp-block-group outer"><!-- wp:group {"className":"middle content"} -->') && ! str_contains((string) ($sameSourceGroupChainSelectorEdge['serialized_blocks'] ?? ''), 'layout-shell') && str_contains($css($sameSourceGroupChainSelectorEdge), '.outer > .middle{color:red}'), 'same-source Group chains keep the selected outer boundary as a native Group');

$semanticWrapperChain = $transform('<section class="feature"><div class="copy"><div class="rich"><h2>Editable heading</h2></div></div></section>');
$semanticWrapperBlock = $semanticWrapperChain['blocks'][0] ?? array();
$assert(
    'core/group' === ($semanticWrapperBlock['blockName'] ?? '')
    && 'section' === ($semanticWrapperBlock['attrs']['tagName'] ?? '')
    && 'core/group' === ($semanticWrapperBlock['innerBlocks'][0]['blockName'] ?? '')
    && 'copy rich' === ($semanticWrapperBlock['innerBlocks'][0]['attrs']['className'] ?? '')
    && array('core/heading') === array_column($semanticWrapperBlock['innerBlocks'][0]['innerBlocks'] ?? array(), 'blockName')
    && ! str_contains((string) ($semanticWrapperChain['serialized_blocks'] ?? ''), 'layout-shell'),
    'a unary semantic wrapper chain stays native Groups around native editable text leaves'
);

$siblingSemanticSections = $transform('<main><section><h2>First</h2></section><section><h2>Second</h2></section></main>');
$assert(2 === count($siblingSemanticSections['blocks'][0]['innerBlocks'] ?? array()), 'sibling semantic sections remain separately selectable editor areas');

$nestedFlex = $transform('<div style="display:flex"><div style="display:flex"><p>A</p><p>B</p></div></div>');
$nestedFlexMarkup = (string) ($nestedFlex['serialized_blocks'] ?? '');
$assert(1 === substr_count($nestedFlexMarkup, '<!-- wp:group') && str_contains($nestedFlexMarkup, 'blocks-engine-css-owned-layout'), 'redundant nested flex wrappers coalesce to the child geometry group');

$flexItemGroup = $transform('<div style="display:flex"><div><p>A</p><p>B</p></div></div>');
$flexItemRoot = $flexItemGroup['blocks'][0] ?? array();
// A shell that saves both css-owned wrappers keeps the flex item as a direct child.
$assert((2 === substr_count((string) ($flexItemGroup['serialized_blocks'] ?? ''), '<!-- wp:group') && str_contains((string) ($flexItemRoot['attrs']['className'] ?? ''), 'blocks-engine-css-owned-layout') && str_contains((string) ($flexItemRoot['innerBlocks'][0]['attrs']['className'] ?? ''), 'blocks-engine-css-owned-layout')) || ('custom/layout-shell' === ($flexItemRoot['blockName'] ?? null) && 2 === count(array_filter($flexItemRoot['attrs']['wrappers'] ?? array(), static fn (array $wrapper): bool => str_contains((string) ($wrapper['attributes']['class'] ?? ''), 'blocks-engine-css-owned-layout')))), 'a flex item wrapper around stacked content remains a direct CSS-owned child');

$namedFlex = $transform('<style>.shell{display:flex}</style><div class="shell"><div style="display:flex"><p>A</p><p>B</p></div></div>');
$assert(1 === substr_count((string) ($namedFlex['serialized_blocks'] ?? ''), '<!-- wp:group') && str_contains((string) ($namedFlex['blocks'][0]['attrs']['className'] ?? ''), 'shell') && str_contains((string) ($namedFlex['blocks'][0]['attrs']['className'] ?? ''), 'blocks-engine-css-owned-layout') && 2 === count($namedFlex['blocks'][0]['innerBlocks'] ?? array()) && str_contains($css($namedFlex), '.shell{display:flex}'), 'author-named flex wrappers transfer their class onto a redundant nested flex child');

$boxedTextWrapper = $transform('<style>@layer utilities{.footer-note{margin-top:calc(var(--spacing) * 12);padding-top:calc(var(--spacing) * 6);border-top-style:solid;border-top-width:1px}}</style><footer><div class="footer-note">Footer text</div></footer>');
$boxedTextWrapperMarkup = (string) ($boxedTextWrapper['serialized_blocks'] ?? '');
$boxedTextWrapperCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $boxedTextWrapper['assets'] ?? array()));
$assert(
    str_contains($boxedTextWrapperMarkup, '<p class="footer-note blocks-engine-lowered-paragraph">Footer text</p>')
        && ! str_contains($boxedTextWrapperMarkup, 'wp-block-group footer-note'),
    'a box-styled div text wrapper is one paragraph box, not a group plus an added paragraph',
    $boxedTextWrapperMarkup
);
$assert(
    str_contains($boxedTextWrapperCss, '@layer blocks-engine-reset{:root :where(p.blocks-engine-lowered-paragraph){margin-block-start:0;margin-block-end:0}}')
        && str_contains($boxedTextWrapperCss, '@layer blocks-engine-reset,utilities;'),
    'the lowered-paragraph margin reset sits in the engine reset layer, below layered author spacing utilities',
    $boxedTextWrapperCss
);

$semanticWork = new HtmlTransformerAnalysisCache();
$selectors = array('.leaf');
for ($index = 0; $index < 20; ++$index) {
    $selectors[] = '.leaf:not(.absent-' . $index . ')';
}
(new HtmlTransformer(analysisCache: $semanticWork))->transform(
    '<style>' . implode(',', $selectors) . '{color:red}</style>'
    . '<ul><li><span class="leaf">Label</span><div><p>Details</p><p>More</p></div></li></ul>'
);
$assert(1 === $semanticWork->inlineSemanticLineChecks, 'many selectors reaching one structural-list span share its line-participation decision');

if ( $failures > 0 ) {
    fwrite(STDERR, "Author selector semantics unit tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}
fwrite(STDOUT, "Author selector semantics unit tests: {$passes} passed\n");
