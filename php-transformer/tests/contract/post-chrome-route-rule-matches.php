<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PostChromeRuleMatches;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$files = array(array('path' => 'index.html', 'content' => '<h1>Journal</h1><a href="/alpha.html">Alpha</a><a href="/beta.html">Beta</a>'));
$selector = 'aside .journal-note';
$files[] = array('path' => 'extra.css', 'content' => $selector . '{outline:3px solid rebeccapurple}');
foreach (array('alpha', 'beta') as $i => $slug) {
    $title = ucfirst($slug);
    $date = '2026-01-0' . ($i + 1);
    $path = $slug . '.html';
    $html = '<!doctype html><html><head><title>' . $title . '</title><script type="application/ld+json">{"@type":"BlogPosting","headline":"' . $title . '","datePublished":"' . $date . '"}</script>'
        . ($i ? '<link data-blocks-engine-node-id="sheet" rel="stylesheet" href="extra.css">' : '')
        . '</head><body><main><article><h1>' . $title . '</h1><time datetime="' . $date . '">' . $date . '</time>'
        . '<div class="entry-content" id="body-' . $slug . '"><p>Article for ' . $slug . '</p><p>End for ' . $slug . '</p></div>'
        . '<aside><div class="journal-note" data-blocks-engine-node-id="note"><p>Journal notice</p></div></aside></article></main></body></html>';
    $files[] = array('path' => $path, 'content' => $html);
    if (!$i) continue;
    $sidecar = box_tree_fixture_sidecar($path, $html, array('note' => array()));
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 'sheet', 'href' => 'extra.css')),
        'rules' => array(array('sheet' => 0, 'path' => array(0), 'selector' => $selector, 'selectors' => array(array('text' => $selector)))),
        'viewports' => array('desktop' => array(array(array('note'))), 'mobile' => array(array(array('note')))),
    );
    $sidecar['content'] = json_encode($tree, JSON_THROW_ON_ERROR);
    $files[] = $sidecar;
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$posts = array_column($plan['pages'], null, 'source_path');
$alpha = $posts['alpha.html']['route_template'] ?? 'single';
$beta = $posts['beta.html']['route_template'] ?? 'single';
if ($alpha !== $beta) throw new RuntimeException('Identical source chrome must share a template: ' . $alpha . ' vs ' . $beta);
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$marker = 'be-m-' . substr(hash('sha256', $selector), 0, 10);
if (!preg_match('/class="[^\"]*\bjournal-note\b[^\"]*\b' . $marker . '\b/', $templates[$alpha])) {
    throw new RuntimeException('The shared chrome must retain the compiled stylesheet hook on its original carrier.');
}
$assets = array_column($plan['assets'], 'content', 'target_path');
$routes = array();
foreach (array('alpha.html' => false, 'beta.html' => true) as $path => $outlined) {
    $css = '';
    foreach (ThemeBootstrap::documentStylesheets($plan, $path) as $sheet) {
        if ('editor' !== $sheet['stylesheet_target']) $css .= $assets[$sheet['target_path']] ?? '';
    }
    $routes[$path] = array('css' => $css, 'source' => array_column($files, 'content', 'path')[$path]);
    if ($outlined !== (str_contains($css, '.' . $marker) && str_contains($css, 'rebeccapurple'))) {
        throw new RuntimeException('Wrong compiled outline delivery for ' . $path);
    }
}
// The same selector can be delivered but match a different carrier. The
// union must not introduce that selector on a previously unmatched element.
$unmatched = '<div class="journal-note"></div><div class="other ' . $marker . '"></div>';
$matched = '<div class="journal-note ' . $marker . '"></div><div class="other"></div>';
if (null !== PostChromeRuleMatches::union(array('alpha' => $unmatched, 'beta' => $matched), array('alpha' => array($marker => true), 'beta' => array($marker => true)))) {
    throw new RuntimeException('A delivered hook must not be added to an unmatched carrier.');
}
if (in_array('--browser-fixture', $_SERVER['argv'] ?? array(), true)) {
    echo json_encode(array('markup' => $templates[$alpha], 'routes' => $routes, 'extra' => $files[1]['content']), JSON_THROW_ON_ERROR);
} else {
    echo "post chrome route rule matches: passed\n";
}
