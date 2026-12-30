<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// A Bootstrap 3 masthead: a desktop bar and a mobile bar, body siblings, each
// shown by its own media query and each holding a copy of the same menu. Both
// bars are the site header, so both move into the header part.
$menu = '<nav class="navbar"><div class="navbar-header"><button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target=".navbar-collapse"><span class="sr-only">Toggle navigation</span><span class="icon-bar"></span></button></div>'
    . '<div class="navbar-collapse collapse"><ul class="nav navbar-nav"><li class="active"><a href="/index.html">Home</a></li><li><a href="/about/index.html">About</a></li><li><a href="/contact/index.html">Contact</a></li></ul></div></nav>';
$desktop = '<div class="topbar hidemobile"><div class="container"><a href="/index.html"><img src="logo.png" alt="Example Shop"></a></div><div class="menubar">' . $menu . '</div></div>';
$mobile = '<div class="topbar showmobile"><div class="container mobile"><div class="logo"><a href="/index.html"><img src="logo.png" alt="Example Shop"></a></div><div class="pull-right">' . $menu . '</div></div></div>';
$page = static fn(string $bars): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Welcome</title>'
    . '<style>.showmobile{display:none}.navbar-toggle{display:none}@media (max-width:767px){.showmobile{display:block}.hidemobile{display:none}.navbar-toggle{display:block;float:right}.navbar-collapse.collapse{display:none}}</style></head><body>'
    . $bars
    . '<div class="contents"><div class="container"><h1>Welcome</h1><p>Home copy.</p></div></div>'
    . '<div class="footer"><div class="container"><p>Example Shop, Main Street 1</p><a href="/privacy/index.html">Privacy</a></div></div></body></html>';
$subnav = '<div class="subnav"><nav><ul><li><a href="#hours">Hours</a></li><li><a href="#map">Map</a></li></ul></nav></div>';

$cases = array(
    'desktop bar then mobile bar' => array('bars' => $desktop . $mobile, 'header' => array('hidemobile', 'showmobile'), 'content' => array()),
    'mobile bar then desktop bar' => array('bars' => $mobile . $desktop, 'header' => array('showmobile', 'hidemobile'), 'content' => array()),
    // A following block with another menu is the page's own navigation.
    'page navigation after the bar' => array('bars' => $desktop . $subnav, 'header' => array('hidemobile'), 'content' => array('subnav')),
);
foreach ($cases as $label => $case) {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $page($case['bars']))))->toArray();
    $plan = (new WordPressSitePlan())->fromResult($result);
    $headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
    $assert(1 === count($headers), "$label: expected one header part, found " . count($headers));
    $header = $headers[0]['canonical_block_markup'];
    $at = -1;
    foreach ($case['header'] as $class) {
        $position = strpos($header, $class);
        $assert(false !== $position && $position > $at, "$label: the header part must hold the {$class} bar in source order");
        $at = $position;
    }
    $content = $plan['pages'][0]['canonical_block_markup'];
    foreach (array('hidemobile', 'showmobile') as $class) $assert(!str_contains($content, $class), "$label: the {$class} bar must leave page content");
    foreach ($case['content'] as $class) $assert(str_contains($content, $class) && !str_contains($header, $class), "$label: the {$class} block must stay page content");
    $assert(str_contains($content, 'Home copy.') && !str_contains($content, 'wp:template-part'), "$label: page content must remain, without an inline header reference");
    foreach ($plan['templates'] as $template) {
        $assert(1 === substr_count($template['canonical_block_markup'], '"slug":"' . $headers[0]['slug'] . '"'), "$label: template {$template['slug']} must place the header part once");
    }
}
// Several routes: the current item's dropdown parent carries route state, and
// two shop routes add a menu item, so their masthead is a second design. Each
// design's part holds both bars and no route keeps a bar in its content.
$site = array();
$routes = array('index.html' => 'Home', 'about/team/index.html' => 'Team', 'about/history/index.html' => 'History', 'contact/index.html' => 'Contact', 'shop/one/index.html' => 'One', 'shop/two/index.html' => 'Two');
foreach ($routes as $path => $title) {
    $item = static fn(string $href, string $label): string => '<li' . ($href === $path ? ' class="active"' : '') . '><a href="/' . $href . '">' . $label . '</a></li>';
    $routeMenu = '<nav class="navbar"><div class="navbar-header"><button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target=".navbar-collapse"><span class="sr-only">Toggle navigation</span><span class="icon-bar"></span></button></div><div class="navbar-collapse collapse"><ul class="nav navbar-nav">'
        . $item('index.html', 'Home') . '<li class="dropdown' . (str_starts_with($path, 'about/') ? ' childactive' : '') . '"><a href="/about/index.html" class="dropdown-toggle">About</a><ul class="dropdown-menu">' . $item('about/team/index.html', 'Team') . $item('about/history/index.html', 'History') . '</ul></li>'
        . $item('contact/index.html', 'Contact') . (str_starts_with($path, 'shop/') ? $item('shop/index.html', 'Shop') : '') . '</ul></div></nav>';
    $site[$path] = str_replace(array('<title>Welcome', '<h1>Welcome', $menu), array('<title>' . $title, '<h1>' . $title, $routeMenu), $page($desktop . $mobile));
}
$plan = (new WordPressSitePlan())->fromResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $site))->toArray());
$headers = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === ($part['area'] ?? null)));
$assert(2 === count($headers), 'routes: expected one header part per masthead design, found ' . count($headers));
foreach ($headers as $part) $assert(str_contains($part['canonical_block_markup'], 'hidemobile') && str_contains($part['canonical_block_markup'], 'showmobile') && 'shared_shell' === $part['placement']['kind'], "routes: header part {$part['slug']} must hold both bars and be placed by templates");
foreach ($plan['pages'] as $routePage) {
    $markup = $routePage['canonical_block_markup'];
    if (!str_contains($markup, 'copy.')) continue;
    $assert(!str_contains($markup, 'hidemobile') && !str_contains($markup, 'showmobile'), "routes: {$routePage['slug']} must not keep a masthead bar in its content");
}

fwrite(STDOUT, "Device variant header bars tests passed\n");
