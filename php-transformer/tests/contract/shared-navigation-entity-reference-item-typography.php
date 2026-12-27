<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\NavigationReferenceItemsRuntime;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

// Exercise the generated hooks without requiring a WordPress installation.
class WP_Block_List extends ArrayObject {}
function add_filter(string $hook, callable $callback, int $priority, int $arguments): void { $GLOBALS['filters'][$hook] = $callback; }
function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return isset($GLOBALS['filters'][$hook]) ? $GLOBALS['filters'][$hook]($value, ...$args) : $value; }
function home_url(string $path): string { return 'https://example.test' . $path; }
function is_singular(): bool { return false; }
function is_front_page(): bool { return false; }
function wp_strip_all_tags(string $label): string { return strip_tags($label); }
eval(NavigationReferenceItemsRuntime::source());

$compile = static function (string $body): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Home</title><style>'
        . 'body{margin:0;font-size:17px;line-height:1.6}nav{display:flex;gap:20px}'
        . '.bar a{font-size:.9rem;font-weight:600;text-decoration:none}.base a{font-weight:650;text-decoration:none}</style></head><body>'
        . $body . '</body></html>')))->toArray()['source_reports']['wordpress_site_plan'];
    $entities = array_values(array_filter($plan['menus'], static fn (array $menu): bool => is_string($menu['token'] ?? null)));
    preg_match_all('/<!--\s*wp:navigation-link\s+(\{.*?\})\s*\/-->/s', implode('', array_column($entities, 'block_markup')), $matches);
    // Each reference by the class its source menu carried.
    $references = array();
    foreach (array_merge($plan['template_parts'], $plan['pages']) as $document) {
        preg_match_all('/<!--\s*wp:navigation\s+(\{.*?\})\s*\/-->/s', $document['canonical_block_markup'], $found);
        foreach ($found[1] as $json) {
            $attrs = json_decode($json, true);
            $references[in_array('bar', explode(' ', $attrs['className'] ?? ''), true) ? 'header' : 'footer'] = $attrs;
        }
    }
    ksort($references);
    return array('entities' => count($entities), 'items' => array_map(static fn (string $json): array => json_decode($json, true), $matches[1]), 'references' => $references);
};
// The attributes each item renders with inside one reference.
$render = static function (array $items, array $reference): array {
    $blocks = array_map(static fn (array $attrs): object => (object) array('name' => 'core/navigation-link', 'inner_blocks' => new WP_Block_List(), 'parsed_block' => array('attrs' => $attrs)), $items);
    apply_filters('render_block_data', array('blockName' => 'core/navigation', 'attrs' => $reference));
    $result = apply_filters('block_core_navigation_render_inner_blocks', new WP_Block_List($blocks));
    apply_filters('render_block_core/navigation', '');
    return array_map(static fn (object $block): array => $block->parsed_block['attrs'], array_values($result->getArrayCopy()));
};
$typography = static fn (array $items): array => array_map(static function (array $attrs): array {
    $own = $attrs['style']['typography'] ?? array();
    ksort($own);
    return $own;
}, $items);
$headerType = array('fontSize' => '.9rem', 'fontWeight' => '600', 'textDecoration' => 'none');
$footerType = array('fontWeight' => '650', 'textDecoration' => 'none');
$links = '<a href="/one/">One</a><a href="/two/">Two</a><a href="/three/">Three</a>';

// The header sizes its links; the footer lists the same links at the inherited size.
$main = '<main><h1>Welcome</h1><p>Body text.</p></main>';
$bar = '<nav class="bar" aria-label="Primary">' . $links . '</nav>';
$menu = $compile('<header>' . $bar . '</header>' . $main . '<footer class="base"><nav aria-label="Footer">' . $links . '</nav></footer>');
$assert(1 === $menu['entities'] && array('footer', 'header') === array_keys($menu['references']) && $menu['references']['footer']['ref'] === $menu['references']['header']['ref'], 'Both menus reference one saved menu.');
$assert(array_fill(0, 3, $headerType) === $typography($render($menu['items'], $menu['references']['header'])), 'Header links keep the header size and weight.');
$assert(array_fill(0, 3, $footerType) === $typography($render($menu['items'], $menu['references']['footer'])), 'Footer links keep their inherited size and own weight.');
$assert(array_fill(0, 3, array('textDecoration' => 'none')) === $typography($menu['items']), 'The saved menu states only the typography both menus share.');

// A value the owner sets on a shared link wins in both menus.
$edited = $menu['items'];
$edited[0]['label'] = 'Renamed';
$edited[0]['style']['typography']['fontWeight'] = '900';
$edited[1]['fontSize'] = 'large';
foreach ($menu['references'] as $area => $reference) {
    $items = $render($edited, $reference);
    $assert('Renamed' === $items[0]['label'] && '900' === $items[0]['style']['typography']['fontWeight'], "An edited link shows in the $area menu.");
    $assert('large' === $items[1]['fontSize'] && ! isset($items[1]['style']['typography']['fontSize']), "A preset size chosen for a link shows in the $area menu.");
}

// Menus that agree keep their typography in the saved menu and record none.
$same = $compile('<header>' . $bar . '</header>' . $main . '<footer class="bar"><nav aria-label="Footer">' . $links . '</nav></footer>');
$assert(1 === $same['entities'] && array('footer', 'header') === array_keys($same['references']), 'Equal menus reference one saved menu.');
$assert(array_fill(0, 3, $headerType) === $typography($same['items']), 'Equal menus keep their typography in the saved menu.');
foreach ($same['references'] as $reference) $assert(array() === array_column($reference['metadata']['blocksEngineNavigationItems'] ?? array(), 'typography'), 'Equal menus record no typography of their own.');

// A menu folded into a wider one that lists more links keeps its own as well.
$wide = $compile('<header>' . $bar . '<div class="base"><nav aria-label="More">' . $links . '<a href="/four/">Four</a></nav></div></header>' . $main);
$assert(1 === $wide['entities'], 'The narrower menu folds into the wider one.');
$assert(array_fill(0, 3, $headerType) === $typography($render($wide['items'], $wide['references']['header'])), 'The folded header menu keeps its typography.');
$assert(array_fill(0, 4, $footerType) === $typography($render($wide['items'], $wide['references']['footer'])), 'The wider footer menu keeps its typography.');

echo "Shared navigation entity reference item typography contract passed.\n";
