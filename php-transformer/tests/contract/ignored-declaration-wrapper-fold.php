<?php
declare(strict_types=1);

/**
 * A declaration that affects nothing does not keep a wrapper around a child
 * with the same box:
 *
 * - `_height:1%` and `*zoom:1` name no property a browser knows, so it drops
 *   them. The same declaration under its real name still counts.
 * - `background-position` and its like place an image neither box has. A rule
 *   that gives the child one, in any state, makes them count.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function idf_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "ignored-declaration-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main><p>Intro</p>'
    . '<div class="outer" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div><p>Outro</p></main></body></html>';
$box = array('box' => array(8, 120, 1424, 200));
$folds = static function (string $css) use ($html, $box): bool {
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, array('w' => $box, 'c' => $box, 'p1' => array(), 'p2' => array())),
    )))->toArray()['serialized_blocks'];
    return 1 === preg_match('/<div[^>]*class="(?=[^"]*\bouter\b)(?=[^"]*\binner\b)[^"]*"/', $markup);
};

$css = '.outer{font-family:serif}.outer .inner{padding:1px}';
idf_assert($folds($css), 'the plain wrapper should fold');
idf_assert($folds($css . '.outer{_position:static;_height:1%}'), 'a wrapper declaration no browser reads should not keep the wrapper');
idf_assert($folds($css . '.inner{_height:1%}'), 'a child declaration no browser reads should not keep the wrapper');
idf_assert($folds($css . '.outer{*zoom:1}.inner{*height:1%}'), 'a star-prefixed declaration should not keep the wrapper');
idf_assert(! $folds($css . '.inner{height:1%}'), 'the same declaration under its real name should keep the wrapper');
idf_assert(! $folds($css . '.outer{margin-top:4px;_margin-top:8px}.inner{margin-top:8px}'), 'a real declaration beside an ignored one should still keep the wrapper');

idf_assert($folds($css . '.outer{background-position:top left;background-repeat:repeat-y}'), 'placing an image neither box has should not keep the wrapper');
idf_assert(! $folds($css . '.outer{background-repeat:repeat-y}.inner:hover{background-image:url(i.png)}'), 'placing an image the child takes on hover should keep the wrapper');
idf_assert(! $folds($css . '.outer{background-repeat:repeat-y;background-image:url(i.png)}'), 'a declared image should keep the wrapper');

echo "ignored-declaration-wrapper-fold: ok\n";
