<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssElementCandidateIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorCompoundInspector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;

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

$dom = new DOMDocument();
libxml_use_internal_errors(true);
$dom->loadHTML('<!doctype html><div id="root"><section class="outer"><p id="one" class="item a" DATA-VALUE="alpha beta" DATA-LANG="en-US" DATA-START="prefix-value" DATA-END="value-suffix" DATA-CONTAINS="x-mid-y" DATA-QUOTED="a, b c">one</p><!-- note --><p id="two" class="item 10">two</p><input id="control" TYPE="text"><span id="target" class="final">target</span></section></div>');
libxml_clear_errors();
$byId = static fn (string $id): DOMElement => $dom->getElementById($id);
$match = static fn (string $selector, DOMElement $element, bool $suffix = false): array => CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($selector), $suffix);
$assert($match('section > p:nth-of-type(2)', $byId('two'))['matches'], 'structural source selectors count only same-tag siblings');
$assert($match('section > span:nth-of-type(1)', $byId('target'))['matches'], 'mixed tags and comments do not shift the type index');
$assert(!$match('section > span:nth-of-type(4)', $byId('target'))['matches'], 'nth-of-type differs from absolute child position');

foreach ( array( 'p.item#one', '*#one' ) as $selector ) {
    $result = $match($selector, $byId('one'));
    $assert($result['supported'] && $result['matches'], "matches compound {$selector}");
}
$result = $match('P.outer', $byId('one'));
$assert($result['supported'] && ! $result['matches'], 'matches HTML tag names case-insensitively');

foreach ( array( '[data-value]', '[DATA-VALUE="alpha beta"]', '[DaTa-VaLuE~=beta]', '[DATA-LANG|=en]', '[data-start^=prefix]', '[DATA-END$=suffix]', '[data-contains*=mid]', '[DATA-QUOTED="a, b c"]', '[data-lang="EN-us" i]' ) as $selector ) {
    $result = $match($selector, $byId('one'));
    $assert($result['supported'] && $result['matches'], "matches case-insensitive HTML attribute name {$selector}");
}
$result = $match('[\\44 ATA-VALUE="alpha beta"]', $byId('one'));
$assert($result['supported'] && $result['matches'], 'decodes and normalizes escaped HTML attribute names');

$byId('target')->setAttribute('class', 'final final blocks-engine-editor-anchor-one');
$indexedElements = iterator_to_array($dom->getElementsByTagName('*'));
$candidateIndex = new CssElementCandidateIndex($indexedElements);
foreach (array('P', '#one', '.outer > .item.a', '.outer > :is(.final,.a)', ':is(.final,*)', ':not(.item)', '[data-value]', '.item:hover', '.absent') as $selector) {
    $parsed = CssSelectorMatcher::parse($selector);
    $assert(CssSelectorMatcher::filterMatching($indexedElements, $parsed, true) === $candidateIndex->matching($parsed, true), "indexed matching preserves elements and order for {$selector}");
}
foreach (array(
    ':where(p[data-value*=beta])' => array('one'),
    ':is(span.final)' => array('target'),
    ':where(p[data-value*=beta],input[type=text])' => array('one', 'control'),
    ':is(:where(.final, #one), section > p):not(.unused)' => array('one', 'two', 'target'),
    ':is(.final, [data-language-missing], *)' => array_map(static fn (DOMElement $element): string => $element->getAttribute('id'), $indexedElements),
) as $selector => $expected) {
    $parsed = CssSelectorMatcher::parse($selector);
    $candidates = $candidateIndex->candidates($parsed);
    $assert($expected === array_map(static fn (DOMElement $element): string => $element->getAttribute('id'), $candidates), "candidate buckets for {$selector}");
    $assert(CssSelectorMatcher::filterMatching($indexedElements, $parsed, true) === $candidateIndex->matching($parsed, true), "indexed matching preserves elements and order for {$selector}");
}
$byId('target')->setAttribute('class', 'final');

$xml = new DOMDocument();
$xml->loadXML('<!DOCTYPE item [<!ATTLIST item status CDATA "ready">]><item/>');
$xmlIndex = new CssElementCandidateIndex($xml->getElementsByTagName('*'));
$assert(array($xml->documentElement) === $xmlIndex->matching(CssSelectorMatcher::parse('[status=ready]')), 'attribute buckets do not hide DTD defaults');

$result = $match('div section > p + p', $byId('two'));
$assert($result['supported'] && $result['matches'], 'matches adjacent sibling through a comment');
foreach ( array( 'div>section>p~span', 'div section .final' ) as $selector ) {
    $result = $match($selector, $byId('target'));
    $assert($result['supported'] && $result['matches'], "matches combinators {$selector}");
}

foreach ( array( '.\\31 0', '#\\74 wo', '\\64 iv', '--name', '-name', '.\\31 0', '[data-quoted="a\\2c  b c"]' ) as $selector ) {
    $element = '#\\74 wo' === $selector || '.\\31 0' === $selector ? $byId('two') : ('\\64 iv' === $selector ? $byId('root') : $byId('one'));
    $result = $match($selector, $element);
    $assert($result['supported'], "accepts valid identifier grammar {$selector}");
}
$result = $match('\\64 iv', $byId('root'));
$assert($result['supported'] && $result['matches'], 'decodes an escaped type-selector start');
$result = $match('.\\31 0', $byId('two'));
$assert($result['matches'], 'decodes escaped class identifier');
$result = $match('[data-quoted="a\\2c  b c"]', $byId('one'));
$assert($result['matches'], 'decodes escaped attribute value');

