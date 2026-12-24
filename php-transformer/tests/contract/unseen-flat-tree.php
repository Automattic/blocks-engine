<?php
declare(strict_types=1);

/**
 * Empty boxes in flow that have no height and show nothing, such as an unused
 * theme region, are not saved: nor is a `clear` that has no float to clear.
 * One that a rule may show, that clears or places a float, that holds margins
 * apart, or that a script or a sibling selector addresses, is.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function uft_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "unseen-flat-tree: {$message}\n");
        exit(1);
    }
}

$flat = static fn (array $styles = array(), int $width = 1424): array => array('box' => array(8, 300, $width, 0), 'styles' => $styles);
$nodes = array(
    'o' => array('box' => array(8, 100, 1424, 400), 'styles' => array('display' => 'flow-root')),
    'p1' => array(), 'p2' => array(),
    'c' => array('box' => array(8, 100, 1424, 200)),
    'r' => $flat(array('position' => 'relative', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden')),
    'e' => $flat(array('box-shadow' => 'rgba(0, 0, 0, 0.2) 0px 0px 0px 0px')),
    'i' => $flat(),
    'd' => array('box' => array(8, 300, 1424, 200)),
);
$css = '.outer{display:flow-root}.region{position:relative;overflow:hidden}.edge{box-shadow:0 0 0 rgba(0,0,0,.2)}.content{color:#222}.after{color:#333}';
$compile = static function (string $extraCss = '', array $overrides = array(), string $script = '') use ($css, $nodes): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main>'
        . '<div class="outer" data-blocks-engine-node-id="o">'
        . '<div class="content" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div>'
        . '<div class="region" data-blocks-engine-node-id="r"><div class="edge" name="Edge" data-blocks-engine-node-id="e"><div class="inside" data-blocks-engine-node-id="i"></div></div></div>'
        . '<div class="after" data-blocks-engine-node-id="d"><p>Three</p><p>Four</p></div>'
        . '</div></main>' . ('' === $script ? '' : '<script src="a.js"></script>') . '</body></html>';
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css . $extraCss),
        box_tree_fixture_sidecar('index.html', $html, array_replace($nodes, $overrides)),
        ...('' === $script ? array() : array(array('path' => 'a.js', 'kind' => 'js', 'content' => $script))),
    )))->toArray()['serialized_blocks'];
};
$kept = static fn (string $markup): bool => str_contains($markup, 'region');

$markup = $compile();
uft_assert(! $kept($markup) && ! str_contains($markup, 'inside'), 'an empty region without height should emit no block: ' . $markup);
uft_assert(str_contains($markup, 'One') && str_contains($markup, 'Four'), 'the content around it should stay: ' . $markup);

$none = array('display' => 'none');
uft_assert(! $kept($compile('.region{display:none}', array('r' => $flat($none), 'e' => $flat($none), 'i' => $flat($none)))), 'an empty region that is not displayed should emit no block');

// Boxes with a use.
uft_assert($kept($compile('.region{height:20px}', array('r' => array('box' => array(8, 300, 1424, 20), 'styles' => $nodes['r']['styles']), 'd' => array('box' => array(8, 320, 1424, 200))))), 'a box with height keeps its blocks');
uft_assert($kept($compile('@media (min-width:2000px){.region{height:20px}}')), 'a box with height at an uncaptured width keeps its blocks');
uft_assert($kept($compile('.outer:hover .region{height:20px}')), 'a box a state rule reaches keeps its blocks');
uft_assert($kept($compile('.region{overflow:visible}.edge{box-shadow:0 0 4px red}', array('r' => $flat(array('position' => 'relative')), 'e' => $flat(array('box-shadow' => 'rgb(255, 0, 0) 0px 0px 4px 0px'))))), 'a box whose shadow shows keeps its blocks');
uft_assert($kept($compile('.region{margin-top:10px}', array('r' => array('box' => array(8, 310, 1424, 0), 'styles' => $nodes['r']['styles'] + array('margin-top' => '10px')), 'd' => array('box' => array(8, 310, 1424, 200))))), 'a box with a margin keeps its blocks');
uft_assert($kept($compile('.after{margin-top:10px}', array('d' => array('box' => array(8, 310, 1424, 200), 'styles' => array('margin-top' => '10px'))))), 'a clipping box that holds a margin apart keeps its blocks');
uft_assert($kept($compile('', array(), 'document.querySelector(".inside").textContent = "Open";')), 'a box a script addresses keeps its blocks');
uft_assert($kept($compile('.region + .after{color:red}')), 'a box a sibling selector reads keeps its blocks');

// `clear` is of use where a float comes before it, at any width.
$clear = array('r' => $flat(array('clear' => 'both')), 'e' => $flat());
$clearing = '.region{overflow:visible;position:static;clear:both}.edge{box-shadow:none}';
uft_assert(! $kept($compile($clearing, $clear)), 'a clear without a float before it should emit no block');
uft_assert($kept($compile($clearing . '.content{float:left}', $clear + array('c' => array('box' => array(8, 100, 1424, 200), 'styles' => array('float' => 'left'))))), 'a clear after a float keeps its blocks');
uft_assert($kept($compile($clearing . '@media (min-width:2000px){.content{float:left}}', $clear)), 'a clear after a box that floats at another width keeps its blocks');

// A float without width beside a taller float places nothing.
$floats = static fn (int $width): array => array(
    'c' => array('box' => array(8, 100, 700, 200), 'styles' => array('float' => 'left')),
    'r' => array('box' => array(708, 100, $width, 0), 'styles' => array('float' => 'left') + $nodes['r']['styles']),
    'e' => array('box' => array(708, 100, $width, 0)), 'i' => array('box' => array(708, 100, $width, 0)),
);
uft_assert(! $kept($compile('.content{float:left;width:700px}.region{float:left}', $floats(0))), 'an empty float beside a taller one should emit no block');
uft_assert($kept($compile('.content{float:left;width:700px}.region{float:left;width:90px}', $floats(90))), 'an empty float that has a width keeps its blocks');

// A box without area reaches nothing, however far beside the page it lies:
// one page's wider content must not decide what every page's frame keeps.
$beyond = static fn (string $overflow): array => array(
    'o' => array('box' => array(8, 100, 1424, 400), 'styles' => array('display' => 'flow-root', 'overflow-x' => $overflow, 'overflow-y' => $overflow)),
    'r' => array('box' => array(1428, 300, 0, 0), 'styles' => array('position' => 'relative')),
    'e' => array('box' => array(1428, 300, 20, 0)), 'i' => array('box' => array(1428, 300, 20, 0)),
);
$plain = '.region{overflow:visible}.edge{box-shadow:none}';
uft_assert(! $kept($compile($plain, $beyond('visible'))), 'an empty box beside the page should emit no block');
// A scroll container scrolls to its own child, even one without height.
$within = array('r' => array('box' => array(1400, 300, 20, 0), 'styles' => array('position' => 'relative')), 'e' => array('box' => array(1400, 300, 20, 0)), 'i' => array('box' => array(1400, 300, 20, 0)));
uft_assert(! $kept($compile($plain . '.outer{overflow:auto}', array_replace($beyond('auto'), $within))), 'an empty box inside a scroll container should emit no block');
$scroller = array('r' => array('box' => array(1428, 300, 20, 0), 'styles' => array('position' => 'relative')));
uft_assert($kept($compile($plain . '.outer{overflow:auto}', array_replace($beyond('auto'), $scroller))), 'an empty box a scroll container scrolls to keeps its blocks');

echo "unseen-flat-tree: ok\n";
