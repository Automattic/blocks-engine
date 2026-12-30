<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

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

$analysis = (new CssRuleAnalyzer())->analyze(
    array(
        array(
            'content' => '@media (max-width: 40rem) { @supports (display: grid) { .field, [data-label="a,b"] { display:flex; gap:var(--gap, "a;b") } } } .field { display:grid !important; display:block }',
            'source_path' => 'form.css',
            'source_hash' => hash('sha256', 'form.css'),
        ),
    ),
    '',
    array( 'display', 'gap' ),
    1024,
    16,
    16,
    4
);

$rules = $analysis['rules'];
$conditional = $rules[0] ?? array();
$quotedSelector = $rules[1] ?? array();
$base = $rules[2] ?? array();
$assert(3 === count($rules), 'analyzes nested at-rules and selector lists into shared rules');
$assert('all' === ($conditional['condition']['kind'] ?? null) && 'media' === ($conditional['condition']['conditions'][0]['kind'] ?? null) && 'supports' === ($conditional['condition']['conditions'][1]['kind'] ?? null), 'retains nested at-rule conditions');
$assert('[data-label="a,b"]' === ($quotedSelector['selector'] ?? null) && 'var(--gap, "a;b")' === ($quotedSelector['declarations'][1]['value'] ?? null), 'quoted commas and semicolons remain inside selector and declaration values');
$assert(2 === count($base['declarations'] ?? array()), 'preserves duplicate declaration order for cascade resolution');

// `\9` and `\0` at the end of a value were read by old Internet Explorer only.
// Other browsers drop the declaration, unless any identifier or var() is valid there.
$legacy = array(
    'width:auto\9' => false,
    'width:auto\9 !important' => false,
    'margin:0 0 5px\0/' => false,
    'color:#fff\9 /* old */' => false,
    'width:auto' => true,
    'content:"\9"' => true,
    'font-family:Icons\9' => true,
    'animation-name:fade\0' => true,
    '--size:auto\9' => true,
    'width:var(--size)\9' => true,
);
foreach ( $legacy as $declaration => $kept ) {
    $names = array_column(CssRuleAnalyzer::declarationList('height:1px;' . $declaration), 'name');
    $assert(($kept ? 2 : 1) === count($names), $declaration . ($kept ? ' is kept' : ' is dropped'));
}

$dom = new DOMDocument();
libxml_use_internal_errors(true);
$dom->loadHTML('<!doctype html><div class="field" data-label="a,b"></div>');
libxml_clear_errors();
$element = $dom->getElementsByTagName('div')->item(0);
$facts = array();
foreach ( array($base, $conditional) as $rule ) {
    $match = CssSelectorMatcher::matches($element, $rule['parsed_selector']);
    $assert($match['supported'] && $match['matches'], 'analyzed rules use the shared selector matcher');
    foreach ( $rule['declarations'] as $declaration ) {
        $important = 1 === preg_match('/\s*!important\s*$/i', $declaration['value']);
        $fact = array( 'value' => preg_replace('/\s*!important\s*$/i', '', $declaration['value']), 'important' => $important, 'specificity' => $rule['specificity'], 'order' => $rule['order'] );
        CssCascade::apply($facts, $declaration['name'], $fact);
    }
}
$assert('grid' === ($facts['display']['value'] ?? null) && true === ($facts['display']['important'] ?? null), 'shared cascade gives !important precedence over later normal declarations');
$assert('var(--gap, "a;b")' === ($facts['gap']['value'] ?? null), 'shared cascade retains quoted declaration delimiters');

$commentAnalysis = (new CssRuleAnalyzer())->analyze(
    array( array( 'content' => '.field/**/input { align-self:flex-start }', 'source_path' => 'comments.css', 'source_hash' => hash('sha256', 'comments.css') ) ),
    '',
    array( 'align-self' ),
    1024,
    16,
    16,
    4
);
$commentRule = $commentAnalysis['rules'][0] ?? array();
$commentDom = new DOMDocument();
$commentDom->loadHTML('<!doctype html><div class="field"><input></div>');
$commentInput = $commentDom->getElementsByTagName('input')->item(0);
$commentMatch = CssSelectorMatcher::matches($commentInput, $commentRule['parsed_selector'] ?? array());
$assert('.field input' === ($commentRule['selector'] ?? null) && $commentMatch['supported'] && $commentMatch['matches'], 'comments separating identifier-like selector tokens retain descendant boundaries');

