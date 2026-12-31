<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $ok, string $message): void {
    if (! $ok) throw new RuntimeException($message);
};

// A layered text effect: an inline-grid wrapper stacks its label child and
// two generated copies of the label (read from a data attribute) in one
// named grid area. The wrapper lowers to a RichText carrier mark.
$html = '<style>'
    . '.fx{display:inline-grid;grid-template-areas:"stack";color:red}'
    . '.fx>*,.fx:before,.fx:after{grid-area:stack}'
    . '.fx:before,.fx:after{content:attr(data-copy);color:transparent}'
    . '.fx .label{display:block;background-clip:text}'
    . '.box{text-align:center}'
    . '</style><main><div class="box"><div><span class="fx" data-copy="Hello" data-unused="x">'
    . '<span class="label">Hello</span></span></div></div></main>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$css = '';
foreach ($result['assets'] as $asset) {
    if ('author-css' === ($asset['source'] ?? '')) $css .= $asset['content'];
}
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR);
$xpath = new DOMXPath($dom);
$carrier = $xpath->query('//mark[contains(@style,"--blocks-engine-richtext-marker")]')->item(0);
$assert($carrier instanceof DOMElement, 'The wrapper lowers to a RichText carrier mark');
$label = $xpath->query('.//*[contains(concat(" ",@class," ")," label ")]', $carrier)->item(0);
$assert($label instanceof DOMElement && $label->parentNode === $carrier, 'The label stays a direct child of the carrier');

$assert('Hello' === $carrier->getAttribute('data-copy'), 'The carrier keeps the attribute its generated content reads');
$assert(! $carrier->hasAttribute('data-unused'), 'Attributes no generated content reads are not copied');

$declares = static function (DOMElement $element, string $declaration) use (&$css): bool {
    $matched = false;
    (new CssStylesheetTransformer())->transformStyleRules($css, static function (string $selector, string $body) use ($element, $declaration, &$matched): string {
        if (str_contains($body, $declaration)) {
            foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) {
                $parsed = CssSelectorMatcher::parse($arm);
                $matched = $matched || ($parsed['supported'] && CssSelectorMatcher::matches($element, $parsed)['matches']);
            }
        }
        return $selector . '{' . $body . '}';
    });
    return $matched;
};
$assert($declares($carrier, 'grid-template-areas:"stack"'), 'The carrier keeps its own grid rule');
$assert($declares($label, 'grid-area:stack'), 'A child rule under the carrier still places the label');
$assert($declares($label, 'background-clip:text'), 'A descendant rule under the carrier still reaches the label');

// A block span nested in a carrier's text run and a caption beside that run
// share one rule. The caption's own marker keeps the authored arm off every
// RichText run, so the nested run needs an arm for its marker too.
$html = '<style>'
    . '.stats{display:grid;grid-template-columns:repeat(2,1fr)}'
    . '.stats strong{color:#a03010;font-size:39px;line-height:1;display:block}'
    . '.stats strong span{font-size:22px}'
    . '.stats span{color:#405060;margin-top:11px;font-size:10px;display:block}'
    . '@media(max-width:500px){.stats span{letter-spacing:2px}}'
    . '</style><main><div class="stats"><div><strong>2010</strong><span data-note="a">Year opened</span></div>'
    . '<div><strong>40<span>+</span></strong><span data-note="b">Pieces made</span></div></div></main>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$css = '';
foreach ($result['assets'] as $asset) {
    if ('author-css' === ($asset['source'] ?? '')) $css .= $asset['content'];
}
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR);
$xpath = new DOMXPath($dom);
$nested = $xpath->query('//p//*[@data-blocks-engine-richtext-marker][.="+"]')->item(0);
$caption = $xpath->query('//p//*[@data-blocks-engine-richtext-marker][.="Pieces made"]')->item(0);
$assert($nested instanceof DOMElement && 1 === $xpath->query('ancestor::p[.="40+"]', $nested)->length, 'The nested span stays a run of its paragraph text');
$assert($caption instanceof DOMElement, 'The caption is a RichText run too');
foreach (array('display:block', 'margin-top:11px', 'font-size:10px', 'color:#405060', 'letter-spacing:2px') as $declaration) {
    $assert($declares($nested, $declaration), "The shared rule still gives the nested span {$declaration}");
    $assert($declares($caption, $declaration), "The shared rule still gives the caption {$declaration}");
}
$assert($declares($nested, 'font-size:22px'), 'The nested span keeps the size its own rule gives it');
$assert(! $declares($caption, 'font-size:22px'), 'The caption does not take the nested span\'s size');

// The class is on a text run and on a group. The group's link is reached by the
// rule's own arm and by its button's: the host's arm for everything that is not
// a carrier adds nothing, and is not a carrier arm.
$html = '<style>.chips{margin:4px;display:inline-block}.chips a{padding:2px;background:#eee}.chips b{padding:3px}</style><main>'
    . '<p>Filed under <span class="chips">Tea <b>x</b> <a href="/cake">Cake</a></span> today.</p>'
    . '<section class="chips"><h2>More</h2><a href="/more">All</a> <b>z</b></section></main>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$css = '';
foreach ($result['assets'] as $asset) {
    if ('author-css' === ($asset['source'] ?? '')) $css .= $asset['content'];
}
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8"><body>' . $result['serialized_blocks'] . '</body>', LIBXML_NOERROR);
$xpath = new DOMXPath($dom);
$assert(1 === $xpath->query('//mark[contains(@class,"blocks-engine-role-richtext")]//a[@href="/cake"]')->length, 'The first chips element is a text run: ' . $result['serialized_blocks']);
foreach (array('//a[@href="/cake"]' => 'padding:2px', '//a[@href="/more"]' => 'padding:2px', '//mark/b' => 'padding:3px', '//section//b' => 'padding:3px') as $path => $declaration) {
    $assert($declares($xpath->query($path)->item(0), $declaration), "{$path} keeps {$declaration}");
}
$assert(! str_contains($css, '.chips:not(:where(.blocks-engine-role-richtext)) '), 'A descendant rule states no second arm for the host that is not a carrier: ' . $css);

echo "RichText carrier descendant rules passed\n";
