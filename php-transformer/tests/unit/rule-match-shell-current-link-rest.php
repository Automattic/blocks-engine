<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

// Three routes share one header. The menu marks the served route's link with
// a class swap only (`is-here`), so the shell reads each link's resting look
// from the routes it does not name. Rule-match compilation runs per route:
// the about and contact captures compile `.menu a`, the home capture refused
// it. A link's look on the home page then lacks the compiled class its look
// on the other route has. That is the same resting look: without reading it
// as one, the current link keeps its current look and every route gets its
// own header.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$routes = array(
    'index.html' => array('Home', '/', 'refused'),
    'about/index.html' => array('About', '/about/', 'compiled'),
    'contact/index.html' => array('Contact', '/contact/', 'compiled'),
);
$files = array('style.css' => '.menu a{color:#333;padding:4px 8px}.is-here{background:#fe3;color:#000}');
$ids = array('h', 'hd', 's', 'b', 'hr', 'lg', 'n', 'a1', 'a2', 'a3', 'mn', 't', 'p', 'f', 'fp');
foreach ($routes as $path => [$title, $served, $evidence]) {
    $links = '';
    foreach (array('Home' => '/', 'About' => '/about/', 'Contact' => '/contact/') as $label => $href) {
        $links .= '<a href="' . $href . '"' . ($href === $served ? ' class="is-here"' : '') . ' data-blocks-engine-node-id="a' . (substr_count($links, '<a') + 1) . '">' . $label . '</a> ';
    }
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $title . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head>'
        . '<body data-blocks-engine-node-id="b"><header data-blocks-engine-node-id="hr"><p class="logo" data-blocks-engine-node-id="lg">Example Studio</p>'
        . '<nav class="menu" data-blocks-engine-node-id="n">' . $links . '</nav></header>'
        . '<main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $title . '</h1><p data-blocks-engine-node-id="p">' . $title . ' copy.</p></main>'
        . '<footer data-blocks-engine-node-id="f"><p data-blocks-engine-node-id="fp">Main Street 1</p></footer></body></html>';
    $files[$path] = $html;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys($ids, array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $selector = array('text' => '.menu a') + ('refused' === $evidence ? array('unmatched_reason' => 'unsupported') : array());
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => '.menu a', 'selectors' => array($selector))),
        'viewports' => array('desktop' => array(array(array('a1', 'a2', 'a3'))), 'mobile' => array(array(array('a1', 'a2', 'a3')))),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']));
$assert(1 === count($headers), 'One header part, got ' . count($headers) . ': ' . json_encode(array_column($headers, 'slug')));
$templates = ThemeTemplates::rendered($plan);
foreach (array('front-page', 'page') as $slug) {
    $assert(str_contains($templates[$slug] ?? '', '"slug":"' . $headers[0]['slug'] . '"'), 'The ' . $slug . ' template places the header part.');
}
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Example Studio'), $page['source_path'] . ' does not keep the header in its content.');
}
echo "rule-match-shell-current-link-rest: ok\n";