$sourceMapCommentAnalysis = (new CssRuleAnalyzer())->analyze(
    array( array( 'content' => ".field{display:grid}\n/*# sourceMappingURL=site.css.map */", 'source_path' => 'source-map.css', 'source_hash' => hash('sha256', 'source-map.css') ) ),
    '',
    array( 'display' ),
    1024,
    16,
    16,
    4
);
$assert(1 === count($sourceMapCommentAnalysis['rules']) && ! in_array('malformed_stylesheet:source-map.css', $sourceMapCommentAnalysis['diagnostics'], true), 'accepts a complete trailing source-map comment as browser-valid stylesheet trivia');

$unterminatedCommentAnalysis = (new CssRuleAnalyzer())->analyze(
    array( array( 'content' => '.field{display:grid}/* source map', 'source_path' => 'unterminated.css', 'source_hash' => hash('sha256', 'unterminated.css') ) ),
    '',
    array( 'display' ),
    1024,
    16,
    16,
    4
);
$assert(in_array('malformed_stylesheet:unterminated.css', $unterminatedCommentAnalysis['diagnostics'], true), 'retains malformed stylesheet diagnostics for unterminated trailing comments');

$unrelatedCss = '';
for ( $index = 0; $index < 1200; ++$index ) {
    $unrelatedCss .= '.unrelated-' . $index . '{display:grid}';
}
$unrelatedCss .= '.retained{display:flex}';
$filterCalls = 0;
$filteredAnalysis = (new CssRuleAnalyzer())->analyze(
    array( array( 'content' => $unrelatedCss, 'source_path' => 'large.css', 'source_hash' => hash('sha256', $unrelatedCss) ) ),
    '',
    array( 'display' ),
    262144,
    16,
    16,
    4,
    static function (array $selector) use (&$filterCalls): bool {
        return 1201 === ++$filterCalls;
    },
    4096
);
$assert(false === $filteredAnalysis['truncated'] && 1 === count($filteredAnalysis['rules']) && '.retained' === ($filteredAnalysis['rules'][0]['selector'] ?? null), 'relevance filtering scans more than 1,024 unrelated selectors without consuming retained selector capacity');

$scanOverflowAnalysis = (new CssRuleAnalyzer())->analyze(
    array( array( 'content' => str_repeat('.unrelated{display:grid}', 17), 'source_path' => 'overflow.css', 'source_hash' => hash('sha256', 'overflow.css') ) ),
    '',
    array( 'display' ),
    1024,
    16,
    16,
    4,
    static fn (array $selector): bool => true,
    16
);
$assert(true === $scanOverflowAnalysis['truncated'] && 16 === count($scanOverflowAnalysis['rules']) && in_array('css_selector_scan_limit', $scanOverflowAnalysis['diagnostics'], true), 'relevant selector work still fails closed at its independent budget');

$commentGraph = (new HtmlTransformer())->transform('<form method="post"><div class="field"><input name="email"></div><button type="submit">Send</button></form>', array( 'static_css' => '.field/**/input { align-self:flex-start }' ))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$commentGraphNodes = array_column($commentGraph['nodes'] ?? array(), null, 'id');
$assert('flex-start' === ($commentGraphNodes['control-0']['layout']['align_self'] ?? null), 'form layout graphs retain CSS comment selector boundaries');

