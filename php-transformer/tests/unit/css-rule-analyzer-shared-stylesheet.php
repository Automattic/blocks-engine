<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder;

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

// A page's stylesheets are walked once, however many form roots ask about them.
$css = '.form{display:flex;gap:8px;--accent:red} @media (max-width:40rem){.form .row{display:grid;--gap:4px}} @layer base{.field{padding:4px}}';
for ( $i = 0; $i < 200; ++$i ) {
    $css .= ".unrelated-{$i}{margin:{$i}px;--u{$i}:1}";
}
$stylesheets = array( array( 'content' => $css, 'source_path' => 'page.css', 'source_hash' => hash('sha256', $css) ) );
$html = '<!doctype html><html><body>';
for ( $i = 0; $i < 12; ++$i ) {
    $html .= "<div class=\"form\"><div class=\"row\"><label class=\"field\">Name {$i} <input type=\"text\" name=\"n{$i}\"></label></div></div>";
}
$html .= '</body></html>';
$document = new DOMDocument();
@$document->loadHTML($html);
$forms = array();
foreach ( $document->getElementsByTagName('div') as $div ) {
    if ( 'form' === $div->getAttribute('class') ) {
        $forms[] = $div;
    }
}
$build = static fn(DOMElement $form): array => (new FormLayoutGraphBuilder())->build($form, $stylesheets);
$build($forms[0]);
$before = CssRuleAnalyzer::stylesheetWalks();
foreach ( array_slice($forms, 1) as $form ) {
    $build($form);
}
$walks = CssRuleAnalyzer::stylesheetWalks() - $before;
$assert(0 === $walks, '11 more form roots over the same stylesheet reuse its walk; walked ' . $walks . ' more times');

// A warm stream answers exactly as the first walk did, including retention,
// limits that leave a condition block, and the selector scan limit.
$limitsCss = '.a{color:red} @media (min-width:1px){.b{color:red} .c{color:red} .d{color:red}} .e{color:red} .f{color:red}';
$sheet = array( array( 'content' => $limitsCss, 'source_path' => 'limits.css', 'source_hash' => 'h' ) );
$keepAll = static fn(array $parsed): bool => true;
$skipC = static fn(array $parsed): bool => ! CssSelectorMatcher::matches((new DOMDocument())->createElement('i'), $parsed)['matches'] && '.c' !== ($parsed['selector'] ?? null);
$cases = array(
    'rule limit inside a condition block leaves only that block' => array( 2, 10, 10, $keepAll ),
    'retention skips do not count against the rule limit' => array( 3, 10, 10, $skipC ),
    'scan limit stops the analysis' => array( 10, 10, 3, $keepAll ),
);
foreach ( $cases as $label => [ $maxRules, $maxSelectors, $maxScanned, $retain ] ) {
    $analyze = static fn(): array => (new CssRuleAnalyzer())->analyze($sheet, '', array( 'color' ), 100000, $maxRules, $maxSelectors, 4, $retain, $maxScanned);
    $first = $analyze();
    $second = $analyze();
    $assert($first === $second, $label . ': warm analysis matches the first walk');
}
// More stylesheet/property-list keys than the former slot cap must all stay warm.
$manySheets = array();
for ( $i = 0; $i < 160; ++$i ) {
    $css = '.rule-' . $i . '{color:red;margin:1px}';
    $manySheets[] = array( 'content' => $css, 'source_path' => "many-{$i}.css", 'source_hash' => hash('sha256', $css) );
}
$analyzer = new CssRuleAnalyzer();
$analyzeMany = static fn(array $properties): array => $analyzer->analyze($manySheets, '', $properties, 100000, 1000, 1000, 4);
$warmStart = CssRuleAnalyzer::stylesheetWalks();
$firstMany = array( $analyzeMany(array( 'color' )), $analyzeMany(array( 'margin' )) );
$firstPassWalks = CssRuleAnalyzer::stylesheetWalks() - $warmStart;
$secondStart = CssRuleAnalyzer::stylesheetWalks();
$secondMany = array( $analyzeMany(array( 'color' )), $analyzeMany(array( 'margin' )) );
$secondPassWalks = CssRuleAnalyzer::stylesheetWalks() - $secondStart;
$assert(160 === $firstPassWalks, 'first multi-sheet pass walks each sheet once across property lists; walked ' . $firstPassWalks);
$assert(0 === $secondPassWalks && $firstMany === $secondMany, 'second multi-sheet pass reuses all streams with identical results; walked ' . $secondPassWalks);

