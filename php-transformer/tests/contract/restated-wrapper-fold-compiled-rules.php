<?php
declare(strict_types=1);

/**
 * #8225 (Stage B of #8103): when the wrapper's rules and its descendants'
 * rules are all compiled to engine classes (ADR 0007), the wrapper folds on
 * box-tree geometry and paint evidence alone. The selector-survival checks
 * are skipped, and the document-edge id guard is lifted, because no selector
 * reads the structure around it. Its id moves to the survivor.
 *
 * - All compiled: the document-edge `#root` folds and its child takes the
 *   anchor.
 * - One rule kept authored (`#root > .shell`, which the capture's table does
 *   not cover): the wrapper is kept, as before.
 * - An inlined frame inside repeats the page's id, classes and rules, the
 *   latter scoped to the frame: the wrapper folds as it does without one.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

function rwfc_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-compiled-rules: {$message}\n");
        exit(1);
    }
}

$box = array(0, 0, 1440, 200);
$nodes = array('h' => array(), 'hd' => array(), 's' => array(), 'b' => array('box' => $box), 'w' => array('box' => $box), 'c' => array('box' => $box), 'p1' => array(), 'p2' => array());

/**
 * @param list<array{0: string, 1: list<string>}> $matched Selector and the node ids it matched, in sheet order.
 */
$compile = static function (string $css, array $matched, string $frame = '') use ($nodes): string {
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><style data-blocks-engine-node-id="s">' . $css . '</style></head>'
        . '<body data-blocks-engine-node-id="b"><div id="root" data-blocks-engine-node-id="w"><div class="shell" data-blocks-engine-node-id="c">'
        . '<p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p>' . $frame
        . '</div></div></body></html>';
    $sidecar = box_tree_fixture_sidecar('index.html', $html, $nodes);
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 's', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
    foreach ($matched as $index => [$selector, $ids]) {
        $table['rules'][] = array('sheet' => 0, 'path' => array($index), 'selector' => $selector, 'selectors' => array(array('text' => $selector)));
        foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array($ids);
    }
    $tree['rule_matches'] = $table;
    $sidecar['content'] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        $sidecar,
    )))->toArray();
    return (string) $result['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*\bid="root"[^>]*>(?:\s|<!--.*?-->)*<div[^>]*\bshell\b/s', $markup);
$folded = static fn (string $markup): bool => ! $wrapperKept($markup) && 1 === preg_match('/<div[^>]*class="[^"]*\bshell\b[^"]*"[^>]*\bid="root"|<div[^>]*\bid="root"[^>]*class="[^"]*\bshell\b/', $markup);

// 1. Every rule compiled: the document-edge wrapper folds on its evidence, and the child takes its id.
$css = '.shell{padding:1px}p{margin:0}';
$compiled = $compile($css, array(array('.shell', array('c')), array('p', array('p1', 'p2'))));
rwfc_assert(str_contains($compiled, 'be-m-'), 'the capture table should compile the rules: ' . $compiled);
rwfc_assert($folded($compiled), 'a wrapper whose rules are all compiled should fold into its child: ' . $compiled);

// 2. A rule kept authored that reads the wrapper keeps it.
$authored = $compile($css . '#root > .shell{margin:0}', array(array('.shell', array('c')), array('p', array('p1', 'p2'))));
rwfc_assert(str_contains($authored, 'be-m-'), 'the capture table should compile the covered rules: ' . $authored);
rwfc_assert($wrapperKept($authored), 'a wrapper an authored rule reads should be kept: ' . $authored);

// 3. The rules an inlined frame repeats for itself do not reach the wrapper around it.
$scope = 'data-blocks-engine-capture-content-frame-p3';
$frame = '<div class="' . $scope . '"><div class="data-blocks-engine-capture-frame-html"><div class="data-blocks-engine-capture-frame-body"><div id="root"><div class="shell"><p>Form</p></div></div></div></div></div>';
$scoped = ':where(.' . $scope . ') #root{height:100%}:where(.' . $scope . ') #root > .shell{margin:0}:where(.' . $scope . ') .shell{padding:1px}:where(.' . $scope . ') p{margin:0}';
$framed = $compile($css . '#root{height:100%}' . $scoped, array(array('.shell', array('c')), array('p', array('p1', 'p2')), array('#root', array('w'))), $frame);
rwfc_assert($folded(explode($scope, $framed)[0]), 'a wrapper around an inlined frame should fold as it does without one: ' . $framed);

echo "restated-wrapper-fold-compiled-rules: ok\n";
