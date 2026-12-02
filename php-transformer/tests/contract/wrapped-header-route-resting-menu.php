<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;

/*
 * theme_page_shell_copy (#5650): one route wraps the same site header in a
 * pinned layer, so its menu sits at another DOM path. Route-resting menu
 * evidence must still pair that menu with the other routes' copies, or the
 * wrapped route's source header splits from the cluster and a page keeps its
 * own header copy instead of the shared theme header part.
 */
$routes = array('index.html' => '/', 'about/index.html' => '/about/', 'privacy-policy/index.html' => '/privacy-policy/', 'terms/index.html' => '/terms/');
$files = array();
foreach ($routes as $source => $path) {
    $items = '';
    foreach (array('/about/' => 'About', '/work/' => 'Work', '/contact/' => 'Contact') as $href => $label) {
        $current = $href === $path;
        $items .= '<li><div class="item' . ($current ? ' menu__item--selected' : '') . '"><a href="' . $href . '"' . ($current ? ' aria-current="page"' : '') . '>' . $label . '</a></div></li>';
    }
    $header = '<header id="site-header" class="site-header"><a class="brand" href="/"><img src="/logo.png" alt="Shared brand"></a><div class="menu" role="navigation"><ul>' . $items . '</ul></div></header>';
    if ('/' === $path) $header = '<div id="site-header-pinned" class="pinned">' . $header . '</div>';
    $files[] = array('path' => $source, 'content' => '<!doctype html><html><head><title>' . $source . '</title><style>.site-header{display:flex;justify-content:space-between;padding:12px;background:#f4f4f4}.menu ul{display:flex;gap:16px;list-style:none;margin:0}.menu__item--selected a{color:#c00}.pinned{position:sticky;top:0}main h1{color:#' . substr(hash('sha256', $path), 0, 6) . '}</style></head><body>'
        . $header . '<main><h1>' . $source . '</h1><p>Route content.</p></main><footer class="site-footer"><p>Shared footer</p></footer></body></html>');
}

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$parts = array_column($plan['template_parts'], null, 'slug');
$templates = ThemeTemplates::rendered($plan);
$headerRefs = static function (string $markup) use ($parts): array {
    preg_match_all('/<!-- wp:template-part (\{.*?\}) \/-->/', $markup, $matches);
    return array_values(array_filter(array_map(static fn(string $json): string => (string) json_decode($json, true)['slug'], $matches[1]), static fn(string $slug): bool => 'header' === ($parts[$slug]['area'] ?? null)));
};

foreach ($plan['pages'] as $page) {
    if (1 === preg_match('/<header[ >]/', (string) $page['canonical_block_markup'])) throw new RuntimeException("{$page['source_path']} keeps its own copy of the site header.");
    if (array() === $headerRefs($templates[TemplateSlugs::forPage($page)] ?? $templates['page'])) throw new RuntimeException("{$page['source_path']} must render a header template part.");
}
// The served item is route state, not authored chrome: only its current
// route may own a variant; every other route, wrapped or not, shares `header`.
$sharedRoutes = (array) ($parts['header']['placement']['source_paths'] ?? array());
foreach (array('index.html', 'privacy-policy/index.html', 'terms/index.html') as $source) {
    if (!in_array($source, $sharedRoutes, true)) throw new RuntimeException("{$source} must share the theme header part; got " . json_encode($sharedRoutes) . '.');
}
foreach ($plan['diagnostics'] as $diagnostic) {
    if ('header' === ($diagnostic['area'] ?? null) && in_array($diagnostic['code'] ?? null, array('wordpress_site_plan_shell_retained_ambiguous'), true)) {
        throw new RuntimeException('The header shell must not stay route-retained: ' . json_encode($diagnostic));
    }
    foreach ((array) ($diagnostic['exclusions'] ?? array()) as $exclusion) {
        if ('header' === ($diagnostic['area'] ?? null)) throw new RuntimeException('No route may be excluded from the shared header: ' . json_encode($exclusion));
    }
}

echo "wrapped-header-route-resting-menu: passed\n";
