<?php
declare(strict_types=1);

/**
 * #8159 (Stage A part 2 of #8103): author selectors compile to per-element
 * engine classes from the box-tree sidecar's `rule_matches` table.
 *
 * - Without a table (or with a malformed one) inputs are returned unchanged.
 * - A matched selector becomes one class keyed by its matched selector, on
 *   exactly the matched elements unioned across viewports; its specificity
 *   is restated by repeating the class and `:not()` weight (ADR 0007), and the
 *   stripped subject state and pseudo-element are re-appended.
 * - These keep their authored text: `unmatched_reason`, unreadable sheets,
 *   nested rules, rules inside `@scope`, ancestor state, classes or
 *   attributes scripts write, matches outside `<body>`, empty matches,
 *   viewport-dependent matches and matches an unidentified element shares.
 * - #8207: classes the capture's entrance replay or runtime state toggles, and
 *   matches on images, buttons or RichText format tags (whose block carries
 *   the class on another box), keep their authored text too; the other
 *   elements such a selector matched still receive its class.
 * - Through the transformer, the class lands on the converted element and the
 *   rule keeps its `@media` nesting.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;

function rmc_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "rule-match-selector-compilation: {$message}\n");
        exit(1);
    }
}

/**
 * @param list<string> $ids
 * @param list<array{0: string, 1: list<array<string, mixed>>, 2: array<string, list<list<string>>|null>, 3?: list<string>, 4?: list<int>}> $rules selector, selectors, matches per viewport, conditions, path
 * @param list<array<string, mixed>> $sheets
 * @return array<string, mixed>
 */
function rmc_tree(array $ids, array $rules, array $sheets = array(array('owner' => 'n1', 'inline' => 0))): array
{
    $nodes = array();
    foreach ($ids as $id) $nodes[$id] = array('children' => array(), 'viewports' => array('desktop' => array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array()), 'mobile' => array('border_box' => array('x' => 0, 'y' => 0, 'width' => 10, 'height' => 10), 'used_styles' => array())));
    $table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => $sheets, 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
    foreach ($rules as $index => $rule) {
        $conditions = $rule[3] ?? array();
        $table['rules'][] = array('sheet' => 0, 'path' => $rule[4] ?? array_merge(array_fill(0, count($conditions), 0), array($index)), 'selector' => $rule[0], 'selectors' => $rule[1]) + (array() === $conditions ? array() : array('conditions' => $conditions));
        foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array_key_exists($viewport, $rule[2]) ? $rule[2][$viewport] : $rule[2]['desktop'];
    }
    return array('schema' => BoxTree::SCHEMA, 'source_path' => 'index.html', 'viewports' => array('desktop' => array('width' => 1440, 'height' => 900), 'mobile' => array('width' => 390, 'height' => 844)), 'nodes' => $nodes, 'rule_matches' => $table);
}

/** @param array<string, mixed> $tree @return array{0: string, 1: array<string, list<string>>} */
function rmc_compile(string $html, array $tree, array $options = array()): array
{
    [$compiled, , $classes] = RuleMatchSelectorCompilation::apply($html, array('box_tree' => $tree) + $options);
    preg_match('@<style[^>]*>(.*?)</style>@s', $compiled, $style);
    return array($style[1] ?? '', $classes);
}

$html = '<!doctype html><html data-blocks-engine-node-id="n0"><head><style data-blocks-engine-node-id="n1">%s</style></head><body data-blocks-engine-node-id="n2"><main class="a" data-blocks-engine-node-id="n3"><p class="b" data-blocks-engine-node-id="n4">One</p><p class="b" data-blocks-engine-node-id="n5">Two</p></main></body></html>';
$ids = array('n0', 'n1', 'n2', 'n3', 'n4', 'n5');
$css = '.a .b{color:red}.a > .b:hover{color:blue}.a .b::before{content:"x"}main p+p{margin:0}#x p,.a{padding:0}';
$source = sprintf($html, $css);

