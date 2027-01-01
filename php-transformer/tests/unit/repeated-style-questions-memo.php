<?php
/**
 * Repeated questions about an element's author styles are answered once. An
 * answer must not outlive what it was read from: the element's own attributes,
 * the selector matches (also when a new match cache starts counting again) and
 * the installed rules.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session\HtmlTransformerSession;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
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
$context = new StyleResolutionContext(
    static fn (string $selector): array => $session->sourceStyleResolutionState()->parsedSelector($selector),
    static fn (string $className): string => $className,
    static fn (string $url): string => $url
);
$analysisCache = new HtmlTransformerAnalysisCache();
$resolver = new StyleResolver($session, $context, $analysisCache);
$viewport = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorViewportDeclarations($session, $resolver->cascade);
$authorStyles = new AuthorStyleAnalysis('', '', array(), $dom->getElementsByTagName('body')->item(0));
$session->installAuthorStyleAnalysis($authorStyles);
$composer = new StylesheetAnalysisComposer($resolver, $analysisCache);
$install = static function (string $css) use ($composer, $dom, $authorStyles): void {
    $styles = new AuthorStyleAnalysis('', $css, array(), $dom->getElementsByTagName('body')->item(0));
    $authorStyles->installStyleRules($composer->composedAuthorSelectorAnalysis($composer->authorStylesheetPayloads('', $css, $styles))['rules']);
};
$width = static fn (string $id): string => $viewport->atViewport($dom->getElementById($id), array('width'), 1440.0)['width'] ?? '';

$install('.one{width:10px}.two{width:20px}');
$assert('10px' === $width('a') && '10px' === $width('a'), 'a repeated question keeps its answer: ' . $width('a'));
$assert('20px' === $width('b'), 'another element gets its own answer: ' . $width('b'));

$dom->getElementById('a')->setAttribute('style', 'width:30px');
$assert('30px' === $width('a'), 'an element restyled in place is read again: ' . $width('a'));
$dom->getElementById('a')->removeAttribute('style');

$install('.one{width:40px}.two{width:50px}');
$assert('40px' === $width('a'), 'newly installed rules are read: ' . $width('a'));

// The next cache starts at the same revision and hands out its keys anew.
$authorStyles->releaseSelectorMatchCache();
$assert('50px' === $width('b'), 'a new match cache does not give an element the answer of another: ' . $width('b'));
$assert('40px' === $width('a'), 'nor the other way round: ' . $width('a'));

// The quick path for selector lists splits where the scanner does.
foreach ( array(
    '.a:is(.b,.c),.d' => array('.a:is(.b,.c)', '.d'),
    '[data-x="a,b"],.c' => array('[data-x="a,b"]', '.c'),
    ':not(:is(.a,[t=")"]),.b) , p' => array(':not(:is(.a,[t=")"]),.b) ', ' p'),
    "[a='(,'],b" => array("[a='(,']", 'b'),
    '.a\\,b,.c:is(d)' => array('.a\\,b', '.c:is(d)'),
    '.a/* , */,.b' => array('.a/* , */', '.b'),
) as $list => $parts ) {
    $assert($parts === CssStylesheetTransformer::splitSelectorList($list), 'list splits into its selectors: ' . $list . ' ' . json_encode(CssStylesheetTransformer::splitSelectorList($list)));
}

if ( $failures > 0 ) {
    exit(1);
}
echo "repeated style questions memo ok\n";
