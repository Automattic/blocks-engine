<?php
declare(strict_types=1);

/**
 * A text-component wrapper (`<div class="rt"><h2>…</h2></div>`, repeated
 * across a page) folds into its sole heading or paragraph when the box tree
 * proves every rule it restates leaves the child as rendered:
 *
 * - A `.rt > *` rule lost by the child gains a type-qualified arm
 *   (`.rt:where(p)`), which unfolded peer wrappers do not match.
 * - A rule a descendant gains under the fold declares only inherited
 *   keywords the descendant already uses; one that changes it refuses.
 * - `box-sizing` restates onto a child without padding or border.
 * - A declaration reading custom properties restates as the wrapper's used
 *   value unless the child declares one it reads.
 * - An inherited declaration the child declares with the same value, or
 *   whose used value already agrees between wrapper and child, restates;
 *   one the child's own value shadowed stays off the child.
 * - A wrapper margin outranking the child's zero margin moves onto it.
 * - A line height agrees only where every descendant shares the child's
 *   font size.
 * - The wrapper's contextual text paint lands on the child.
 * - The wrapper id moves onto a child without one, so rules the stylesheet
 *   binds to that id still reach the folded block.
 * - A paragraph that opens with a link keeps its text and link when its
 *   padded wrapper folds onto it.
 * - A rule reaching through a universal compound (`.rt > * > :first-child`)
 *   gains a type-qualified arm (`.rt:where(h2) > :first-child`) rather than
 *   one every unfolded peer wrapper's child matches.
 * - A `font` shorthand the child declares differently restates when the
 *   captured font longhands agree between wrapper and child.
 * - A colour a context rule gives the folded wrapper (`.faq .answer`) lands
 *   on the paragraph that takes its place as native text colour, though the
 *   wrapper is no typography-recipe group: the paragraph is the text leaf.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwftw_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-text-wrapper: {$message}\n");
        exit(1);
    }
}

$headingBox = array(108, 120, 800, 40);
$paragraphBox = array(108, 400, 800, 120);
$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main id="m"><p>Intro</p>'
    . '<div class="rt c1" data-blocks-engine-node-id="w1"><h2 data-blocks-engine-node-id="h">Title <span data-blocks-engine-node-id="s">x</span></h2></div>'
    . '<div class="rt c2" data-blocks-engine-node-id="w2"><p data-blocks-engine-node-id="p">Body</p></div>'
    . '<p>Outro</p></main></body></html>';
$text = array('pointer-events' => 'auto', 'line-height' => '24px', 'font-size' => '16px', 'margin-left' => '100px');
$nodes = array(
    'w1' => array('box' => $headingBox, 'styles' => $text + array('box-sizing' => 'border-box')),
    'h' => array('box' => $headingBox, 'styles' => array('margin-left' => '0px') + $text),
    's' => array('styles' => $text),
    'w2' => array('box' => $paragraphBox, 'styles' => $text + array('box-sizing' => 'border-box')),
    'p' => array('box' => $paragraphBox, 'styles' => array('margin-left' => '0px') + $text),
);
// The shape a site builder emits for its rich-text component.
$css = '.rt{pointer-events:none;box-sizing:border-box;mix-blend-mode:var(--blend,normal);display:var(--d,block);letter-spacing:.05em}'
    . '.rt>*{pointer-events:auto}'
    . '.rt p,.rt h2{margin:0;line-height:normal;font-size:16px}'
    . '#m .c1,#m .c2{margin-left:100px;font:16px/1.5 serif;pointer-events:auto}';
$compile = static function (string $css, array $nodes) use ($html): array {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    );
    $result = (new ArtifactCompiler())->compile(array('files' => $files))->toArray();
    $styles = '';
    array_walk_recursive($result, static function (mixed $value) use (&$styles): void {
        if (is_string($value) && str_contains($value, '.rt') && str_contains($value, '{')) $styles .= "\n" . $value;
    });
    return array('markup' => (string) $result['serialized_blocks'], 'styles' => $styles);
};
$headingFolded = static fn (string $markup): bool => 1 === preg_match('/<h2[^>]* class="[^"]*\brt\b[^"]*\bc1\b[^"]*"/', $markup) && ! str_contains($markup, 'wp-block-group rt c1');
$paragraphFolded = static fn (string $markup): bool => 1 === preg_match('/<p class="[^"]*\brt\b[^"]*\bc2\b[^"]*"[^>]*>Body/', $markup) && ! str_contains($markup, 'wp-block-group rt c2');

// 1. Both wrappers fold; the lost `.rt > *` rule gains type-qualified arms.
$folded = $compile($css, $nodes);
rwftw_assert($headingFolded($folded['markup']), 'the heading wrapper should fold: ' . $folded['markup']);
rwftw_assert($paragraphFolded($folded['markup']), 'the paragraph wrapper should fold: ' . $folded['markup']);
rwftw_assert(1 === preg_match('/\.rt>\*,[^{]*\.rt:where\(h2\)[^{]*\{pointer-events:auto\}/', $folded['styles']), 'the child rule should gain a type-qualified arm: ' . $folded['styles']);
rwftw_assert(1 !== preg_match('/(?:^|[,}])\s*\.rt\s*[,{][^}]*pointer-events:auto/', $folded['styles']), 'no arm may reach the unfolded peer wrappers: ' . $folded['styles']);

// 2. A rule the descendant gains must restate what it already uses, or it
// stays out of the heading.
$changed = $nodes;
$changed['s']['styles']['pointer-events'] = 'none';
$changedRun = $compile($css, $changed);
rwftw_assert($headingFolded($changedRun['markup']) && 1 === preg_match('/<h2[^>]* class="[^"]*\b(blocks-engine-attribute-[a-f0-9]+-\d+)\b/', $changedRun['markup'], $sparing)
    && 1 === preg_match('/\.rt:where\(:not\(\.' . preg_quote($sparing[1], '/') . '\)\)\s*>\s*\*[^{]*\{pointer-events:auto\}/', $changedRun['styles']), 'a gained rule that changes a descendant should stay out of the heading: ' . $changedRun['markup'] . $changedRun['styles']);
rwftw_assert($paragraphFolded($changedRun['markup']), 'the other wrapper should still fold: ' . $changedRun['markup']);

// 3. box-sizing moves only onto a child without padding or border.
$padded = $nodes;
$padded['p']['styles']['padding-top'] = '4px';
rwftw_assert(! $paragraphFolded($compile($css . '.rt p{padding-top:4px}', $padded)['markup']), 'box-sizing should not move onto a padded content-box child');

// 4. A custom property the child declares itself contests the resolved value.
rwftw_assert(! $paragraphFolded($compile($css . '.rt p{--d:flex}', $nodes)['markup']), 'a custom property the child redeclares should keep the wrapper');

// 5. An inherited longhand the wrapper sets differently from the child's
// own, which the child used, stays off the child: the wrapper rule spares
// it. One the child's own value did not decide keeps the wrapper.
$lineHeight = $nodes;
$lineHeight['p']['styles']['line-height'] = 'normal';
$sparedRun = $compile($css, $lineHeight);
rwftw_assert($paragraphFolded($sparedRun['markup']) && 1 === preg_match('/<p class="[^"]*\b(blocks-engine-attribute-[a-f0-9]+-\d+)\b[^"]*"[^>]*>Body/', $sparedRun['markup'], $spared)
    && 1 === preg_match('/\.c2:where\(:not\([^)]*\.' . preg_quote($spared[1], '/') . '\b[^{]*\{[^}]*line-height:1\.5/', $sparedRun['styles']), 'an inherited value the child shadowed should stay off the folded child: ' . $sparedRun['markup'] . $sparedRun['styles']);
$lineHeight['p']['styles']['line-height'] = '30px';
rwftw_assert(! $paragraphFolded($compile($css, $lineHeight)['markup']), 'an inherited value that would change the child should keep the wrapper');

// 6. A child margin that outranks the wrapper margin contests it.
rwftw_assert(! $paragraphFolded($compile($css . '#m .rt p{margin:0}', $nodes)['markup']), 'an outranking child margin should keep the wrapper');

// 7. A line height that agrees on the child may not on a descendant with its own font size.
$smallSpan = $nodes;
$smallSpan['s']['styles']['font-size'] = '12px';
rwftw_assert(! $headingFolded($compile($css . '.rt span{font-size:12px}', $smallSpan)['markup']), 'a descendant sized apart should keep the wrapper whose line height it inherits');

// 8. The contextual paint the wrapper group would have carried into colour
// and typography support lands on the folded child, unless the child varies
// it by state.
$paintCss = ':root{--ink:#123456;--type:16px/1.5 serif}' . str_replace('font:16px/1.5 serif;', 'font:var(--type);color:var(--ink);', $css);
$painted = $nodes;
foreach ($painted as $id => $node) $painted[$id]['styles'] += array('color' => 'rgb(18, 52, 86)', 'font-family' => 'serif');
$paintRun = $compile($paintCss, $painted)['markup'];
rwftw_assert($headingFolded($paintRun), 'the painted heading wrapper should fold: ' . $paintRun);
rwftw_assert(1 === preg_match('/<!-- wp:heading \{[^}]*"className":"rt c1(?: blocks-engine-attribute-[\w-]+)?","style":\{"color":\{"text":"#123456"\},"typography":\{"fontFamily":"serif"\}\}/', $paintRun), 'the folded heading should carry the wrapper paint: ' . $paintRun);
$hoverPaint = $compile($paintCss . '.rt h2:hover{color:#654321}', $painted)['markup'];
rwftw_assert($headingFolded($hoverPaint), 'a heading with a hover colour should still fold: ' . $hoverPaint);
rwftw_assert(1 === preg_match('/<!-- wp:heading \{[^}]*"className":"rt c1(?: blocks-engine-attribute-[\w-]+)?","style":\{"typography":\{"fontFamily":"serif"\}\}/', $hoverPaint), 'a colour the heading varies by state should stay in the stylesheet: ' . $hoverPaint);

// 9. A wrapper id no author selector names still moves onto a child with no
// id of its own: the stylesheet binds a rule whose attribute ancestry it
// cannot keep to its subject's id, and the folded heading is that subject.
$idHtml = str_replace(array('<main id="m">', '<div class="rt c1" '), array('<main id="m" data-k="v">', '<div id="w-one" class="rt c1" '), $html);
$idResult = (new ArtifactCompiler())->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => $idHtml),
    array('path' => 's.css', 'kind' => 'css', 'content' => $css . '[data-k] .c1{text-transform:uppercase}'),
    box_tree_fixture_sidecar('index.html', $idHtml, $nodes),
)))->toArray();
$idMarkup = (string) $idResult['serialized_blocks'];
$idStyles = '';
array_walk_recursive($idResult, static function (mixed $value) use (&$idStyles): void {
    if (is_string($value) && str_contains($value, 'uppercase')) $idStyles .= "\n" . $value;
});
rwftw_assert($headingFolded($idMarkup), 'the identified heading wrapper should fold: ' . $idMarkup);
rwftw_assert(str_contains($idStyles, ':where(#w-one)'), 'the attribute-ancestry rule should bind to the wrapper id: ' . $idStyles);
rwftw_assert(1 === preg_match('/<h2 id="w-one" class="[^"]*\brt c1\b/', $idMarkup), 'the folded heading should carry the id that rule targets: ' . $idMarkup);

// 10. A padded wrapper folds onto a paragraph that opens with a link; the
// paragraph keeps its link and text rather than saving empty.
$linkHtml = '<html><head><link rel="stylesheet" href="s.css"></head><body><main>'
    . '<div class="answer" data-blocks-engine-node-id="w"><p data-blocks-engine-node-id="p"><a href="/form" data-blocks-engine-node-id="a">Open the form</a> and tell us what you need.</p></div>'
    . '</main></body></html>';
$linkNodes = array(
    'w' => array('box' => array(100, 100, 780, 70), 'styles' => array('padding-top' => '2.4px', 'padding-right' => '4px', 'padding-bottom' => '15.2px', 'padding-left' => '4px')),
    'p' => array('box' => array(104, 102.4, 772, 52.4)),
    'a' => array('box' => array(104, 102.4, 200, 22), 'styles' => array('display' => 'inline')),
);
$linkMarkup = (string) (new ArtifactCompiler())->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => $linkHtml),
    array('path' => 's.css', 'kind' => 'css', 'content' => '.answer{padding:.15rem .25rem .95rem}'),
    box_tree_fixture_sidecar('index.html', $linkHtml, $linkNodes),
)))->toArray()['serialized_blocks'];
rwftw_assert(! str_contains($linkMarkup, 'wp-block-group answer'), 'the padded wrapper should fold onto its paragraph: ' . $linkMarkup);
rwftw_assert(1 === preg_match('#<p class="[^"]*\banswer\b[^"]*"><a href="/form">Open the form</a> and tell us what you need\.</p>#', $linkMarkup), 'the folded paragraph should keep its leading link and text: ' . $linkMarkup);

// 11. A rule reaching a descendant through a universal compound keeps
// reaching it through the folded child's type, not through the wrapper's
// bare compound that every peer wrapper's own first child also matches.
$deep = $compile($css . '.rt>*>:first-child{vertical-align:top}', $nodes);
rwftw_assert($headingFolded($deep['markup']), 'the heading wrapper should fold under a universal-compound rule: ' . $deep['markup']);
rwftw_assert($paragraphFolded($deep['markup']), 'the paragraph wrapper should still fold: ' . $deep['markup']);
rwftw_assert(1 === preg_match('/\.rt>\*>:first-child,[^{]*\.rt:where\(h2\):where\(\.blocks-engine-attribute-[\w-]+\)\s*>\s*:first-child[^{]*\{vertical-align:top\}/', $deep['styles']), 'the descendant rule should gain a type-qualified arm: ' . $deep['styles']);
rwftw_assert(1 !== preg_match('/(?:^|[,}])\s*\.rt\s*>\s*:first-child\s*[,{]/', $deep['styles']), 'no arm may reach the unfolded peer wrappers\' children: ' . $deep['styles']);

// 12. Wrapper and child both declare the `font` shorthand through custom
// properties, so it has no longhands to compare: the captured longhands
// decide whether the outcome agrees.
$fontCss = ':root{--wrapper-font:16px/24px serif;--child-font:16px/24px serif}' . str_replace('font:16px/1.5 serif', 'font:var(--wrapper-font)', $css) . '.rt p{font:var(--child-font)}';
$fontNodes = $nodes;
foreach (array('w2', 'p') as $id) $fontNodes[$id]['styles'] += array('font-family' => 'serif', 'font-weight' => '400', 'font-style' => 'normal');
rwftw_assert($paragraphFolded($compile($fontCss, $fontNodes)['markup']), 'a font shorthand whose captured longhands agree should fold');
$fontNodes['p']['styles']['font-weight'] = '700';
rwftw_assert(! $paragraphFolded($compile($fontCss, $fontNodes)['markup']), 'a font shorthand whose captured longhands differ should keep the wrapper');

// 13. A context rule colours the padded wrapper (`.faq .answer`), not the
// paragraph: once the wrapper folds, the paragraph inherits from nothing and
// must own that colour natively, or a colour set on the block around it never
// reaches the answer. A colour the wrapper varies by state stays in the rule.
$answerHtml = '<html><head><link rel="stylesheet" href="s.css"></head><body><main>'
    . '<details class="faq" data-blocks-engine-node-id="d"><summary>Question?</summary><div class="answer" data-blocks-engine-node-id="w"><p data-blocks-engine-node-id="p"><a href="/form" data-blocks-engine-node-id="a">Open the form</a> and tell us what you need.</p></div></details>'
    . '</main></body></html>';
$answerNodes = $linkNodes;
foreach ($answerNodes as $id => $node) $answerNodes[$id]['styles'] = ($node['styles'] ?? array()) + array('color' => 'rgb(72, 86, 74)');
$answerCss = ':root{--muted:#48564a}.faq .answer{color:var(--muted);padding:.15rem .25rem .95rem}';
$answerMarkup = static fn (string $css): string => (string) (new ArtifactCompiler())->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => $answerHtml),
    array('path' => 's.css', 'kind' => 'css', 'content' => $css),
    box_tree_fixture_sidecar('index.html', $answerHtml, $answerNodes),
)))->toArray()['serialized_blocks'];
$answer = $answerMarkup($answerCss);
rwftw_assert(! str_contains($answer, 'wp-block-group answer'), 'the coloured answer wrapper should fold onto its paragraph: ' . $answer);
rwftw_assert(1 === preg_match('/<!-- wp:paragraph \{[^}]*"className":"answer"[^}]*"style":\{"color":\{"text":"#48564a"\}/', $answer) && str_contains($answer, 'has-text-color'), 'the folded paragraph should own the colour its wrapper\'s context rule painted: ' . $answer);
$hoverAnswer = $answerMarkup($answerCss . '.faq .answer:hover{color:#654321}');
rwftw_assert(! str_contains($hoverAnswer, 'wp-block-group answer') && ! str_contains($hoverAnswer, '"text":"#48564a"'), 'a colour the wrapper varies by state should fold but stay in the stylesheet: ' . $hoverAnswer);

echo "restated-wrapper-fold-text-wrapper: ok\n";
