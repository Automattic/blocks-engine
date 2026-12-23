<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// The padding control saves an inline value per side, which loses to an
// important author rule. Such a rule steps aside for the side the block sets
// and keeps every other side, and applies in full before any edit.
$site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><link rel="stylesheet" href="style.css"><main><section><h2>Films</h2><p class="note">Body copy.</p></section><div class="panel"><h2>Panel</h2><p>One</p></div><div class="outer"><h2>Outer</h2><p class="outer">Two</p></div><div class="wrap"><p>Three</p><p>Four</p></div><div class="frame"><p>Five</p></div></main>',
    'style.css' => 'h2{padding:10px 0}h2:first-child{padding-top:0!important}.note{padding:4px 8px!important}.panel{padding:55px 0 30px}.outer{padding:15px 0 30px}.outer,.note{padding-top:0!important}.wrap>*:first-child{padding-top:0!important}.frame{padding:6px 12px!important}',
)))->toArray()['source_reports'];
$plan = $site['wordpress_site_plan'];
$site = $site['compiled_site'];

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
$sides = static function (string $tag, string $style) use ($site, $rules): array {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $site['pages'][0]['block_markup'] . '</body></html>');
    $element = $dom->getElementsByTagName($tag)->item(0);
    if (!$element instanceof DOMElement) throw new RuntimeException("Compiled page has no $tag.");
    if ('' !== $style) $element->setAttribute('style', $style);
    $matched = array();
    foreach ($rules as [$arm, $name]) if (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($arm))['matches']) $matched[$name] = true;
    ksort($matched);
    return array_keys($matched);
};

$all = array('padding-bottom', 'padding-left', 'padding-right', 'padding-top');
foreach (array(
    array('h2', '', array('padding-top')),
    array('h2', 'padding-top:12px', array()),
    array('h2', 'padding-left:12px', array('padding-top')),
    array('p', '', $all),
    array('p', 'padding-top:12px', array('padding-bottom', 'padding-left', 'padding-right')),
) as [$tag, $style, $expected]) {
    $actual = $sides($tag, $style);
    if ($expected !== $actual) throw new RuntimeException("$tag style=\"$style\": important padding must reach " . json_encode($expected) . ', got ' . json_encode($actual));
}

// The guard reads text blocks only, so a container keeps its native padding.
if (!str_contains(stripslashes((string) json_encode($plan)), '<!-- wp:group {"className":"panel","style":{"spacing":{"padding":')) throw new RuntimeException('A container beside guarded text keeps its padding as a block attribute.');
// Its own important side is split between text blocks and everything else; the
// text half cannot select it, so its other sides stay on the block too.
if (1 !== preg_match('/<!-- wp:group \{"className":"outer","style":\{"spacing":\{"padding":\{[^}]*"bottom":/', stripslashes((string) json_encode($plan)))) throw new RuntimeException('A container an important padding rule names keeps its other sides as a block attribute.');
// A rule that reaches no text block stays whole: a split would only add CSS.
$frame = array_values(array_unique(array_column(array_filter($rules, static fn (array $rule): bool => str_contains($rule[0], '.frame')), 0)));
if (1 !== count($frame) || str_contains($frame[0], 'h1')) throw new RuntimeException('Important padding on a container alone must not be split, got ' . json_encode($frame));
echo "Important padding yields to block padding passed\n";