// A rule's declarations count once toward the byte bound below, not once per
// selector it lists: a sheet of long grouped rules is walked once for all
// analyses.
$grouped = '';
for ( $rule = 0; $rule < 100; ++$rule ) {
    $grouped .= implode(',', array_map(static fn(int $arm): string => ".grouped-{$rule}-{$arm}", range(1, 40)))
        . '{color:red;' . implode(';', array_map(static fn(int $token): string => "--token-{$token}:value", range(1, 40))) . '}';
}
$groupedSheet = array( array( 'content' => $grouped, 'source_path' => 'grouped.css', 'source_hash' => 'grouped' ) );
$readGrouped = static fn(): array => (new CssRuleAnalyzer())->analyze($groupedSheet, '', array( 'color' ), 2097152, 10000, 10000, 4);
$groupedStart = CssRuleAnalyzer::stylesheetWalks();
$groupedReads = array( $readGrouped(), $readGrouped(), $readGrouped() );
$groupedWalks = CssRuleAnalyzer::stylesheetWalks() - $groupedStart;
$assert(4000 === count($groupedReads[0]['rules']) && $groupedReads[0] === $groupedReads[2], 'every selector of a grouped rule is reported with its declarations');
$assert(1 === $groupedWalks, 'three analyses of a sheet of grouped rules walk it once; walked ' . $groupedWalks);

ini_set('memory_limit', '512M');
// Parsed selectors take many times their text. A sheet that only outgrows the
// byte bound because of them keeps its rules without them: later analyses parse
// the selectors they read, but do not walk the whole sheet again.
$heavy = '';
for ( $i = 0; $i < 40; ++$i ) {
    $heavy .= '.heavy-' . $i . ':is(' . implode(',', array_map(static fn(int $arm): string => '.arm-' . $arm, range(1, 800))) . '){color:red}';
}
$heavySheet = array( array( 'content' => $heavy, 'source_path' => 'heavy.css', 'source_hash' => 'heavy' ) );
$readHeavy = static fn(): array => array_map(
    static fn(array $rule): array => array( $rule['selector'], hash('sha256', serialize($rule)), $rule['parsed_selector'] === CssSelectorMatcher::parse($rule['selector']) ),
    (new CssRuleAnalyzer())->analyze($heavySheet, '', array( 'color' ), 2097152, 100, 100, 4)['rules']
);
$heavyStart = CssRuleAnalyzer::stylesheetWalks();
$heavyReads = array( $readHeavy(), $readHeavy(), $readHeavy() );
$heavyWalks = CssRuleAnalyzer::stylesheetWalks() - $heavyStart;
$assert(40 === count($heavyReads[0]) && array( true ) === array_unique(array_column($heavyReads[0], 2)) && $heavyReads[0] === $heavyReads[1] && $heavyReads[0] === $heavyReads[2], 'a sheet kept without its parsed selectors still reports them on every analysis');
$assert(1 === $heavyWalks, 'three analyses of a sheet whose parsed selectors outgrow the byte bound walk it once; walked ' . $heavyWalks);

