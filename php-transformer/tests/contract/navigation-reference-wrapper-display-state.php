<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// One menu is printed twice: in a drawer hidden from 768px, and in a bar whose
// wrapper is hidden below 992px. Core flattens each wrapper into the
// navigation, so its display follows its items, and the two references of the
// shared menu carry different display markers. The section pages paint every
// plain top-level item active, though none of them links to the served page.
$sections = array('/red/', '/blue/');
$menu = static function (string $route) use ($sections): string {
    $item = static fn (string $href, string $text): string => '<li class="nav-item' . ($href === $route || in_array($route, $sections, true) ? ' active' : '') . '"><a class="nav-link" href="' . $href . '">' . $text . '</a></li>';
    return '<ul class="menu">' . $item('/about/', 'About')
        . '<li class="nav-item dropdown menu-toggle"><a class="nav-link" href="/topics/">Topics</a><ul class="dropdown-menu"><li><a href="/red/">Red</a></li><li><a href="/blue/">Blue</a></li></ul></li>'
        . $item('/clients/', 'Clients') . $item('/partners/', 'Partners') . '</ul>';
};
$css = '.menu{display:flex;list-style:none;margin:0;padding:0}.nav-link{display:block;padding:8px;color:#222}.active .nav-link{color:#c00}'
    . '.dropdown-menu{display:none;position:absolute}.dropdown:hover .dropdown-menu{display:block}'
    . '.bar .fold{display:none;flex-basis:100%;margin-top:6px}@media(min-width:992px){.bar .fold{display:flex}}'
    . '.drawer .panel{display:block;width:240px;margin-top:4px}@media(min-width:768px){.drawer .panel{display:none}}'
    . '.hero{min-height:300px;background:#eee}.promo{color:red}';
$page = static function (string $title, string $route) use ($menu, $css, $sections): string {
    $section = in_array($route, $sections, true);
    return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $title . '</title><style>' . $css . '</style></head><body>'
        . '<header' . ($section ? ' class="hero"><p class="promo">' . $title . ' news</p>' : '>')
        . '<nav class="drawer" aria-label="Mobile"><div class="panel">' . $menu($route) . '</div></nav>'
        . '<nav class="bar" aria-label="Main"><div class="fold">' . $menu($route) . '</div></nav>'
        . ($section ? '<h1>' . $title . '</h1>' : '') . '</header><main><p>' . $title . ' body text.</p></main></body></html>';
};
$files = array('index.html' => $page('Home', '/'));
foreach (array('about', 'topics', 'clients', 'partners', 'red', 'blue') as $slug) $files[$slug . '/index.html'] = $page(ucfirst($slug), '/' . $slug . '/');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$entities = array_values(array_filter($plan['menus'], static fn (array $menu): bool => is_string($menu['token'] ?? null)));
$assert(1 === count($entities), 'Every reference shares one navigation entity.');
preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*\/?-->/s', $entities[0]['block_markup'], $matches);
$entityItems = array_map(static fn (string $json): array => json_decode($json, true), $matches[1]);

$recorded = array();
foreach (array_merge($plan['template_parts'], $plan['pages']) as $document) {
    preg_match_all('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/-->/s', (string) $document['canonical_block_markup'], $references);
    foreach ($references[1] as $json) {
        $own = json_decode($json, true)['metadata']['blocksEngineNavigationItems'] ?? null;
        if (is_array($own)) $recorded[(string) ($document['slug'] ?? '')][] = $own;
    }
}
$marker = static function (?string $classes): string {
    preg_match('/(?:^|\s)(blocks-engine-navigation-wrapper-display-[a-f0-9]{12})(?=\s|$)/', (string) $classes, $match);
    return $match[1] ?? '';
};
$assert('' === implode('', array_map(static fn (array $item): string => $marker($item['className'] ?? null), $entityItems)), 'The shared menu carries neither reference\'s display marker.');

eval('function add_filter(string $hook, callable $callback): void { $GLOBALS["__filters"][$hook][] = $callback; }
function apply_filters(string $hook, $value) { return $value; }
function is_front_page(): bool { return "/" === $GLOBALS["__served"]; }
function is_singular(): bool { return ! is_front_page(); }
function get_queried_object_id(): int { return is_front_page() ? 0 : 7; }
function get_post_type($id): string { return "page"; }
function get_page_uri($id): string { return trim($GLOBALS["__served"], "/"); }');
eval(NavigationReferenceItemsRuntime::source());
$render = static function (string $route, array $presentation) use ($entityItems): array {
    $GLOBALS['__served'] = $route;
    $blocks = array_map(static function (array $attrs): object {
        $block = new stdClass();
        $block->name = 'core/navigation-link';
        $block->inner_blocks = array();
        $block->parsed_block = array('attrs' => $attrs);
        return $block;
    }, $entityItems);
    // Core nests a submenu's items in it.
    $top = array();
    foreach ($blocks as $block) {
        $depth = $block->parsed_block['attrs']['metadata']['blocksEngineNavigationItem']['depth'] ?? 0;
        if (0 === $depth) $top[] = $block; else end($top)->inner_blocks[] = $block;
    }
    ($GLOBALS['__filters']['render_block_data'][0])(array('blockName' => 'core/navigation', 'attrs' => array('metadata' => array('blocksEngineNavigationItems' => $presentation))));
    ($GLOBALS['__filters']['block_core_navigation_render_inner_blocks'][0])($top);
    ($GLOBALS['__filters']['render_block_core/navigation'][0])('');
    return array_map(static fn (object $block): string => (string) ($block->parsed_block['attrs']['className'] ?? ''), $blocks);
};

$mismatched = array('resting' => 0, 'current' => 0);
foreach ($recorded as $slug => $references) {
    $routes = isset($files[$slug . '/index.html']) ? array('/' . $slug . '/') : array('/', '/about/', '/clients/');
    foreach ($references as $index => $presentation) foreach ($routes as $route) {
        $markers = array_values(array_unique(array_filter(array_map(static fn (array $item): string => $marker($item['className'] ?? null), $presentation))));
        if (array() === $markers) continue;
        foreach ($render($route, $presentation) as $position => $classes) {
            $own = $marker($presentation[$position]['className'] ?? null);
            $current = rtrim((string) ($entityItems[$position]['url'] ?? ''), '/') === rtrim($route, '/');
            if ('' !== $own && $current !== ! empty($presentation[$position]['current'])) {
                ++$mismatched[$current ? 'current' : 'resting'];
            }
            $assert($own === $marker($classes), "{$slug} reference {$index}: item {$position} on {$route} follows its own wrapper's display.");
        }
    }
}
$assert(0 < $mismatched['resting'], 'A page captured resting items in their current state.');
$assert(0 < $mismatched['current'], 'The shared header serves an item it captured resting.');

echo "Navigation reference wrapper display state contract passed.\n";
