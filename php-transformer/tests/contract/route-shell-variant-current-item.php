<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteShellVariants;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// Seven routes show one menu. Four present it in a light header, three in a
// dark one. The dark headers differ only in which item is current, so they
// are one variant part and one template.
$items = array('/' => 'Home', '/about' => 'About', '/news' => 'News', '/contact' => 'Contact', '/faq' => 'Questions', '/plans' => 'Plans', '/tour' => 'Tour');
$dark = array('/faq', '/plans', '/tour');
$css = '*{box-sizing:border-box;margin:0}body{font-family:sans-serif}.hidden{display:none}.top{display:flex;justify-content:space-between;align-items:center;padding:16px 24px}.light{background:#fff;color:#111}.dark{background:#111;color:#fff}.menu{display:flex;gap:24px;list-style:none;padding:0}.menu a{color:inherit;text-decoration:none}.menu a.is-current{text-decoration:underline}.promo{background:#c00;padding:4px 8px}main{padding:48px 24px}footer{padding:24px}';
$source = static fn(string $route): string => 'website' . rtrim($route, '/') . '/index.html';

/**
 * @param array<string,string> $extraItem Menu markup one route adds, by route.
 * @param array<string,string> $extraClass Class one route adds to its current link, by route.
 */
$compile = static function (string $form = 'links', array $extraItem = array(), array $extraClass = array()) use ($items, $dark, $css, $source): array {
    $files = array('website/site.css' => $css);
    foreach ($items as $route => $label) {
        $links = array();
        foreach ($items as $path => $text) $links[] = '<a href="' . $path . '"' . ($path === $route ? ' class="is-current' . ($extraClass[$route] ?? '') . '" aria-current="page"' : '') . '>' . $text . '</a>';
        if (isset($extraItem[$route])) $links[] = $extraItem[$route];
        $nav = 'list' === $form ? '<nav aria-label="Main"><ul class="menu"><li>' . implode('</li><li>', $links) . '</li></ul></nav>' : '<nav class="menu" aria-label="Main">' . implode('', $links) . '</nav>';
        $files[$source($route)] = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>' . $label . '</title><link rel="stylesheet" href="/site.css"></head><body><div class="site"><div class="tray hidden"><p>Tray notice</p></div><header class="top ' . (in_array($route, $dark, true) ? 'dark' : 'light') . '"><span class="brand">Example</span>' . $nav . '</header><main><h1>' . $label . '</h1><p>' . $label . ' page copy.</p></main><footer><p>Example footer</p></footer></div></body></html>';
    }
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    WordPressSitePlan::assertValid($plan);
    return $plan;
};
/** The routes each header part serves. @return array<string,list<string>> */
$headers = static function (array $plan): array {
    $served = array();
    foreach ($plan['template_parts'] as $part) if ('header' === $part['area']) $served[$part['slug']] = array_keys($part['provenance']['sources']);
    return $served;
};
$sources = static function (array $routes) use ($source): array { $paths = array_map($source, $routes); sort($paths); return $paths; };

function is_front_page(): bool { return '/' === $GLOBALS['served']; }
function is_singular(): bool { return true; }
function get_queried_object_id(): int { return 42; }
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function get_post_type(int $id): string { return 'page'; }
function get_permalink(int $id): string { return 'https://example.test/?page_id=42'; }
function get_page_uri(int $id): string { return trim($GLOBALS['served'], '/'); }