// Streams are bounded by bytes as well as entries. Route copies of a large
// shared stylesheet hold few, very long selector lists; caching every copy
// kept each one alive for the whole process. Without the bound this case
// holds them all, so it needs the memory limit raised above to fail cleanly.
$probeCss = '.probe{color:red}';
$probeSheet = array( array( 'content' => $probeCss, 'source_path' => 'probe.css', 'source_hash' => hash('sha256', $probeCss) ) );
$analyzeProbe = static fn(): array => (new CssRuleAnalyzer())->analyze($probeSheet, '', array( 'color' ), 2097152, 10, 10, 4);
$analyzeProbe();
// Keep the selectors within the parser's size limit so the cache holds
// the parsed arms, not just a short unsupported result for each stream.
$arms = implode(',', array_map(static fn(int $arm): string => '.arm-' . $arm, range(1, 800)));
$assert(CssSelectorMatcher::parse('.copy-0:is(' . $arms . ')')['supported'], 'eviction fixture must exercise parsed selector arms');
for ( $i = 0; $i < 110; ++$i ) {
    $copy = '.copy-' . $i . ':is(' . $arms . '){color:red}';
    (new CssRuleAnalyzer())->analyze(array( array( 'content' => $copy, 'source_path' => "copy-{$i}.css", 'source_hash' => hash('sha256', $copy) ) ), '', array( 'color' ), 2097152, 100, 100, 4);
}
$evictionStart = CssRuleAnalyzer::stylesheetWalks();
$analyzeProbe();
$assert(1 === CssRuleAnalyzer::stylesheetWalks() - $evictionStart, 'large parsed selector lists evict an older stream instead of all staying cached');

// Every pass over a page reads its stylesheets in the same order. When they
// hold slightly more than a cache keeps, dropping the oldest entry for the
// newest drops each one just before it is read again, so every pass would
// redo all of them. A later pass may only redo what did not fit.
$pageSheets = array();
$pageSelectors = array();
for ( $i = 0; $i < 25; ++$i ) {
    $selector = '.page-' . $i . ':is(' . $arms . ')';
    $pageSelectors[] = $selector;
    $css = $selector . '{color:red}';
    $pageSheets[] = array( 'content' => $css, 'source_path' => "page-{$i}.css", 'source_hash' => hash('sha256', $css) );
}
$readPage = static fn(): array => (new CssRuleAnalyzer())->analyze($pageSheets, '', array( 'color' ), 2097152, 1000, 1000, 4);
$firstRead = $readPage();
$repeatStart = CssRuleAnalyzer::stylesheetWalks();
$repeats = array( $readPage(), $readPage(), $readPage() );
$repeatWalks = CssRuleAnalyzer::stylesheetWalks() - $repeatStart;
$assert($repeats === array( $firstRead, $firstRead, $firstRead ), 'repeated passes over the page answer as the first did');
$assert($repeatWalks > 0 && $repeatWalks <= 3 * 5, 'three more passes over 25 stylesheets walk only those past the byte budget; walked ' . $repeatWalks);

$pageSelectors = array_slice($pageSelectors, 0, 10);
$firstParses = array_map(static fn(string $selector): array => CssSelectorMatcher::parse($selector), $pageSelectors);
$parseStart = CssSelectorMatcher::parseCount();
$repeatParses = array_map(static fn(string $selector): array => CssSelectorMatcher::parse($selector), $pageSelectors);
$assert($firstParses === $repeatParses, 'a selector read again answers as its first parse did');
$assert(0 === CssSelectorMatcher::parseCount() - $parseStart, 'a second pass over 10 selectors larger than the parsed bound parses none again; parsed ' . (CssSelectorMatcher::parseCount() - $parseStart));

$selectors = static fn(array $analysis): array => array_column($analysis['rules'], 'selector');
$limited = (new CssRuleAnalyzer())->analyze($sheet, '', array( 'color' ), 100000, 2, 10, 4, $keepAll, 10);
$assert(array( '.a', '.b' ) === $selectors($limited) && $limited['truncated'] && in_array('css_rule_or_selector_limit', $limited['diagnostics'], true), 'rule limit keeps source order and reports truncation');
$scanned = (new CssRuleAnalyzer())->analyze($sheet, '', array( 'color' ), 100000, 10, 10, 4, $keepAll, 3);
$assert(array( '.a', '.b', '.c' ) === $selectors($scanned) && in_array('css_selector_scan_limit', $scanned['diagnostics'], true), 'scan limit stops after the third scanned selector');

echo "css-rule-analyzer shared stylesheet: {$passes} passed, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
