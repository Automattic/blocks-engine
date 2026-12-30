<?php
declare(strict_types=1);

/**
 * The CSS a route loads leaves out rules that match nothing on it:
 *
 * - rules for another route's own class whose name starts like one WordPress
 *   prints (`.format-card`, `.menu-toggle`), while `.format-image` and
 *   `.menu-item-7` stay;
 * - rules gated on a route that loads its own copy, in the sheet the other
 *   routes still load, however little that saves;
 * - the authored arm of a compiled rule whose every element converted to a
 *   carrier the arm excludes, while a class some element still holds as
 *   authored keeps it.
 *
 * Each row lists text a route's CSS must (true) or must not (false) hold, a
 * size limit, and the styles Chrome computes with that CSS.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$page = static fn (string $title, string $body, string $class = ''): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="/site.css"></head><body' . ('' === $class ? '' : ' class="' . $class . '"') . '>' . $body . '</body></html>';

/** Adds the capture's element ids and a table of what each single-class rule matched. */
$captured = static function (string $path, string $html, string $css): array {
    $nodes = $classes = array();
    $html = preg_replace_callback('/<(?!!)([a-z][a-z0-9]*)([^>]*)>/', static function (array $tag) use (&$nodes, &$classes): string {
        $id = 'n' . count($nodes);
        $nodes[$id] = array();
        $classes[$id] = preg_match('/ class="([^"]*)"/', $tag[2], $list) ? explode(' ', $list[1]) : array();
        return '<' . $tag[1] . $tag[2] . ' data-blocks-engine-node-id="' . $id . '">';
    }, $html);
    preg_match('/<link[^>]*data-blocks-engine-node-id="(n\d+)"/', $html, $link);
    $sidecar = box_tree_fixture_sidecar($path, $html, $nodes);
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $table = array('schema' => BoxTree::RULE_MATCHES_SCHEMA, 'sheets' => array(array('owner' => $link[1], 'href' => '/site.css')), 'rules' => array(), 'viewports' => array('desktop' => array(), 'mobile' => array()));
    preg_match_all('/\.([\w-]+)\{[^}]*\}/', $css, $rules);
    foreach ($rules[1] as $index => $class) {
        $table['rules'][] = array('sheet' => 0, 'path' => array($index), 'selector' => '.' . $class, 'selectors' => array(array('text' => '.' . $class)));
        $matched = array_keys(array_filter($classes, static fn (array $list): bool => in_array($class, $list, true)));
        foreach (array('desktop', 'mobile') as $viewport) $table['viewports'][$viewport][] = array($matched);
    }
    $tree['rule_matches'] = $table;
    $sidecar['content'] = (string) json_encode($tree, JSON_THROW_ON_ERROR);
    return array(array('path' => $path, 'kind' => 'html', 'content' => $html), $sidecar);
};

$menuCss = '.format-card{border:2px solid #aa3300}.format-card b{color:#aa3300}.menu-toggle{letter-spacing:7px}.page-intro{font-size:22px}.avatar-photo{width:90px}'
    . '.format-image{margin-top:31px}.menu-item-7{margin-top:32px}.page-numbers{margin-top:33px}.avatar-96{margin-top:34px}.note{color:#225588}';
// Core prints these four itself, so a page naming none of them keeps them.
$menu = '<p class="format-image">Photo</p><p class="menu-item-7">Seven</p><p class="page-numbers">Page</p><p class="avatar-96">Face</p><div class="page-intro">Our loaves</div><div class="format-card"><b>Rye</b></div><div class="menu-toggle">Sizes</div><div class="avatar-photo">Baker</div>';
for ($i = 0; $i < 90; ++$i) {
    $menuCss .= '.loaf-' . $i . '{margin-top:' . ($i + 1) . 'px;border-top:2px dotted #' . sprintf('%06x', $i * 7919) . ';padding:' . ($i % 7) . 'px}';
    $menu .= '<p class="loaf-' . $i . '">Loaf ' . $i . '</p>';
}
$gated = '';
foreach (array('summer' => 160, 'winter' => 8) as $season => $rules) for ($i = 0; $i < $rules; ++$i) $gated .= 'body.' . $season . ' .item{--' . $season . '-' . $i . ':' . $i . ';padding-bottom:calc(' . ($i + 1) . 'px)}';
$seasons = array('site.css' => $gated);
for ($i = 0; $i < 6; ++$i) $seasons[0 === $i ? 'index.html' : 'day-' . $i . '.html'] = $page('Day ' . $i, '<main><nav><ul><li class="item"><a href="/index.html">Day ' . $i . '</a></li></ul></nav><p>Text ' . $i . '</p></main>', $i % 2 ? 'winter' : 'summer');
$compiledCss = '.badge{display:grid;width:42px;background-color:#ffeecc}.tag{letter-spacing:3px}.mixed{color:#117733}';

