<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/tests/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = <<<'HTML'
<html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd">
<style data-blocks-engine-node-id="s">.menu a{padding:7px 12px;background:#eee}.menu a:last-child{padding:4px;margin-left:auto}.menu a:hover{box-shadow:0 0 4px black}.menu a.cta{background:red}.menu{display:flex}</style>
</head><body data-blocks-engine-node-id="b">
<nav class="menu" data-blocks-engine-node-id="n">
    <a href="/first/" data-blocks-engine-node-id="a">First</a>
    <a class="cta" href="/offer/" data-blocks-engine-node-id="c">Offer</a>
    <a href="/second/" data-blocks-engine-node-id="z">Second</a>
</nav></body></html>
HTML;
$sidecar = box_tree_fixture_sidecar('index.html', $html, array_fill_keys(array('h', 'hd', 's', 'b', 'n', 'a', 'c', 'z'), array()));
$tree = json_decode($sidecar['content'], true, flags: JSON_THROW_ON_ERROR);
$matches = array(array(array('a', 'c', 'z')), array(array('z')), array(array('a', 'c', 'z')), array(array('c')));
$tree['rule_matches'] = array(
    'schema' => BoxTree::RULE_MATCHES_SCHEMA,
    'sheets' => array(array('owner' => 's', 'inline' => 0)),
    'rules' => array(
        array('sheet' => 0, 'path' => array(0), 'selector' => '.menu a', 'selectors' => array(array('text' => '.menu a'))),
        array('sheet' => 0, 'path' => array(1), 'selector' => '.menu a:last-child', 'selectors' => array(array('text' => '.menu a:last-child'))),
        array('sheet' => 0, 'path' => array(2), 'selector' => '.menu a:hover', 'selectors' => array(array('text' => '.menu a:hover', 'matched_as' => '.menu a', 'state' => array('hover')))),
        array('sheet' => 0, 'path' => array(3), 'selector' => '.menu a.cta', 'selectors' => array(array('text' => '.menu a.cta'))),
    ),
    'viewports' => array('desktop' => $matches, 'mobile' => $matches),
);
$result = (new HtmlTransformer())->transform($html, array('box_tree' => $tree))->toArray();
$links = $result['blocks'][0]['innerBlocks'] ?? array();
if ( 3 !== count($links) ) throw new RuntimeException('Expected three native menu links.');
$padding = $links[0]['attrs']['metadata']['blocksEngineNavigationAnchor']['className'] ?? '';
if ( ! str_starts_with($padding, BoxTree::RULE_MATCH_CLASS_PREFIX)
    || str_contains($links[0]['attrs']['className'] ?? '', $padding) ) {
    throw new RuntimeException('Captured padding belongs on the plain link alone.');
}
$offer = $links[1]['attrs']['metadata']['blocksEngineNavigationAnchor']['className'] ?? '';
if ( ! str_contains($offer, $padding) || 2 !== substr_count($offer, BoxTree::RULE_MATCH_CLASS_PREFIX) ) {
    throw new RuntimeException('The offer background must override the base background on the same link.');
}
// The last link keeps both padding rules on itself; the margin that pushes it
// to the end of the menu places its item.
$last = $links[2]['attrs']['metadata']['blocksEngineNavigationAnchor']['className'] ?? '';
$css = (string) json_encode($result['assets'] ?? array(), JSON_UNESCAPED_SLASHES);
if ( ! str_contains($last, $padding) || 2 !== substr_count($last, BoxTree::RULE_MATCH_CLASS_PREFIX)
    || str_contains($links[2]['attrs']['className'] ?? '', BoxTree::RULE_MATCH_CLASS_PREFIX)
    || 1 !== preg_match('/\.wp-block-navigation-item[^{} ]*\{margin-left:auto\}/', $css) ) {
    throw new RuntimeException('Keep the padding on the last link and its auto margin on the item.');
}

// A link that centers its text in a tall box through its own utility classes:
// the height may not move to the link without the flex layout that uses it.
$centered = static function (string $rule) use ($html, $tree): array {
    $source = str_replace(
        array('.menu a{padding:7px 12px;background:#eee}', '<a href="/first/"', '</style>'),
        array($rule, '<a class="inline-flex items-center" href="/first/"', '.inline-flex{display:inline-flex}.items-center{align-items:center}</style>'),
        $html
    );
    return (new HtmlTransformer())->transform($source, array('box_tree' => $tree))->toArray()['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
};
$tall = $centered('.menu a{padding:7px 12px;min-height:48px}');
// A button lays out its own text: every declaration belongs to its box.
$button = $centered('.menu a{padding:7px 12px;background:#344bd6;display:inline-flex;justify-content:center;text-align:center;line-height:1.25;border:1px solid transparent}');
if ( ! str_starts_with($button['metadata']['blocksEngineNavigationAnchor']['className'] ?? '', 'inline-flex')
    || str_contains($button['className'] ?? '', BoxTree::RULE_MATCH_CLASS_PREFIX) ) {
    throw new RuntimeException('A filled button keeps its whole captured rule on the link.');
}
if ( isset($tall['metadata']['blocksEngineNavigationAnchor']['className'])
    || ! str_contains($tall['className'] ?? '', BoxTree::RULE_MATCH_CLASS_PREFIX)
    || ! str_contains($tall['className'] ?? '', 'items-center') ) {
    throw new RuntimeException('Keep a link height on the item that centers the text.');
}
foreach (array('min-height:48px;display:inline-flex;align-items:center', 'outline:2px solid blue', 'outline-color:blue;outline-offset:2px') as $declarations) {
    $attrs = $centered('.menu a{padding:7px 12px;' . $declarations . '}');
    if (!str_starts_with($attrs['metadata']['blocksEngineNavigationAnchor']['className'] ?? '', BoxTree::RULE_MATCH_CLASS_PREFIX)) {
        throw new RuntimeException('Keep captured link padding with its own presentation: ' . $declarations);
    }
}
