<?php
declare(strict_types=1);

/**
 * A dropdown item whose link sits directly in its `<li>` lowers to a linked
 * core/navigation-submenu. When the capture's rule match table compiles the
 * link's own rules to engine classes (`.nav>li>a` → `be-m-…`), those classes
 * name the link alone. They must reach core's link through the item's anchor
 * metadata, like a sibling core/navigation-link, and not core's `<li>`:
 * there the link's padding would apply to the item box as well.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

function nlscl_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "navigation-linked-submenu-compiled-link-classes: {$message}\n");
        exit(1);
    }
}

$css = '.nav{margin:0;padding:0;list-style:none}.nav>li{position:relative;float:left}.nav>li>a{display:block;padding:10px 8px}'
    . '.dropdown-menu{display:none;position:absolute;top:100%;left:0;margin:0;padding:0;list-style:none}';
$html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><style data-blocks-engine-node-id="s">' . $css . '</style></head>'
    . '<body data-blocks-engine-node-id="b"><header data-blocks-engine-node-id="hdr"><nav data-blocks-engine-node-id="nv"><ul class="nav" data-blocks-engine-node-id="ul">'
    . '<li data-blocks-engine-node-id="l1"><a href="/" data-blocks-engine-node-id="a1">Home</a></li>'
    . '<li class="dropdown" data-blocks-engine-node-id="l2"><a href="/about/" class="dropdown-toggle" data-blocks-engine-node-id="a2">About</a>'
    . '<ul class="dropdown-menu" data-blocks-engine-node-id="sub"><li data-blocks-engine-node-id="l3"><a href="/team/" data-blocks-engine-node-id="a3">Team</a></li></ul></li>'
    . '<li data-blocks-engine-node-id="l4"><a href="/contact/" data-blocks-engine-node-id="a4">Contact</a></li>'
    . '</ul></nav></header><main data-blocks-engine-node-id="m"><h1 data-blocks-engine-node-id="h1">Welcome</h1></main></body></html>';
$ids = array('h', 'hd', 's', 'b', 'hdr', 'nv', 'ul', 'l1', 'a1', 'l2', 'a2', 'sub', 'l3', 'a3', 'l4', 'a4', 'm', 'h1');
$matched = array(
    array('.nav', array('ul')),
    array('.nav>li', array('l1', 'l2', 'l4')),
    array('.nav>li>a', array('a1', 'a2', 'a4')),
    array('.dropdown-menu', array('sub')),
);

$sidecar = box_tree_fixture_sidecar('index.html', $html, array_fill_keys($ids, array()));
$tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
$table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => 's', 'inline' => 0)), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
foreach ($matched as $index => [$selector, $nodes]) {
    $table['rules'][] = array('sheet' => 0, 'path' => array($index), 'selector' => $selector, 'selectors' => array(array('text' => $selector)));
    foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array($nodes);
}
$tree['rule_matches'] = $table;
$sidecar['content'] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
$result = (new ArtifactCompiler())->compile(array('files' => array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
    $sidecar,
)))->toArray();
$blocks = (string) $result['serialized_blocks'];

$attrs = static function (string $block, string $label) use ($blocks): array {
    preg_match_all('/<!-- wp:' . $block . ' (\{.*?\}) \/?-->/', $blocks, $matches);
    foreach ($matches[1] as $json) {
        $decoded = json_decode($json, true);
        if (is_array($decoded) && $label === ($decoded['label'] ?? null)) return $decoded;
    }
    nlscl_assert(false, "no {$block} labelled {$label}: {$blocks}");
    return array();
};
$compiled = static fn (string $classes): array => array_values(array_filter(preg_split('/\s+/', $classes) ?: array(), static fn (string $class): bool => str_starts_with($class, 'be-m-')));

$link = $attrs('navigation-link', 'Home');
$linkClass = $compiled((string) ($link['metadata']['blocksEngineNavigationAnchor']['className'] ?? ''));
nlscl_assert(1 === count($linkClass), 'the table should compile the link rule onto a sibling link\'s anchor: ' . json_encode($link));

$submenu = $attrs('navigation-submenu', 'About');
nlscl_assert(! in_array($linkClass[0], $compiled((string) ($submenu['className'] ?? '')), true),
    'the link rule\'s compiled class must not style the submenu item box: ' . json_encode($submenu));
nlscl_assert(in_array($linkClass[0], $compiled((string) ($submenu['metadata']['blocksEngineNavigationAnchor']['className'] ?? '')), true),
    'the link rule\'s compiled class should reach the submenu\'s own link: ' . json_encode($submenu));

echo "navigation-linked-submenu-compiled-link-classes: ok\n";
