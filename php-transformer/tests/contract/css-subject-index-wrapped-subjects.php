<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatchCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSubjectIndex;

// A subject wrapped in :is()/:where() is filed under its alternatives' keys,
// so unrelated elements skip it and an element carrying several keys gets it once.
$selectors = array(
    'wrapped' => '.scope :where(:is(#hero,.hero-anchor)):not(#skip)',
    'list' => ':is(:where(#card):not(.x),:where(.tile):not(.x))',
    'keyless' => ':is(:hover,:focus)',
);
$index = CssSubjectIndex::build(array_map(static fn (string $selector): array => array('selector' => $selector, 'parsed_selector' => CssSelectorMatcher::parse($selector)), array_values($selectors)));
$document = new DOMDocument();
$document->loadHTML('<div class="scope"><p id="hero" class="hero-anchor"></p><p class="tile"></p><p id="other"></p></div>', LIBXML_NOERROR);
$xpath = new DOMXPath($document);
$cases = array(
    '//*[@id="hero"]' => array($selectors['wrapped'], $selectors['keyless']),
    '//*[@class="tile"]' => array($selectors['list'], $selectors['keyless']),
    '//*[@id="other"]' => array($selectors['keyless']),
);
foreach ($cases as $query => $expected) {
    $element = $xpath->query($query)->item(0);
    $actual = array_column(array_column(CssSubjectIndex::entries($element, $index), 'rule'), 'selector');
    if ($expected !== $actual) throw new RuntimeException($query . ' candidates: ' . json_encode($actual));
}
// A value-keyed index files an exact `[name="value"]` subject under its value,
// case-folded so the matcher's case-insensitive comparisons stay candidates.
// Other operators keep the name key, and the default index is unchanged.
$valued = array(
    'exact' => '[data-seg="a-1"]',
    'folded' => '[data-seg="A-1" i]',
    'wrapped' => ':is(#hook,[data-seg="b-2"])',
    'prefix' => '[data-seg^="a"]',
);
$rules = array_map(static fn (string $selector): array => array('selector' => $selector, 'parsed_selector' => CssSelectorMatcher::parse($selector)), array_values($valued));
$byValue = CssSubjectIndex::build($rules, true);
$byName = CssSubjectIndex::build($rules);
$document = new DOMDocument();
$document->loadHTML('<div><p class="t" data-seg="a-1"></p><p class="t" data-seg="b-2"></p><p class="t" data-seg="c-3"></p></div>', LIBXML_NOERROR);
$xpath = new DOMXPath($document);
$cases = array(
    'a-1' => array($valued['exact'], $valued['folded'], $valued['prefix']),
    'b-2' => array($valued['wrapped'], $valued['prefix']),
    'c-3' => array($valued['prefix']),
);
$cache = new CssSelectorMatchCache();
foreach ($cases as $value => $expected) {
    $element = $xpath->query('//*[@data-seg="' . $value . '"]')->item(0);
    $selectors = static fn (array $rules): array => array_column($rules, 'selector');
    $actual = $selectors(array_column(CssSubjectIndex::entries($element, $byValue), 'rule'));
    if ($expected !== $actual) throw new RuntimeException($value . ' value-keyed candidates: ' . json_encode($actual));
    // Elements alike in tag, classes and attribute names share cached lists
    // only when they also carry the same filed values.
    $cached = $selectors($cache->styleRuleCandidates($element, 'value-keyed', $byValue));
    if ($expected !== $cached) throw new RuntimeException($value . ' cached value-keyed candidates: ' . json_encode($cached));
    $all = $selectors(array_column(CssSubjectIndex::entries($element, $byName), 'rule'));
    if (array_values($valued) !== $all) throw new RuntimeException($value . ' name-keyed candidates: ' . json_encode($all));
}
echo "CSS subject index wrapped-subject contract passed\n";