$parsed = CssSelectorMatcher::parse('.final:hover:focus:active');
$assert($parsed['supported'] && array( 'start' => 6, 'end' => 25 ) === $parsed['pseudo_state_suffix_span'] && 6 === $parsed['rightmost_rewrite_end'], 'exposes dynamic pseudo suffix span and rewrite boundary');
$assert(! CssSelectorMatcher::matches($byId('target'), $parsed)['supported'], 'dynamic suffix requires caller acknowledgement');
$assert(CssSelectorMatcher::matches($byId('target'), $parsed, true)['matches'], 'caller acknowledgement permits structural dynamic-pseudo match');

foreach ( array( 'p:first-child' => 'one', 'p:nth-child(2)' => 'two', 'span:last-child' => 'target' ) as $selector => $id ) {
    $result = $match($selector, $byId($id));
    $assert($result['supported'] && $result['matches'], "matches structural pseudo-class {$selector}");
}
$assert(! $match('p:nth-child(1)', $byId('two'))['matches'], 'rejects a non-matching structural child index');
$assert($match('section > p:not(.a)', $byId('two'))['matches'] && ! $match('section > p:not(.a)', $byId('one'))['matches'], 'matches simple negated compounds through direct-child selectors');
$assert($match(':is(#root) [data-value]', $byId('one'))['matches'], 'matches a single-simple-selector is() ancestry compound');
$assert($match(':is(p.item)[data-value]', $byId('one'))['matches'], 'matches a single-simple-selector is() rightmost compound');
$assert($match(':where(#root) [data-value]', $byId('one'))['matches'], 'matches a single-simple-selector where() ancestry compound');
$assert($match(':where(p.item)[data-value]', $byId('one'))['matches'], 'matches a single-simple-selector where() rightmost compound');

$assert($match('section > :is(.missing, .a)', $byId('one'))['matches'] && ! $match('section > :is(.missing, .a)', $byId('two'))['matches'], 'matches an is() selector list when any alternative matches');
$assert($match('#root :where(.missing, section) > .item', $byId('two'))['matches'], 'matches a where() selector list in ancestry');
$assert($match(':is(.missing, div .outer) > .final', $byId('target'))['matches'], 'matches a complex is() alternative against the whole document');
$assert(10 === CssSelectorMatcher::specificity(CssSelectorMatcher::parse(':is(p, .a)')), 'weighs an is() selector list as its most specific alternative');
$assert(10 === CssSelectorMatcher::specificity(CssSelectorMatcher::parse('.a:where(#one, .b)')), 'weighs a where() selector list as zero');
$assert(array( 'ids' => 1, 'classes' => 0, 'types' => 0 ) === CssSelectorMatcher::selectorListArgumentSpecificity(CssSelectorMatcher::parse(':is(.a, #one)')['compounds'][0]), 'splits an is() selector list weight into simple-selector counts');

// `:has()` reads the element's relationships: a descendant, child, or
// sibling named by its relative argument, weighed as the most specific one.
$section = $dom->getElementsByTagName('section')->item(0);
$assert($match('section:has(#one)', $section)['matches'] && ! $match('section:has(.missing)', $section)['matches'], 'matches a has() descendant argument');
$assert($match('section:has(> input + span)', $section)['matches'] && ! $match('section:has(> span + input)', $section)['matches'], 'matches a has() child argument without leaving its anchor');
$assert($match('p#one:has(+ p)', $byId('one'))['matches'] && ! $match('p#two:has(+ p)', $byId('two'))['matches'], 'matches a has() next-sibling argument');
$assert($match('input:has(~ span)', $byId('control'))['matches'] && ! $match('span:has(~ input)', $byId('target'))['matches'], 'matches a has() subsequent-sibling argument');
$assert($match('section:has(.item):has(#two)', $section)['matches'], 'conjoins has() relationships');
$assert(101 === CssSelectorMatcher::specificity(CssSelectorMatcher::parse('section:has(#one, .item)')), 'weighs a has() selector list as its most specific argument');
foreach ( array( ':has(:hover)', ':has(.x)::before', ':has()', 'a:has(>)', ':has(.x, :unknown)' ) as $selector ) {
    $assert(! CssSelectorMatcher::parse($selector)['supported'], "rejects a has() argument the matcher cannot read {$selector}");
}

