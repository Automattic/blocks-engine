<?php
declare(strict_types=1);

// One menu shown twice opens its submenu inside a phone menu and as a panel
// under a desktop bar. Each keeps its own way on the parent's own page too.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;

$page = static function (string $served): string {
    $menu = static function (string $kind, string $toggle) use ($served): string {
        $item = static fn (string $name, string $more = '', string $sub = ''): string => '<li class="' . $kind . '"' . ($served === $name ? ' aria-current="page"' : '') . '><div class="' . $kind . '-row"><a href="/' . $name . '.html">' . ucfirst($name) . '</a>' . $more . '</div>' . $sub . '</li>';
        return '<ul class="' . $kind . '-menu">' . $item('index') . $item('two', $toggle, '<ul class="' . $kind . '-sub">' . $item('three') . $item('four') . '</ul>') . '</ul>';
    };
    return '<!doctype html><html><head><title>' . $served . '</title><style>ul{list-style:none;margin:0;padding:0}.phone-sub{display:none}.phone-row{display:flex}.bar{position:relative}.wide-menu{display:flex}.wide-sub{display:none;position:absolute;left:0;right:0;padding:10px;background:#ffc}.wide:hover>.wide-sub{display:block}@media(min-width:800px){.drawer{display:none}}@media(max-width:799px){.bar{display:none}}</style></head><body><header>'
        . '<nav class="drawer" aria-label="Phone">' . $menu('phone', '<button aria-expanded="false" aria-label="Two"><svg width="10" height="5" viewBox="0 0 10 5"><path d="M0 0L5 5L10 0Z"/></svg></button>') . '</nav><nav class="bar" aria-label="Main">' . $menu('wide', '') . '</nav>'
        . '</header><main><h1>' . $served . '</h1></main></body></html>';
};
$files = array();
foreach (array('index', 'two', 'three', 'four') as $name) $files[] = array('path' => $name . '.html', 'kind' => 'html', 'content' => $page($name));
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$markup = implode("\n", array_column(array_merge($plan['template_parts'], $plan['pages']), 'canonical_block_markup'));
preg_match_all('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/-->/s', $markup, $references);
$recorded = array();
foreach ($references[1] as $json) $recorded[] = json_decode($json, true)['metadata']['blocksEngineNavigationItems'] ?? array();
$entity = (string) ($plan['menus'][0]['block_markup'] ?? '');
preg_match_all('/<!--\s*wp:navigation-(?:link|submenu)\s+(\{.*?\})\s*\/?-->/s', $entity, $items);

eval('class WP_Block_List extends ArrayObject {}
function add_filter(string $hook, callable $callback): void { $GLOBALS["filters"][$hook] = $callback; }
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function home_url(string $path): string { return "https://example.test" . $path; }
function wp_strip_all_tags(string $label): string { return strip_tags($label); }
function is_front_page(): bool { return false; }
function is_singular(): bool { return true; }
function get_queried_object_id(): int { return 7; }
function get_post_type(int $id): string { return "page"; }
function get_page_uri(int $id): string { return $GLOBALS["served"]; }');
eval(NavigationReferenceItemsRuntime::source());
$parent = static function (string $served, array $presentation) use ($items): string {
    $GLOBALS['served'] = $served;
    $blocks = array_map(static fn (string $json): object => (object) array('name' => 'core/navigation-link', 'inner_blocks' => array(), 'parsed_block' => array('attrs' => json_decode($json, true))), $items[1]);
    ($GLOBALS['filters']['render_block_data'])(array('blockName' => 'core/navigation', 'attrs' => array('metadata' => array('blocksEngineNavigationItems' => $presentation))));
    // Core nests a submenu's items in it.
    $blocks[1]->inner_blocks = array($blocks[2], $blocks[3]);
    ($GLOBALS['filters']['block_core_navigation_render_inner_blocks'])(array($blocks[0], $blocks[1]));
    return (string) ($blocks[1]->parsed_block['attrs']['className'] ?? '');
};
$failures = 0;
$check = static function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) { ++$failures; fwrite(STDERR, "FAIL: $message\n"); }
};
$structure = static function (string $classes): array {
    $found = preg_grep('/^blocks-engine-(?:navigation-(?:in-flow|panel-place|panel-box|submenu-background)-|submenu-icon-)/', explode(' ', $classes)) ?: array();
    sort($found);
    return $found;
};
$check(2 === count($recorded) && 4 === count($items[1]), 'both menus share one saved menu');
$ways = array();
foreach ($recorded as $presentation) {
    $elsewhere = $structure($parent('four', $presentation));
    $check(array() !== $elsewhere, 'the parent opens its submenu this menu\'s way');
    $check($elsewhere === $structure($own = $parent('two', $presentation)), "and does so on its own page: $own");
    $ways[] = $elsewhere;
}
$check(array() === array_intersect(...array_pad($ways, 2, array())), 'neither takes the other\'s');

if ($failures) exit(1);
echo "Navigation reference submenu structure passed\n";
