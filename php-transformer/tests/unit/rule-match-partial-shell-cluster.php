<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\RuleMatchSelectorCompilation;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Five routes share one header; only the served page's `active` menu item
// differs. Rule-match compilation runs per route from
// the route's own box tree: the home page's capture refused `.site-header`,
// and the terms page was captured without a box tree. Both keep the authored
// selector, so their header has no compiled class. It is still the same
// header, and every route must share one header part.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$routes = array(
    'index.html' => array('Home', 'refused'),
    'about/index.html' => array('About', 'compiled'),
    'contact/index.html' => array('Contact', 'compiled'),
    'privacy/index.html' => array('Privacy', 'compiled'),
    'terms/index.html' => array('Terms', 'none'),
);
$files = array('style.css' => '.site-header{background:#222;padding:12px}');
foreach ($routes as $path => [$title, $evidence]) {
    // The served page's menu item carries the site's `active` class.
    $items = '';
    foreach (array('Home' => '/', 'About' => '/about/', 'Contact' => '/contact/') as $label => $href) {
        $id = count(explode('<li', $items));
        $items .= '<li' . ('/' . preg_replace('/index\.html$/', '', $path) === $href ? ' class="active"' : '') . ' data-blocks-engine-node-id="l' . $id . '"><a href="' . $href . '" data-blocks-engine-node-id="a' . $id . '">' . $label . '</a></li>';
    }
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $title . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head>'
        . '<body data-blocks-engine-node-id="b"><div class="site-header" data-blocks-engine-node-id="hr"><a class="logo" href="/" data-blocks-engine-node-id="lg">Example Shop</a>'
        . '<nav data-blocks-engine-node-id="n"><ul class="menu" data-blocks-engine-node-id="m">' . $items . '</ul></nav></div>'
        . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $title . '</h1><p data-blocks-engine-node-id="p">' . $title . ' copy.</p></main>'
        . '<footer data-blocks-engine-node-id="f"><p data-blocks-engine-node-id="fp">Example Shop, Main Street 1</p></footer></body></html>';
    $files[$path] = $html;
    if ('none' === $evidence) continue;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys(array('h', 'hd', 's', 'b', 'hr', 'lg', 'n', 'm', 'l1', 'a1', 'l2', 'a2', 'l3', 'a3', 'mn', 't', 'p', 'f', 'fp'), array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $selector = array('text' => '.site-header') + ('refused' === $evidence ? array('unmatched_reason' => 'unsupported') : array());
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => '.site-header', 'selectors' => array($selector))),
        'viewports' => array('desktop' => array(array(array('hr'))), 'mobile' => array(array(array('hr')))),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(1 === count($headers), 'One header part, got ' . count($headers) . '.');
$assert(str_contains($headers[0]['canonical_block_markup'], RuleMatchSelectorCompilation::CLASS_PREFIX), 'The header part keeps the compiled class for the routes whose stylesheet uses it.');
$assert(str_contains($headers[0]['canonical_block_markup'], 'site-header'), 'The header part keeps the authored class for the routes that kept the authored selector.');
$templates = ThemeTemplates::rendered($plan);
foreach (array('front-page', 'page') as $slug) {
    $assert(str_contains($templates[$slug] ?? '', '"slug":"header"'), 'The ' . $slug . ' template places the header part.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Example Shop'), $page['source_path'] . ' does not keep the header in its content.');
}
echo "rule-match-partial-shell-cluster: ok\n";