// Both structural pseudo-classes use An+B; interleaved tags distinguish their indices.
$nthDom = new DOMDocument();
$nthDom->loadHTML('<ul><li></li><!-- comment --><span></span><li></li><li></li><li></li><li></li><li></li></ul>');
$nthCases = array(
    '3' => array(3), '3n' => array(3, 6), '3n+1' => array(1, 4, 7),
    '-n+2' => array(1, 2), 'odd' => array(1, 3, 5, 7), 'even' => array(2, 4, 6),
    'n' => array(1, 2, 3, 4, 5, 6, 7), '+2n-1' => array(1, 3, 5, 7),
    '0n+5' => array(5), ' -N + 3 ' => array(1, 2, 3), '2N - 1' => array(1, 3, 5, 7),
    'EvEn' => array(2, 4, 6), '0' => array(), '-2' => array(), '+3' => array(3),
    'n-2' => array(1, 2, 3, 4, 5, 6, 7), '-2n+5' => array(1, 3, 5),
    '2n of li' => null, 'n 2' => null, '2 n+1' => null, 'n+-1' => null,
);
foreach ( array('nth-child', 'nth-of-type') as $pseudo ) {
    foreach ( $nthCases as $argument => $indices ) {
        $parsed = CssSelectorMatcher::parse('li:' . $pseudo . '(' . $argument . ')');
        $assert((null !== $indices) === $parsed['supported'], "support for {$pseudo}({$argument})");
        if ( null === $indices ) continue;
        $assert(11 === CssSelectorMatcher::specificity($parsed), 'An+B retains one pseudo-class specificity');
        foreach ( $nthDom->getElementsByTagName('li') as $index => $element ) {
            $position = $index + 1 + ('nth-child' === $pseudo && $index > 0 ? 1 : 0);
            $assert(in_array($position, $indices, true) === CssSelectorMatcher::matches($element, $parsed)['matches'], "{$pseudo}({$argument}) at {$position}");
        }
    }
}

foreach ( array( ':disabled', ':where(.x,)', ':is(.x,.y:hover)', ':nth-child()', 'p::before', 'svg|a', '.a||.b', '.a, .b', '.a[', '.a >', '-', '.-', '#-', '.10', '\\', ".a\\\n", ".a\\\r", ".a\\\r\n", "[data-value=\"a\nb\"]", "[data-value=\"a\\\nb\"]", "[data-value=\"a\\\r\nb\"]", "[data-value=\"a\\\"]" ) as $selector ) {
    $assert(! CssSelectorMatcher::parse($selector)['supported'], "rejects unsupported or malformed {$selector}");
}

// HTML matches `type` (and the rest of its case-insensitive attribute list)
// ASCII-case-insensitively; other attributes stay case-sensitive.
foreach ( array( '[type=text]', '[TYPE="TEXT"]', 'input[type="Text"]' ) as $selector ) {
    $result = $match($selector, $byId('control'));
    $assert($result['supported'] && $result['matches'], "matches HTML case-insensitive attribute value {$selector}");
}
$result = $match('[type=email]', $byId('control'));
$assert($result['supported'] && ! $result['matches'], 'case-insensitive attribute value still compares the value');
$result = $match('[data-value~="ALPHA"]', $byId('one'));
$assert($result['supported'] && ! $result['matches'], 'attributes outside the HTML list stay case-sensitive');
$result = $match('[TYPE="TEXT" I]', $byId('control'));
$assert($result['supported'] && $result['matches'], 'explicit ASCII-insensitive attribute flag is matched');
$result = $match('[TYPE="TEXT" s]', $byId('control'));
$assert($result['supported'] && ! $result['matches'], 'explicit case-sensitive attribute flag is matched');

$invalidUtf8 = ".\xff";
$assert(! CssSelectorMatcher::parse($invalidUtf8)['supported'], 'rejects malformed UTF-8');
$parsed = CssSelectorMatcher::parse('/*x*/ div > .final:hover');
$assert($parsed['supported'] && array( 'start' => 12, 'end' => 24 ) === $parsed['rightmost_compound_span'] && array( 'start' => 18, 'end' => 24 ) === $parsed['pseudo_state_suffix_span'], 'preserves original source spans around comments and whitespace');