foreach (array('links', 'list') as $form) {
    $plan = $compile($form);
    $served = $headers($plan);
    $assert(2 === count($served), "The {$form} menu gives a light and a dark header part: " . json_encode($served));
    $assert(in_array($sources($dark), $served, true), "One {$form} part names every dark route as its source: " . json_encode($served));
    $slug = (string) array_search($sources($dark), $served, true);
    $pages = array_column($plan['pages'], null, 'source_path');
    $templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
    $used = array_values(array_unique(array_map(static fn(string $route): string => (string) ($pages[$source($route)]['route_template'] ?? ''), $dark)));
    $assert(1 === count($used) && str_contains((string) ($templates[$used[0]] ?? ''), '"slug":"' . $slug . '"'), "The dark {$form} routes share one template with the dark header: " . json_encode($used));
    $part = array_column($plan['template_parts'], null, 'slug')[$slug];
    $assert(WordPressSitePlan::contentHash($part['canonical_block_markup']) === $part['content_hash'], 'The shared part keeps a matching content hash.');
    $assert(!str_contains((string) json_encode(array($plan['template_parts'], $plan['menus'])), 'blocks-engine-current-navigation-item'), 'No route\'s current item is saved in the shared header.');

    // The theme marks the served route's item in the one shared menu.
    $assert(1 === count($plan['menus']), 'The light and dark headers show one menu.');
    preg_match_all('/<!-- wp:navigation-link (\{.*?\}) \/-->/', (string) $plan['menus'][0]['block_markup'], $links);
    $bootstrap = (string) (array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'] ?? '');
    $hook = strpos($bootstrap, "add_filter( 'render_block_core/navigation-link', static function");
    $assert(false !== $hook, 'The theme registers the current-item filter.');
    $start = (int) strpos($bootstrap, 'static function', (int) $hook);
    $mark = eval('return ' . substr($bootstrap, $start, (int) strpos($bootstrap, "\n}, 10, 2 );", $start) + 2 - $start) . ';');
    foreach (array_keys($items) as $route) {
        $GLOBALS['served'] = $route;
        $current = array();
        foreach ($links[1] as $json) {
            $attrs = json_decode($json, true);
            if (str_contains($mark('<li class="wp-block-navigation-item"><a class="wp-block-navigation-item__content" href="' . $attrs['url'] . '">' . $attrs['label'] . '</a></li>', array('attrs' => $attrs)), 'aria-current="page"')) $current[] = $attrs['url'];
        }
        $assert(array($route) === $current, "The {$form} menu marks only the served item on {$route}: " . json_encode($current));
    }
}

// Any other difference keeps a header apart: another link, or a class of its
// own that a stylesheet uses for something else than the current item.
foreach (array(
    'another link' => $compile('links', array('/plans' => '<a href="/pricing">Pricing</a>')),
    'a styled class' => $compile('links', array(), array('/plans' => ' promo')),
) as $difference => $plan) {
    $served = $headers($plan);
    $assert(3 === count($served) && in_array($sources(array('/plans')), $served, true) && in_array($sources(array('/faq', '/tour')), $served, true), "A dark header with {$difference} keeps its own part: " . json_encode($served));
}

// The theme restores the current item of navigation blocks only. A variant that
// still marks a plain link current keeps its own part, and with it the mark.
$twin = new ReflectionMethod(RouteShellVariants::class, 'routeVariantTwin');
$variant = static fn(string $route, string $link): array => array('area' => 'header', 'provenance' => array('reason' => 'route_variant'), 'placement' => array('source_paths' => array($source($route))), 'canonical_block_markup' => '<!-- wp:paragraph --><p>' . $link . '</p><!-- /wp:paragraph -->');
$routes = array_map(static fn(string $route): array => array('source_path' => $source($route), 'route' => array('path' => $route)), $dark);
$assert(null === $twin->invoke(null, array($variant('/faq', '<a href="/plans">Plans</a>')), $variant('/plans', '<a href="/plans" aria-current="page">Plans</a>'), $routes), 'A plain link marked current is not merged into a part that cannot mark it.');
$assert(null !== $twin->invoke(null, array($variant('/faq', '<a href="/plans">Plans</a>')), $variant('/plans', '<a href="/plans">Plans</a>'), $routes), 'The same plain link unmarked is one part.');

echo "route-shell-variant-current-item: ok\n";
