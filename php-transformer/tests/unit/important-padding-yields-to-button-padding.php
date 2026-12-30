<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// core/button saves its padding inline on the link, which loses to an important
// author rule. Every projected copy of such a rule steps aside for the side the
// owner sets and keeps the others, and an unedited button renders as before.
$button = static function (string $css, string $body): array {
    $site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<!doctype html><style>.btn{display:inline-block;padding:6px 12px}' . $css . '</style><main><p>Intro</p>' . $body . '</main>',
    )))->toArray()['source_reports']['compiled_site'];
    $rules = array();
    foreach ($site['assets'] as $asset) {
        if ('css' !== $asset['kind']) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use (&$rules): void {
            foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
                if (!str_starts_with($name, 'padding') || !preg_match('/!\s*important/i', $value)) continue;
                foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) $rules[] = array(trim($arm), $name);
            }
        });
    }
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $site['pages'][0]['block_markup'] . '</body></html>');
    $link = (new DOMXPath($dom))->query('//*[contains(@class, "wp-block-button__link")]')->item(0);
    if (!$link instanceof DOMElement) throw new RuntimeException('Compiled page has no core/button link.');
    return array($link, $rules);
};
/** The important padding declarations that reach the link when its inline style is `$style`. */
$reaching = static function (DOMElement $link, array $rules, string $style): array {
    $link->setAttribute('style', $style);
    $matched = array();
    foreach ($rules as [$arm, $name]) if (CssSelectorMatcher::matches($link, CssSelectorMatcher::parse($arm))['matches']) $matched[$name] = true;
    ksort($matched);
    return array_keys($matched);
};
$expect = static function (array $expected, array $actual, string $case): void {
    if ($expected !== $actual) throw new RuntimeException($case . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
};
$sides = array('padding-bottom', 'padding-left', 'padding-right', 'padding-top');

$html = '<button type="button" class="btn square">Grid</button>';
foreach (array(
    'a class rule' => '.square{padding:12px!important}',
    'a type rule' => 'button{padding:12px!important}',
    'two rules giving one value' => '.square{padding:12px!important}.btn{padding:12px 12px!important}',
) as $case => $css) {
    [$link, $rules] = $button($css, $html);
    // The block already carries the value the rule gives, so nothing changes before an edit.
    if (1 !== preg_match('/padding-top:12px;padding-right:12px;padding-bottom:12px;padding-left:12px/', $link->getAttribute('style'))) throw new RuntimeException("$case: the button carries its important padding, got " . $link->getAttribute('style'));
    $expect(array(), $reaching($link, $rules, 'padding-top:23px;padding-right:12px;padding-bottom:12px;padding-left:12px'), "$case, every side set");
    $expect(array_values(array_diff($sides, array('padding-top'))), $reaching($link, $rules, 'padding-top:23px'), "$case, one side set");
}

// Rules that differ by width leave the block without a padding of its own; all yield to an edit.
[$link, $rules] = $button('.square{padding:12px!important}@media(max-width:600px){.btn{padding:4px!important}}', $html);
$expect(array(), $reaching($link, $rules, 'padding:23px;padding-top:23px;padding-right:23px;padding-bottom:23px;padding-left:23px'), 'a rule per width');

// Another important rule overrides the carried value in some state: neither may
// yield, or the page would change before any edit.
[$link, $rules] = $button('.square:hover{padding:20px!important}.btn.square{padding:12px!important}', $html);
$carried = $link->getAttribute('style');
if (!str_contains($carried, 'padding-top')) throw new RuntimeException('a competing state rule: the button carries its resting padding');
$expect($sides, $reaching($link, $rules, $carried), 'a competing state rule');

echo "Important padding yields to button padding passed\n";