$candidateCache = new CssSelectorMatchCache();
$candidateIndex = array(
    'universal' => array(
        array( 'order' => 4, 'rule' => array( 'selector' => ':not(.excluded)' ) ),
    ),
    'ids' => array( 'target' => array( array( 'order' => 1, 'rule' => array( 'selector' => '#target' ) ) ) ),
    'classes' => array( 'final' => array( array( 'order' => 2, 'rule' => array( 'selector' => '.final' ) ) ) ),
    'tags' => array( 'span' => array( array( 'order' => 3, 'rule' => array( 'selector' => 'span' ) ), array( 'order' => 5, 'rule' => array( 'selector' => 'span[data-value]' ) ) ) ),
    'attributes' => array( 'data-value' => array( array( 'order' => 0, 'rule' => array( 'selector' => '[data-value]' ) ) ) ),
    'total' => 6,
);
$candidateSelectors = array_column($candidateCache->styleRuleCandidates($byId('target'), 'test', $candidateIndex), 'selector');
$assert(array( '#target', '.final', 'span', ':not(.excluded)', 'span[data-value]' ) === $candidateSelectors, 'candidate index merges id, class, tag, and universal rules in source order while type wins over direct attributes');
$pathCache = new CssSelectorMatchCache();
$pathCachedElement = $byId('target');
$pathCache->attribute($pathCachedElement, 'id');
$pathCache->attribute($pathCachedElement, 'id');
$pathCache->classTokens($pathCachedElement);
$pathCache->attributeNames($pathCachedElement);
$assert(1 === $pathCache->connectedElementKeyBuilds && 4 === $pathCache->connectedElementKeyHits, 'connected element wrappers compute their document path once per immutable cache revision');
$candidateSelectors = array_column($candidateCache->styleRuleCandidates($byId('one'), 'test-attributes', $candidateIndex), 'selector');
$assert(array( '[data-value]', ':not(.excluded)' ) === $candidateSelectors, 'direct attribute-presence buckets select only elements carrying the attribute');
$assert($candidateCache->matches($byId('target'), '.final', CssSelectorMatcher::parse('.final'))['matches'], 'selector result cache matches the initial class');
$byId('target')->setAttribute('class', 'changed');
$candidateCache->clear();
$assert(! $candidateCache->matches($byId('target'), '.final', CssSelectorMatcher::parse('.final'))['matches'], 'clearing the immutable revision cache observes class mutations');
$candidateSelectors = array_column($candidateCache->styleRuleCandidates($byId('target'), 'test', $candidateIndex), 'selector');
$assert(array( '#target', 'span', ':not(.excluded)', 'span[data-value]' ) === $candidateSelectors, 'clearing the immutable revision cache rebuilds class candidates after mutation');
$assert(4 === $candidateCache->candidateRulesRetained, 'candidate cache accounts for retained rule references');

// RichText normalization parses each fragment into a separate document. Those
// documents reuse paths such as /html/body/p/span, which must not alias class,
// selector, or candidate results from an earlier fragment.
$fragmentOne = new DOMDocument();
$fragmentOne->loadHTML('<!doctype html><p><span class="font-default">first</span></p>');
$fragmentTwo = new DOMDocument();
$fragmentTwo->loadHTML('<!doctype html><p><span class="color-override">second</span></p>');
$fragmentOneSpan = $fragmentOne->getElementsByTagName('span')->item(0);
$fragmentTwoSpan = $fragmentTwo->getElementsByTagName('span')->item(0);
if ( ! $fragmentOneSpan instanceof DOMElement || ! $fragmentTwoSpan instanceof DOMElement ) {
    throw new RuntimeException('Selector-cache document identity fixture did not produce both spans.');
}
$fragmentCache = new CssSelectorMatchCache();
$fragmentIndex = array(
    'universal' => array(),
    'ids' => array(),
    'classes' => array(
        'font-default' => array( array( 'order' => 0, 'rule' => array( 'selector' => '.font-default' ) ) ),
        'color-override' => array( array( 'order' => 1, 'rule' => array( 'selector' => '.color-override' ) ) ),
    ),
    'tags' => array(),
    'attributes' => array(),
    'total' => 2,
);
$fragmentCache->matches($fragmentOneSpan, '.font-default', CssSelectorMatcher::parse('.font-default'));
$fragmentCache->styleRuleCandidates($fragmentOneSpan, 'fragments', $fragmentIndex);
$assert(array( 'color-override' ) === $fragmentCache->classTokens($fragmentTwoSpan), 'connected nodes at the same path remain isolated by owner document');
$assert(! $fragmentCache->matches($fragmentTwoSpan, '.font-default', CssSelectorMatcher::parse('.font-default'))['matches'], 'selector results do not cross connected document boundaries');
$fragmentSelectors = array_column($fragmentCache->styleRuleCandidates($fragmentTwoSpan, 'fragments', $fragmentIndex), 'selector');
$assert(array( '.color-override' ) === $fragmentSelectors, 'candidate rules do not cross connected document boundaries');

// DOM nodes are native libxml objects exposed through temporary PHP wrappers.
// Once a wrapper is released, PHP can immediately reuse its spl_object_id() for
// a wrapper around a different node. A cache keyed by that bare integer then
// returns the first node's classes, attributes, selector result, and candidate
// rules for the second node.
$identityDom = new DOMDocument();
$identityDom->loadHTML('<!doctype html><div><i id="identity-first" class="first" data-state="first" data-first="yes"></i><b id="identity-second" class="second" data-state="second" data-second="yes"></b></div>');
$identityCache = new CssSelectorMatchCache();
$identityIndex = array(
    'universal' => array(),
    'ids' => array(),
    'classes' => array(
        'first' => array( array( 'order' => 0, 'rule' => array( 'selector' => '.first' ) ) ),
        'second' => array( array( 'order' => 1, 'rule' => array( 'selector' => '.second' ) ) ),
    ),
    'tags' => array(),
    'attributes' => array(),
    'total' => 2,
);
$identityFirst = $identityDom->getElementById('identity-first');
if ( ! $identityFirst instanceof DOMElement ) {
    throw new RuntimeException('Selector-cache identity fixture did not produce the first element.');
}
$identityCache->classTokens($identityFirst);
$identityCache->attribute($identityFirst, 'data-state');
$identityCache->attributeNames($identityFirst);
$identityCache->matches($identityFirst, '.first', CssSelectorMatcher::parse('.first'));
$identityCache->styleRuleCandidates($identityFirst, 'identity', $identityIndex);
unset($identityFirst);

