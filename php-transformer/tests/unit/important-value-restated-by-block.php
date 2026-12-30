<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;

// A utility class (`.t-primary{color:…!important}`, `.p-0{padding:0!important}`)
// is imported as the block's own value too. That block renders the same whether
// or not the rule yields, so the rule must yield, on it and on every other
// block the rule reaches. A block whose imported value differs from an
// important rule still needs that rule.
$css = ':root{--brand:#ffb018}.btn{display:inline-block;padding:6px 12px;background:#123456;color:#ffffff}'
    . '.t-brand{color:var(--brand)!important}.p-0{padding:0!important}.card{background:#eee}'
    . '.t-state{color:#ffb018!important}.t-state:hover{color:#ff0000!important}';
$html = '<!doctype html><link rel="stylesheet" href="style.css"><main><p>Intro</p>'
    . '<div><a class="btn t-brand" href="/a">Brand</a></div><p>Then</p><div><a class="btn t-state" href="/b">State</a></div>'
    . '<div class="plain p-0"><p>One</p><p>Two</p></div>'
    . '<div class="card p-0" style="padding-top:0;padding-right:0;padding-bottom:0;padding-left:0"><p>Three</p><p>Four</p></div></main>';
$site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'style.css' => $css)))->toArray()['source_reports']['compiled_site'];

$rules = array();
foreach ($site['assets'] as $asset) {
    if ('css' !== $asset['kind']) continue;
    (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$rules): void {
        foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
            if (!preg_match('/!\s*important/i', $value)) continue;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) if (!str_contains($arm, ':hover')) $rules[] = array(trim($arm), $name);
        }
    });
}
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $site['pages'][0]['block_markup'] . '</body></html>');
$xpath = new DOMXPath($dom);
$element = static function (string $query) use ($xpath): DOMElement {
    $node = $xpath->query($query)->item(0);
    return $node instanceof DOMElement ? $node : throw new RuntimeException("Compiled page has no $query.");
};
$link = static fn (string $label): DOMElement => $element('//a[contains(@class, "wp-block-button__link")][normalize-space(.) = "' . $label . '"]');
$group = static fn (string $class): DOMElement => $element('//div[contains(@class, "wp-block-group")][contains(concat(" ", @class, " "), " ' . $class . ' ")]');
/** Whether an important `$property` reaches the element, as imported or with `$style` as its inline style. */
$reaches = static function (DOMElement $element, string $property, ?string $style = null) use ($rules): bool {
    $before = $element->getAttribute('style');
    if (null !== $style) $element->setAttribute('style', $style);
    $hit = false;
    foreach ($rules as [$arm, $name]) $hit = $hit || ($name === $property && CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($arm))['matches']);
    $element->setAttribute('style', $before);
    return $hit;
};
$expect = static function (bool $expected, bool $actual, string $case): void {
    if ($expected !== $actual) throw new RuntimeException($case . ': the important rule must ' . ($expected ? 'still reach it.' : 'step aside.'));
};

$expect(true, str_contains($link('Brand')->getAttribute('class'), 'has-text-color'), 'the button carries its utility colour');
$expect(false, $reaches($link('Brand'), 'color'), 'a button carrying the only important colour');
$expect(true, $reaches($link('State'), 'color'), 'a button whose colour another important rule changes on hover');
$expect(true, $reaches($group('plain'), 'padding-top'), 'an unedited group');
$expect(false, $reaches($group('plain'), 'padding-top', 'padding-top:23px'), 'a group beside one that restates the rule, once edited');
$expect(false, $reaches($group('card'), 'padding-top'), 'a group restating the rule');
$work = array();
foreach (array(0, 20) as $extraRules) {
    $extraCss = '';
    $extraMarkup = '';
    for ($index = 0; $index < $extraRules; ++$index) {
        $extraCss .= '.other-' . $index . ':hover{color:red!important}';
        $extraMarkup .= '<span class="other-' . $index . '">Other</span>';
    }
    $cache = new HtmlTransformerAnalysisCache();
    (new HtmlTransformer(analysisCache: $cache))->transform(
        '<style>' . $css . $extraCss . '</style>' . str_replace('Intro', 'Intro ' . $extraMarkup, $html)
    );
    $work[] = $cache->importantStateRuleChecks;
}
if (0 === $work[0] || $work[0] !== $work[1]) {
    throw new RuntimeException('Unexpected important state rule work: ' . implode(', ', $work));
}
echo "Important value restated by its block passed\n";
