<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;

// Exercise the generated hooks without requiring a WordPress installation.
class WP_Block_List extends ArrayObject {}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['filters'][$hook] = $callback; }
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return isset($GLOBALS['filters'][$hook]) ? $GLOBALS['filters'][$hook]($value, ...$args) : $value; }
function home_url(string $path): string { return 'https://example.test' . $path; }
function is_singular(): bool { return false; }
function is_front_page(): bool { return false; }
function wp_strip_all_tags(string $label): string { return strip_tags($label); }

eval(NavigationReferenceItemsRuntime::source());
$render = static function (array $items, mixed $presentation): WP_Block_List {
    $nav = array('blockName' => 'core/navigation', 'attrs' => array('metadata' => array('blocksEngineNavigationItems' => $presentation)));
    apply_filters('render_block_data', $nav);
    $result = apply_filters('block_core_navigation_render_inner_blocks', new WP_Block_List($items));
    if ('Core content' !== apply_filters('render_block_core/navigation', 'Core content')) throw new RuntimeException('Navigation render hook changed the content');
    return $result;
};
$item = static fn (string $label): object => (object) array(
    'name' => 'core/navigation-link', 'inner_blocks' => new WP_Block_List(),
    'parsed_block' => array('attrs' => array('label' => $label, 'className' => 'entity', 'url' => '/menu/')),
);
$omit = array('omit' => true, 'label' => 'First', 'omitUrl' => '/menu/');
$override = array('className' => 'reference');
foreach (array(
    array('first' => $omit, 'second' => $override),
    array(1, 'text'),
    array($override, false),
    array($override),
    array($override, array_replace($omit, array('omitUrl' => array('nested')))),
    array($omit, array('blocksEngineNavigationAnchor' => array('style' => array('nested')))),
) as $presentation) {
    $items = array($item('First'), $item('Second'));
    $before = array_map(static fn (object $block): array => $block->parsed_block, $items);
    $result = $render($items, $presentation);
    if ($items !== $result->getArrayCopy() || $before !== array_map(static fn (object $block): array => $block->parsed_block, $items)) {
        throw new RuntimeException('Invalid reference presentation changed the entity items');
    }
}
foreach (array('text', 1, true, null, array('entry')) as $metadata) {
    $items = array($item('First'), $item('Second'));
    $items[1]->parsed_block['attrs']['metadata'] = $metadata;
    if ($items !== $render($items, array($omit, $override))->getArrayCopy() || 'entity' !== $items[1]->parsed_block['attrs']['className']) {
        throw new RuntimeException('Invalid item metadata must prevent reference replay');
    }
}
$valid = $render(array($item('First'), $item('Second')), array($omit, $override));
if (1 !== count($valid) || 'reference' !== $valid[0]->parsed_block['attrs']['className']) throw new RuntimeException('Valid references still omit items and replay presentation');
echo "Navigation reference item metadata regression passed\n";