$identitySecond = $identityDom->getElementById('identity-second');
if ( ! $identitySecond instanceof DOMElement ) {
    throw new RuntimeException('Selector-cache identity fixture did not produce the second element.');
}
// Native-node retention may prevent wrapper-ID reuse. The invariant is that
// distinct nodes never share selector inputs, regardless of PHP's allocation.
$assert(array( 'second' ) === $identityCache->classTokens($identitySecond), 'class-token cache does not alias a distinct element with a recycled wrapper ID');
$assert('second' === $identityCache->attribute($identitySecond, 'data-state'), 'attribute cache does not alias a distinct element with a recycled wrapper ID');
$assert(array( 'id', 'class', 'data-state', 'data-second' ) === $identityCache->attributeNames($identitySecond), 'attribute-name cache does not alias a distinct element with a recycled wrapper ID');
$assert(! $identityCache->matches($identitySecond, '.first', CssSelectorMatcher::parse('.first'))['matches'], 'selector-result cache does not alias a distinct element with a recycled wrapper ID');
$identitySelectors = array_column($identityCache->styleRuleCandidates($identitySecond, 'identity', $identityIndex), 'selector');
$assert(array( '.second' ) === $identitySelectors, 'candidate-rule cache does not alias a distinct element with a recycled wrapper ID');

$candidateBound = 64;
$boundedCandidateCache = new CssSelectorMatchCache(null, $candidateBound);
$largeUniversalRules = array();
for ( $index = 0; $index < intdiv($candidateBound, 2); ++$index ) {
    $largeUniversalRules[] = array( 'order' => $index, 'rule' => array( 'selector' => '*' ) );
}
$largeCandidateIndex = array(
    'universal' => $largeUniversalRules,
    'ids' => array(),
    'classes' => array(),
    'tags' => array(),
    'total' => count($largeUniversalRules),
);
$boundedCandidateCache->styleRuleCandidates($byId('one'), 'large', $largeCandidateIndex);
$boundedCandidateCache->styleRuleCandidates($byId('two'), 'large', $largeCandidateIndex);
$boundedCandidateCache->styleRuleCandidates($byId('target'), 'large', $largeCandidateIndex);
$assert($candidateBound === $boundedCandidateCache->candidateRulesRetained, 'candidate cache retains rule references up to the bound after pressure');
$oversizedUniversalRules = array();
for ( $index = 0; $index <= $candidateBound; ++$index ) {
    $oversizedUniversalRules[] = array( 'order' => $index, 'rule' => array( 'selector' => '*' ) );
}
$boundedCandidateCache->styleRuleCandidates($byId('control'), 'oversized', array(
    'universal' => $oversizedUniversalRules,
    'ids' => array(),
    'classes' => array(),
    'tags' => array(),
    'total' => count($oversizedUniversalRules),
));
$assert($candidateBound === $boundedCandidateCache->candidateRulesRetained, 'a single oversized candidate list is returned without retention');
$boundedCandidateCache->clear();
$assert(0 === $boundedCandidateCache->candidateRulesRetained, 'clearing the immutable revision cache resets retained candidate accounting');

// Candidates come back in cascade order whether or not entries carry a
// sequence, and an entry filed under two of the element's keys comes back once.
$orderElement = $byId('one');
$orderElement->setAttribute('class', 'z a');
$ordered = static fn (array $z, array $a): array => array_column(CssSubjectIndex::entries($orderElement, array(
    'universal' => array(), 'ids' => array(), 'classes' => array('z' => $z, 'a' => $a), 'tags' => array(), 'attributes' => array(), 'total' => 0,
)), 'rule');
$entry = static fn (string $rule, int $order, ?int $sequence = null): array => array('order' => $order, 'rule' => $rule) + (null === $sequence ? array() : array('sequence' => $sequence));
$assert(array('first', 'second', 'third') === $ordered(array($entry('third', 9), $entry('first', 1)), array($entry('second', 2), $entry('first', 1))), 'candidates without a sequence are ordered by position and listed once');
$assert(array('first', 'second', 'third') === $ordered(array($entry('second', 1, 7), $entry('third', 2, 3)), array($entry('first', 1, 6), $entry('second', 1, 7))), 'a sequence orders candidates that share a position');
$assert(array('first', 'second', 'third') === $ordered(array($entry('third', 5), $entry('second', 4, 9)), array($entry('first', 4, 1))), 'candidates that mix both forms keep the full order');

