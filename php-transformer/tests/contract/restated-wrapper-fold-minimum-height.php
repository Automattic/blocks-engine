<?php
declare(strict_types=1);

/**
 * A text box with a minimum height above its text folds into the text: the
 * text paints nothing and starts at the top of the box, so with the minimum
 * height of its own it ends where the box ended. Room a height or the text's
 * place leaves, paint that would grow with the text, at any width, and a size
 * of the text's own keep the box. So does content laid out in the height of
 * the box it is in, which would spread over the room: the rows of a grid.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$folds = static function (string $css, array $wrapper = array(), array $child = array(), array $box = array(20, 120, 400, 40), string $words = ''): bool {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="note" id="note-1" data-blocks-engine-node-id="w">' . ('' === $words ? '<p class="words" data-blocks-engine-node-id="c">Fresh bread daily</p>' : $words) . '</div>'
        . '<p>Outro</p></main></body></html>';
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'p{margin:0}#note-1{' . ('' === $words ? 'position:relative;left:12px;' : '') . 'width:400px}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(8, 80, 1424, 400)),
            'w' => array('box' => array(20, 120, 400, 110), 'styles' => $wrapper + ('' === $words ? array('position' => 'relative', 'left' => '12px', 'right' => '-12px') : array()) + array('width' => '400px', 'height' => '110px', 'min-height' => '110px')),
            'c' => array('box' => $box, 'styles' => $child + array('width' => '400px', 'height' => '40px', 'min-height' => '0px')),
            'r' => array('box' => $box, 'styles' => array('width' => '400px', 'height' => '40px', 'display' => 'grid')),
        )),
    )))->toArray()['serialized_blocks'];
    return 1 === preg_match('/<(?:p|div)[^>]*class="(?=[^"]*\bnote\b)(?=[^"]*\bwords\b)/', $markup);
};

$failures = array();
if (! $folds('.note{min-height:110px}')) $failures[] = 'a box only its minimum height makes taller stays around its text';
if (! $folds('.note{min-height:var(--least)}#note-1{--least:110px}')) $failures[] = 'a minimum height from a variable keeps the box';
if ($folds('.note{height:110px}', array('min-height' => '0px'))) $failures[] = 'a box of a fixed height lost its room below the text';
if ($folds('.note{min-height:110px}', array(), array(), array(20, 155, 400, 40))) $failures[] = 'text that is not at the top of its box moved up';
if ($folds('.note{min-height:110px}.words{background:#fc0}', array(), array('background-color' => 'rgb(255, 204, 0)'))) $failures[] = 'the paint of the text grew with the box';
if ($folds('.note{min-height:110px}@media(max-width:300px){.words{background:#fc0}}')) $failures[] = 'paint at a width not captured grew with the box';
if ($folds('.note{min-height:110px}@media(max-width:300px){.words{height:30px}}')) $failures[] = 'a height of the text at a width not captured replaced the minimum height';
if ($folds('.note{min-height:110px}.words:hover{background:#fc0}')) $failures[] = 'paint under the pointer grew with the box';
if ($folds('.note{min-height:110px}@media(max-width:300px){.words{display:grid}}')) $failures[] = 'text laid out as a grid at a width not captured lost the box';
if ($folds('.note{min-height:110px}@media(max-width:300px){.words{align-content:end}}')) $failures[] = 'text placed at the bottom at a width not captured moved down';
$rows = '<div class="words" data-blocks-engine-node-id="c"><div class="rows" data-blocks-engine-node-id="r"><p>Bread</p><p>Cakes</p></div></div>';
if ($folds('.note{min-height:110px}.rows{display:grid}', array(), array(), array(20, 120, 400, 40), $rows)) $failures[] = 'the rows of a grid in the box spread over its room';
if (! $folds('.note{min-height:110px}', array(), array(), array(20, 120, 400, 40), '<div class="words" data-blocks-engine-node-id="c"><p>Bread</p><p>Cakes</p></div>')) $failures[] = 'two paragraphs at the top of a box stay in it';

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-minimum-height:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-minimum-height: ok\n";
