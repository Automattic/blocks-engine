<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// One header reaches routes in two ways: an included part with a linked
// stylesheet, and inline markup carrying the same rules in a <style> block.
// Only the include routes share a stylesheet, so only they join the isolated
// shell compilation. Inline routes compile the same header in their own page
// context; that equal route-compiled identity must keep them in the shared
// header rather than leave their copy in post content.
$links = array('Home' => '/index.html', 'Work' => '/work/index.html', 'About' => '/about/index.html');
$header = static function (?string $current) use ($links): string {
    if ('Shop' === $current) $links['Shop'] = '/shop/index.html';
    $items = '';
    foreach ($links as $label => $href) {
        $items .= '<li><a href="' . $href . '"' . ($label === $current ? ' aria-current="page"' : '') . '>' . $label . '</a></li>';
    }
    return '<header id="site-header"><p class="brand">Studio</p><nav aria-label="Site"><ul class="menu">' . $items . '</ul></nav></header>';
};
$headerCss = '#site-header{display:flex;justify-content:space-between;align-items:center;padding:12px 24px}#site-header .menu{display:flex;gap:16px;list-style:none;margin:0}';
// Route-local style blocks also carry a header rule, so the isolated
// compilation (which keeps only stylesheets common to its members) differs
// from every route's own compilation.
$routeCss = '#site-header .menu{justify-content:flex-end}';
$files = array('parts/header.html' => $header(null), 'assets/header.css' => $headerCss);
$routes = array(
    'index.html' => null,
    'work/a/index.html' => null,
    'work/b/index.html' => null,
    'work/c/index.html' => null,
    'work/d/index.html' => null,
    'work/index.html' => 'Work',
    'about/index.html' => 'About',
    // A genuinely different header keeps more than one shell identity in play.
    'shop/index.html' => 'Shop',
);
// Both candidate paths: a plain page landmark (behind a route-specific notice,
// so no repeated route edge claims it first) and a landmark inside a captured
// desktop device document.
$shapes = array(
    'page landmark' => static fn(string $path, string $shell): string => '<div class="site"><p class="notice">Notice for ' . $path . '</p>' . $shell,
    'device document' => static fn(string $path, string $shell): string => '<div class="site data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $shell,
);
foreach ($shapes as $shape => $open) {
    $shapeFiles = $files;
    foreach ($routes as $path => $current) {
        $local = '.page-' . substr(hash('sha256', $path), 0, 8) . '{color:#333}' . $routeCss;
        $head = null === $current ? '<link rel="stylesheet" href="/assets/header.css"><style>' . $local . '</style>' : '<style>' . $local . $headerCss . '</style>';
        $shell = null === $current ? '<!--#include virtual="/parts/header.html" -->' : $header($current);
        $shapeFiles[$path] = '<!doctype html><html><head><title>' . $path . '</title>' . $head . '</head><body>' . $open($path, $shell) . '<main><h1>' . $path . '</h1></main></div></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $shapeFiles))->toWordPressSitePlanView()['wordpress_site_plan'];
    $pages = array_column($plan['pages'], null, 'source_path');
    foreach (array('index.html', 'work/a/index.html', 'work/index.html', 'about/index.html') as $path) {
        if (str_contains($pages[$path]['canonical_block_markup'], '"anchor":"site-header"')) {
            throw new RuntimeException("{$shape}: {$path} must reference the shared header, not keep it in post content.");
        }
    }
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['slug'] ?? null)));
    $sources = array_keys($headers[0]['provenance']['sources'] ?? array());
    sort($sources);
    $expected = array('about/index.html', 'index.html', 'work/a/index.html', 'work/b/index.html', 'work/c/index.html', 'work/d/index.html', 'work/index.html');
    if (1 !== count($headers) || $expected !== $sources) {
        throw new RuntimeException("{$shape}: include and inline routes with one compiled header must share one header part; got " . json_encode($sources) . '.');
    }
}
echo "Shared header style-delivery membership contract passed.\n";
