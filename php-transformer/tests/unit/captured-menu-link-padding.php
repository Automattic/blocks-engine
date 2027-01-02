<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\StaticStyleParityRunner;

$brand = '<a class="brand" href="/" data-blocks-engine-node-id="br">Trail Guide<span data-blocks-engine-node-id="tag">Find your trail</span></a>';
$brandInclude = '<!--#include virtual="/parts/header-brand.html" -->';
$header = '<header class="top over" data-blocks-engine-node-id="hr">' . $brandInclude . '<nav aria-label="Main" data-blocks-engine-node-id="nav"><a href="/#trips" data-blocks-engine-node-id="a">Trips</a><a href="/about.html" data-blocks-engine-node-id="b">About</a><a href="/contact.html" data-blocks-engine-node-id="c">Contact</a></nav></header>';
$include = '<!--#include virtual="/parts/header-shared.html" -->';
$parts = array('website/parts/header-shared.html' => $header, 'website/parts/header-brand.html' => $brand);
$files = $parts;
$css = 'body{margin:0;font-size:16px;line-height:1.5;font-family:serif}p{margin:0}.top{display:flex;justify-content:space-between;align-items:center;padding:22px 20px}.top.over{position:absolute;inset:0 0 auto}.brand{font-weight:700;font-size:20px;line-height:1.15}.brand span{display:block;font-size:14px}.top nav{display:flex;gap:14px}.top nav a{padding:10px 0}.top.over :focus-visible{outline-color:#05a}@media(min-width:800px){.top nav{gap:30px}}';
$files['website/style.css'] = $css;
foreach (array('index' => 'Home', 'about' => 'About', 'contact' => 'Contact') as $slug => $title) {
    $path = 'website/' . $slug . '.html';
    $html = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="style"></head><body>' . $include . '<main><h1>' . $title . '</h1><p>Find a mountain trip.</p></main></body></html>';
    $files[$path] = $html;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys(array('style', 'hr', 'br', 'tag', 'nav', 'a', 'b', 'c'), array()), 'box-tree/' . $slug . '.json');
    $tree = json_decode($sidecar['content'], true, flags: JSON_THROW_ON_ERROR);
    $tree['includes'] = array_map(static fn (string $part): string => hash('sha256', $part), $parts);
    $matches = array(array(array('a', 'b', 'c')), array(array('br', 'nav', 'a', 'b', 'c')));
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 'style', 'href' => '/style.css')),
        'rules' => array(
            array('sheet' => 0, 'path' => array(7), 'selector' => '.top nav a', 'selectors' => array(array('text' => '.top nav a'))),
            array('sheet' => 0, 'path' => array(8), 'selector' => '.top.over :focus-visible', 'selectors' => array(array('text' => '.top.over :focus-visible', 'matched_as' => '.top.over *', 'state' => array('focus-visible')))),
        ),
        'viewports' => array('desktop' => $matches, 'mobile' => $matches),
    );
    $files[$sidecar['path']] = json_encode($tree, JSON_THROW_ON_ERROR);
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$part = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']))[0]['canonical_block_markup'];
$menu = $plan['menus'][0]['block_markup'];

// Render the stable Core navigation shape using the reference's presentations
// where supplied, otherwise the shared entity's own presentations.
$native = preg_replace_callback('/<!-- wp:navigation (\{.*?\}) \/-->/', static function (array $match) use ($menu): string {
    $attrs = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    $items = $attrs['metadata']['blocksEngineNavigationItems'] ?? array();
    $index = 0;
    $links = preg_replace_callback('/<!-- wp:navigation-link (\{.*?\}) \/-->/', static function (array $item) use ($items, &$index): string {
        $link = json_decode($item[1], true, flags: JSON_THROW_ON_ERROR);
        $own = $items[$index++] ?? array('className' => $link['className'] ?? '', 'blocksEngineNavigationAnchor' => $link['metadata']['blocksEngineNavigationAnchor'] ?? array());
        return '<li class="wp-block-navigation-item ' . htmlspecialchars($own['className'] ?? '') . '"><a class="wp-block-navigation-item__content ' . htmlspecialchars($own['blocksEngineNavigationAnchor']['className'] ?? '') . '"><span class="wp-block-navigation-item__label">' . htmlspecialchars($link['label']) . '</span></a></li>';
    }, $menu);
    return '<nav class="wp-block-navigation ' . htmlspecialchars($attrs['className']) . '"><ul class="wp-block-navigation__container">' . $links . '</ul></nav>';
}, $part);
$styles = (string) file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css') . '.wp-block-navigation__container{display:flex;gap:inherit}';
foreach ($plan['writes'] as $write) {
    if ('theme.json' !== $write['target_path']) continue;
    $theme = json_decode($write['payload']['data'], true, flags: JSON_THROW_ON_ERROR);
    foreach (array('spacing' => array('spacingSizes', 'spacing'), 'typography' => array('fontSizes', 'font-size')) as $family => [$key, $prefix]) {
        foreach ($theme['settings'][$family][$key] ?? array() as $preset) $styles .= ':root{--wp--preset--' . $prefix . '--' . $preset['slug'] . ':' . $preset['size'] . '}';
    }
}
foreach ($plan['assets'] as $asset) {
    if ('css' === $asset['kind'] && 'editor' !== ($asset['stylesheet_target'] ?? 'both')) $styles .= $asset['content'] ?? '';
}
if (isset($argv[1])) file_put_contents($argv[1], json_encode(array(
    'source' => '<!doctype html><style>' . $css . '</style>' . str_replace($brandInclude, $brand, $header),
    'candidate' => '<!doctype html><style>' . $styles . '</style>' . StaticStyleParityRunner::candidateHtmlFromSerializedBlocks((string) $native),
), JSON_THROW_ON_ERROR));
