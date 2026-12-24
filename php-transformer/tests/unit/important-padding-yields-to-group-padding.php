<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A group saves its padding inline, which loses to an important author rule.
// Such a rule steps aside for the side the owner sets, keeps the others, and
// still beats every other author rule while the group sets none.
$reports = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><link rel="stylesheet" href="style.css"><main><p>Intro</p><div class="entry"><p>One</p><p>Two</p></div><div class="frame"><p>Three</p></div><div class="note"><div class="lead"><p>N</p><p>M</p></div><p>O</p></div><div class="inset" style="padding-top:9px"><p>Five</p><p>Six</p></div></main>',
    'style.css' => '.entry{padding:40px 0 30px;background:#eee}.entry,.photo{padding-top:0!important}.frame{padding:6px 12px!important}.note>*:first-child{padding-bottom:0!important}.inset{background:#ccc}@media(max-width:600px){.inset{padding-top:0!important}}',
)))->toArray()['source_reports'];
$site = $reports['compiled_site'];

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
$markup = $site['pages'][0]['block_markup'];
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $markup . '</body></html>');
/** The important padding declarations that reach the group when its inline style is `$style`. */
$reaching = static function (string $class, ?string $style, string $tag = '') use ($dom, $rules): array {
    $element = (new DOMXPath($dom))->query('//*[contains(concat(" ", @class, " "), " ' . $class . ' ")]')->item(0);
    if (!$element instanceof DOMElement || !str_contains($element->getAttribute('class'), 'wp-block-group')) throw new RuntimeException("Compiled page has no .$class group.");
    if ('' !== $tag) {
        $element = $element->ownerDocument->createElement($tag);
        $element->setAttribute('class', $class);
    }
    if (null !== $style) $element->setAttribute('style', $style);
    $matched = array();
    foreach ($rules as [$arm, $name]) if (CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($arm))['matches']) $matched[$name] = true;
    ksort($matched);
    return array_keys($matched);
};
$all = array('padding-bottom', 'padding-left', 'padding-right', 'padding-top');
foreach (array(
    'an unedited group' => array(array('padding-top'), 'entry', ''),
    'the side the owner sets' => array(array(), 'entry', 'padding-top:23px'),
    'another side' => array(array('padding-top'), 'entry', 'padding-left:23px'),
    'an unedited group, every side' => array($all, 'frame', ''),
    'one of every side' => array(array('padding-bottom', 'padding-left', 'padding-right'), 'frame', 'padding-top:23px'),
    'an element that is no group' => array(array('padding-top'), 'entry', 'padding-top:23px', 'img'),
    // The imported inline value loses to the rule in the source, so it must here.
    'an imported inline value' => array(array('padding-top'), 'inset', null),
) as $case => $arguments) {
    $expected = array_shift($arguments);
    $actual = $reaching(...$arguments);
    if ($expected !== $actual) throw new RuntimeException("$case: important padding must reach " . json_encode($expected) . ', got ' . json_encode($actual));
}
// Neither a guard on one side nor a rule whose subject names nothing keeps the
// group's other sides from becoming block settings.
if (1 !== preg_match('/<!-- wp:group \{"className":"entry","style":\{"spacing":\{"padding":\{"bottom":/', stripslashes((string) json_encode($reports['wordpress_site_plan'])))) throw new RuntimeException('A group keeps its other sides as a block attribute.');
echo "Important padding yields to group padding passed\n";
