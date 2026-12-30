<?php
declare(strict_types=1);

/**
 * The phone menu paints a submenu's parent on the pages the submenu holds; the
 * desktop and footer menus paint only the served item. They hold the same links,
 * so they share one menu, and each placement must keep its own behaviour.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;

class WP_Block_List extends ArrayObject {}
function add_filter(string $hook, callable $callback): void { $GLOBALS['filters'][$hook] = $callback; }
function apply_filters(string $hook, mixed $value): mixed { return isset($GLOBALS['filters'][$hook]) ? $GLOBALS['filters'][$hook]($value) : $value; }
function home_url(string $path): string { return 'https://example.test' . $path; }
function is_singular(): bool { return false; }
function is_front_page(): bool { return false; }
function wp_strip_all_tags(string $label): string { return strip_tags($label); }

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if (!$condition) throw new RuntimeException($message . ('' === $detail ? '' : "\n" . substr($detail, 0, 3000)));
};

$css = '.p1{list-style:none}.p1.on{background-color:#fed}.d1{list-style:none;padding:4px}.d2{color:#222}.d2.is-now{color:#a00;background-color:#fff}';
$menu = static function (string $served, bool $phone): string {
    $item = static function (string $label, string $after = '') use ($served, $phone): string {
        $current = $served === $label;
        $link = '<a class="' . ($phone ? 'p2' : 'd2' . ($current ? ' is-now' : '')) . '" href="/' . ('Home' === $label ? '' : strtolower($label) . '/') . '">' . $label . '</a>';
        $on = $phone && ($current || ('Guides' === $label && 'Forest' === $served));
        return '<li class="' . ($phone ? 'p1' . ($on ? ' on' : '') : 'd1') . '"' . ($phone && $current ? ' aria-current="page"' : '') . '>' . $link . $after . '</li>';
    };
    return '<ul>' . $item('Home') . $item('Guides', '<ul>' . $item('Forest') . '</ul>') . $item('About') . '</ul>';
};
$files = array('style.css' => $css);
foreach (array('index.html' => 'Home', 'guides/index.html' => 'Guides', 'forest/index.html' => 'Forest', 'about/index.html' => 'About') as $path => $title) {
    $files[$path] = '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<header><p>Example Studio</p><nav aria-label="Phone">' . $menu($title, true) . '</nav><nav aria-label="Site">' . $menu($title, false) . '</nav></header>'
        . '<main><h1>' . $title . '</h1><p>Body of ' . $title . '.</p></main>'
        . '<footer><nav aria-label="Footer">' . $menu($title, false) . '</nav></footer></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$assert(1 === count($plan['menus']), 'The three placements share one menu.', (string) json_encode($plan['menus']));
preg_match_all('/<!--\s*wp:navigation-(link|submenu)\s+(\{.*?\})\s*\/?-->/s', (string) $plan['menus'][0]['block_markup'], $matches);
$assert(4 === count($matches[2]), 'The shared menu holds its four items.');

$references = array();
foreach ($plan['template_parts'] as $part) {
    preg_match_all('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/-->/s', (string) $part['canonical_block_markup'], $found);
    foreach ($found[1] as $json) $references[] = json_decode($json, true);
}

eval(NavigationReferenceItemsRuntime::source());
$answers = array('phone' => array(), 'other' => array());
foreach ($references as $attrs) {
    $blocks = array_map(static fn(string $kind, string $json): object => (object) array('name' => 'core/navigation-' . $kind, 'inner_blocks' => new WP_Block_List(), 'parsed_block' => array('attrs' => json_decode($json, true))), $matches[1], $matches[2]);
    // Home, Guides holding Forest, About.
    $blocks[1]->inner_blocks = new WP_Block_List(array($blocks[2]));
    apply_filters('render_block_data', array('blockName' => 'core/navigation', 'attrs' => $attrs));
    apply_filters('block_core_navigation_render_inner_blocks', new WP_Block_List(array($blocks[0], $blocks[1], $blocks[3])));
    apply_filters('render_block_core/navigation', '');
    $placement = 1 === preg_match('/(?<!\S)p1(?!\S)/', (string) $blocks[1]->parsed_block['attrs']['className']) ? 'phone' : 'other';
    $answers[$placement][] = !empty($blocks[1]->parsed_block['attrs']['metadata']['blocksEngineCurrentSection']);
}
$assert(array(true) === array_unique($answers['phone']) && count($answers['other']) > 1 && array(false) === array_unique($answers['other']), 'Only the phone menu paints the parent of the served page.', (string) json_encode($answers));

echo "navigation section parent per placement contract passed\n";
