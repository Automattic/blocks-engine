<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// Pages load the stylesheet of the header they share. The header wears the
// same utility class on a list, so its copy of the rule must still yield to a
// group only the pages hold.
$page = static fn (string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="style.css"></head><body><header class="top"><a href="index.html">Home</a><ul class="flush links"><li><a href="other.html">Other</a></li><li>Open daily</li></ul></header><main><h1>' . $title . '</h1><div class="flush band"><h2>' . $title . ' band</h2><p>First line</p><p>Second line</p></div></main><footer><p>Shared footer</p></footer></body></html>';
$site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Home'),
    'other.html' => $page('Other'),
    'style.css' => '.top{background:#eee;padding:4px}.band{background:#def}.flush{padding:0!important}',
)))->toArray()['source_reports'];
$assets = $site['compiled_site']['assets'];
$site = $site['wordpress_site_plan'];

$checked = 0;
foreach ($site['pages'] as $plan) {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $plan['canonical_block_markup'] . '</body></html>');
    $band = (new DOMXPath($dom))->query('//*[contains(concat(" ", @class, " "), " band ") and contains(concat(" ", @class, " "), " wp-block-group ")]')->item(0);
    if (!$band instanceof DOMElement) throw new RuntimeException('The page must hold the band as a group.');
    $important = static function () use ($assets, $band): array {
        $sides = array();
        foreach ($assets as $asset) {
            if ('css' !== $asset['kind']) continue;
            (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use ($band, &$sides): void {
                foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
                    if (!str_starts_with($name, 'padding') || !preg_match('/!\s*important/i', $value)) continue;
                    foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                        if (CssSelectorMatcher::matches($band, CssSelectorMatcher::parse(trim($arm)))['matches']) $sides[$name] = true;
                    }
                }
            });
        }
        ksort($sides);
        return array_keys($sides);
    };
    $band->removeAttribute('style');
    $rest = $important();
    if (array() === $rest) throw new RuntimeException('Important padding must reach the band before any edit.');
    $band->setAttribute('style', 'padding-top:23px');
    $edited = $important();
    if (array('padding-bottom', 'padding-left', 'padding-right') !== $edited) throw new RuntimeException('Important padding must yield to the top padding the band sets, got ' . json_encode($edited));
    ++$checked;
}
if (2 !== $checked) throw new RuntimeException("Two pages must be checked, got $checked.");
echo "Shared part important padding yields to a page group passed\n";
