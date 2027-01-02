<?php
/**
 * The author rules are read once for every question about a viewport, and the
 * resting rules stay read while a runtime state is asked about. What was read
 * must not outlive the rules or the container style queries it rests on.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorViewportDeclarations;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorViewportRules;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolutionContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StyleResolver;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\StylesheetAnalysisComposer;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};

$dom = new DOMDocument();
$dom->loadHTML('<html><body><p id="a" class="one">A</p><p id="b" class="two">B</p></body></html>');
$session = new HtmlTransformerSession(new Runtime(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SourceElementDescription(new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Classification\SourceElementClassifier(), new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\CommerceStructureRecognizer()));
$state = $session->sourceStyleResolutionState();
$context = new StyleResolutionContext(
    static fn (string $selector): array => $state->parsedSelector($selector),
    static fn (string $className): string => $className,
    static fn (string $url): string => $url
);
$analysisCache = new HtmlTransformerAnalysisCache();
$resolver = new StyleResolver($session, $context, $analysisCache);
$viewport = new AuthorViewportDeclarations($session, $resolver->cascade);
$body = $dom->getElementsByTagName('body')->item(0);
$authorStyles = new AuthorStyleAnalysis('', '', array(), $body);
$session->installAuthorStyleAnalysis($authorStyles);
$composer = new StylesheetAnalysisComposer($resolver, $analysisCache);
$rules = static function (string $css) use ($composer, $body): array {
    return $composer->composedAuthorSelectorAnalysis($composer->authorStylesheetPayloads('', $css, new AuthorStyleAnalysis('', $css, array(), $body)))['rules'];
};
$element = static fn (string $id): DOMElement => $dom->getElementById($id);

// Every question, and a runtime state in between, reads each rule set once.
$resting = $rules('.one{width:10px;color:red}.two{width:20px}@media(max-width:600px){.two{width:25px}}.one::before{width:5px}');
$authorStyles->installStyleRules($resting, $rules('.one{width:10px;color:red}.two{width:20px}.one.open{width:99px}'));
$read = AuthorViewportRules::$ruleSetsRead;
$assert('10px' === ( $viewport->reference($element('a'), array( 'width' ))['width'] ?? '' ), 'the resting width is read');
$assert('99px' === ( $viewport->collapsed($element('a'), array( 'width' ), array( 'open' ))['width'] ?? '' ), 'the open state has its own width');
$assert('red' === ( $viewport->reference($element('a'), array( 'color', 'width' ))['color'] ?? '' ), 'another property set is read from the same rules');
$assert('25px' === ( $viewport->collapsed($element('b'), array( 'width' ))['width'] ?? '' ), 'a condition that holds on a phone applies there');
$assert('20px' === ( $viewport->reference($element('b'), array( 'width' ))['width'] ?? '' ), 'and not on a desktop');
$assert('5px' === ( $viewport->atViewport($element('a'), array( 'width' ), 1440.0, pseudoElement: 'before')['width'] ?? '' ), 'a generated box has its own rules');
$assert('99px' === ( $viewport->collapsed($element('a'), array( 'width' ), array( 'open' ))['width'] ?? '' ), 'the open state is asked about again');
$assert(2 === AuthorViewportRules::$ruleSetsRead - $read, 'two rule sets are read once each: ' . ( AuthorViewportRules::$ruleSetsRead - $read ));

// Rules the capture wrote to keep a disclosure open are left out on request.
$captured = $rules('.one{width:10px}.one{width:70px}');
$captured[1]['capture_only'] = true;
$authorStyles->installStyleRules($captured);
$assert('70px' === ( $viewport->reference($element('a'), array( 'width' ))['width'] ?? '' ), 'a capture rule applies unless it is left out');
$assert('10px' === ( $viewport->reference($element('a'), array( 'width' ), true)['width'] ?? '' ), 'a capture rule is left out on request');

// Newly installed rules replace what was read, also with as many rules.
$authorStyles->installStyleRules($rules('.one{width:30px}.two{width:40px}'));
$assert('30px' === ( $viewport->reference($element('a'), array( 'width' ))['width'] ?? '' ), 'new rules are read');
$assert('30px' === ( $viewport->reference($element('a'), array( 'width' ), true)['width'] ?? '' ), 'new rules are read without the capture rules too');

// Whether a container style query holds is asked again with another stylesheet.
$authorStyles->installStyleRules($rules('.one{width:1px}@container style(--mode: wide){.one{width:2px}}'));
$state->setFormLayoutCss(':root{--mode:narrow}@container style(--mode: wide){.one{width:2px}}');
$assert('1px' === ( $viewport->atViewport($element('a'), array( 'width' ), 1440.0)['width'] ?? '' ), 'a style query that does not hold');
$state->setFormLayoutCss(':root{--mode:wide}@container style(--mode: wide){.one{width:2px}}');
$authorStyles->releaseSelectorMatchCache();
$assert('2px' === ( $viewport->atViewport($element('a'), array( 'width' ), 1440.0)['width'] ?? '' ), 'holds once the stylesheet sets the value');

// Properties only some devices or widths set are found among those rules alone.
$authorStyles->installStyleRules($rules('.one{width:1px}@media(max-width:600px){.one{color:red}}@media(max-width:600px){.two{height:1px}}'));
$assert(array( 'color' ) === array_keys($authorStyles->subjectVariantProperties($element('a'))), 'the properties a condition sets');
$authorStyles->installStyleRules($rules('.one{width:1px}@media(max-width:600px){.one{height:1px}}'));
$assert(array( 'height' ) === array_keys($authorStyles->subjectVariantProperties($element('a'))), 'are read again from new rules');
$assert(array() === $authorStyles->subjectVariantProperties($element('b')), 'an element no such rule names has none');

// The font faces belong to the stylesheet they were read from.
$state->setFormLayoutCss('@font-face{font-family:"One Sans";src:url(a.woff2)}');
$assert(array( 'one sans' ) === array_keys($resolver->typography()->authorFontFaceFamilies()), 'the families a sheet declares');
$state->setFormLayoutCss('@font-face{font-family:Two;src:url(b.woff2)}');
$assert(array( 'two' ) === array_keys($resolver->typography()->authorFontFaceFamilies()), 'are read again from another sheet');

if ( $failures > 0 ) {
    exit(1);
}
echo "author rule sets read once ok\n";
