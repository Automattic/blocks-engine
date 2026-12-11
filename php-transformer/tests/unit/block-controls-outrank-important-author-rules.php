<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;

// A source stylesheet paints headings with `!important` colour and font size.
// An inline block value loses to an important author rule, so once the owner
// picks a colour or size in the editor the heading must step out of those
// rules. Before any edit the heading must still match each of them.
$author = ':root{--ink:#061f38}'
    . 'h1,.card h1{color:var(--ink)!important;line-height:1.1}'
    . '.page .hero-title{font-family:Georgia,serif;color:var(--ink)}'
    . '.page .hero-title{font-size:57px!important}'
    . '@media(max-width:600px){.page .hero-title{font-size:43px!important}}'
    . '.page .lede{background-color:#f4efe6!important;color:#333!important}'
    . '.reveal{opacity:0;transition:opacity .4s}.reveal.shown{opacity:1}'
    . 'h1::after{content:"";color:var(--ink)!important}';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<!doctype html><link rel="stylesheet" href="style.css"><main class="page">'
        . '<h1 class="hero-title reveal shown">Welcome to the café</h1><p class="lede">Body copy.</p></main>',
    'style.css' => $author,
)))->toArray();
$site = $result['source_reports']['compiled_site'];
$markup = $site['pages'][0]['block_markup'];
$css = '';
foreach ($site['assets'] as $asset) {
    if ('css' === $asset['kind']) $css .= $asset['content'] . "\n";
}

// Every [arm, important properties] pair of the compiled stylesheet.
$rules = array();
(new CssStylesheetTransformer())->transformStyleRules($css, static function (string $prelude, string $body) use (&$rules): string {
    $important = array();
    foreach (CssRuleAnalyzer::declarationList($body) as ['name' => $name, 'value' => $value]) {
        if (preg_match('/!\s*important\s*$/i', $value)) $important[] = $name;
    }
    if (array() !== $important) {
        foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $arm) $rules[] = array(trim($arm), $important);
    }
    return $prelude . '{' . $body . '}';
});
$outranking = static function (DOMElement $element, array $properties) use ($rules): array {
    $hits = array();
    foreach ($rules as [$arm, $important]) {
        $matched = CssSelectorMatcher::matches($element, CssSelectorMatcher::parse($arm));
        if ($matched['matches'] && array() !== array_intersect($properties, $important)) $hits[] = $arm . ' {' . implode(',', array_intersect($properties, $important)) . '}';
    }
    return $hits;
};
$element = static function (string $markup, string $tag): DOMElement {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><html><body>' . $markup . '</body></html>');
    $node = $dom->getElementsByTagName($tag)->item(0);
    if (!$node instanceof DOMElement) throw new RuntimeException('Compiled page has no ' . $tag . '.');
    return $node;
};

// Each property must still be reached by an important rule.
$covered = static fn (array $hits, array $properties): bool => array() === array_filter($properties, static fn (string $property): bool => array() === array_filter($hits, static fn (string $hit): bool => (bool) preg_match('/[{,]' . preg_quote($property, '/') . '[,}]/', $hit)));
$unedited = $outranking($element($markup, 'h1'), array('color', 'font-size'));
if (!$covered($unedited, array('color', 'font-size'))) throw new RuntimeException("Before any edit the heading keeps the source's important colour and size:\n" . implode("\n", $unedited));
$unedited = $outranking($element($markup, 'p'), array('color', 'background-color'));
if (!$covered($unedited, array('color', 'background-color'))) throw new RuntimeException("Before any edit the paragraph keeps the source's important colours:\n" . implode("\n", $unedited));

// What the editor saves for a custom text colour and font size on the
// heading, and a custom text and background colour on the paragraph.
$edited = preg_replace('/<h1 class="([^"]*)"(?: style="([^"]*)")?/', '<h1 class="$1 has-text-color" style="$2;color:#0b1c10;font-size:37px"', $markup, 1, $count);
$edited = preg_replace('/<p class="([^"]*)"(?: style="([^"]*)")?/', '<p class="$1 has-text-color has-background" style="$2;color:#0b1c11;background-color:#fafafa"', (string) $edited, 1, $more);
if (1 !== $count || 1 !== $more) throw new RuntimeException('Compiled page has no classed heading and paragraph to edit.');
$hits = array_merge($outranking($element($edited, 'h1'), array('color', 'font-size')), $outranking($element($edited, 'p'), array('color', 'background-color')));
if (array() !== $hits) throw new RuntimeException("An important author rule still outranks the block's own colour or font size:\n" . implode("\n", $hits));

// A pseudo-element is not the block: its important colour stays.
if (!preg_match('/h1::after\{[^}]*color:[^}]*!important/', $css)) throw new RuntimeException('An important rule on a pseudo-element keeps its colour unguarded.');
echo "Block controls outrank important author rules passed.\n";
