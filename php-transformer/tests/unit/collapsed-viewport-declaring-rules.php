<?php
/**
 * Collapsed-viewport questions ask for a few properties (display, position,
 * flex flow) of many elements. A rule that declares none of them cannot
 * contribute a fact, so its selectors must not be matched against each
 * element asked about: on site-builder captures with thousands of author
 * rules that matching dominated page compilation.
 *
 * The contract: only rules declaring a requested property are matched, and
 * the declarations returned are unchanged. Widths where the same conditions
 * hold share one rule list, and an item of a long gallery is not resolved again
 * for every item before it.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlCompilation;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;

$elements = 20;
$colorRules = 200;
$document = new DOMDocument();
$document->loadHTML('<!doctype html><html><body>' . str_repeat('<div class="item"></div>', $elements) . '</body></html>');
$body = $document->getElementsByTagName('body')->item(0);
$rule = static fn (int $order, string $selector, array $declarations, array $conditions = array()): array => array(
    'order' => $order,
    'declarations' => $declarations,
    'conditions' => $conditions,
    'selectors' => array(array('selector' => $selector, 'parsed' => CssSelectorMatcher::parse($selector))),
);
$rules = array();
for ($index = 0; $index < $colorRules; ++$index) {
    $rules[] = $rule($index, '.item:nth-child(' . ($index + 1) . ')', array('color' => '#123456'));
}
$rules[] = $rule($colorRules, '.item', array('display' => 'flex'));
$rules[] = $rule($colorRules + 1, '.item', array('display' => 'none'), array('@media (max-width: 767px)'));

$reflection = new ReflectionClass(HtmlCompilation::class);
$compile = static function (DOMElement $body, array $rules) use ($reflection): array {
    $compilation = new HtmlCompilation();
    $authorStyles = new AuthorStyleAnalysis('', '', array(), $body);
    $authorStyles->installStyleRules($rules);
    $reflection->getProperty('session')->getValue($compilation)->installAuthorStyleAnalysis($authorStyles);

    return array($compilation, $reflection->getProperty('styleResolver')->getValue($compilation), $authorStyles->selectorMatchCache());
};
[, $resolver, $cache] = $compile($body, $rules);

$results = array();
foreach ($body->getElementsByTagName('div') as $element) {
    $results[] = $resolver->authorViewport->collapsed($element, array('display'));
}
$lookups = $cache->matchHits + $cache->matchMisses;

if (array_fill(0, $elements, array('display' => 'none')) !== $results) {
    fwrite(STDERR, 'FAIL: collapsed-viewport display changed: ' . json_encode($results) . PHP_EOL);
    exit(1);
}
// Two display rules per element; the 200 color-only rules are never matched.
if ($lookups > 2 * $elements) {
    fwrite(STDERR, sprintf('FAIL: %d selector lookups for %d elements; rules that declare no requested property were matched.%s', $lookups, $elements, PHP_EOL));
    exit(1);
}

// Four breakpoints split the widths into five ranges. Sampling both sides of
// each breakpoint asks about sixteen widths, but only five lists of rules.
$breakpoints = array(600, 800, 1000, 1200);
$rules = array($rule(0, '.item', array('display' => 'flex')));
foreach ($breakpoints as $index => $breakpoint) {
    $rules[] = $rule($index + 1, '.item', array('order' => (string) $index), array('/* step */', '@media (min-width: ' . $breakpoint . 'px)'));
}
[, $resolver, $cache] = $compile($body, $rules);
$item = $body->getElementsByTagName('div')->item(0);
$widths = $resolver->authorViewport->sampleWidths();
foreach ($widths as $width) {
    $passed = count(array_filter($breakpoints, static fn (int $breakpoint): bool => $breakpoint <= $width));
    $expected = array('display' => 'flex') + (0 === $passed ? array() : array('order' => (string) ($passed - 1)));
    $actual = $resolver->authorViewport->atViewport($item, array('display', 'order'), $width);
    if ($expected != $actual) {
        fwrite(STDERR, "FAIL: declarations at {$width}px changed: " . json_encode($actual) . PHP_EOL);
        exit(1);
    }
}
$lists = $cache->candidateRuleMisses;
if ($lists > count($breakpoints) + 1 || count($breakpoints) + 1 !== count($resolver->authorViewport->distinctWidths($widths))) {
    fwrite(STDERR, sprintf('FAIL: %d rule lists built for %d widths with %d distinct sets of conditions.%s', $lists, count($widths), count($breakpoints) + 1, PHP_EOL));
    exit(1);
}

// Whether a gallery item covers an image before it: its own placement and its
// parent's display are the same whichever earlier item is asked about.
$itemLookups = static function (int $items) use ($compile, $reflection, $rule): int {
    $document = new DOMDocument();
    $document->loadHTML('<!doctype html><html><body><div class="gallery">' . str_repeat('<div class="tile"><img src="/tile.jpg"></div>', $items) . '</div></body></html>');
    [$compilation, , $cache] = $compile($document->getElementsByTagName('body')->item(0), array(
        $rule(0, '.gallery', array('display' => 'block')),
        $rule(1, '.tile', array('display' => 'block')),
    ));
    $projector = $reflection->getProperty('sourceBlockAttributeProjector')->getValue($compilation);
    $last = $document->getElementsByTagName('div')->item($items);
    if ((new ReflectionMethod($projector, 'overlaysEarlierImage'))->invoke($projector, $last)) {
        fwrite(STDERR, 'FAIL: a tile in normal flow reads as a layer over an earlier image.' . PHP_EOL);
        exit(1);
    }

    return $cache->matchHits + $cache->matchMisses;
};
[$few, $many] = array($itemLookups(10), $itemLookups(200));
if (0 === $few || $many !== $few) {
    fwrite(STDERR, sprintf('FAIL: %d selector lookups for the last of 200 tiles, %d for the last of 10.%s', $many, $few, PHP_EOL));
    exit(1);
}

echo "collapsed-viewport-declaring-rules: {$lookups} selector lookups for {$elements} elements, {$lists} rule lists for " . count($widths) . " widths\n";
