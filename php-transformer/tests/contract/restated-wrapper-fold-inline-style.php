<?php
declare(strict_types=1);

/**
 * A restated wrapper fold proves a wrapper's ordinary inline style, inherited
 * language and style containment like the declarations of its rules:
 *
 * - The inline style folds with the wrapper when each declaration lands on
 *   the child without changing what renders. It is the strongest rule the
 *   wrapper has, so a child value it would beat keeps the wrapper.
 * - Percentages, containing blocks, stacking, opacity, transforms and
 *   inherited values must come out as they were; each case that would
 *   change one keeps the wrapper.
 * - A `lang` that restates the inherited language is dropped, unless a
 *   selector reads the attribute.
 * - `contain: style` moves unless a counter the child changes would reach
 *   past the wrapper.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
// The child has a rule of its own that names the wrapper, so no other
// coalescing path takes the wrapper first.
$box = array(8, 120, 1424, 200);
$compile = static function (string $wrapperAttributes, string $css, array $wrapper = array(), array $child = array(), string $after = '', string $childAttributes = '', string $tag = 'div', string $inner = '') use ($box): array {
    $inner = '' !== $inner ? $inner : '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>';
    $html = '<html lang="en"><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header>'
        . '<main data-blocks-engine-node-id="m"><p>Intro</p><section class="host" data-blocks-engine-node-id="h">'
        . '<div class="col" ' . $wrapperAttributes . ' data-blocks-engine-node-id="w"><' . $tag . ' class="inner" ' . $childAttributes . ' data-blocks-engine-node-id="c">'
        . $inner . '</' . $tag . '></div>' . $after . '</section><p>Outro</p></main></body></html>';
    $nodes = array('m' => array('box' => $box), 'h' => array('box' => $box), 'w' => array('box' => $box, 'styles' => $wrapper), 'c' => array('box' => $box, 'styles' => $child), 'p1' => array(), 'p2' => array());
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.col .inner{padding:1px}.inner{color:navy}' . $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray();
    return array((string) $result['serialized_blocks'], (string) json_encode($result, JSON_UNESCAPED_SLASHES));
};
$folded = static fn (string $markup): bool => 1 === preg_match('/<(?:div|section|p|ul|ol)[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup);
$expect = static function (string $case, bool $fold, array $compiled, string $css = '') use (&$failures, $folded): void {
    if ($folded($compiled[0]) !== $fold) $failures[] = $case . ': expected the wrapper to be ' . ($fold ? 'folded' : 'kept') . "\n    " . substr((string) strstr($compiled[0], 'col'), 0, 300);
    elseif ('' !== $css && 1 !== preg_match($css, $compiled[1])) $failures[] = $case . ': the folded child lost the declaration ' . $css;
};

// What folds, and that the declaration survives.
$expect('inherited text', true, $compile('style="text-transform:uppercase"', '', array('text-transform' => 'uppercase'), array('text-transform' => 'uppercase')), '/text-transform:\s*uppercase/');
$expect('writing mode', true, $compile('style="writing-mode:horizontal-tb"', ''));
$expect('full size', true, $compile('style="width:100%;height:100%"', ''), '/width:\s*100%/');
$expect('restated language', true, $compile('lang="en"', ''));
$expect('vendor-prefixed inherited property', true, $compile('', '.col{-webkit-text-size-adjust:none;-webkit-tap-highlight-color:transparent}'));
$expect('style containment', true, $compile('', '.col{contain:style}'));
$expect('style containment, counter reset with nothing after it', true, $compile('', '.col{contain:style}.inner{counter-reset:step}'));

// Percentages and containing blocks.
$expect('percentage of a narrowed wrapper', false, $compile('style="width:50%"', '.inner{width:50%}', array('width' => '712px'), array('width' => '356px')));
$expect('containing block of a positioned descendant', false, $compile('style="position:relative"', '.inner{position:static}.inner p{position:absolute;top:0}', array('position' => 'relative')));
// Stacking, opacity and transforms.
$expect('stacking', true, $compile('style="position:relative;z-index:2"', '', array('position' => 'relative', 'z-index' => '2')), '/z-index:\s*2/');
$expect('stacking around another order', false, $compile('style="position:relative;z-index:2"', '.inner{position:relative;z-index:1}', array('position' => 'relative', 'z-index' => '2'), array('position' => 'relative', 'z-index' => '1')));
$expect('opacity composing with the child', false, $compile('style="opacity:.5"', '.inner{opacity:.5}', array('opacity' => '0.5'), array('opacity' => '0.5')));
$expect('transform composing with the child', false, $compile('style="transform:scale(.5)"', '.inner{transform:scale(.5)}', array('transform' => 'matrix(0.5, 0, 0, 0.5, 0, 0)'), array('transform' => 'matrix(0.5, 0, 0, 0.5, 0, 0)')));
// Inheritance: the inline style would beat the child's own value.
$expect('child color', false, $compile('style="color:rgb(255, 0, 0)"', '', array('color' => 'rgb(255, 0, 0)'), array('color' => 'navy')));
$expect('child inline color', false, $compile('style="color:rgb(255, 0, 0)"', '', array('color' => 'rgb(255, 0, 0)'), array('color' => 'rgb(0, 128, 0)'), '', 'style="color:rgb(0, 128, 0)"'));
$expect('relative font size of the child', false, $compile('style="font-size:20px"', '.inner{font-size:2em}', array('font-size' => '20px'), array('font-size' => '40px')));
// Values that cannot be read as they land.
$expect('custom property beside a declaration', false, $compile('style="--tone:red;text-transform:uppercase"', ''));
$expect('important inline declaration', false, $compile('style="text-transform:uppercase!important"', ''));
// Language.
$expect('different language', false, $compile('lang="fr"', ''));
$expect('language read by a selector', false, $compile('lang="en"', '.col[lang="en"] p{color:red}'));
// Counters leaving the containment.
$expect('counter increment', false, $compile('', '.col{contain:style}.inner{counter-increment:step}'));
$expect('counter reset reaching a sibling', false, $compile('', '.col{contain:style}.inner{counter-reset:step}', array(), array(), '<p>Later</p>'));
$expect('counter reset reaching a generated box', false, $compile('', '.col{contain:style}.inner{counter-reset:step}.host::after{content:counter(step)}'));
$expect('list resetting the implicit counter before a sibling', false, $compile('', '.col{contain:style}', array(), array(), '<p>Later</p>', '', 'ol', '<li>One</li><li>Two</li>'));
$expect('layout containment', false, $compile('', '.col{contain:layout}'));

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-inline-style:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-inline-style: ok\n";
