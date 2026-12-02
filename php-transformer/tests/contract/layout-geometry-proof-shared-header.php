<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\LayoutGeometryProof;

// A capture measures the same header wrapper on every route and proves on
// each that it reduces onto its child with the same corrective CSS. Each
// route's proof has its own source hash, but the carrier class must name the
// rule it applies: per-route class names would make every route's header
// differ, so no header cluster dominates and the header stays page content.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$header = '<header class="site-header"><div class="brand-shell" data-hook="static-carrier" style="width:80%"><div class="brand-target"><p>Site name</p><p>Site tagline</p></div></div><nav class="site-nav"><a href="/index.html">Home</a><a href="/page-a/index.html">Page A</a><a href="/page-b/index.html">Page B</a></nav></header>';
$routes = array('index.html' => 'Home', 'page-a/index.html' => 'Page A', 'page-b/index.html' => 'Page B');
$boxes = array(array('viewport' => 1440, 'state' => 'default', 'source' => array('x' => 0, 'y' => 0, 'width' => 1152, 'height' => 48), 'simulated' => array('x' => 0, 'y' => 0, 'width' => 1152, 'height' => 48)));
$wrapperSelector = 'div:nth-of-type(1) > main:nth-of-type(1) > header:nth-of-type(1) > div:nth-of-type(1)';
$files = array(); $nodes = array(); $reductions = array();
foreach ($routes as $path => $title) {
    // An app shell: the header sits inside the page's own scrolling main, so
    // each route compiles its own copy of it.
    $html = '<!DOCTYPE html><html><head><title>' . $title . '</title><style>html,body{height:100%;overflow:hidden;margin:0}.scroller{height:100vh;overflow-y:auto}</style></head><body><div id="app"><main class="scroller">' . $header . '<section><h1>' . $title . '</h1><p>' . $title . ' body copy.</p></section><footer class="site-footer"><p>Footer text</p></footer></main></div></body></html>';
    $files[$path] = $html;
    $id = substr(hash('sha256', $path), 0, 8);
    $nodes[] = array('id' => 'wrapper-' . $id, 'source_path' => $path, 'source_hash' => hash('sha256', $html), 'selector' => $wrapperSelector, 'boxes' => $boxes);
    $nodes[] = array('id' => 'target-' . $id, 'source_path' => $path, 'source_hash' => hash('sha256', $html), 'selector' => $wrapperSelector . ' > div:nth-of-type(1)', 'boxes' => $boxes);
    $reductions[] = array('wrapper' => 'wrapper-' . $id, 'target' => 'target-' . $id, 'kind' => 'generic', 'invariants' => array('selectors' => true, 'runtime' => true, 'semantics' => true, 'viewports' => true), 'corrective_css' => array('declarations' => array(array('property' => 'display', 'value' => 'flex'))));
}
$files['layout-geometry-proof.json'] = array('content' => json_encode(array('schema' => LayoutGeometryProof::SCHEMA, 'nodes' => $nodes, 'reductions' => $reductions)), 'kind' => 'json');
$artifact = array('entrypoint' => 'index.html', 'entrypoints' => array_keys($routes), 'reports' => array('layout-geometry-proof.json'), 'files' => $files);

$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared($artifact);
$pages = $compiler->preparePages($artifact, $shared);
$result = $compiler->compose($shared, array_values($compiler->compilePreparedPages($shared, array_values($pages))))->toArray();
$plan = $result['source_reports']['wordpress_site_plan'];

$assert(count($routes) <= count($result['source_reports']['layout_geometry_proof'] ?? array()), 'Every route applies its header proof.');
$parts = array_column($plan['template_parts'], null, 'slug');
$assert(isset($parts['header']) && 1 === count(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'])), 'The proven header becomes one shared part.');
$assert(0 < preg_match_all('/be-layout-proof-[a-f0-9]{32}/', $parts['header']['canonical_block_markup'], $carriers) && 1 === count(array_unique($carriers[0])), 'The header part keeps one proof carrier.');
foreach ($plan['templates'] as $template) $assert(str_contains($template['canonical_block_markup'], '"slug":"header"'), $template['slug'] . ' references the shared header.');
foreach ($plan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Site name'), 'Page content keeps no header copy: ' . $page['source_path']);
    $assert(str_contains($page['canonical_block_markup'], 'body copy.'), 'Route content remains page-owned.');
}
$assert(!in_array('wordpress_site_plan_shell_retained_ambiguous', array_column($plan['diagnostics'], 'code'), true), 'The header shell is not reported ambiguous.');

echo "Layout geometry proof shared header contract passed\n";
