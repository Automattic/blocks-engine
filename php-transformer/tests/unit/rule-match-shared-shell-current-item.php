<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Three routes share one header bar; each marks its own menu item `active`.
// The front page's capture refused `.navbar-nav`, the other routes compiled
// it to a rule-match class. The front page takes the shared copy of the
// header, so the current-item rule written for that copy's menu must reach
// the front page too.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$routes = array('index.html' => array('Home', false), 'about/index.html' => array('About', true), 'contact/index.html' => array('Contact', true));
$files = array('style.css' => '.navbar-nav{display:flex;list-style:none;margin:0}.navbar-nav>li>a{display:block;padding:10px;color:#333}.navbar-nav>.active>a{background:#f8ba16;color:#fff}');
foreach ($routes as $path => [$active, $compiled]) {
    $items = '';
    $i = 0;
    foreach (array('Home' => '/', 'About' => '/about/', 'Contact' => '/contact/') as $label => $href) {
        ++$i;
        $items .= '<li' . ($label === $active ? ' class="active"' : '') . ' data-blocks-engine-node-id="l' . $i . '"><a href="' . $href . '" data-blocks-engine-node-id="a' . $i . '">' . $label . '</a></li>';
    }
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $active . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head><body data-blocks-engine-node-id="b">'
        . '<div class="topbar" data-blocks-engine-node-id="tb"><a class="logo" href="/" data-blocks-engine-node-id="lg">Example Shop</a><nav class="navbar" data-blocks-engine-node-id="n"><ul class="nav navbar-nav" data-blocks-engine-node-id="m">' . $items . '</ul></nav></div>'
        . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $active . '</h1><p data-blocks-engine-node-id="p">' . $active . ' copy.</p></main>'
        . '<footer data-blocks-engine-node-id="f"><p data-blocks-engine-node-id="fp">Example Shop, Main Street 1</p></footer></body></html>';
    $files[$path] = $html;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys(array('h', 'hd', 's', 'b', 'tb', 'lg', 'n', 'm', 'l1', 'a1', 'l2', 'a2', 'l3', 'a3', 'mn', 't', 'p', 'f', 'fp'), array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $selector = array('text' => '.navbar-nav') + ($compiled ? array() : array('unmatched_reason' => 'unsupported'));
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => '.navbar-nav', 'selectors' => array($selector))),
        'viewports' => array('desktop' => array(array(array('m'))), 'mobile' => array(array(array('m')))),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$header = current(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(is_array($header), 'The header bar is a template part.');
$assert(str_contains(ThemeTemplates::rendered($plan)['front-page'] ?? '', '"slug":"' . $header['slug'] . '"'), 'The front page renders the shared header.');
$assert(1 === preg_match('/blocks-engine-navigation-instance-[0-9a-f]+-\d+/', $header['canonical_block_markup'], $instance), 'The shared menu has an instance class.');
$front = current(array_filter($plan['pages'], static fn(array $page): bool => 'index.html' === $page['source_path']));
$frontRoute = preg_split('/\s+/', (string) ($front['document_metadata']['root_attributes']['class'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: array();

// A rule arm applies on the front page unless a route gate leaves it out:
// one that excludes a front-page route class, or requires one it lacks.
$applies = static function (string $arm) use ($frontRoute): bool {
    preg_match_all('/:not\(\.(be-rs?-[0-9a-f]+)\)/', $arm, $excluded);
    if (array() !== array_intersect($excluded[1], $frontRoute)) return false;
    preg_match_all('/(?<!:not\()\.(be-rs?-[0-9a-f]+)/', preg_replace('/:not\([^()]*\)/', '', $arm) ?? $arm, $required);
    return array() === array_diff($required[1], $frontRoute);
};
$current = false;
foreach ($plan['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? null) || !is_string($asset['content'] ?? null)) continue;
    preg_match_all('/([^{}]*)\{([^}]*)\}/', $asset['content'], $rules, PREG_SET_ORDER);
    foreach ($rules as [, $selectors, $declarations]) {
        if (!str_contains($declarations, '#f8ba16')) continue;
        foreach (preg_split('/,(?![^()]*\))/', $selectors) ?: array() as $arm) {
            if (str_contains($arm, $instance[0]) && str_contains($arm, 'aria-current') && $applies($arm)) $current = true;
        }
    }
}
$assert($current, 'The current-item rule for the shared menu applies on the front page.');
echo "rule-match-shared-shell-current-item: ok\n";
