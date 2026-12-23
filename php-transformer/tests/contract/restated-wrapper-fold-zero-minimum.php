<?php
declare(strict_types=1);

/**
 * A wrapper that only adds padding folds into its child when the child's
 * sizes size nothing: a minimum of zero, or a hack browsers drop (`_height`).
 * A real size, a condition that brings one, or a flex parent, in which a zero
 * minimum lets an item shrink, keeps the wrapper.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfzm_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-zero-minimum: {$message}\n");
        exit(1);
    }
}

$folds = static function (string $css, string $parentDisplay = 'block', array $childStyles = array('min-height' => '0px')): bool {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="frame" data-blocks-engine-node-id="w"><div class="entry" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div>'
        . '<p>Outro</p></main></body></html>';
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.frame{padding:0 0 10px}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(8, 80, 1424, 400), 'styles' => array('display' => $parentDisplay)),
            'w' => array('box' => array(8, 120, 1424, 210), 'styles' => array('padding-bottom' => '10px')),
            'c' => array('box' => array(8, 120, 1424, 200), 'styles' => $childStyles),
            'p1' => array(), 'p2' => array(),
        )),
    )))->toArray()['serialized_blocks'];
    return 1 === preg_match('/<div[^>]*class="(?=[^"]*\bframe\b)(?=[^"]*\bentry\b)/', $markup);
};

rwfzm_assert($folds('.entry{min-height:0}'), 'a child with a zero minimum height should take the padding');
rwfzm_assert($folds('.entry{min-height:0;_height:1%;_position:static}'), 'a child with hacks browsers drop should take the padding');
rwfzm_assert(! $folds('.entry{min-height:40px}', 'block', array('min-height' => '40px')), 'a child with a real minimum height should keep the wrapper');
rwfzm_assert(! $folds('.entry{min-height:0}@media (min-width:2000px){.entry{min-height:900px}}'), 'a minimum height at an uncaptured width should keep the wrapper');
rwfzm_assert(! $folds('main{display:flex;flex-direction:column}.entry{min-height:0}', 'flex'), 'a wrapper that is a flex item should be kept');

echo "restated-wrapper-fold-zero-minimum: ok\n";
