<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\LayoutGeometryProof;

// A capture producer ships measured wrapper reductions as the declared root
// `layout-geometry-proof.json` report, not as an inline artifact key. The
// engine's own route-state projection then rewrites navigation attributes in
// the measured document before conversion. Neither step may silently discard
// the proof: the measured wrapper must coalesce exactly as the inline,
// byte-identical contract does.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$nav = static fn(string $current): string => '<header><nav class="site-nav"><a href="/index.html"' . ('home' === $current ? ' class="active"' : '') . '>Home</a><a href="/about/index.html"' . ('about' === $current ? ' class="active"' : '') . '>About</a></nav></header>';
$home = '<!DOCTYPE html><html><body>' . $nav('home') . '<main><div class="proof-shell" data-hook="static-carrier" style="width:80%"><div class="proof-target"><p>Copy</p><p>More copy</p></div></div></main></body></html>';
$about = '<!DOCTYPE html><html><body>' . $nav('about') . '<main><div class="proof-shell" style="width:80%"><div class="proof-target"><p>About</p><p>More about</p></div></div></main></body></html>';
$boxes = array(array('viewport' => 1440, 'state' => 'default', 'source' => array('x' => 0, 'y' => 0, 'width' => 1152, 'height' => 48), 'simulated' => array('x' => 0, 'y' => 0, 'width' => 1152, 'height' => 48)));
$wrapperSelector = 'main:nth-of-type(1) > div:nth-of-type(1)';
$report = static function (array $documents) use ($boxes, $wrapperSelector): array {
    $nodes = $reductions = array();
    foreach ($documents as $path => $html) {
        $node = array('source_path' => $path, 'source_hash' => hash('sha256', $html), 'boxes' => $boxes);
        $nodes[] = $node + array('id' => 'wrapper-' . count($reductions), 'selector' => $wrapperSelector);
        $nodes[] = $node + array('id' => 'target-' . count($reductions), 'selector' => $wrapperSelector . ' > div:nth-of-type(1)');
        $reductions[] = array('wrapper' => 'wrapper-' . count($reductions), 'target' => 'target-' . count($reductions), 'kind' => 'generic', 'invariants' => array('selectors' => true, 'runtime' => true, 'semantics' => true, 'viewports' => true), 'corrective_css' => array('declarations' => array(array('property' => 'display', 'value' => 'block'))));
    }
    return array('schema' => LayoutGeometryProof::SCHEMA, 'nodes' => $nodes, 'reductions' => $reductions);
};
// A producer hashes the source files, and a file may leave out the tags that
// normalization writes. One stale node rejects the proof for every page.
$withoutTags = static fn(string $html): string => str_replace(array('<html><body>', '</body></html>'), '', $html);
$artifactOf = static function (array $documents, array $measured) use ($report): array {
    $files = array(array('path' => LayoutGeometryProof::REPORT_PATH, 'content' => json_encode($report($measured)), 'kind' => 'json'));
    foreach ($documents as $path => $html) $files[] = array('path' => str_replace('-2', '', $path), 'content' => $html, 'kind' => 'html');
    return array('entrypoint' => 'index.html', 'entrypoints' => array_keys($documents), 'reports' => array(LayoutGeometryProof::REPORT_PATH), 'files' => $files);
};
$compiler = new ArtifactCompiler();
foreach (array(
    'every tag written' => array('index.html' => $home, 'about/index.html' => $about),
    'one page without a body tag' => array('index.html' => $home, 'about/index.html' => $withoutTags($about)),
    // A second file at the same path is renamed, and its measurements use that name.
    'a renamed page without a body tag' => array('index.html' => $home, 'about/index.html' => $about, 'about/index-2.html' => $withoutTags($about)),
) as $name => $documents) {
    $artifact = $artifactOf($documents, $documents);
    $shared = $compiler->prepareShared($artifact);
    $pages = $compiler->preparePages($artifact, $shared);
    $result = $compiler->compose($shared, array_values($compiler->compilePreparedPages($shared, array_values($pages))))->toArray();
    $applied = $result['source_reports']['layout_geometry_proof'] ?? array();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    foreach ($result['pages'] ?? array() as $page) $markup .= (string) ($page['serialized_blocks'] ?? $page['content'] ?? '');

    $assert(!in_array('layout_geometry_proof_identity_stale', array_column($result['diagnostics'] ?? array(), 'code'), true), $name . ': the declared capture report validates against the measured source documents.');
    $assert(array_keys($documents) === array_column($applied, 'source_path') && array($wrapperSelector) === array_unique(array_column($applied, 'wrapper_selector')), $name . ': a proof declared as the capture report is applied to each measured wrapper, even after route-state projection rewrites the document.');
    $assert(!str_contains($markup, 'proof-shell') && str_contains($markup, 'proof-target') && 1 === preg_match('/be-layout-proof-[a-f0-9]{32}/', $markup), $name . ': each measured wrapper coalesces onto its target with the proof-owned corrective carrier.');
}

// Page plans composed before they are compiled are normalized again. The source
// hash still counts there, unless another step also changed the page.
foreach (array('only its tags written' => str_replace($nav('home'), '', $home), 'its navigation projected too' => $home) as $name => $document) {
    $document = $withoutTags($document);
    $artifact = $artifactOf(array('index.html' => $document, 'about/index.html' => $about), array('index.html' => $document));
    $shared = $compiler->prepareShared($artifact);
    $result = $compiler->compose($shared, array_values($compiler->preparePages($artifact, $shared)))->toArray();
    $stale = in_array('layout_geometry_proof_identity_stale', array_column($result['diagnostics'] ?? array(), 'code'), true);
    $assert(('only its tags written' === $name) === !$stale, $name . ': a prepared page keeps its measurements only while nothing else changed it.');
}

// A page sent as base64 is known by the hash of its base64, line breaks included.
$encoded = base64_encode($withoutTags($home) . "\r\n");
$artifact = $artifactOf(array('index.html' => ''), array('index.html' => $encoded));
$artifact['files'][1] = array('path' => 'index.html', 'content_base64' => $encoded, 'kind' => 'html');
$applied = $compiler->compile($artifact)->toArray()['source_reports']['layout_geometry_proof'] ?? array();
$assert(array('index.html') === array_column($applied, 'source_path'), 'a base64 page without a body tag keeps its measurements.');

echo "Layout geometry proof capture report contract passed\n";
