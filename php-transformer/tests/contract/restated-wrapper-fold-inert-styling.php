<?php
declare(strict_types=1);

/**
 * A restated wrapper fold drops what changes nothing the page renders:
 *
 * - An inline style that only restates custom properties the nearest
 *   ancestor stating them already set to the same text is inert, so long
 *   as nothing between redefines the property or a property its value
 *   reads. A different value, or a wrapper rule redefining a read
 *   property, is not inert; it moves onto the child on the wrapper's
 *   carrier (restated-wrapper-fold.php).
 * - A `data-*` attribute that author CSS compares only with values the
 *   wrapper does not carry is unread, so a selector that cannot be
 *   projected (inside `:has()`) does not keep the wrapper. A comparison
 *   the value satisfies still reads it.
 * - A wrapper rule the child already takes through another selector of
 *   the same rule (`div, p { … }`) still reaches the child after the fold.
 *   The same declarations in two separate rules do not count.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfis_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-inert-styling: {$message}\n");
        exit(1);
    }
}

$box = array(8, 120, 1424, 200);
$compile = static function (string $html, string $css, array $nodes): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$document = static fn (string $body): string => '<html><head><link rel="stylesheet" href="s.css"></head><body>'
    . '<header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>' . $body . '<p>Outro</p></main></body></html>';
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\bcol\b(?![^"]*\binner\b)[^"]*"/', $markup);
$folded = static fn (string $markup): bool => 1 === preg_match('/<(?:div|p)[^>]*class="(?=[^"]*\bcol\b)(?=[^"]*\binner\b)[^"]*"/', $markup) && ! $wrapperKept($markup);

// 1. Custom properties the wrapper restates from its provider.
$provided = static fn (string $wrapperStyle): string => $document(
    '<div class="provider" style="--tone:var(--base);--edge:2px" data-blocks-engine-node-id="o">'
    . '<div class="col" style="' . $wrapperStyle . '" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div></div>'
);
$nodes = array('m' => array('box' => $box), 'o' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$css = '.col .inner{padding:1px}.inner{color:var(--tone)}';
$restated = $compile($provided('--tone:var(--base);--edge:2px'), $css, $nodes);
rwfis_assert($folded($restated), 'a wrapper restating its provider\'s custom properties should fold: ' . $restated);
// A different value is not inert, but it reaches the child on the carrier
// the child takes with the wrapper's classes (restated-wrapper-fold.php).
rwfis_assert(1 === preg_match('/\bcol be-inline-geometry-[a-f0-9]+ inner\b/', $compile($provided('--tone:red'), $css, $nodes)), 'a wrapper stating a different custom property value should fold its carrier onto the child');
// A wrapper rule redefining a property the restated value reads makes it
// not inert, but the rule and the carrier both move onto the child.
rwfis_assert(1 === preg_match('/\bcol be-inline-geometry-[a-f0-9]+ inner\b/', $compile($provided('--tone:var(--base)'), $css . '.col{--base:blue}', $nodes)), 'a wrapper whose rule redefines a property its restated value reads should fold with its carrier');
rwfis_assert($wrapperKept($compile($provided('--tone:var(--base);color:red'), $css, $nodes)), 'a wrapper style with an ordinary declaration should be kept');

// 2. A data attribute author CSS compares only with other values.
$hooked = $document(
    '<div class="col" data-hook="provider" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One <span data-hook="icon">*</span></p><p data-blocks-engine-node-id="p2">Two</p></div></div>'
);
$hookNodes = array('m' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());
$unread = $compile($hooked, '.col .inner{padding:1px}.inner p:has(>[data-hook=icon]){color:red}', $hookNodes);
rwfis_assert($folded($unread) && ! str_contains($unread, 'provider'), 'a data attribute CSS compares only with other values should be dropped: ' . $unread);
rwfis_assert($wrapperKept($compile($hooked, '.col .inner{padding:1px}main div:has(>[data-hook^="prov"]) p{color:red}', $hookNodes)), 'a comparison the wrapper value satisfies should still read it');

// 3. The same rule reaching the wrapper and the child through two selectors.
$paragraph = $document('<div class="col" data-blocks-engine-node-id="w"><p class="inner" data-blocks-engine-node-id="c">Lead</p></div>');
$paragraphNodes = array('m' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box));
$shared = $compile($paragraph, 'div,p{margin:0;padding:0;border:0}.col .inner{color:blue}', $paragraphNodes);
rwfis_assert($folded($shared), 'a wrapper rule the child takes through another selector of the same rule should fold: ' . $shared);
rwfis_assert($wrapperKept($compile($paragraph, 'div{margin:0;padding:0;border:0}p{margin:0;padding:0;border:0}.col .inner{color:blue}', $paragraphNodes)), 'the same declarations in a separate rule should keep the wrapper');

echo "restated-wrapper-fold-inert-styling: ok\n";
