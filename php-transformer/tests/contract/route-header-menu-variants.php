<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeTemplates;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

// Every route has the same header, but some list other menu items. A header is
// site chrome whichever items it lists: none stays in page content, and each
// distinct menu is one header part, bound by the templates of its routes.
$items = array('home' => 'Home', 'classes' => 'Classes', 'journal' => 'Journal', 'team' => 'Team', 'visit' => 'Visit');
$menu = array('classes', 'journal', 'team', 'visit');
$css = 'body{margin:0}.skip{position:absolute;left:-999px}.bar{display:flex;gap:16px;padding:16px;border-bottom:1px solid #ccc}.menu{display:flex;gap:12px}.menu a{color:#555;text-decoration:none}.menu a.active{color:#a10}';

foreach (array(
    'an item left out and another order' => array(array('team' => array('classes', 'team', 'visit'), 'journal' => array('classes', 'team', 'journal', 'visit')), array(), 3),
    'one other menu on two routes' => array(array('team' => array('classes', 'team', 'visit'), 'visit' => array('classes', 'team', 'visit')), array(), 2),
    'another label' => array(array(), array('team' => array('visit' => 'Find us')), 2),
    'only the current item' => array(array(), array(), 1),
) as $case => [$menus, $labels, $partCount]) {
    $files = array('site.css' => $css);
    $expected = array();
    foreach ($items as $route => $title) {
        $links = '';
        foreach ($menus[$route] ?? $menu as $slug) {
            $label = $labels[$route][$slug] ?? $items[$slug];
            $links .= '<a href="/' . $slug . '/"' . ($slug === $route ? ' class="active" aria-current="page"' : '') . '>' . $label . '</a>';
            $expected[$route][] = array($label, '/' . $slug);
        }
        $files['home' === $route ? 'index.html' : $route . '/index.html'] = '<!doctype html><html lang="en"><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body><a class="skip" href="#main">Skip to content</a><header class="bar"><a class="logo" href="/">Example Studio</a><nav class="menu" aria-label="Main">' . $links . '</nav></header><main id="main"><h1>' . $title . '</h1><p>' . $title . ' page copy.</p></main></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);

    $parts = array_column(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area']), 'canonical_block_markup', 'slug');
    $assert($partCount === count($parts), "{$case}: one header part per distinct menu: " . json_encode(array_keys($parts)));
    $saved = array_column($plan['menus'], 'block_markup', 'token');
    $templates = ThemeTemplates::rendered($plan);
    foreach ($plan['pages'] as $page) {
        $route = 'index.html' === $page['source_path'] ? 'home' : dirname($page['source_path']);
        $assert(!str_contains($page['canonical_block_markup'], '<header') && !str_contains($page['canonical_block_markup'], 'wp:navigation'), "{$case}: {$route} keeps no header in its content.");
        $template = 'home' === $route ? $templates['front-page'] : ($templates[$page['route_template'] ?? 'page-' . $page['slug']] ?? $templates['page']);
        $assert(1 === preg_match_all('/"slug":"(header[^"]*)"/', $template, $bound), "{$case}: the {$route} template binds one header.");
        preg_match('/\{\{wordpress-site-plan:navigation:([^}]+)\}\}/', $parts[$bound[1][0]], $reference);
        preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', $saved[$reference[1] ?? ''] ?? '', $links);
        $shown = array_map(static function (string $json): array { $attrs = json_decode($json, true); return array($attrs['label'], rtrim($attrs['url'], '/')); }, $links[1]);
        $assert($expected[$route] === $shown, "{$case}: {$route} shows its own menu: " . json_encode($shown));
        // The theme marks the served item; no part saves one route's state.
        $assert(!str_contains($parts[$bound[1][0]] . $saved[$reference[1]], 'blocks-engine-current-navigation-item'), "{$case}: the {$route} menu saves no current item.");
    }
}

echo "route-header-menu-variants: passed\n";
