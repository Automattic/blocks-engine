<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tests/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = <<<'HTML'
<html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd">
<style data-blocks-engine-node-id="s">.menu a{padding:7px 12px}.menu{display:flex}</style>
</head><body data-blocks-engine-node-id="b">
<nav class="menu" data-blocks-engine-node-id="n">
    <a href="/first/" data-blocks-engine-node-id="a">First</a>
    <a href="/second/" data-blocks-engine-node-id="z">Second</a>
</nav></body></html>
HTML;
$sidecar = box_tree_fixture_sidecar('index.html', $html, array_fill_keys(array('h', 'hd', 's', 'b', 'n', 'a', 'z'), array()));
$tree = json_decode($sidecar['content'], true, flags: JSON_THROW_ON_ERROR);
$matches = array(array(array('a', 'z')));
$tree['rule_matches'] = array(
    'schema' => BoxTree::RULE_MATCHES_SCHEMA,
    'sheets' => array(array('owner' => 's', 'inline' => 0)),
    'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => '.menu a', 'selectors' => array(array('text' => '.menu a')))),
    'viewports' => array('desktop' => $matches, 'mobile' => $matches),
);
$result = (new HtmlTransformer())->transform($html, array('box_tree' => $tree))->toArray();
$links = $result['blocks'][0]['innerBlocks'] ?? array();
if ( 2 !== count($links) ) throw new RuntimeException('Expected two native menu links.');
foreach ($links as $link) {
    $attrs = $link['attrs'];
    $anchor = $attrs['metadata']['blocksEngineNavigationAnchor']['className'] ?? '';
    if ( ! str_contains($anchor, BoxTree::RULE_MATCH_CLASS_PREFIX) || str_contains($attrs['className'] ?? '', BoxTree::RULE_MATCH_CLASS_PREFIX) ) {
        throw new RuntimeException('Captured link padding belongs on the anchor alone.');
    }
}
