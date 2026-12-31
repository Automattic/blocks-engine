<?php
declare(strict_types=1);

/**
 * A plain section around one box folds into the box, which becomes the section.
 *
 * Builders lay a section's content out in a grid inside it. The section adds
 * no box of its own, so the grid's group takes its tag, id and classes. Rules
 * that name the box's or the section's tag, a grid whose tracks are
 * percentages of its own width, and a script-only focus target do not keep it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rws_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-section: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $css = '', string $tag = 'section', array $overrides = array(), string $attributes = 'tabindex="-1"'): string {
    $box = array(0, 100, 1000, 300);
    $nodes = array(
        'o' => array('box' => array(0, 0, 1000, 400)),
        't' => array('box' => array(0, 0, 1000, 100)),
        's' => array('box' => $box),
        'g' => array('box' => $box, 'styles' => array('display' => 'grid', 'grid-template-columns' => '500px 500px')),
        'a' => array('box' => array(0, 100, 500, 300)),
        'b' => array('box' => array(500, 100, 500, 300)),
    );
    foreach ($overrides as $id => $override) $nodes[$id] = array_replace_recursive($nodes[$id], $override);
    $html = '<!doctype html><html><head><style>.mesh{display:grid;grid-template-columns:50% 50%}p{margin:0}' . $css . '</style></head><body>'
        . '<main data-blocks-engine-node-id="o"><div class="intro" data-blocks-engine-node-id="t"><p>Intro</p><p>Again</p></div>'
        . "<{$tag} id=\"offer\" class=\"band\" {$attributes} data-blocks-engine-node-id=\"s\"><div class=\"mesh\" data-blocks-engine-node-id=\"g\"><p data-blocks-engine-node-id=\"a\">One</p><p data-blocks-engine-node-id=\"b\">Two</p></div></{$tag}></main></body></html>";
    return (string) (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), box_tree_fixture_sidecar('index.html', $html, $nodes))))->toArray()['serialized_blocks'];
};
$folded = static fn (string $blocks, string $tag = 'section'): bool => 1 === preg_match('~<' . $tag . ' id="offer" class="(?=[^"]*\bband\b)(?=[^"]*\bmesh\b)[^"]*"~', $blocks) && 1 === substr_count($blocks, 'mesh') / 2;

rws_assert($folded($compile()), 'the grid should become the section: ' . $compile());
rws_assert($folded($compile('', 'article'), 'article'), 'an article folds alike: ' . $compile('', 'article'));
rws_assert($folded($compile('section{letter-spacing:1px}div{gap:0}')), 'rules on either tag still reach the box: ' . $compile('section{letter-spacing:1px}div{gap:0}'));

$cases = array(
    'the grid is narrower than the section' => $compile('.band{background:#eee}.mesh{width:800px}', 'section', array('g' => array('box' => array(0, 100, 800, 300)), 's' => array('styles' => array('background-color' => 'rgb(238, 238, 238)')))),
    'a rule reads the box inside the section' => $compile('.band>div{gap:0}'),
    'the section is a tab stop' => $compile('', 'section', array(), 'tabindex="0"'),
    'the section is named' => $compile('', 'section', array(), 'aria-label="Offer"'),
);
foreach ($cases as $case => $blocks) rws_assert(! $folded($blocks), $case . ': the section should be kept: ' . $blocks);

echo "restated-wrapper-fold-section: ok\n";
