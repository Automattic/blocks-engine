<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RouteStateProjector;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleTreeCache;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetWalk;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\TypographyParityAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorStyleAnalysis;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssStylesheetChunker;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssVariableExpander;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\FontMaterialization\FontMaterializationPlanBuilder;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RestyleCoverage;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\SharedChromeStylesheets;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

foreach (array(':is(', ':where(') as $wrapper) {
    $selector = str_repeat($wrapper, 40) . '.target' . str_repeat(')', 40);
    $assert(!CssSelectorMatcher::parse($selector)['supported'], 'Deep functional selectors must remain unsupported');
    $stream = (new CssStylesheetWalk(new CssRuleTreeCache(), 'test.css', array('display'), 4096, 8))
        ->stream($selector . '{display:block}', null);
    $assert($selector === ($stream[0]['selectors'][0]['selector'] ?? null) && false === ($stream[0]['selectors'][0]['parsed_selector']['supported'] ?? null), 'Stylesheet analysis must report the nested selector as unsupported');
}

$dom = new DOMDocument();
$root = $dom->appendChild($dom->createElement('div'));
$leaf = $root;
for ($level = 0; $level < 60; ++$level) $leaf = $leaf->appendChild($dom->createElement('div'));
foreach (array(
    array($leaf, '.missing ' . str_repeat('* ', 29) . '*'),
    array($root, ':has(' . str_repeat('* ', 29) . '.missing)'),
    array($root, ':not(:has(' . str_repeat('* ', 29) . '.missing))'),
) as [$element, $selector]) {
    $parsed = CssSelectorMatcher::parse($selector);
    $assert($parsed['supported'], 'The combinator budget must be exercised during matching');
    $assert(!CssSelectorMatcher::matches($element, $parsed)['matches'], 'Backtracking must not cause a false positive, even under negation');
    $assert(array() === CssSelectorMatcher::filterMatching(array($element), $parsed), 'Bulk matching must also fail closed');
    if ($element === $root) {
        $assert(!CssSelectorMatcher::matches($element, $parsed)['supported'], 'Budget exhaustion must be distinct from a normal non-match');
    }
}

foreach (array(8 => true, 2000 => false) as $depth => $expected) {
    $assert(CssCascade::supportsConditionApplies(str_repeat('(', $depth) . 'display:grid' . str_repeat(')', $depth)) === $expected, 'Bound support-test nesting');
}
$assert(!CssCascade::supportsConditionApplies(str_repeat('not ', 80) . '(display:grid)'), 'Bound boolean recursion');

$nested = str_repeat('@media screen{', 2000) . '.a,.b{display:block}' . str_repeat('}', 2000);
$assert(array($nested) === (new CssStylesheetChunker())->chunk($nested, 1), 'Deep groups must remain opaque');

$variables = array('--leaf' => 'var(--undefined,)');
for ($i = 29; $i >= 0; --$i) {
    $variables['--v' . $i] = str_repeat('var(' . ($i === 29 ? '--leaf' : '--v' . ($i + 1)) . ')', 3);
}
$lookups = 0;
$expanded = CssVariableExpander::expand('var(--v0)', static function (string $name) use ($variables, &$lookups): ?string {
    ++$lookups;
    return $variables[$name] ?? null;
});
$assert('' === $expanded && $lookups <= count($variables) + 1, 'Empty substitutions must reuse work');
$fonts = new FontMaterializationPlanBuilder();
$assert('Example Sans' === $fonts->resolveCssVariableValue('var(--family)', array('--family' => 'Example Sans')), 'Ordinary family aliases resolve');
$variables['--leaf'] = 'Example Sans';
$assert('var(--v0)' === $fonts->resolveCssVariableValue('var(--v0)', $variables), 'Oversized family values remain unresolved');
$variables['--cycle'] = 'var(--cycle)var(--cycle)';
$properties = '';
foreach ($variables as $name => $value) $properties .= $name . ':' . $value . ';';
$markup = '<!-- wp:paragraph {"className":"target"} --><p class="target">Text</p><!-- /wp:paragraph -->';
foreach (array(
    'var(--v0)' => 0,
    'var(--cycle)' => 0,
    'var(--alias)' => 1,
) as $value => $expected) {
    $css = ':root{' . $properties . '--alias:var(--scoped,var(--wp--preset--color--primary))}.target{color:' . $value . '}';
    $coverage = RestyleCoverage::measure(array($markup), array(array('kind' => 'css', 'content' => $css)), false);
    $assert(1 === $coverage['text_elements'] && $expected === $coverage['text_preset'], 'Coverage preserves scoped references while bounding root expansion');
}

$typography = new TypographyParityAnalyzer();
$noRules = str_repeat('x', 500000) . '}';
$fontRule = 'h1{font-family:"Diagnostic Serif"}';
$assert(in_array('Diagnostic Serif', array_column($typography->findings('', $noRules . $fontRule), 'font_family'), true), 'A brace-free run must not hide the next font rule');

$media = str_repeat('@media (min-width:10px),(max-width:1000px){', 8) . '.fill{height:100%}' . str_repeat('}', 8);
$result = (new HtmlTransformer())->transform('<style>' . $media . '</style><section><div><div class="fill">Text</div></div></section>')->toArray();
$assert(str_contains(implode('', array_column($result['assets'], 'content')), 'height:100%'), 'An oversized media product must not trigger a height rewrite');