// Eviction is bound behaviour, not bound arithmetic, so it is proven at a
// small capacity rather than by filling the production bound. The bound is in
// bytes; each selector here is one row holding one result, so the bound is
// sized to hold exactly eight such rows. Overflow evicts whole rows until the
// cache is an eighth below its bound, so the ninth row costs two cold rows.
$pressureBound = 8;
$pressureRowBytes = CssSelectorMatchCache::ROW_OVERHEAD_BYTES + 16;
$pressureCache = new CssSelectorMatchCache($pressureBound * $pressureRowBytes);
$hotSelector = '.cache-0';
for ( $index = 0; $index < $pressureBound; ++$index ) {
    $selector = '.cache-' . $index;
    $pressureCache->matches($byId('target'), $selector, CssSelectorMatcher::parse($selector));
}
$pressureCache->matches($byId('target'), $hotSelector, CssSelectorMatcher::parse($hotSelector));
$pressureCache->matches($byId('target'), '.cache-overflow', CssSelectorMatcher::parse('.cache-overflow'));
$pressureCache->matches($byId('target'), $hotSelector, CssSelectorMatcher::parse($hotSelector));
$assert($pressureBound + 1 === $pressureCache->matchExecutions && 2 === $pressureCache->matchHits && 2 === $pressureCache->matchEvictions && 2 === $pressureCache->matchRowEvictions && $pressureBound === $pressureCache->matchPeakEntries && $pressureBound * $pressureRowBytes >= $pressureCache->matchBytes, 'hot selector results survive deterministic capacity pressure while the oldest cold result is evicted');

$defaultBoundCache = new CssSelectorMatchCache();
for ( $index = 0; $index <= $pressureBound; ++$index ) {
    $selector = '.default-bound-' . $index;
    $defaultBoundCache->matches($byId('target'), $selector, CssSelectorMatcher::parse($selector));
}
$assert(0 === $defaultBoundCache->matchEvictions, 'the production bound retains far more than a small document needs');
$threw = false;
try {
    new CssSelectorMatchCache(0);
} catch ( InvalidArgumentException $error ) {
    $threw = true;
}
$assert($threw, 'a cache that can retain nothing is refused rather than evicting every result it just computed');

$candidatePressureDom = new DOMDocument();
$candidatePressureDom->loadHTML('<!doctype html><div id="candidate-pressure"></div>');
$candidatePressureRoot = $candidatePressureDom->getElementById('candidate-pressure');
$candidatePressureElements = array();
for ( $index = 0; $index <= CssSelectorMatchCache::MAX_CANDIDATE_LISTS; ++$index ) {
    // Candidate lists are shared by selector signature, so each element
    // needs its own signature to occupy its own list.
    $element = $candidatePressureDom->createElement('i');
    $element->setAttribute('class', 'pressure-' . $index);
    $candidatePressureRoot->appendChild($element);
    $candidatePressureElements[] = $element;
}
$candidatePressureCache = new CssSelectorMatchCache();
$emptyCandidateIndex = array('universal' => array(), 'ids' => array(), 'classes' => array(), 'tags' => array(), 'attributes' => array(), 'total' => 0);
for ( $index = 0; $index < CssSelectorMatchCache::MAX_CANDIDATE_LISTS; ++$index ) {
    $candidatePressureCache->styleRuleCandidates($candidatePressureElements[$index], 'pressure', $emptyCandidateIndex);
}
$candidatePressureCache->styleRuleCandidates($candidatePressureElements[0], 'pressure', $emptyCandidateIndex);
$candidatePressureCache->styleRuleCandidates($candidatePressureElements[CssSelectorMatchCache::MAX_CANDIDATE_LISTS], 'pressure', $emptyCandidateIndex);
$candidatePressureCache->styleRuleCandidates($candidatePressureElements[0], 'pressure', $emptyCandidateIndex);
$assert(CssSelectorMatchCache::MAX_CANDIDATE_LISTS + 1 === $candidatePressureCache->candidateRuleMisses && 2 === $candidatePressureCache->candidateRuleHits && 1 === $candidatePressureCache->candidateRuleEvictions && CssSelectorMatchCache::MAX_CANDIDATE_LISTS === $candidatePressureCache->candidateRulePeakEntries && 0 === $candidatePressureCache->candidateRulePeakRetained, 'zero-rule candidate lists remain bounded and hot lists survive capacity pressure');

$lazyClassCache = new CssSelectorMatchCache();
$attributeOnly = $candidatePressureDom->createElement('div');
$attributeOnly->setAttribute('data-ready', 'yes');
$lazyClassCache->matches($attributeOnly, 'div[data-ready]', CssSelectorMatcher::parse('div[data-ready]'));
$assert(0 === $lazyClassCache->classTokenBuilds, 'selectors without class requirements do not tokenize source classes');
$lazyClassCache->matches($attributeOnly, '.ready', CssSelectorMatcher::parse('.ready'));
$lazyClassCache->matches($attributeOnly, '.ready.active', CssSelectorMatcher::parse('.ready.active'));
$assert(1 === $lazyClassCache->classTokenBuilds, 'class membership uses one token set across selector matches for an element');

$restingDom = new DOMDocument();
$restingDom->loadHTML('<a class="root hasBg">Get in touch</a>');
$restingAnchor = $restingDom->getElementsByTagName('a')->item(0);
$restingSelector = CssSelectorMatcher::parse('.root:not(:hover):not([disabled]).hasBg');
$restingMatch = CssSelectorMatcher::matches($restingAnchor, $restingSelector);
$assert(true === $restingSelector['supported'] && true === $restingMatch['supported'] && true === $restingMatch['matches'], 'a negated dynamic state describes the resting document a static snapshot represents');
$assert(40 === CssSelectorMatcher::specificity($restingSelector), 'a negated dynamic state keeps its pseudo-class specificity');
$disabledAnchor = $restingDom->createElement('a');
$disabledAnchor->setAttribute('class', 'root hasBg');
$disabledAnchor->setAttribute('disabled', 'disabled');
$assert(false === CssSelectorMatcher::matches($disabledAnchor, $restingSelector)['matches'], 'a real attribute negation alongside a dynamic one still excludes its element');
$hoverSelector = CssSelectorMatcher::parse('.root:hover');
$assert(false === CssSelectorMatcher::matches($restingAnchor, $hoverSelector)['supported'], 'an unnegated dynamic state stays outside the resting cascade');

