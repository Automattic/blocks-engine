<?php
declare(strict_types=1);

// A source flex nav row never wraps unless the author says so (`flex-wrap`'s
// initial value is `nowrap`). core/navigation wraps by default, so a narrow
// viewport drops whole items to a second line. The row is carried as core's
// native `layout.flexWrap:nowrap`, and the engine's responsive container rule
// follows core's wrap setting instead of forcing `wrap` (#2987). Every
// lowering that emits a horizontal core/navigation follows the same rule
// (#7880).

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message, string $context = ''): void {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n{$context}\n"); exit(1); }
};
$links = '<a href="/a">Services</a><a href="/b">Process</a><a href="/c">Before After</a><a href="/d">Contact</a>';
$navigation = static function (string $css, string $nav = '') use ($links): array {
    $html = '<style>.bar{display:flex;justify-content:space-between}' . $css . '</style><header><div class="bar"><a href="/">Brand</a>' . ('' !== $nav ? $nav : '<nav class="links">' . $links . '</nav>') . '</div></header><main><p>Body</p></main>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $markup = (string) $result['serialized_blocks'];
    preg_match('/<!-- wp:navigation (\{.*?\}) -->/', $markup, $match);
    $css = implode("\n", array_map(static fn(array $asset): string => (string) ($asset['content'] ?? ''), array_filter((array) ($result['assets'] ?? array()), static fn(array $asset): bool => 'css' === ($asset['kind'] ?? ''))));
    return array('attrs' => json_decode($match[1] ?? 'null', true), 'markup' => $markup, 'css' => $css);
};

// 1. A flex row (shown only from a breakpoint up) that never wraps.
$row = $navigation('.links{display:none;gap:32px;align-items:center}@media (min-width:768px){.links{display:flex}}');
$assert(is_array($row['attrs']), 'the nav is core/navigation', $row['markup']);
$assert('nowrap' === ($row['attrs']['layout']['flexWrap'] ?? null) && 'flex' === ($row['attrs']['layout']['type'] ?? null), 'a non-wrapping flex row is carried as native flexWrap:nowrap', json_encode($row['attrs']));

// 2. An authored wrap, at any viewport, keeps core's default.
$wrapped = $navigation('.links{display:flex;gap:32px}@media (max-width:900px){.links{flex-wrap:wrap}}');
$assert(!isset($wrapped['attrs']['layout']['flexWrap']), 'an authored wrap is not overridden', json_encode($wrapped['attrs']));
$flow = $navigation('.links{display:flex;flex-flow:row wrap;gap:32px}');
$assert(!isset($flow['attrs']['layout']['flexWrap']), 'a flex-flow wrap is not overridden', json_encode($flow['attrs']));

// 3. A column row and a non-flex row are untouched.
$column = $navigation('.links{display:flex;flex-direction:column}');
$assert('nowrap' !== ($column['attrs']['layout']['flexWrap'] ?? null), 'a column is not given a row wrap setting', json_encode($column['attrs']));
$block = $navigation('.links a{display:inline-block;margin:0 8px}');
$assert(!isset($block['attrs']['layout']['flexWrap']), 'a non-flex nav is unchanged', json_encode($block['attrs']));

// 4. A flex nav wrapping a list: the list holds the items, so its row decides (#3814).
$list = '<nav class="links"><ul class="menu"><li><a href="/a">Services</a></li><li><a href="/b">Process</a></li><li><a href="/c">Contact</a></li></ul></nav>';
$listWraps = $navigation('.links{display:flex}.menu{display:flex;flex-wrap:var(--menu-wrap,wrap)}', $list);
$assert(!isset($listWraps['attrs']['layout']['flexWrap']), 'a wrapping list inside a flex nav keeps core\'s wrap', json_encode($listWraps['attrs']));
$listRow = $navigation('.links{display:flex}.menu{display:flex}', $list);
$assert('nowrap' === ($listRow['attrs']['layout']['flexWrap'] ?? null), 'a non-wrapping list inside a flex nav is still nowrap', json_encode($listRow['attrs']));

// 5. A custom property could resolve to `wrap` or `column`: keep core's default,
// as a source row group does (InlineGeometry::withRowNoWrap()).
$custom = $navigation('.links{display:flex;flex-flow:var(--links-flow)}');
$assert(!isset($custom['attrs']['layout']['flexWrap']), 'a custom-property flex-flow keeps core\'s wrap', json_encode($custom['attrs']));

// 6. Every lowering that emits a horizontal core/navigation carries the row's
// nowrap: the brand carrier (a brand anchor beside a menu list, #7880) and a
// menu row beside its controls.
$compileHtml = static function (string $html): array {
    $result = (new ArtifactCompiler())->compile(array('generated_html' => $html))->toArray();
    $markup = (string) $result['serialized_blocks'];
    preg_match('/<!-- wp:navigation (\{.*?\}) \/?-->/', $markup, $match);
    return array('attrs' => json_decode($match[1] ?? 'null', true), 'markup' => $markup);
};
$carrierPage = static fn (string $css): string => '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
    . 'nav{display:flex;align-items:center;justify-content:space-between;padding:10px 28px}'
    . '.nav-logo{display:flex;align-items:center;gap:10px;text-decoration:none}.nav-logo img{width:46px;height:46px}'
    . '.nav-links{display:flex;gap:20px;list-style:none;margin:0;padding:0}' . $css
    . '</style></head><body><nav><a class="nav-logo" href="#"><img src="logo.png" alt="Mascot" width="52" height="52"> Now Deals PA</a>'
    . '<ul class="nav-links"><li><a href="#c">Categories</a></li><li><a href="#a">About Us</a></li><li><a href="#s">See Inventory</a></li></ul></nav>'
    . '<main><h1>Title</h1></main></body></html>';
