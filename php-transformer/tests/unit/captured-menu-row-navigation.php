<?php
declare(strict_types=1);

/**
 * A header with no header, nav or list element: a logo beside a row of boxes
 * with one link each. On phones an icon-only button replaces the row. The
 * capture opened it and stored its panel elsewhere in the page: a scrim and a
 * sheet at the right edge with a close button and the same links.
 *
 * The row, the button and the panel are one menu. The only trace of the served
 * page is a class that says nothing by itself, so the menu, and the header
 * around it, is the same on every route.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

$css = '.app{height:100vh;display:flex;flex-direction:column;overflow:hidden}.scroll{overflow:hidden scroll}.bar{display:flex}.brand{margin-inline-end:auto}'
    . '.row{display:flex;gap:24px;padding:0 16px}.q7x{opacity:.6;flex-shrink:0}.q7x:hover,.z4k{opacity:1}.fill{display:block;width:100%;height:100%}'
    . '.opener{display:flex;margin:0 4px;padding:0 4px;border:0;background:0 0}@media (max-width:766px){.wide{display:none!important}}@media (min-width:767px){.phone{display:none!important}}'
    . '.root{position:absolute;inset:0;background:rgba(10,20,30,.4)}.track{position:absolute;top:0;inset-inline-end:0;height:100%}'
    . '.sheet{position:relative;display:flex;flex-direction:column;gap:8px;width:100%;max-width:min(320px,100vw);min-height:100%;padding:12px 6px 12px 12px}'
    . '.paint{position:absolute;inset:0;background:#fefefe}.end{display:flex;justify-content:flex-end}.sheet .q7x{padding:12px 16px}';
$routes = array('index.html' => 'Home', 'about/index.html' => 'About', 'rates/index.html' => 'Rates', 'contact/index.html' => 'Contact');
$icon = static fn (string $path): string => '<svg viewBox="0 0 24 24" width="36" height="36"><path d="' . $path . '"/></svg>';

$compile = static function (string $extraPanelLink = '') use ($css, $routes, $icon): array {
    $files = array('website/site.css' => $css);
    foreach ($routes as $served => $title) {
        $items = '';
        foreach ($routes as $path => $label) {
            $items .= '<div class="q7x' . ($path === $served ? ' z4k' : '') . '"><a href="/' . $path . '" style="text-decoration:none"><div class="fill"><div><p><span>' . $label . '</span></p></div></div></a></div>';
        }
        $files['website/' . $served] = '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body><main><div class="app">'
            . '<div><div class="bar"><div class="brand"><a href="/index.html"><img src="/logo.png" alt="Harbour Lights" width="36" height="36"></a></div><div class="row wide">' . $items . '</div>'
            . '<button type="button" class="opener phone" aria-label="Navigation Menu" aria-haspopup="menu" aria-expanded="false" aria-controls="panel-1" data-blocks-engine-capture-dialog-trigger="panel-1">' . $icon('M4 6h16v1H4zM4 12h16v1H4z') . '</button></div></div>'
            . '<div class="scroll"><section><h1>' . $title . ' page</h1><p>Text of ' . $title . '.</p></section></div></div>'
            . '<div hidden id="panel-1" class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" data-blocks-engine-capture-dialog-panel="panel-1" data-blocks-engine-capture-observed-placement="true">'
            . '<div class="root"><div role="none"></div><div class="track"><div data-focus-guard="true" tabindex="0"></div><div class="sheet"><div class="paint"></div>'
            . '<div class="end"><button type="button" aria-label="Close menu">' . $icon('M6,6 L18,18 M6,18 L18,6') . '</button></div>' . $items . $extraPanelLink . '</div></div></div></div></main></body></html>';
    }

    return (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};

$plan = $compile();
$parts = array_column($plan['template_parts'], 'canonical_block_markup', 'slug');
$assert(array('header') === array_keys($parts), 'Every route shares one header part, not ' . json_encode(array_keys($parts)) . '.');
$assert(1 === preg_match_all('/<!-- wp:navigation (\{.*?\}) \/-->/', $parts['header'], $references), 'The header holds one navigation.');
$assert('mobile' === json_decode($references[1][0], true)['overlayMenu'], 'The navigation opens from its own button on phones only.');
$markup = implode('', array_merge($parts, array_column($plan['pages'], 'canonical_block_markup')));
$assert(! str_contains($markup, 'authored-button') && ! str_contains($markup, 'panel-1'), 'Neither the source button nor its panel stays beside the navigation.');
foreach ($plan['pages'] as $page) $assert(! str_contains($page['canonical_block_markup'], 'logo.png'), 'The header left the content of ' . $page['source_path'] . '.');
$assert(str_contains(array_column($plan['templates'], 'canonical_block_markup', 'slug')['page'], '<!-- wp:template-part {"slug":"header"'), 'A new page gets the header.');

preg_match_all('/<!--\s*wp:navigation-link\s+(\{.*?\})\s*\/-->/s', (string) $plan['menus'][0]['block_markup'], $links);
$links = array_map(static fn (string $json): array => json_decode($json, true), $links[1]);
$assert(array_values($routes) === array_map(static fn (array $link): string => strip_tags($link['label']), $links), 'The menu lists the row\'s links in order.');
foreach ($links as $link) $assert(! in_array('fill', explode(' ', $link['className']), true), 'A box that fills its link does not make the item as wide as the row.');

$sheets = '';
foreach ($plan['writes'] as $write) if (str_ends_with((string) $write['target_path'], '.css')) $sheets .= $write['payload']['data'] ?? '';
$assert(1 === preg_match('/\.current-menu-item[^{}]*\{opacity:1\}/', $sheets), 'The served item\'s own paint follows the current menu item.');
$assert(1 === preg_match('/\.is-menu-open[^{}]*\{background:rgba\(10,20,30,\.4\)!important/', $sheets), 'The open menu dims the page.');
$assert(1 === preg_match('/\.is-menu-open[^{}]*__responsive-dialog\{[^{}]*;right:0!important;[^{}]*max-width:min\(320px,100vw\)!important;[^{}]*padding:12px 6px 12px 12px!important/', $sheets), 'The open menu is the source\'s sheet at the right edge.');

// A panel with a link the row lacks is not that row's phone form.
$kept = implode('', array_column($compile('<div class="q7x"><a href="/press/index.html"><p>Press</p></a></div>')['pages'], 'canonical_block_markup'));
$assert(! str_contains($kept, 'wp:navigation ') && str_contains($kept, 'panel-1'), 'A panel that lists more than the row keeps its own button.');

echo "captured-menu-row-navigation: passed\n";