// `:root` is the document element. Several engine projectors emit `:root`-scoped
// support CSS as a specificity device, and author stylesheets declare custom
// properties on bare `:root`, so a matcher that rejected it could not read
// selectors the engine itself writes.
$rootDom = new DOMDocument();
$rootDom->loadHTML('<html><body><p class="lead">Copy</p></body></html>');
$documentElement = $rootDom->documentElement;
$paragraph = $rootDom->getElementsByTagName('p')->item(0);

$rootSelector = CssSelectorMatcher::parse(':root');
$assert(true === $rootSelector['supported'], ':root is a supported resting-state selector');
$assert(10 === CssSelectorMatcher::specificity($rootSelector), ':root contributes class-level specificity');
$assert(true === CssSelectorMatcher::matches($documentElement, $rootSelector)['matches'], ':root matches the document element');
$assert(false === CssSelectorMatcher::matches($paragraph, $rootSelector)['matches'], ':root matches nothing below the document element');

$rootScoped = CssSelectorMatcher::parse(':root .lead');
$assert(true === $rootScoped['supported'], ':root scoping a descendant is supported');
$assert(20 === CssSelectorMatcher::specificity($rootScoped), ':root plus a class is two class-level components');
$assert(true === CssSelectorMatcher::matches($paragraph, $rootScoped)['matches'], ':root-scoped support CSS matches its target');
$assert(false === CssSelectorMatcher::matches($documentElement, $rootScoped)['matches'], ':root-scoped support CSS does not match the root itself');

$rootAttribute = CssSelectorMatcher::parse(':root[data-theme="light"] .lead');
$assert(true === $rootAttribute['supported'], ':root carrying an attribute filter is supported');
$assert(false === CssSelectorMatcher::matches($paragraph, $rootAttribute)['matches'], 'a :root attribute filter is honoured against the document element');

// `:where()` matches without contributing specificity. The engine emits it when
// projecting author rules precisely so the author's own ranking survives the
// rewrite, so reading it as though it counted made a projected rule outrank the
// rule it was derived from. The tokenizer already recorded which simple
// selectors came from inside it; specificity() now honours that record.
// Each expectation matches Chromium's own cascade for the same rules.
$specificityOf = static fn (string $selector): int => CssSelectorMatcher::specificity(CssSelectorMatcher::parse($selector));

$assert(0 === $specificityOf(':where(.a.b)'), ':where() contributes no specificity at all');
$assert(0 === $specificityOf(':where(div)'), ':where() zeroes a type selector too');
$assert(10 === $specificityOf('.a:where(.b)'), 'only the part outside :where() counts');
$assert(11 === $specificityOf('.a :where(.b) a'), ':where() is discounted across a descendant chain');

// The surrounding readings must not drift while that discount is applied.
$assert(10 === $specificityOf('.a'), 'a class is one class-level component');
$assert(100 === $specificityOf('#x'), 'an id is one id-level component');
$assert(11 === $specificityOf('a:not(.x)'), ':not() contributes its argument');
$assert(20 === $specificityOf(':root .x'), ':root counts as a class-level component');

// A wholly-wrapping :where() selects exactly what it wraps, at zero specificity.
// Tailwind v4 writes every sibling-spacing utility that way, and reading the
// argument as a single compound made the whole rule unsupported.
$spacingDoc = new DOMDocument();
$spacingDoc->loadHTML('<?xml encoding="utf-8" ?><body><ol class="space-y-8"><li id="first"><p>A</p></li><li id="middle"><p>B</p></li><li id="last"><p>C</p></li></ol></body>', LIBXML_NOERROR | LIBXML_NOWARNING);
$spacingItem = static function (string $id) use ($spacingDoc): DOMElement {
    $element = $spacingDoc->getElementById($id);
    if ( ! $element instanceof DOMElement ) {
        throw new RuntimeException('Fixture item ' . $id . ' not parsed');
    }
    return $element;
};

$tailwindSpacing = CssSelectorMatcher::parse(':where(.space-y-8>:not(:last-child))');
$assert($tailwindSpacing['supported'], 'a wholly-wrapped complex :where() is supported');
$assert(CssSelectorMatcher::matches($spacingItem('first'), $tailwindSpacing)['matches'], 'it matches a non-final sibling');
$assert(CssSelectorMatcher::matches($spacingItem('middle'), $tailwindSpacing)['matches'], 'it matches a middle sibling');
$assert(! CssSelectorMatcher::matches($spacingItem('last'), $tailwindSpacing)['matches'], 'it still honours :not(:last-child) on the final sibling');
$assert(0 === $specificityOf(':where(.space-y-8>:not(:last-child))'), 'everything inside the wrapper scores zero, structural pseudo-classes included');
$assert(0 === $specificityOf(':where(#a .b > c)'), 'ids and types inside the wrapper score zero too');

