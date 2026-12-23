<?php
declare(strict_types=1);

/**
 * Capture aliases of route-state classes do not split the shared header.
 *
 * Every route carries one header: a logo, a desktop menu marking the served
 * route's item `menu-item-current`, and a submenu panel disclosing it. One
 * route discloses the panel with literal `open` / `menu-item-current`
 * classes; others carry the responsive capture aliases (named by the class's
 * hash) that stand for the same classes seen only in the small-viewport
 * document. Route state is not chrome identity, so every route shares one
 * header part: none keeps its header in post content behind a header-less
 * route template, and none gets its own header variant.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$alias = static fn(string $token): string => CaptureEvidence::RESPONSIVE_CLASS_PREFIX . substr(hash('sha256', $token), 0, 12);
$routes = array(
    '/' => array('website/index.html', 'Home', 'none'),
    '/alpha.html' => array('website/alpha.html', 'Alpha', 'literal'),
    '/beta.html' => array('website/beta.html', 'Beta', 'alias'),
    '/gamma.html' => array('website/gamma.html', 'Gamma', 'alias'),
    '/delta.html' => array('website/delta.html', 'Delta', 'none'),
);
$files = array(array('path' => 'website/style.css', 'content' => '.top{display:flex;justify-content:space-between;padding:16px}.desktop-nav ul{display:flex;gap:16px;list-style:none}.menu-wrap{display:none;position:absolute}.banner{padding:40px;background:#223;color:#fff}.footer-wrap{padding:24px;background:#eee}'));
foreach ($routes as $url => [$path, $title, $state]) {
    // Each panel item is a desktop-only copy and a mobile-only copy; only the
    // mobile copy marks the served route, literally or by alias.
    $item = static function (string $href, string $label) use ($url, $state, $alias): string {
        $current = $href !== $url ? '' : array('literal' => ' nav-current', 'alias' => ' ' . $alias('nav-current'), 'none' => '')[$state];
        $link = '<a class="menu-link" href="' . $href . '">' . $label . '</a>';
        return '<li class="menu-item ' . CaptureEvidence::DESKTOP_ONLY_CLASS . '">' . $link . '</li>'
            . '<li class="menu-item ' . CaptureEvidence::MOBILE_ONLY_CLASS . $current . '">' . $link . '</li>';
    };
    $desktop = static fn(string $href, string $label): string => '<li' . ($href === $url ? ' class="active"' : '') . '><a href="' . $href . '">' . $label . '</a></li>';
    $panel = 'menu-wrap' . array('literal' => ' open', 'alias' => ' ' . $alias('open'), 'none' => '')[$state];
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<div class="wrapper"><div class="site-top"><div class="top"><div class="logo"><a href="/">Example Firm</a></div>'
        . '<nav class="desktop-nav"><ul>' . $desktop('/', 'Home') . $desktop('/alpha.html', 'Alpha') . $desktop('/beta.html', 'Beta') . $desktop('/gamma.html', 'Gamma') . $desktop('/delta.html', 'Delta') . '</ul></nav></div>'
        . '<div class="menus"><div class="' . $panel . '"><ul class="menu">' . $item('/alpha.html', 'Alpha') . $item('/beta.html', 'Beta') . $item('/gamma.html', 'Gamma') . $item('/delta.html', 'Delta') . '</ul></div></div></div>'
        . '<div class="banner"><h2>Example Firm</h2><p>Advice that protects ideas.</p></div>'
        . '<div class="main-wrap"><main><h1>' . $title . '</h1><p>Body copy for ' . $title . '.</p></main></div>'
        . '<div class="footer-wrap"><footer><p>Example Firm, 1 Main Street</p></footer></div></div></body></html>';
    $files[] = array('path' => $path, 'content' => $html);
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];

$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'Route state classes and their capture aliases split the header into parts: ' . implode(', ', array_column($headers, 'slug')));
$paths = $headers[0]['placement']['source_paths'] ?? array();
sort($paths);
$expected = array_column($routes, 0);
sort($expected);
$assert($expected === $paths, 'The shared header comes from every route: ' . json_encode($paths));
$assert(!str_contains($headers[0]['canonical_block_markup'], CaptureEvidence::RESPONSIVE_CLASS_PREFIX), 'The shared header keeps no route state alias.');

foreach ($plan['pages'] as $page) {
    $assert(!isset($page['route_template']), $page['source_path'] . ' gets its own template instead of the shared header: ' . ($page['route_template'] ?? ''));
    $assert(!str_contains($page['canonical_block_markup'], 'menu-wrap') && !str_contains($page['canonical_block_markup'], 'Example Firm</a>'), $page['source_path'] . ' keeps header chrome in post content.');
}
foreach ($plan['templates'] as $template) {
    if (in_array($template['slug'], array('index', 'page', 'single', '404'), true)) $assert(str_contains($template['canonical_block_markup'], '"slug":"header"'), $template['slug'] . ' does not render the shared header.');
}

// Without a header landmark the shared header is found from the routes'
// repeated edge. The front page discloses nothing; each inner route carries
// aliases of the open panel and of its own current item, plus that item's
// literal current class on the desktop copy. The front page shares the
// header rather than keeping it in post content.
$edgeRoutes = array('index' => 'Home', 'about' => 'About', 'visit' => 'Visit', 'events' => 'Events');
$edgePage = static function (string $current) use ($edgeRoutes, $alias): string {
    $menu = '';
    foreach ($edgeRoutes as $slug => $label) {
        $link = '<a class="menu-link" href="' . $slug . '.html">' . $label . '</a>';
        $menu .= '<li class="menu-item ' . CaptureEvidence::DESKTOP_ONLY_CLASS . ($slug === $current ? ' nav-current' : '') . '">' . $link . '</li>'
            . '<li class="menu-item ' . CaptureEvidence::MOBILE_ONLY_CLASS . ($slug === $current ? ' ' . $alias('nav-current') : '') . '">' . $link . '</li>';
    }
    $panel = 'menu-wrap' . ('index' === $current ? '' : ' ' . $alias('open'));
    return '<!doctype html><html><head><title>' . $edgeRoutes[$current] . '</title><style>.banner{display:flex;justify-content:space-between;padding:16px}.menu-wrap{display:none}footer{background:#eee}</style></head><body>'
        . '<div class="site"><div class="banner"><a class="brand" href="index.html">Harbor Parish</a><div class="menus"><div class="' . $panel . '"><ul class="menu">' . $menu . '</ul></div></div></div>'
        . '<main><section><h2>' . $edgeRoutes[$current] . ' welcome</h2><p>' . $edgeRoutes[$current] . ' body copy.</p></section></main>'
        . '<footer><p>Harbor Parish, 1 Shore Road</p></footer></div></body></html>';
};
$edgeFiles = array();
foreach (array_keys($edgeRoutes) as $slug) $edgeFiles['website/' . $slug . '.html'] = $edgePage($slug);
$edgePlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $edgeFiles))->toWordPressSitePlanView()['wordpress_site_plan'];
$edgeHeaders = array_values(array_filter($edgePlan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($edgeHeaders), 'Route state aliases split the edge header into parts: ' . implode(', ', array_column($edgeHeaders, 'slug')));
$edgePaths = $edgeHeaders[0]['placement']['source_paths'] ?? array();
sort($edgePaths);
$assert(array('website/about.html', 'website/events.html', 'website/index.html', 'website/visit.html') === $edgePaths, 'The edge header comes from every route, the front page included: ' . json_encode($edgePaths));
foreach ($edgePlan['pages'] as $page) {
    $assert(!str_contains($page['canonical_block_markup'], 'Harbor Parish</a>'), $page['source_path'] . ' keeps header chrome in post content.');
}

echo "shell route state aliases shared header: ok\n";
