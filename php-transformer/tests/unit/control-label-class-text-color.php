<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A captured form's plain action publishes as its native button with the
// author classes kept. When a class rule paints the button's text, that colour
// must be owned by the editable Core label's colour support, so a colour set
// on a containing block is not silently overridden by the retained class
// (#7227). An inline source colour stays on the native box unchanged.
$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><section class="wrap">'
    . '<p class="muted">Try an example</p>'
    . '<form><input name="q" data-blocks-engine-capture-native-control-state=\'{"version":1,"kind":"input","type":"text","value":"","defaultValue":""}\'>'
    . '<button type="button" class="action muted">Muted example</button>'
    . '<button type="button" class="action" style="color:#123456">Inline example</button>'
    . '<button type="button" class="action plain">Context example</button>'
    . '<button type="button" class="action narrow">Narrow example</button></form>'
    . '</section></main></body></html>';
$css = ':root{--muted:rgb(157 151 144)}body{color:#2a2a28}.muted{color:var(--muted)}.action{padding:8px;border:1px solid #ccc;text-align:left}'
    . '.wrap .plain{color:#654321}.narrow{color:#224466}@media (max-width:600px){.narrow{color:#884422}}';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $html),
    array('path' => 's.css', 'content' => $css),
)))->toArray();
$markup = implode('', array_column($result['source_reports']['wordpress_site_plan']['pages'], 'canonical_block_markup'));

$labels = array();
preg_match_all('/<!-- wp:button (\{.*?\}) -->\s*<div class="wp-block-button"><button\b([^>]*)>([^<]*)<\/button>/', $markup, $matches, PREG_SET_ORDER);
foreach ($matches as $match) {
    $labels[$match[3]] = array(json_decode($match[1], true, 512, JSON_THROW_ON_ERROR), $match[2]);
}
[$attrs, $tag] = $labels['Muted example'] ?? throw new RuntimeException('Missing the muted control label: ' . $markup);
if ((!isset($attrs['textColor']) && !isset($attrs['style']['color']['text'])) || !str_contains($tag, 'has-text-color')) {
    throw new RuntimeException('A class-painted control label must own its colour natively: ' . $markup);
}
if (!str_contains($markup, '"blocksEngineControlBox":{"type":"button","class":"action muted"}')) {
    throw new RuntimeException('The native control box must keep its author classes: ' . $markup);
}
[$attrs] = $labels['Inline example'] ?? throw new RuntimeException('Missing the inline control label: ' . $markup);
if (isset($attrs['textColor']) || isset($attrs['style']['color'])) {
    throw new RuntimeException('An inline source colour stays on the native box, not the label: ' . $markup);
}
// Colour a class recipe does not own alone (a contextual selector, or a
// breakpoint) keeps its stylesheet ownership rather than freezing inline.
foreach (array('Context example', 'Narrow example') as $text) {
    [$attrs] = $labels[$text] ?? throw new RuntimeException('Missing the ' . $text . ' label: ' . $markup);
    if (isset($attrs['textColor']) || isset($attrs['style']['color'])) {
        throw new RuntimeException($text . ' must keep its stylesheet colour ownership: ' . $markup);
    }
}
// A label coloured inside its button keeps that rule while the button has no
// colour of its own, at rest and at a breakpoint. A text colour chosen on the
// block is set on the link, so the label must then inherit it. Its hover
// colour is not the block's setting and stays.
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => '<html><head><link rel="stylesheet" href="s.css"></head><body><main><p>Intro text</p>'
        . '<a class="cta" href="/join"><span class="caption">Join us</span></a></main></body></html>'),
    array('path' => 's.css', 'content' => '.cta{display:inline-block;padding:10px 20px;background:#a9825b;color:#000}.cta .caption{color:#f6f0e5;font-weight:700}'
        . '.cta .caption:hover{color:#40362f}@media (max-width:600px){.cta .caption{color:#ffcc00}}'),
)))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];
$document = new DOMDocument();
$document->loadHTML(implode('', array_column($plan['pages'], 'canonical_block_markup')), LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($document);
$label = $xpath->query('//a[contains(@class,"wp-block-button__link")]//*[contains(@class,"caption")]')->item(0);
if (!$label instanceof DOMElement) {
    throw new RuntimeException('Missing the separately coloured button label');
}
$labelColors = static function () use ($plan, $label): array {
    $colors = array();
    foreach ($plan['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        (new CssStylesheetTransformer())->transformStyleRules($asset['content'], static function (string $prelude, string $body) use (&$colors, $label): string {
            $color = CssRuleAnalyzer::declarations($body, array('color'))[0]['value'] ?? null;
            foreach (null === $color ? array() : CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) {
                $resting = str_replace(':hover', '', $arm);
                if (str_contains($arm, 'mark:where(') || array() === CssSelectorMatcher::filterMatching(array($label), CssSelectorMatcher::parse($resting))) continue;
                $colors[($resting === $arm ? 'rest ' : 'hover ') . strtolower((string) preg_replace('/^var\([^,]+,(.+)\)$/', '$1', $color))] = true;
            }
            return $prelude . '{' . $body . '}';
        });
    }
    ksort($colors);
    return array_keys($colors);
};
if (array('hover #40362f', 'rest #f6f0e5', 'rest #fc0') !== ($untouched = $labelColors())) {
    throw new RuntimeException('An untouched button label must keep its resting, breakpoint and hover colours: ' . json_encode($untouched));
}
$link = $xpath->query('ancestor::a[1]', $label)->item(0);
$link->setAttribute('class', $link->getAttribute('class') . ' has-text-color');
if (array('hover #40362f') !== ($chosen = $labelColors())) {
    throw new RuntimeException('A text colour chosen on the button must reach its label: ' . json_encode($chosen));
}
echo "PASS: class-painted control labels own their text colour natively\n";
