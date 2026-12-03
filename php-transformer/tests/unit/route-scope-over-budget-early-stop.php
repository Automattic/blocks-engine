<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactFileIndex;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactStylesheets;

// Already-projected author sheets isolate the compose budget from HTML lowering.
// Every route carries the same subject, so a route dropping most of the rules
// needs guards on the shared sheet. Its legacy page copy is only a small delta.
$files = $projections = $primary = $markup = array();
for ($sheet = 0; $sheet < 3; ++$sheet) {
    $path = 'catalog-' . $sheet . '.css';
    $base = '';
    $alternate = '';
    for ($rule = 0; $rule < 500; ++$rule) {
        $base .= "p.card-$sheet{order:$rule}";
        if (0 === $rule % 50) $alternate .= "p.card-$sheet{z-index:$rule}";
    }
    $files[] = array('path' => $path, 'kind' => 'css', 'content' => $base);
    $primary[] = array('path' => $path, 'content' => $base);
    for ($route = 0; $route < 8; ++$route) {
        $owner = 'catalog-' . $route . '.html';
        $markup[$owner] = '<p class="card-0 card-1 card-2">Catalog item</p>';
        $projections[] = array('path' => $path, 'owner' => $owner, 'content' => 0 === $route % 2 ? $base : $alternate);
    }
}
$diagnostics = array();
$stylesheets = new ArtifactStylesheets(new ArtifactFileIndex());
$output = $stylesheets->applyAuthorStylesheetProjections($files, $projections, $primary, '', $markup, $diagnostics);

// Trunk emits three shared sheets and four page copies per sheet. Pin paths,
// order, and every CSS byte, independently of the early-stop diagnostic.
$css = array_column($output, 'content', 'path');
if (15 !== count($css) || '52ac80f6de72488312f23ab86dc6d6b04e2d933fe205aaf5d819c96e7d1b8c08' !== hash('sha256', serialize($css))) {
    throw new RuntimeException('Over-budget compose changed the shared sheet or page copies.');
}
if (3 !== count($diagnostics)) throw new RuntimeException('Expected a fallback for each shared sheet.');
foreach ($diagnostics as $diagnostic) {
    if ('author_stylesheet_route_scope_fallback' !== $diagnostic['code']
        || !preg_match('/add (\d+) cached-sheet bytes accumulated at early stop, over budget 8192\b/', $diagnostic['message'], $bytes)
        || (int) $bytes[1] <= 8192 || (int) $bytes[1] >= 17790) {
        throw new RuntimeException('Expected variant rendering to stop before the full 17790 bytes of growth: ' . $diagnostic['message']);
    }
}
echo "Route scope over-budget early stop passed\n";
