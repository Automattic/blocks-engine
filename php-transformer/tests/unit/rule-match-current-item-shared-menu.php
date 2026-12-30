<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// The routes share one menu, and each marks its own item `active`. The
// capture's rule table names the one link `.navbar li.active > a` matched on
// each route. That link is whichever item was current, not a place in the
// menu: the shared menu must not make every route's item bold on every page.
// On phones every link is bold, and that stays on phones.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$menu = array('Home' => '/', 'About' => '/about/', 'Services' => '/services/', 'Contact' => '/contact/');
$print = '/services/print/';
$rules = array(
    '.navbar-nav' => array('m'),
    '.navbar li.active>a' => null,
    '.navbar-nav>li>a' => array('a1', 'a2', 'a3', 'a4'),
    '.navbar-nav>li>a:first-child' => array('a1', 'a2', 'a3', 'a4'),
    '.navbar-nav>li>a:last-child' => array('a1', 'a2', 'a4'),
    '.navbar a' => array('a1', 'a2', 'a3', 'a4', 'a5'),
);
$files = array('style.css' => '.navbar-nav{display:flex;list-style:none;margin:0}.navbar li.active>a{font-weight:700}.navbar-nav>li>a{display:block;padding:10px;color:#333}.navbar-nav>li>a:first-child{padding-right:5px}.navbar-nav>li>a:last-child{padding-right:15px}@media (max-width:990px){.navbar a{font-weight:700}}');
foreach ($menu + array('Print' => $print) as $active => $route) {
    $path = ltrim($route, '/') . 'index.html';
    $items = '';
    $current = 'a5';
    $position = 0;
    foreach ($menu as $label => $href) {
        ++$position;
        if ($label === $active) $current = 'a' . $position;
        $submenu = 'Services' === $label ? '<ul data-blocks-engine-node-id="sm"><li' . ('Print' === $active ? ' class="active"' : '') . ' data-blocks-engine-node-id="l5"><a href="' . $print . '" data-blocks-engine-node-id="a5">Print</a></li></ul>' : '';
        $items .= '<li' . ($label === $active ? ' class="active"' : '') . ' data-blocks-engine-node-id="l' . $position . '"><a href="' . $href . '" data-blocks-engine-node-id="a' . $position . '">' . $label . '</a>' . $submenu . '</li>';
    }
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $active . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head><body data-blocks-engine-node-id="b">'
        . '<header data-blocks-engine-node-id="tb"><a class="logo" href="/" data-blocks-engine-node-id="lg">Example Shop</a><div class="navbar" data-blocks-engine-node-id="n"><ul class="nav navbar-nav" data-blocks-engine-node-id="m">' . $items . '</ul></div></header>'
        . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $active . '</h1><p data-blocks-engine-node-id="p">' . $active . ' copy.</p></main></body></html>';
    $files[$path] = $html;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys(array('h', 'hd', 's', 'b', 'tb', 'lg', 'n', 'm', 'l1', 'a1', 'l2', 'a2', 'l3', 'a3', 'l4', 'a4', 'sm', 'l5', 'a5', 'mn', 't', 'p'), array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $matches = array_map(static fn(?array $ids): array => array($ids ?? array($current)), array_values($rules));
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array_map(static fn(string $selector, int $index): array => array('sheet' => 0, 'path' => '.navbar a' === $selector ? array($index, 0) : array($index), 'selector' => $selector, 'selectors' => array(array('text' => $selector))) + ('.navbar a' === $selector ? array('conditions' => array('@media (max-width: 990px)')) : array()), array_keys($rules), range(0, count($rules) - 1)),
        'viewports' => array('desktop' => $matches, 'mobile' => $matches),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$header = current(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(is_array($header) && 1 === preg_match('/blocks-engine-navigation-instance-[0-9a-f]+-\d+/', $header['canonical_block_markup'], $instance), 'The routes share one menu.');
$current = $phone = false;
foreach ($plan['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null) || str_contains((string) $asset['source_path'], 'editor')) continue;
    // Rules at any width are what is left once the conditional ones are out.
    $anyWidth = (string) preg_replace('/@media[^{]*(\{(?:[^{}]|(?1))*\})/', '', $asset['content']);
    $phone = $phone || 1 === preg_match('/@media \(max-width:990px\)\{(?:[^{}]*\{[^{}]*\})*[^{}]*navigation[^{}]*\{[^{}]*font-weight:700/', $asset['content']);
    preg_match_all('/([^{}]*)\{[^{}]*font-weight:700[^{}]*\}/', $anyWidth, $blocks);
    foreach ($blocks[1] as $selectors) {
        if (!str_contains($selectors, 'blocks-engine-navigation-instance-')) continue;
        $assert(str_contains($selectors, '[aria-current="page"]') && !str_contains($selectors, ':nth-child('), 'Only the current item is bold at every width: ' . trim($selectors));
        if (str_contains($selectors, $instance[0])) $current = true;
    }
}
$assert($current, 'The current item is bold.');
$assert($phone, 'Every item stays bold on phones.');
echo "rule-match-current-item-shared-menu: ok\n";