// The wrapper only disappears when it is the entire selector.
$assert(10 === $specificityOf(':where(.a).b'), 'a trailing compound keeps the normal reading');
$assert(10 === $specificityOf(':where(.a) .b'), 'a following compound keeps the normal reading');

$neutralNative = CssSelectorMatcher::parse(':root :where(.space-y-8>:not(:last-child)):not(.unused-weight):not(never-rendered)');
$assert($neutralNative['supported'], 'a complex neutral native path can carry external specificity shims');
$assert(21 === CssSelectorMatcher::specificity($neutralNative), 'only the native scope and external class/type shims contribute weight');
$assert(CssSelectorMatcher::matches($spacingItem('first'), $neutralNative)['matches'] && !CssSelectorMatcher::matches($spacingItem('last'), $neutralNative)['matches'], 'external specificity shims preserve the wrapped source relationship');

// What the compounds left of the subject require of the elements they stand
// for, when the selector reads nothing else beside its subject.
$requirements = static fn (string $selector): ?array => CssSelectorMatcher::relativeRequirements(CssSelectorMatcher::parse($selector));
$assert(array() === $requirements('p.a:not(.b):first-child'), 'a lone compound requires nothing of another element');
$assert(array(array(array('.a'), array('[data-x="1"]'), array('<div')), array(array('#b', '.' . \Automattic\BlocksEngine\PhpTransformer\Support\EngineMarker::editorAnchorClass('b')))) === $requirements('DIV.a[data-x="1"] > #b .c'), 'each compound left of the subject lists its type, id, classes and attributes');
$assert(array(array(array('.a', '.b'))) === $requirements(':is(.a, .b) .c'), 'a compound matching any of a list requires a token of one of them');
$assert(array(array(array('[data-x="1"]', '[data-x="b"]'))) === $requirements(':where([data-x="1"], [data-x="B"]) .c'), 'an exact attribute value is required in lower case');
$assert(array(array(array('[data-x'))) === $requirements(':is([data-x], [data-x^="b"]) .c'), 'alternatives reading one attribute otherwise require it once');
$assert(array(array(array('[class'))) === $requirements('[class="a b"] .c'), 'a whole class list requires the attribute alone');
$assert(array(array(array('<div'), array('.a', '.b'))) === $requirements('div:is(.a.d, .b) .c'), 'a list adds to what its compound requires');
$assert(array(array()) === $requirements(':is(.a, :first-child) .c'), 'a list one alternative of which requires nothing requires nothing');
$assert(array(array()) === $requirements(':is(.a, :not(.b)) .c'), 'a negated token is not a required one');
$assert(array(array(array('.a'))) === $requirements('.a:nth-child(2) + .c:empty'), 'sibling position and emptiness are the element\'s own');
foreach ( array('.a:has(.b) .c', '.a .c:has(.b)', '.a .c:not(.b .c)', '.a :is(.b > .c, .d)', '.a::before .c') as $relational ) {
    $assert(null === $requirements($relational), $relational . ' reads elements its compounds do not name');
}

// What a selector targets once every negation is removed.
foreach ( array(
    'empty selector' => array('', ''),
    'no negation' => array('.a > .b:hover', '.a > .b:hover'),
    'only a negation' => array(':not(.a)', ''),
    'text on both sides' => array('.a:not(.b) > .c', '.a > .c'),
    'empty negation' => array('.a:not().b', '.a.b'),
    'nested parentheses' => array('.a:not(:is(.b, :nth-child(2n + 1))) .c', '.a .c'),
    'nested negation' => array('.a:not(.b:not(.c)).d', '.a.d'),
    'mixed case keeps surrounding case' => array('.Aa:NOT(.B):nOt(.C) .Dd', '.Aa .Dd'),
    'adjacent negations' => array('.a:not(.b):not(.c).d', '.a.d'),
    'negation inside another function' => array(':is(.a:not(.b), .c)', ':is(.a, .c)'),
    'unclosed negation' => array('.a:not(.b > .c', '.a'),
    'unclosed nested parenthesis' => array('.a:not(:is(.b) .c', '.a'),
    'negation opened at the end' => array('.a:not(', '.a'),
    'name without a parenthesis' => array('.a:not .b:not', '.a:not .b:not'),
    'unmatched closing parentheses' => array('.a):not(.b)).c', '.a)).c'),
    'removal joins a new negation' => array(':no:not(.a)t(.b)', ':not(.b)'),
    'multibyte text' => array('.é:not(.ü).ñ', '.é.ñ'),
) as $case => list($selector, $expected) ) {
    $assert($expected === CssSelectorCompoundInspector::positiveSelector($selector), "positive selector: {$case}");
}

if ( $failures > 0 ) {
    fwrite(STDERR, "CssSelectorMatcher unit tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}
fwrite(STDOUT, "CssSelectorMatcher unit tests: {$passes} passed\n");
