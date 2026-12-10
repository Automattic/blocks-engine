<?php
declare(strict_types=1);

/**
 * Some builders mark the current menu item with one token of a shared
 * attribute (`data-state="menu selected link"` against `data-state="menu false
 * link"`) and style it with `[data-state~=selected]`. A shared menu renders
 * every item on every route, so that paint must follow WordPress's runtime
 * current item, not every item and not the item the entry capture selected.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\AuthorSelectorProjectionState;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Attribute predicates name current state only when the current value matches
// and the resting value does not.
$state = new AuthorSelectorProjectionState();
$state->markCurrentNavigationAttributes(array('data-state' => 'menu selected  link'), array('data-state' => 'menu false  link'));
foreach (array('.it[data-state~=selected] .lbl', '.it[data-state~="selected"]', "[data-state*='selected']", '[data-state^="menu s"]', '[data-state="menu selected  link"]', '[data-state~=SELECTED i]') as $selector) {
    $assert($state->selectsCurrentNavigationState($selector), 'Current attribute predicate is route state: ' . $selector);
}
foreach (array('.it[data-state~=link]:hover .lbl', '[data-state~=drop]', '[data-state~=header] a', '[data-state]', '[data-state^=menu]', '[data-state~=SELECTED]') as $selector) {
    $assert(!$state->selectsCurrentNavigationState($selector), 'Predicate shared by resting items is not route state: ' . $selector);
}
$assert('.it .lbl' === preg_replace('/\s+/', ' ', trim($state->withoutCurrentNavigationAttributes('.it[data-state~=selected] .lbl'))), 'The resting selector drops only the current predicate.');
$assert('.it[data-state~=link] .lbl' === $state->withoutCurrentNavigationAttributes('.it[data-state~=link] .lbl'), 'A resting predicate stays.');

$files = array('assets/site.css' => '.menu{display:flex;gap:16px;list-style:none}.it .lbl{color:#242424}.it[data-state~=selected] .lbl{color:#5d1ff2}');
foreach (array('index.html' => 'Home', 'about/index.html' => 'About', 'contact/index.html' => 'Contact', 'post/index.html' => 'Post') as $path => $current) {
    $items = '';
    foreach (array('Home' => '/', 'About' => '/about/', 'Contact' => '/contact/') as $label => $url) {
        $selected = $label === $current;
        $items .= '<li class="it" data-state="menu ' . ($selected ? 'selected' : 'false') . '  link"><a href="' . $url . '"' . ($selected ? ' aria-current="page"' : '') . '><span class="lbl">' . $label . '</span></a></li>';
    }
    $files[$path] = '<!doctype html><html><head><title>' . $current . '</title><link rel="stylesheet" href="/assets/site.css"></head><body><header class="top"><nav class="main"><ul class="menu">'
        . $items . '</ul></nav></header><main><h1>' . $current . '</h1><p>Content for ' . $current . '.</p></main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toWordPressSitePlanView()['wordpress_site_plan'];
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(1 === count($headers), 'All routes share one header.');
$menus = implode('', array_column($plan['menus'], 'block_markup'));
$assert(!str_contains($menus, 'data-state') && !str_contains($menus, 'selected'), 'The shared menu does not keep the captured current marker.');
$assert(!str_contains($menus, 'blocks-engine-attribute-'), 'Selected paint is not frozen onto the entry route\'s current item.');

$css = implode("\n", array_column($plan['assets'], 'content'));
preg_match_all('/([^{}]+)\{([^{}]+)\}/', $css, $rules, PREG_SET_ORDER);
$projected = array();
foreach ($rules as [, $selector, $declarations]) {
    if (!str_contains(strtolower($declarations), '#5d1ff2')) continue;
    foreach (array_map('trim', explode(',', $selector)) as $arm) {
        // A retained authored arm keeps its attribute predicate and so stays inert.
        if (str_contains($arm, '[data-state~=selected]')) continue;
        $assert(str_contains($arm, '[aria-current="page"]') || str_contains($arm, '.current-menu-item'), 'Selected paint follows the runtime current item, not every item: ' . $arm);
        $assert(!str_contains($arm, ':nth-child('), 'Selected paint is not pinned to a captured position: ' . $arm);
        $projected[] = $arm;
    }
}
$assert(array() !== $projected, 'Selected paint survives as a runtime current-item rule.');
$assert((bool) array_filter($projected, static fn(string $arm): bool => str_contains($arm, '.wp-block-navigation-item__label')), 'Selected paint addresses the native label.');

echo "Navigation attribute token current state: passed\n";