// Cascade layers (Tailwind v4's own output shape) gate cascade priority, not
// whether their declarations apply. Their contents must be analyzed exactly
// like an unconditional top-level rule, including a layer nested inside a
// media query and the no-op statement form that only declares layer order.
$layerAnalysis = (new CssRuleAnalyzer())->analyze(
    array(
        array(
            'content' => '@layer theme, base, utilities; @layer theme { .field { display:grid } } @layer utilities { @media (min-width: 40rem) { .field { display:flex } } } @layer { .anonymous { display:block } }',
            'source_path' => 'layers.css',
            'source_hash' => hash('sha256', 'layers.css'),
        ),
    ),
    '',
    array( 'display' ),
    1024,
    16,
    16,
    4
);
$layerRules = $layerAnalysis['rules'];
$assert(false === $layerAnalysis['truncated'] && array() === $layerAnalysis['diagnostics'], 'cascade layer statements and blocks are not reported as malformed');
$assert(3 === count($layerRules), 'a named layer, a layer nested inside a media query, and an anonymous layer are all traversed');
$assert('.field' === ($layerRules[0]['selector'] ?? null) && array_key_exists('condition', $layerRules[0]) && null === $layerRules[0]['condition'], 'a named cascade layer rule carries no condition of its own');
$assert(0 === ($layerRules[0]['layer'] ?? null), 'a named cascade layer records the rank from the leading layer-order statement');
$assert('.field' === ($layerRules[1]['selector'] ?? null) && 'media' === ($layerRules[1]['condition']['kind'] ?? null), 'a media query nested inside a cascade layer keeps its own condition');
$assert(2 === ($layerRules[1]['layer'] ?? null), 'a later named cascade layer outranks earlier layers');
$assert('.anonymous' === ($layerRules[2]['selector'] ?? null), 'an anonymous cascade layer block is traversed');
$assert(3 === ($layerRules[2]['layer'] ?? null), 'an anonymous cascade layer records a rank after the named layers');

$propertyInsideLayer = (new CssRuleAnalyzer())->analyze(
    array(
        array(
            'content' => '@layer properties { @property --tw-foo { syntax: "*"; inherits: false; initial-value: 0 } } @layer utilities { .field { display:flex } }',
            'source_path' => 'property-layer.css',
            'source_hash' => hash('sha256', 'property-layer.css'),
        ),
    ),
    '',
    array( 'display' ),
    1024,
    16,
    16,
    4
);
$assert(false === $propertyInsideLayer['truncated'] && array() === $propertyInsideLayer['diagnostics'] && 1 === count($propertyInsideLayer['rules']) && '.field' === ($propertyInsideLayer['rules'][0]['selector'] ?? null), 'non-style at-rules nested in a cascade layer are skipped so later layered style rules still analyze');

$unspacedMediaAnalysis = (new CssRuleAnalyzer())->analyze(
    array( array( 'content' => '@media(max-width:600px){.narrow-hidden{display:none}}@supports(display:grid){.grid{display:grid}}', 'source_path' => 'unspaced.css', 'source_hash' => hash('sha256', 'unspaced.css') ) ),
    '',
    array( 'display' ),
    1024,
    16,
    16,
    4
);
$unspacedConditions = array_map(static fn (array $rule): mixed => $rule['condition'] ?? null, $unspacedMediaAnalysis['rules']);
$assert(array( array( 'kind' => 'media', 'query' => '(max-width:600px)' ), array( 'kind' => 'supports', 'query' => '(display:grid)' ) ) === $unspacedConditions, 'a condition written directly after its at-rule name gates its rules like a spaced one');

// Custom properties split only at top-level `;`/`{`/`}`: a data: URI keeps its
// `;`, comments are trivia, and a container style query is not a declaration.
$customProperties = CssRuleAnalyzer::customProperties(':root{/* --x: 1 */--icon: url("data:image/svg+xml;utf8,<svg/>");--gap:4px} @container style(--mode: dark){.a{--fg:#fff}}');
$assert(array( array( 'name' => '--icon', 'value' => 'url("data:image/svg+xml;utf8,<svg/>")' ), array( 'name' => '--gap', 'value' => '4px' ), array( 'name' => '--fg', 'value' => '#fff' ) ) === $customProperties, 'custom properties keep data: URIs whole and skip comments and container style queries');

if ( $failures > 0 ) {
    fwrite(STDERR, "CssRuleAnalyzer unit tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}
fwrite(STDOUT, "CssRuleAnalyzer unit tests: {$passes} passed\n");
