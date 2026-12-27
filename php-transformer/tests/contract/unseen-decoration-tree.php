<?php
declare(strict_types=1);

/**
 * Empty boxes stacked out of flow behind content, none of which paints, are
 * not saved, however deep and however large they are. One that paints at rest,
 * in a state or under a media query, or that a script or a sibling selector addresses, is.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function udt_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "unseen-decoration-tree: {$message}\n");
        exit(1);
    }
}

$css = '.panel{position:relative}.backdrop{position:absolute;top:0;bottom:0;left:0;width:100%;overflow:hidden}.edge{position:relative;height:100%}.fill{height:100%}.content{color:#222}';
$box = array(8, 120, 1424, 200);
$nodes = array(
    'w' => array('box' => $box, 'styles' => array('position' => 'relative')),
    'b' => array('box' => $box, 'styles' => array('position' => 'absolute', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden')),
    'e' => array('box' => $box, 'styles' => array('position' => 'relative')),
    'f' => array('box' => $box),
    'c' => array('box' => $box),
    'p1' => array(),
    'p2' => array(),
);
$compile = static function (string $extraCss = '', array $overrides = array(), string $script = '', string $hook = '') use ($css, $nodes): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
        . '<div class="panel" data-blocks-engine-node-id="w">'
        . '<div class="backdrop"' . $hook . ' data-blocks-engine-node-id="b"><div class="edge" data-blocks-engine-node-id="e"><div class="fill" data-blocks-engine-node-id="f"></div></div></div>'
        . '<div class="content" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div>'
        . '</div><p>Outro</p></main>' . ('' === $script ? '' : '<script src="a.js"></script>') . '</body></html>';
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css . $extraCss),
        box_tree_fixture_sidecar('index.html', $html, array_replace($nodes, $overrides)),
        ...('' === $script ? array() : array(array('path' => 'a.js', 'kind' => 'js', 'content' => $script))),
    )))->toArray()['serialized_blocks'];
};
$kept = static fn (string $markup): bool => str_contains($markup, 'backdrop');

$markup = $compile();
udt_assert(! $kept($markup) && ! str_contains($markup, 'fill'), 'an unpainted tree of empty boxes out of flow should emit no block: ' . $markup);
udt_assert(str_contains($markup, 'content') && str_contains($markup, 'One'), 'the content beside it should stay: ' . $markup);
// Nor does it count as a second child, or as a box its wrapper must contain:
// a wrapper that adds nothing else folds into the content.
udt_assert(1 === substr_count($markup, '<div class="wp-block-group') && 1 === preg_match('/class="[^"]*\bpanel\b[^"]*\bcontent\b/', $markup), 'a wrapper left with one child of its own box should fold: ' . $markup);

udt_assert($kept($compile('.fill{background:#eee}', array('f' => array('box' => $box, 'styles' => array('background-color' => 'rgb(238, 238, 238)'))))), 'a painted inner box keeps the tree');
udt_assert($kept($compile('@media (min-width:2000px){.fill{background:#eee}}')), 'a box painted at an uncaptured width keeps the tree');
udt_assert($kept($compile('.panel:hover .fill{background:#eee}')), 'a box painted on hover keeps the tree');
udt_assert($kept($compile('', array('b' => array('box' => $box)))), 'a tree in flow keeps its blocks');
udt_assert($kept($compile('.backdrop{width:3000px}', array('b' => array('box' => array(8, 120, 3000, 200), 'styles' => array('position' => 'absolute'))))), 'a box that adds scrollable overflow keeps the tree');
udt_assert($kept($compile('', array(), 'document.querySelector(".fill").addEventListener("click", function () { this.textContent = "Open"; });')), 'a box a script addresses keeps the tree');

udt_assert($kept($compile('.backdrop + .content{color:red}')), 'a box a sibling selector reads keeps the tree');
udt_assert($kept($compile('.panel > .content:nth-child(2){color:red}')), 'a box that sets the position of its sibling keeps the tree');

// A data attribute matters only where a stylesheet or a script names it.
$hook = ' data-test-hook="page-bg"';
udt_assert(! $kept($compile('', array(), 'document.title = "Shop";', $hook)), 'a data attribute nothing names should not keep the tree');
udt_assert($kept($compile('[data-test-hook]{color:red}', array(), '', $hook)), 'a box a stylesheet addresses by its data attribute keeps the tree');
udt_assert($kept($compile('', array(), 'document.querySelector("[data-test-hook]").textContent = "Open";', $hook)), 'a box a script addresses by its data attribute keeps the tree');
udt_assert($kept($compile('', array(), 'for (const box of document.querySelectorAll("div")) if (box.dataset.testHook) box.textContent = "Open";', $hook)), 'a box a script finds by its dataset key keeps the tree');
udt_assert($kept($compile('', array(), '', ' data-blocks-engine-capture-dialog-panel="p"')), 'a box the capture marks keeps the tree');

echo "unseen-decoration-tree: ok\n";