$parts = array(array('placement' => array('kind' => 'shared_shell'), 'ancestor_context' => array('classes' => array('shell'))));
$pages = array_fill(0, 2, array('canonical_block_markup' => str_repeat('<div class="shell">', 35) . str_repeat('</div>', 35)));
$css = '.shell{display:flex;flex-direction:column}.shell{min-height:100vh}';
for ($i = 0; $i < 400; ++$i) $css .= '.shell.rule' . $i . '{display:block}';
$diagnostics = array();
SharedChromeStylesheets::projectDetachedPaintOrder(array(array('kind' => 'css', 'content' => $css)), $parts, $pages, null, $diagnostics);
$assert(in_array('detached_viewport_shell_limit', array_column($diagnostics, 'code'), true), 'Exhausted shell projections must be diagnosed');

$files = array(array('kind' => 'html', 'path' => 'index.html', 'content' => '<link rel="stylesheet" href="entry.css"><p>Text</p>'));
$files[] = array('kind' => 'css', 'path' => 'entry.css', 'content' => str_repeat('@import "leaf.css";', 1030));
$files[] = array('kind' => 'css', 'path' => 'leaf.css', 'content' => 'p{color:red}');
$compiler = new ArtifactCompiler();
$artifact = array('files' => $files);
foreach (array(false, true) as $staged) {
    if ($staged) {
        $shared = $compiler->prepareShared($artifact);
        $plans = $compiler->preparePages($artifact, $shared);
        $receipts = array_map(static fn (array $page): array => $compiler->compilePreparedPage($shared, $page), $plans);
        $receiptDiagnostics = array();
        foreach ($receipts as $receipt) {
            foreach ($receipt['compiled_documents'] as $document) array_push($receiptDiagnostics, ...$document['diagnostics']);
        }
        $assert(in_array('stylesheet_import_limit', array_column($receiptDiagnostics, 'code'), true), 'Prepared pages diagnose truncated imports before composition');
        $result = $compiler->compose($shared, $receipts)->toArray();
    } else {
        $result = $compiler->compile($artifact)->toArray();
    }
    $assert(in_array('stylesheet_import_limit', array_column($result['diagnostics'], 'code'), true), 'Both compiler paths must diagnose truncated imports');
}

foreach (array(1 => false, 80 => true) as $count => $keep) {
    $tokens = array_map(static fn (int $i): string => 'timing-' . $i, range(1, $count));
    $files = array(
        array('kind' => 'html', 'path' => 'index.html', 'content' => '<header id="masthead" class="' . implode(' ', $tokens) . '">Menu</header>'),
        array('kind' => 'html', 'path' => 'about.html', 'content' => '<header id="masthead">Menu</header>'),
        array('kind' => 'css', 'path' => 'style.css', 'content' => '.' . implode(',.', $tokens) . '{transition-duration:1s}'),
    );
    $output = array_column((new RouteStateProjector())->project($files)['files'], 'content', 'path');
    $assert(str_contains($output['index.html'], 'class="timing-1') === $keep, 'Resting chrome retains class lists when the varying token budget is exceeded');
}

foreach (array(2 => false, 64 => true) as $count => $keep) {
    $files = array();
    foreach (array('index', 'about') as $route) {
        $classes = array_map(static fn (int $i): string => 'scope-' . $i, range(1, $count));
        $token = $route . '-menu';
        $files[] = array('kind' => 'html', 'path' => $route . '.html', 'content' => '<link rel="stylesheet" href="' . $route . '.css"><header class="' . $token . '">Menu</header>');
        $files[] = array('kind' => 'css', 'path' => $route . '.css', 'content' => '.' . implode(' > .', $classes) . ' > .' . $token . '{color:blue}');
    }
    $output = array_column((new RouteStateProjector())->project($files)['files'], 'content', 'path');
    $assert(str_contains($output['index.html'], 'class="index-menu"') === $keep, 'Route class alignment does not alias selectors over its class budget');
}

foreach (array(1, 80) as $copies) {
    $css = str_repeat('p+p{color:red}[data-paint]{--own:1;padding:2px}.box{padding:4px}', $copies) . '.box{width:100px}';
    $markup = '<main><p><img src="/a.png" width="80" height="80" alt="A"></p><p>Copy</p>'
        . str_repeat('<div class="box" data-paint><p>Text</p></div>', $copies) . '</main>';
    $result = (new HtmlTransformer())->transform('<style>' . $css . '</style>' . $markup)->toArray();
    $assert(1 === preg_match('/<figure[^>]+blocks-engine-semantic-/', $result['serialized_blocks']), 'Sibling discovery preserves the image paragraph marker');
    $assert(str_contains($result['serialized_blocks'], 'blocks-engine-attribute-'), 'Repeated data selectors still receive a subject marker');
    $projected = implode('', array_column($result['assets'], 'content'));
    $assert(str_contains($projected, '.box{box-sizing:content-box}'), 'Repeated padding rules still restate box sizing');
}

// Large positional groups use a shared digest but retain distinct positions.
$positional = '.positioned[class^="positioned"]:first-child';
$parsed = CssSelectorMatcher::parse($positional);
$dom = new DOMDocument();
$body = $dom->appendChild($dom->createElement('body'));
for ($i = 0; $i < 512; ++$i) {
    $child = $body->appendChild($dom->createElement('p'));
    $child->setAttribute('class', 'positioned');
    $child->setAttribute('data-context', str_repeat('x', 128));
}
$styles = new AuthorStyleAnalysis((string) $dom->saveHTML(), $positional . '{color:red}', array(), $body);
$styles->installStyleRules(array(array('selectors' => array(array('selector' => $positional, 'parsed' => $parsed)))));
$identities = array();
foreach ($body->childNodes as $child) {
    $identities[$styles->contextIdentity($child)] = true;
}
$assert(512 === count($identities), 'A shared sibling digest must not merge selector positions');

echo "CSS work limits passed\n";