// No table, a foreign schema or a malformed table: unchanged inputs.
$options = array('box_tree' => array('schema' => BoxTree::SCHEMA, 'nodes' => array(), 'viewports' => array()), 'static_css' => $css);
rmc_assert(array($source, $options, array()) === RuleMatchSelectorCompilation::apply($source, $options), 'a sidecar without a table changes nothing');
$broken = rmc_tree($ids, array(array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5'))))));
$broken['rule_matches']['viewports']['mobile'] = array();
rmc_assert(null === BoxTree::ruleMatches($broken), 'a viewport list of the wrong length reads as no table');
rmc_assert(array($source, array('box_tree' => $broken), array()) === RuleMatchSelectorCompilation::apply($source, array('box_tree' => $broken)), 'a malformed table changes nothing');

$tree = rmc_tree($ids, array(
    array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5')))),
    array('.a > .b:hover', array(array('text' => '.a > .b:hover', 'matched_as' => '.a > .b', 'state' => array('hover'))), array('desktop' => array(array('n4', 'n5')))),
    array('.a .b::before', array(array('text' => '.a .b::before', 'matched_as' => '.a .b', 'pseudo_element' => 'before')), array('desktop' => array(array('n4', 'n5')))),
    // Union across viewports: n5 is unobserved at mobile.
    array('main p + p', array(array('text' => 'main p + p')), array('desktop' => array(array('n5')), 'mobile' => null)),
    array('#x p, .a', array(array('text' => '#x p'), array('text' => '.a')), array('desktop' => array(array(), array('n3')))),
));
[$compiled, $classes] = rmc_compile($source, $tree);
$class = static fn (string $matched): string => RuleMatchSelectorCompilation::CLASS_PREFIX . substr(hash('sha256', $matched), 0, 10);
$descendant = $class('.a .b');
$child = $class('.a>.b');
$sibling = $class('main p+p');
rmc_assert(str_contains($compiled, ".{$descendant}.{$descendant}{color:red}"), 'a descendant rule compiles to its class, repeated for its two-class weight: ' . $compiled);
rmc_assert(str_contains($compiled, ".{$child}.{$child}:hover{color:blue}"), 'subject state is re-appended: ' . $compiled);
rmc_assert(str_contains($compiled, ".{$descendant}.{$descendant}::before{content:\"x\"}"), 'a pseudo-element rule shares its originating selector\'s class: ' . $compiled);
rmc_assert(str_contains($compiled, ":where(.{$sibling}):not({$sibling}):not({$sibling}):not({$sibling}){margin:0}"), 'a type-only selector restates type weight without class weight: ' . $compiled);
rmc_assert(str_contains($compiled, '#x p,.' . $class('.a') . '{padding:0}'), 'an unmatched selector keeps its text beside a compiled one: ' . $compiled);
rmc_assert(array($descendant, $child) === array_slice($classes['n4'], 0, 2) && in_array($sibling, $classes['n5'], true) && ! in_array($sibling, $classes['n4'] ?? array(), true), 'each class lands on exactly its matched elements');
rmc_assert(! isset($classes['n0']) && ! isset($classes['n2']), 'no class lands outside <body>');
foreach (array('.a .b' => ".{$descendant}.{$descendant}", 'main p + p' => ":where(.{$sibling}):not({$sibling}):not({$sibling}):not({$sibling})", '#x .a p' => ".{$descendant}:not(#{$descendant}):not({$descendant})") as $authored => $restated) {
    rmc_assert(CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($authored)) === CssSelectorMatcher::specificityCounts(CssSelectorMatcher::parse($restated)), "{$restated} keeps the weight of {$authored}");
}

// Native terms replace both the byline wrapper and its links at render time.
$chip = '.byline.post-labels a';
$chipSource = str_replace('<p class="b" data-blocks-engine-node-id="n4">One</p>', '<span class="byline post-labels" data-blocks-engine-node-id="n6"><a rel="tag" href="/tag/one/" data-blocks-engine-node-id="n4">One</a></span>', $html);
$chipCss = '.byline{line-height:24px}' . $chip . '{display:inline-block;border:1px solid;padding:3px 8px}';
[$compiled] = rmc_compile(sprintf($chipSource, $chipCss), rmc_tree(array_merge($ids, array('n6')), array(
    array('.byline', array(array('text' => '.byline')), array('desktop' => array(array('n6')))),
    array($chip, array(array('text' => $chip)), array('desktop' => array(array('n4')))),
)));
rmc_assert($chipCss === $compiled, 'the chip and line-height rules keep selectors that match native term output');

// Selectors the table cannot vouch for keep their authored text.
$kept = array(
    'unmatched_reason' => array('.a .b', array(array('text' => '.a .b', 'unmatched_reason' => 'time-budget')), array('desktop' => array(array()))),
    'ancestor state' => array('.a:hover .b', array(array('text' => '.a:hover .b')), array('desktop' => array(array('n4')))),
    'non-structural state' => array('.a .b:target', array(array('text' => '.a .b:target')), array('desktop' => array(array('n4')))),
    'root match' => array(':root', array(array('text' => ':root')), array('desktop' => array(array('n0')))),
    'body match' => array('body', array(array('text' => 'body')), array('desktop' => array(array('n2')))),
    'empty match' => array('.a .c', array(array('text' => '.a .c')), array('desktop' => array(array()))),
    'viewport-dependent match' => array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5')), 'mobile' => array(array('n4')))),
    'nested rule' => array('.a .b', array(array('text' => '.a .b', 'matched_as' => ':is(.x) .a .b')), array('desktop' => array(array('n4'))), array(), array(0, 0)),
);
foreach ($kept as $reason => $rule) {
    [$compiled] = rmc_compile(sprintf($html, $rule[0] . '{color:red}'), rmc_tree($ids, array($rule)));
    rmc_assert($rule[0] . '{color:red}' === $compiled, "{$reason} keeps the authored selector: {$compiled}");
}
$unreadable = rmc_tree($ids, array($kept['ancestor state']), array(array('owner' => 'n1', 'href' => 'https://cdn.example/x.css', 'unreadable' => 'cross-origin')));
rmc_assert(null !== BoxTree::ruleMatches($unreadable), 'an unreadable sheet is part of a readable table');

$matched = array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5'))));
[$compiled] = rmc_compile(sprintf($html, '@scope (.a){.a .b{color:red}}@media (width>1px){.a .b{color:red}}'), rmc_tree($ids, array($matched)));
rmc_assert(str_starts_with($compiled, '@scope (.a){.a .b{color:red}}@media (width>1px){.' . $descendant), 'a rule inside @scope keeps its text; one inside @media compiles: ' . $compiled);
[$compiled] = rmc_compile(sprintf($html, '.a .b{color:red}') . '<script>document.querySelector("main").classList.toggle("a", open)</script>', rmc_tree($ids, array($matched)));
rmc_assert('.a .b{color:red}' === $compiled, 'a class the runtime toggles keeps the selector: ' . $compiled);
[$compiled] = rmc_compile(sprintf($html, '.a .b{color:red}'), rmc_tree($ids, array($matched)), array('runtime_projection_script_assets' => array(array('path' => 'app.js', 'content' => 'el.classList.add(name)'))));
rmc_assert('.a .b{color:red}' === $compiled, 'a class write the runtime names by variable keeps every class selector: ' . $compiled);
[$compiled] = rmc_compile(str_replace('<p class="b" data-blocks-engine-node-id="n5">', '<p class="b">', sprintf($html, '.a .b{color:red}')), rmc_tree($ids, array(array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4')))))));
rmc_assert('.a .b{color:red}' === $compiled, 'a selector an unidentified element matches keeps its text: ' . $compiled);
// #8207 entrance motion: the capture's viewport-entrance runtime toggles
// `is-visible`, so the trigger rule keeps its selector while the resting rule
// compiles; a script-added runtime state class keeps its selector too.
$entrance = htmlspecialchars((string) json_encode(array('attributes' => array('class' => array('before' => 'reveal', 'after' => 'reveal is-visible')), 'rootMargin' => '0px', 'threshold' => array(0.15), 'repeat' => false)), ENT_QUOTES);
$page = '<!doctype html><html data-blocks-engine-node-id="n0"><head><style data-blocks-engine-node-id="n1">%s</style></head><body data-blocks-engine-node-id="n2"><main class="a" data-blocks-engine-node-id="n3"><p class="reveal is-visible" data-blocks-engine-capture-viewport-entrance="' . $entrance . '" data-blocks-engine-node-id="n4">One</p><p class="b open" data-blocks-engine-capture-runtime-state-classes="open" data-blocks-engine-node-id="n5">Two</p></main></body></html>';
$css = '.reveal{opacity:0;transition:opacity 1s}.reveal.is-visible{opacity:1}.b.open{color:red}';
[$compiled, $classes] = rmc_compile(sprintf($page, $css), rmc_tree($ids, array(
    array('.reveal', array(array('text' => '.reveal')), array('desktop' => array(array('n4')))),
    array('.reveal.is-visible', array(array('text' => '.reveal.is-visible')), array('desktop' => array(array('n4')))),
    array('.b.open', array(array('text' => '.b.open')), array('desktop' => array(array('n5')))),
)));
rmc_assert(str_starts_with($compiled, '.' . $class('.reveal') . '{opacity:0;transition:opacity 1s}.reveal.is-visible{opacity:1}.b.open{color:red}'), 'a class the entrance replay or a runtime script toggles keeps the trigger selector: ' . $compiled);

// An attribute-tested start pose keeps its text with the pose a runtime class
// completes: the editor has the classes but not the attribute, so a compiled
// start alone would hide the text there.
$pose = '[data-reveal^="fade"]{opacity:0}[data-reveal^="fade"].is-visible{opacity:1}[data-reveal="fade-in"]{color:red}';
$posePage = str_replace('class="reveal is-visible"', 'class="reveal is-visible" data-reveal="fade-in"', $page);
[$compiled] = rmc_compile(sprintf($posePage, $pose), rmc_tree($ids, array(
    array('[data-reveal^="fade"]', array(array('text' => '[data-reveal^="fade"]')), array('desktop' => array(array('n4')))),
    array('[data-reveal^="fade"].is-visible', array(array('text' => '[data-reveal^="fade"].is-visible')), array('desktop' => array(array('n4')))),
    array('[data-reveal="fade-in"]', array(array('text' => '[data-reveal="fade-in"]')), array('desktop' => array(array('n4')))),
)));
rmc_assert('[data-reveal^="fade"]{opacity:0}[data-reveal^="fade"].is-visible{opacity:1}.' . $class('[data-reveal="fade-in"]') . '{color:red}' === $compiled, 'an attribute-tested start pose keeps its text beside the pose a runtime class completes: ' . $compiled);
rmc_assert(array($class('.reveal')) === ($classes['n4'] ?? null) && ! isset($classes['n5']), 'only the resting rule\'s class lands on the entrance element');

// #8207 typography: RichText strips a format tag's class onto a carrier
// inside the kept tag, where `bolder` and `0.875em` would compound, so rules
// matching `<strong>` or `<small>` keep their selectors and the bare tag.
$page = '<!doctype html><html data-blocks-engine-node-id="n0"><head><style data-blocks-engine-node-id="n1">%s</style></head><body data-blocks-engine-node-id="n2"><p class="address" data-blocks-engine-node-id="n3"><strong data-blocks-engine-node-id="n4">Street</strong> <small data-blocks-engine-node-id="n5">Call</small></p></body></html>';
$css = 'b,strong{font-weight:bolder}small{font-size:.875em}.address strong{font-size:1.2rem}.address{font-weight:700}';
[$compiled, $classes] = rmc_compile(sprintf($page, $css), rmc_tree($ids, array(
    array('b, strong', array(array('text' => 'b'), array('text' => 'strong')), array('desktop' => array(array(), array('n4')))),
    array('small', array(array('text' => 'small')), array('desktop' => array(array('n5')))),
    array('.address strong', array(array('text' => '.address strong')), array('desktop' => array(array('n4')))),
    array('.address', array(array('text' => '.address')), array('desktop' => array(array('n3')))),
)));
rmc_assert(str_starts_with($compiled, 'b,strong{font-weight:bolder}small{font-size:.875em}.address strong{font-size:1.2rem}.' . $class('.address') . '{'), 'rules matching format tags keep their selectors: ' . $compiled);
rmc_assert(array('n3') === array_keys($classes), 'no class lands on a format tag');

// #8207 desktop group: an image block carries its class on the figure and a
// button block on its wrapper, so rules matching `<img>` or `<button>` keep
// their selectors and keep styling the element itself.
$page = '<!doctype html><html data-blocks-engine-node-id="n0"><head><style data-blocks-engine-node-id="n1">%s</style></head><body data-blocks-engine-node-id="n2"><nav class="a" data-blocks-engine-node-id="n3"><img src="logo.svg" alt="" data-blocks-engine-node-id="n4"><button class="b" type="button" data-blocks-engine-node-id="n5">Menu</button></nav></body></html>';
$css = 'img,svg{vertical-align:middle}.a img{height:2rem}.a .b{padding:0}nav.a{display:flex}';
[$compiled, $classes] = rmc_compile(sprintf($page, $css), rmc_tree($ids, array(
    array('img, svg', array(array('text' => 'img'), array('text' => 'svg')), array('desktop' => array(array('n4'), array()))),
    array('.a img', array(array('text' => '.a img')), array('desktop' => array(array('n4')))),
    array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n5')))),
    array('nav.a', array(array('text' => 'nav.a')), array('desktop' => array(array('n3')))),
)));
rmc_assert(str_starts_with($compiled, 'img,svg{vertical-align:middle}.a img{height:2rem}.a .b{padding:0}.' . $class('nav.a') . ':not(' . $class('nav.a') . '){'), 'rules matching images or buttons keep their selectors: ' . $compiled);
rmc_assert(array('n3') === array_keys($classes), 'no class lands on an image or a button');

// #8207 shared chrome: a utility class matched by the navigation list and, on
// this route only, by an image still puts its class on the list, as on a
// route without the image, so repeated chrome lowers identically on every
// route. The image gets no class and keeps the authored selector.
$page = '<!doctype html><html data-blocks-engine-node-id="n0"><head><style data-blocks-engine-node-id="n1">%s</style></head><body data-blocks-engine-node-id="n2"><ul class="nav mx-auto" data-blocks-engine-node-id="n3"><li data-blocks-engine-node-id="n4">Home</li></ul>%s</body></html>';
$css = '.mx-auto{margin-left:auto}';
$withImage = rmc_compile(sprintf($page, $css, '<img class="mx-auto" src="a.jpg" alt="" data-blocks-engine-node-id="n5">'), rmc_tree($ids, array(
    array('.mx-auto', array(array('text' => '.mx-auto')), array('desktop' => array(array('n3', 'n5')))),
)));
$withoutImage = rmc_compile(sprintf($page, $css, ''), rmc_tree($ids, array(
    array('.mx-auto', array(array('text' => '.mx-auto')), array('desktop' => array(array('n3')))),
)));
// #5297 / loop e0097a4a7dd7: the authored class-only compound already names
// the list at the class's weight, so no compiled arm repeats it. Each
// repeated arm was projected again for every block role, which made
// compiled utilities the largest share of a route stylesheet.
rmc_assert(str_starts_with($withImage[0], '.mx-auto{margin-left:auto}'), 'a class-only selector that also matched an image keeps its authored text alone: ' . $withImage[0]);
rmc_assert(str_starts_with($withoutImage[0], '.' . $class('.mx-auto') . '{margin-left:auto}'), 'without the image the selector compiles alone: ' . $withoutImage[0]);
rmc_assert(array('n3' => array($class('.mx-auto'))) === $withImage[1] && $withImage[1] === $withoutImage[1], 'the list carries the same class on both routes and the image none');
// A selector the authored text cannot restate by classes alone keeps the
// compiled arm beside it: the attribute test is not what the class tests.
$attribute = rmc_compile(sprintf($page, '[class~=mx-auto]{margin-left:auto}', '<img class="mx-auto" src="a.jpg" alt="" data-blocks-engine-node-id="n5">'), rmc_tree($ids, array(
    array('[class~=mx-auto]', array(array('text' => '[class~=mx-auto]')), array('desktop' => array(array('n3', 'n5')))),
)));
rmc_assert(1 === preg_match('/^\[class~=mx-auto\],\.' . RuleMatchSelectorCompilation::CLASS_PREFIX . '[0-9a-f]{10}\{margin-left:auto\}/', $attribute[0]), 'a non-class selector that also matched an image keeps the compiled arm: ' . $attribute[0]);

rmc_assert(RuleMatchSelectorCompilation::canonical('*.a  >  .b:nth-child( odd ) , a[href=x]:before') === RuleMatchSelectorCompilation::canonical('.a > .b:nth-child(2n+1), a[href="x"]::before'), 'author and browser spellings agree');

// Through the transformer: the converted element carries the class.
$page = sprintf($html, '@media (max-width:600px){.a .b{color:red}}');
$tree = rmc_tree($ids, array(array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5'))), array('@media (max-width: 600px)'))));
$result = (new HtmlTransformer())->transform($page, array('box_tree' => $tree))->toArray();
$emitted = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets']));
rmc_assert(2 === substr_count($result['serialized_blocks'], 'class="b ' . $descendant . '"'), 'both matched paragraphs carry the class: ' . $result['serialized_blocks']);
rmc_assert(str_contains($emitted, '@media (max-width:600px){.' . $descendant . '.' . $descendant) && ! str_contains($emitted, '.a .b'), 'the emitted rule keeps its @media nesting: ' . $emitted);
rmc_assert(! str_contains($result['serialized_blocks'], BoxTree::NODE_ATTRIBUTE), 'the node-id carrier is not emitted');

// A comment before an at-rule is not part of its condition: the block's
// rules compile like those of an uncommented block. Left authored, the
// commented 1024px rule would keep naming `.a .b` while the 600px rule names
// the class, and shared chrome lifts the authored hook into a stylesheet
// enqueued after the route's, reordering the breakpoints.
$page = sprintf($html, '.a .b{color:red}/* ===== RESPONSIVE ===== */ @media (max-width:1024px){.a .b{color:green}}@media (max-width:600px){.a .b{color:blue}}');
$tree = rmc_tree($ids, array(
    array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5')))),
    array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5'))), array('@media (max-width: 1024px)'), array(1, 0)),
    array('.a .b', array(array('text' => '.a .b')), array('desktop' => array(array('n4', 'n5'))), array('@media (max-width: 600px)'), array(2, 0)),
));
$result = (new HtmlTransformer())->transform($page, array('box_tree' => $tree))->toArray();
$emitted = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $result['assets']));
$tablet = strpos($emitted, '@media (max-width:1024px){.' . $descendant . '.' . $descendant . '{color:green}');
$phone = strpos($emitted, '@media (max-width:600px){.' . $descendant . '.' . $descendant . '{color:blue}');
rmc_assert(false !== $tablet && false !== $phone && $tablet < $phone && ! str_contains($emitted, '.a .b'), 'a commented @media block compiles and keeps its source order: ' . $emitted);

echo "rule-match-selector-compilation: ok\n";
