<?php
declare(strict_types=1);

/**
 * `position: relative` on a wrapper that offsets nothing and contains nothing
 * absolute does not keep it: not around a child centred by its margins, nor
 * around one that declares the same position. Nor do zero spacing or a clear
 * that act on the child as they did on the wrapper. An offset, a stacking
 * level or an absolute descendant does.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rlw_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "relative-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $css = '', array $overrides = array(), string $class = 'inner'): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m">'
        . '<div class="outer" data-blocks-engine-node-id="w"><div class="' . $class . '" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p class="last" data-blocks-engine-node-id="p2">Two</p></div></div>'
        . '<p data-blocks-engine-node-id="p3">Outro</p></main></body></html>';
    $nodes = array(
        'm' => array('box' => array(0, 0, 1440, 900)),
        'w' => array('box' => array(0, 0, 1440, 200), 'styles' => array('position' => 'relative')),
        'c' => array('box' => array(290, 0, 860, 200), 'styles' => array('margin-left' => '290px', 'margin-right' => '290px')),
        'p1' => array(),
        'p2' => array(),
        'p3' => array(),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.outer{position:relative}.inner{max-width:860px;margin:0 auto}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array_replace_recursive($nodes, $overrides)),
    )))->toArray()['serialized_blocks'];
};
// Folded means the wrapper's box became the child's: one block takes both names.
$folded = static fn (string $markup): bool => 1 === substr_count($markup, '<div class="wp-block-group')
    && 1 === preg_match('/<div class="[^"]*\bouter\b[^"]*\b(?:inner|same)\b/', $markup);

$markup = $compile();
rlw_assert($folded($markup) && 1 === preg_match('/class="[^"]*\bouter\b[^"]*\binner\b/', $markup), 'a relative wrapper around a centred child should fold: ' . $markup);

// Nor does a declaration the child repeats, nor zero spacing the child
// declares as zero too or overrides: the child takes the same value whichever wins.
$markup = $compile('.outer{margin:0;padding:0;clear:both}.same{position:relative;margin:0 -0;margin-top:0 !important;padding:15px 0}', array('c' => array('box' => array(0, 0, 1440, 200), 'styles' => array('position' => 'relative', 'margin-left' => '0px', 'margin-right' => '0px'))), 'same');
rlw_assert($folded($markup), 'a wrapper that only repeats what the child declares, or loses to it, should fold: ' . $markup);

rlw_assert(! $folded($compile('.same{padding:15px 0}.outer{padding:0}', array('c' => array('box' => array(0, 0, 1440, 200), 'styles' => array('margin-left' => '0px', 'margin-right' => '0px', 'padding-top' => '15px', 'padding-bottom' => '15px'))), 'same')), 'zero padding that would beat the child\'s keeps the wrapper');
rlw_assert(! $folded($compile('.outer{top:4px}', array('w' => array('styles' => array('top' => '4px'))))), 'an offset keeps the wrapper');
rlw_assert(! $folded($compile('.outer{z-index:1}', array('w' => array('styles' => array('z-index' => '1'))))), 'a stacking level keeps the wrapper');
rlw_assert(! $folded($compile('.inner{min-height:100%}')), 'a child sized by a percentage height keeps the wrapper, whose parent is taller');
rlw_assert(! $folded($compile('.last{position:absolute;left:0}', array('p2' => array('styles' => array('position' => 'absolute'))))), 'an absolute descendant keeps the wrapper whose box places it');

echo "relative-wrapper-fold: ok\n";