$rows = array(
    'classes that only look like WordPress\'s own' => array(
        'files' => array('site.css' => $menuCss, 'index.html' => $page('Home', '<main><p class="note">Fresh bread daily</p></main>'), 'breads.html' => $page('Breads', '<main>' . $menu . '</main>')),
        'routes' => array(
            'index.html' => array(
                'expect' => array('.format-card' => false, '.menu-toggle' => false, '.page-intro' => false, '.avatar-photo' => false, '.format-image' => true, '.menu-item-7' => true, '.page-numbers' => true, '.avatar-96' => true),
                'limit' => 500,
                'styles' => array('.note' => array('color' => 'rgb(34, 85, 136)')),
            ),
            'breads.html' => array(
                'styles' => array('.format-card b' => array('color' => 'rgb(170, 51, 0)'), '.menu-toggle' => array('letter-spacing' => '7px'), '.page-intro' => array('font-size' => '22px'), '.avatar-photo' => array('width' => '90px')),
            ),
        ),
    ),
    'rules gated on routes that load their own copy' => array(
        'files' => $seasons,
        'routes' => array(
            'index.html' => array('expect' => array('.be-rs-' => false), 'styles' => array('.item' => array('padding-bottom' => '160px'))),
            'day-1.html' => array('expect' => array('--summer-9:' => false), 'styles' => array('.item' => array('padding-bottom' => '8px'))),
        ),
    ),
    'compiled classes whose elements all became carriers' => array(
        'files' => array(array('path' => 'site.css', 'kind' => 'css', 'content' => $compiledCss), ...$captured('index.html', $page('Home', '<main><div class="card"><span class="badge">A</span><h2>Rye</h2></div><p>Fresh <span class="tag">new</span> <span class="mixed">loaves</span></p><p class="mixed">Soft</p></main>'), $compiledCss)),
        'routes' => array('index.html' => array(
            // Only `.mixed` still names an element conversion left alone.
            'arms' => 1,
            'limit' => 2370,
            'styles' => array('p.mixed' => array('color' => 'rgb(17, 119, 51)'), 'main > p mark' => array('letter-spacing' => '3px'), '.card mark' => array('width' => '42px')),
        )),
    ),
);

$chrome = HeadlessChrome::find();
$directory = sys_get_temp_dir() . '/route-stylesheet-dead-rules-' . getmypid();
mkdir($directory);
register_shutdown_function(static function () use ($directory): void { array_map('unlink', glob($directory . '/*') ?: array()); rmdir($directory); });
foreach ($rows as $name => $row) {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $row['files']))->toArray()['source_reports']['wordpress_site_plan'];
    $sheets = array_column($plan['assets'], null, 'target_path');
    $pages = array_column($plan['pages'], null, 'source_path');
    $menus = array_column($plan['menus'], 'block_markup', 'token');
    foreach ($row['routes'] as $route => $expected) {
        $css = '';
        foreach (ThemeBootstrap::documentStylesheets($plan, $route) as $sheet) if ('editor' !== $sheet['stylesheet_target']) $css .= $sheets[$sheet['target_path']]['content'] . "\n";
        foreach ($expected['expect'] ?? array() as $needle => $kept) $assert($kept === str_contains($css, $needle), "{$name}: {$route} " . ($kept ? 'keeps ' : 'leaves out ') . $needle);
        if (isset($expected['arms'])) $assert($expected['arms'] === preg_match_all('/\.be-m-[0-9a-f]+:not\(:where\(\.blocks-engine-role-/', $css), "{$name}: {$route} ships {$expected['arms']} guarded compiled arm");
        if (isset($expected['limit'])) $assert(strlen($css) <= $expected['limit'], "{$name}: {$route} loads " . strlen($css) . " bytes of CSS, limit {$expected['limit']}");

        // The page as WordPress renders it: the navigation block prints its menu's links.
        $body = preg_replace_callback('/<!-- wp:navigation (\{.*?\}) \/-->/', static function (array $block) use ($menus): string {
            $attributes = json_decode($block[1], true);
            preg_match('/wp:navigation-link (\{.*?\}) \/-->/', $menus[preg_replace('/^.*:|\}\}$/', '', $attributes['ref'])], $link);
            return '<nav class="wp-block-navigation ' . $attributes['className'] . '"><ul class="wp-block-navigation__container"><li class="wp-block-navigation-item item ' . (json_decode($link[1], true)['className'] ?? '') . '"><a class="wp-block-navigation-item__content">Day</a></li></ul></nav>';
        }, $pages[$route]['canonical_block_markup']);
        $metadata = $pages[$route]['document_metadata'];
        $probe = 'const out={};for(const [selector,properties] of Object.entries(' . json_encode($expected['styles']) . ')){const style=getComputedStyle(document.querySelector(selector));out[selector]=Object.fromEntries(Object.keys(properties).map(property=>[property,style.getPropertyValue(property)]));}document.body.setAttribute("data-measured",JSON.stringify(out));';
        file_put_contents($file = $directory . '/page.html', '<!doctype html><html class="' . ($metadata['root_attributes']['class'] ?? '') . '"><head><style>' . $css . '</style></head><body class="' . ($metadata['body_attributes']['class'] ?? '') . '">' . $body . '<script>' . $probe . '</script></body></html>');
        $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, 'body[data-measured]');
        preg_match('/data-measured="([^"]*)"/', $dom, $measured);
        $actual = json_decode(html_entity_decode($measured[1] ?? ''), true);
        $assert($expected['styles'] === $actual, "{$name}: {$route} renders " . json_encode($actual));
    }
}
echo "Route stylesheet dead rules passed\n";