$carrier = $compileHtml($carrierPage(''));
$assert(str_contains($carrier['markup'], 'blocks-engine-brand-navigation-carrier') && is_array($carrier['attrs']), 'the brand and menu import as a brand carrier holding core/navigation', $carrier['markup']);
$assert('nowrap' === ($carrier['attrs']['layout']['flexWrap'] ?? null) && 'flex' === ($carrier['attrs']['layout']['type'] ?? null), 'the brand carrier navigation carries its list\'s nowrap row', json_encode($carrier['attrs']));
$carrierWraps = $compileHtml($carrierPage('@media(max-width:500px){.nav-links{flex-wrap:wrap}}'));
$assert(is_array($carrierWraps['attrs']) && !isset($carrierWraps['attrs']['layout']['flexWrap']), 'a brand carrier list that wraps at a breakpoint keeps core\'s wrap', json_encode($carrierWraps['attrs']));

$item = static fn (string $id, string $label): string => '<div class="item"><button id="' . $id . '" type="button" aria-haspopup="menu" aria-controls="p-' . $id . '" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="p-' . $id . '">' . $label . '</button>'
    . '<div class="panel data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" hidden id="p-' . $id . '" data-blocks-engine-capture-dialog-panel="p-' . $id . '"><a href="#' . $id . '-1">One</a><a href="#' . $id . '-2">Two</a></div></div>';
$menuRowPage = static fn (string $css): string => '<style>.row{display:flex;gap:16px}' . $css . '</style><nav class="bar"><a href="#top" class="logo"><img src="logo.png" alt="Acme"></a><div class="row">'
    . $item('shop', 'Shop') . $item('help', 'Help') . '<a href="#about">About</a>'
    . '<div class="lang" aria-label="Switch language"><button type="button" aria-pressed="true">EN</button><span>|</span><button type="button" aria-pressed="false">ES</button></div></div></nav>';
$menuRow = $compileHtml($menuRowPage(''));
$assert(is_array($menuRow['attrs']), 'the menu row beside controls is core/navigation', $menuRow['markup']);
$assert('nowrap' === ($menuRow['attrs']['layout']['flexWrap'] ?? null), 'a menu row beside controls carries its row\'s nowrap', json_encode($menuRow['attrs']));
$menuRowWraps = $compileHtml($menuRowPage('.row{flex-wrap:wrap}'));
$assert(is_array($menuRowWraps['attrs']) && !isset($menuRowWraps['attrs']['layout']['flexWrap']), 'a wrapping menu row keeps core\'s wrap', json_encode($menuRowWraps['attrs']));

// 7. A list of inline-block items is one unbreakable line under
// `white-space:nowrap`. In a box narrower than the menu it overflows from the
// start edge, so the flex row must not wrap, shrink or centre its overflow.
$inlineList = static fn (string $css): array => $navigation('.links{position:relative;width:0}.menu{position:absolute;width:100%;margin:0;padding:0;text-align:center}.menu li{display:inline-block}' . $css, $list);
$unbreakable = $inlineList('.menu{white-space:nowrap}');
$assert('nowrap' === ($unbreakable['attrs']['layout']['flexWrap'] ?? null) && 'center' === ($unbreakable['attrs']['layout']['justifyContent'] ?? null), 'an unbreakable inline row is carried as nowrap', json_encode($unbreakable['attrs']));
$assert(str_contains($unbreakable['css'], '{text-align:center;justify-content:safe center!important}'), 'an overflowing centred row starts at its box and its items keep centred text', $unbreakable['css']);
$assert(str_contains($unbreakable['css'], '.wp-block-navigation-item{flex-shrink:0}'), 'items keep their widths in an overflowing row', $unbreakable['css']);
foreach (array('', '.menu{white-space:nowrap}@media (max-width:900px){.menu{white-space:normal}}') as $breakable) {
    $assert(!isset($inlineList($breakable)['attrs']['layout']['flexWrap']), 'an inline row that may break keeps core\'s wrap', $breakable);
}
// A row that breaks at some widths carries each width's own rule.
$byWidth = $inlineList('@media only screen and (min-width:641px){.menu{white-space:nowrap}}');
$assert(!isset($byWidth['attrs']['layout']['flexWrap']) && 1 === preg_match('/@media only screen and \(min-width:641px\)\s*\{[^{}]*__container\{flex-wrap:nowrap!important\}/', $byWidth['css']), 'a row that is unbreakable from a width up does not wrap there', $byWidth['css']);

// The responsive list container's wrap rule is asserted in
// tests/unit/engine-support-css-asset.php.

fwrite(STDOUT, "navigation nowrap row tests: passed\n");
