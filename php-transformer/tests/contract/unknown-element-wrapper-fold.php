<?php
declare(strict_types=1);

/**
 * An element name HTML does not define (`<content>`) has no meaning and no
 * rendering of its own, and its group is a `div` already. Around one child
 * with the same box it folds on the same proof as a `div`:
 *
 * - a `name` nothing reads goes with it, as its group never saves one;
 * - a rule that names the element, or reads its `name`, keeps it;
 * - a custom element (`x-shell`), which a script may define, is kept;
 * - so is an element HTML defines (`section`);
 * - so is one laid out inline, or with a box unlike its child's.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function uef_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "unknown-element-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$folds = static function (string $tag, string $attributes = '', string $css = '', array $wrapperBox = array()): bool {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
        . '<' . $tag . ' class="outer"' . $attributes . ' data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
        . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></' . $tag . '><p>Outro</p></main></body></html>';
    $box = array('box' => array(8, 120, 1424, 200));
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.outer{display:block;font-family:serif}.outer .inner{padding:1px}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array('w' => $wrapperBox + $box, 'c' => $box, 'p1' => array(), 'p2' => array())),
    )))->toArray()['serialized_blocks'];
    uef_assert(str_contains($markup, 'One') && str_contains($markup, 'Two'), $tag . ' should keep its content: ' . $markup);
    return 1 === preg_match('/<div[^>]*class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', $markup);
};

uef_assert($folds('div'), 'a div should fold');
uef_assert($folds('content'), 'an unknown element should fold like a div');
uef_assert($folds('pagebody'), 'any unknown name should fold like a div');
uef_assert($folds('content', ' name="page-one"'), 'a name nothing reads should not keep the wrapper');
uef_assert($folds('content', ' name="page-one"', 'input[name="email"]{color:red}'), 'a rule reading another name should not keep the wrapper');

uef_assert(! $folds('content', ' name="page-one"', '[name="page-one"]{color:red}'), 'a rule reading the name should keep the wrapper');
uef_assert(! $folds('content', '', 'content{margin-top:0}'), 'a rule naming the element should keep the wrapper');
uef_assert(! $folds('div', ' name="page-one"'), 'a name on a div should keep the wrapper as before');
uef_assert(! $folds('x-shell'), 'a custom element should be kept');
uef_assert(! $folds('section'), 'an element HTML defines should be kept');
uef_assert(! $folds('content', '', '', array('styles' => array('display' => 'inline'))), 'an inline unknown element should be kept');
uef_assert(! $folds('content', '', '', array('box' => array(8, 100, 1424, 240))), 'an unknown element with its own box should be kept');

echo "unknown-element-wrapper-fold: ok\n";
