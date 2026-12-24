<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__) . '/contract/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// A rule compiled to a class on one route only is gated as a pair:
// `:where(:root:is(.be-r-…)) .x` below the root and `.x:where(:root:is(.be-r-…))`
// as the root. That route's own stylesheet copy knows the gate holds, so the
// pair selects every `.x`: it ships as one plain arm. That is true whatever
// classes a script of unknown bytes adds to the root.
$css = '';
$parts = '';
$ids = array('h', 'hd', 's', 'b', 'mn', 't', 'sc');
$rules = array();
$matches = array();
for ($i = 0; $i < 60; ++$i) {
    $css .= "section.intro div.part-{$i} p{--sample-{$i}:{$i};letter-spacing:" . ($i / 100) . "px;padding-top:{$i}px}";
    $parts .= "<div class=\"part-{$i}\" data-blocks-engine-node-id=\"d{$i}\"><p data-blocks-engine-node-id=\"p{$i}\">Part {$i}</p></div>";
    array_push($ids, "d{$i}", "p{$i}");
    $matches[] = array(array("p{$i}"));
}
$files = array('style.css' => $css);
foreach (array('index.html' => false, 'about/index.html' => true, 'contact/index.html' => true) as $path => $refused) {
    $html = '<!doctype html><html data-blocks-engine-node-id="h"><head data-blocks-engine-node-id="hd"><title>' . $path . '</title><link rel="stylesheet" href="/style.css" data-blocks-engine-node-id="s"></head><body data-blocks-engine-node-id="b"><main data-blocks-engine-node-id="mn"><h1 data-blocks-engine-node-id="t">' . $path . '</h1><section class="intro" data-blocks-engine-node-id="sc">' . $parts . '</section></main><script src="https://cdn.example.net/unknown.js"></script></body></html>';
    $files[$path] = $html;
    $sidecar = box_tree_fixture_sidecar($path, $html, array_fill_keys($ids, array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'href' => '/style.css')),
        'rules' => array_map(static fn(int $i): array => array('sheet' => 0, 'path' => array($i), 'selector' => "section.intro div.part-{$i} p", 'selectors' => array(array('text' => "section.intro div.part-{$i} p") + ($refused ? array('unmatched_reason' => 'unsupported') : array()))), array_keys($matches)),
        'viewports' => array('desktop' => $matches, 'mobile' => $matches),
    );
    $files[$sidecar['path']] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$copies = 0;
foreach ($plan['assets'] as $asset) {
    $content = (string) ($asset['content'] ?? '');
    if ('css' !== $asset['kind'] || !str_contains($content, '--sample-')) continue;
    if (!empty($asset['stylesheet_instances'])) {
        $assert(1 === preg_match('/:where\((:root:is\(\.be-r-[0-9a-f]+\))\) (\.be-m-[^,{]+),\2:where\(\1\)/', $content), 'Fixture gates a rule-match class as a pair');
        continue;
    }
    if (!str_contains($content, '.be-m-')) continue;
    ++$copies;
    $assert(!str_contains($content, ':where(:root'), 'A pair of root guards that always holds ships as one plain arm: ' . substr($content, 0, 600));
}
$assert(1 === $copies, 'The route that compiled the class gets its own copy');
echo "Route root guard pairs ship as one plain arm\n";
