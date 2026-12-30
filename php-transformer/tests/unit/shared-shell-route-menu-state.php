<?php
declare(strict_types=1);

/**
 * One site header and footer that every route captured in its own state are
 * still one shell. The state is the capture's or the route's: the section
 * holding the served item stands open, the capture opened the phone menu on
 * some routes only, and a device copy carries marks the capture added. Every
 * template binds the one part and no page keeps a copy in its content.
 * A header that offers something else stays apart.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$css = 'header{display:block}.bar{display:flex;gap:12px;list-style:none;margin:0;padding:0}'
    . '.bar-link{display:inline-block;padding:10px 16px;border-bottom:1px solid transparent;color:#223344}.bar-link.bar-now{border-bottom-color:#aa3300;color:#aa3300}'
    . '.sub-link{display:inline-block;padding:6px 10px;color:#223344}.sub-link.sub-now{color:#aa3300}.drop{position:absolute;display:none}.bar-item:hover .drop{display:block}'
    . '.panel{position:fixed;inset:0;background:#fff}.panel[data-shut="true"]{display:none}.row{display:block}.row.now{color:#aa3300}.row .kids{display:none}.row.open .kids{display:block}'
    . '[data-blocks-engine-capture-device-only="mobile"]{display:none}';
$menu = array(array('/', 'Home', array()), array(null, 'Services', array(array('/planning/', 'Planning'), array('/surveys/', 'Surveys'))), array('/contact/', 'Contact', array()));

// The desktop menu: boxed links, and a toggle beside the section's label. It has
// no id, so only its place in the header pairs it across routes.
$bar = static function (string $route) use ($menu): string {
    $item = static function (?string $href, string $label, string $class, string $kids = '') use ($route): string {
        $current = $href === $route ? 'true' : 'false';
        $tag = '' === $kids ? 'a' : 'div';
        return '<li class="' . $class . '-item" data-is-current="' . $current . '" aria-current="' . $current . '"><div class="box"><' . $tag
            . ('' === $kids ? ' href="' . $href . '"' : ' role="button" tabindex="0" aria-haspopup="true" aria-expanded="false"')
            . ' class="' . $class . '-link' . ($href === $route ? ' ' . $class . '-now' : '') . '"><div class="hold"><span class="label">' . $label . '</span></div></' . $tag . '>'
            . ('' === $kids ? '' : '<div class="iconbox"><button class="icon" aria-label="Toggle ' . $label . '"><svg width="0" height="0" viewBox="0 0 16 11" fill="black" xmlns="http://www.w3.org/2000/svg"><path d="M8 10L16 1L8 7Z"></path></svg></button></div>')
            . '</div>' . $kids . '</li>';
    };
    $items = '';
    foreach ($menu as [$href, $label, $children]) {
        $kids = '';
        foreach ($children as [$childHref, $childLabel]) $kids .= $item($childHref, $childLabel, 'sub');
        $items .= $item($href, $label, 'bar', '' === $kids ? '' : '<div class="drop" role="group" aria-label="' . $label . '"><ul class="list">' . $kids . '</ul></div>');
    }
    return '<nav class="mega" aria-label="Site"><ul class="bar">' . $items . '</ul></nav>';
};

// The phone menu's panel: the section holding the served item stands open.
$rows = static function (string $route) use ($menu): string {
    $items = '';
    foreach ($menu as [$href, $label, $children]) {
        $open = in_array($route, array_column($children, 0), true);
        $items .= '<li class="row' . ($href === $route ? ' now' : '') . ($open ? ' open' : '') . '"' . ($href === $route ? ' aria-current="page"' : '') . '><div class="wrap">'
            . '<a href="' . ($href ?? '#') . '">' . $label . '</a>' . '</div>';
        if (array() !== $children) {
            $items .= '<button type="button" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-label="' . $label . '"></button><ul class="kids">';
            foreach ($children as [$childHref, $childLabel]) $items .= '<li class="row' . ($childHref === $route ? ' now' : '') . '"' . ($childHref === $route ? ' aria-current="page"' : '') . '><a href="' . $childHref . '">' . $childLabel . '</a></li>';
            $items .= '</ul>';
        }
        $items .= '</li>';
    }
    return '<nav aria-label="Site"><ul class="rows">' . $items . '</ul></nav>';
};

$page = static function (string $route, bool $opened, bool $deviceDocument = false, string $extra = '') use ($bar, $rows): string {
    $id = 'data-blocks-engine-capture-dialog-0a1b2c3d4e';
    $box = static fn(string $shut): string => '<div class="panel" id="site-panel" role="dialog" aria-modal="true" data-shut="' . $shut . '">' . $rows($route) . '</div>';
    $evidence = htmlspecialchars((string) json_encode(array('resting' => array('html' => $box('true'), 'hidden' => true), 'opened' => array('html' => $box('false'))), JSON_UNESCAPED_SLASHES), ENT_QUOTES);
    $header = '<header id="top"><div class="tools"><div id="site-toggle" class="toggle" role="button" tabindex="0" aria-label="Open menu"'
        . ($opened ? ' aria-controls="' . $id . '" aria-haspopup="dialog" aria-expanded="false" data-blocks-engine-capture-dialog-trigger="' . $id . '"' : '') . '><span>Menu</span></div>'
        . ($opened ? '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="' . $id . '" data-blocks-engine-capture-dialog-panel="' . $id . '" data-blocks-engine-capture-existing-panel="' . $evidence . '">' . $box('true') . '</div>' : '')
        // The capture moves the panel beside its toggle; elsewhere it is where the source put it.
        . '</div>' . $bar($route) . $extra . ($opened ? '' : $box('true')) . '</header>';
    $footer = '<footer id="end">' . $bar($route) . '<p>Example Co.</p>'
        . ($deviceDocument ? '<div id="badge--data-blocks-engine-capture-mobile" class="badge" data-blocks-engine-capture-device-only="mobile"><p>Phone badge</p></div>' : '') . '</footer>';
    $body = $header . '<main><h1>Page ' . $route . '</h1><p>Text for ' . $route . '</p></main>' . $footer;
    return '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
        . ($deviceDocument ? '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $body . '</div>' : '<div id="root">' . $body . '</div>')
        . '</body></html>';
};

$plan = static function (array $pages, array $styles = array()) use ($css): array {
    $files = array('site.css' => $css) + $styles;
    foreach ($pages as $route => $html) $files[ltrim($route, '/') . 'index.html'] = $html;
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
};
$parts = static fn(array $plan, string $area): array => array_values(array_filter($plan['template_parts'], static fn(array $part): bool => $area === ($part['area'] ?? null)));
$shares = static function (array $plan, string $case) use ($parts, $assert): void {
    foreach (array('header', 'footer') as $area) {
        $slugs = array_column($parts($plan, $area), 'slug');
        $assert(array($area) === $slugs, "{$case}: one {$area} part serves the site: " . json_encode($slugs));
        foreach ($plan['templates'] as $template) $assert(str_contains($template['canonical_block_markup'], '"slug":"' . $area . '"'), "{$case}: template {$template['slug']} binds the {$area}.");
        foreach ($plan['pages'] as $row) $assert(!preg_match('/<' . $area . '[\s>]/', $row['canonical_block_markup']), "{$case}: {$row['source_path']} keeps no {$area} in its content.");
    }
};

$routes = array('/', '/planning/', '/surveys/', '/contact/', '/news/');

// The capture opened the phone menu on every route but one.
$pages = array();
foreach ($routes as $route) $pages[$route] = $page($route, '/news/' !== $route);
$built = $plan($pages);
$shares($built, 'menu opened on some routes');
foreach (array('header', 'footer') as $area) {
    // The current item is native navigation state, so no page's own is written into the part.
    $markup = $parts($built, $area)[0]['canonical_block_markup'];
    $assert(str_contains($markup, '<!-- wp:navigation '), "The shared {$area} holds a native menu.");
    $assert(!preg_match('/<[^>]*(?:aria-current="(?:page|true)"|\b(?:bar|sub)-now\b|class="row[^"]* now\b)/', $markup), "The shared {$area} names no page as the current one.");
}

// A menu route without evidence, and an entry page without it.
$pages = array();
foreach ($routes as $route) $pages[$route] = $page($route, !in_array($route, array('/', '/surveys/'), true));
$shares($plan($pages), 'entry route without an opened menu');

// The label of the section is a control without a link; it keeps its look and words.
$menus = implode('', array_column($built['menus'], 'block_markup'));
$assert(1 === preg_match('/<!-- wp:navigation-submenu (\{.*?\}) -->/', $menus, $submenu), 'The section with children is a native submenu.');
$assert(str_contains($submenu[1], 'bar-link') && str_contains($submenu[1], 'Services') && !str_contains($submenu[1], 'iconbox'), 'The submenu takes the label control, not the box it shares with the icon: ' . $submenu[1]);

// The entry page and another page the menu lists were captured without it.
$pages = array();
foreach (array_slice($routes, 0, 4) as $route) $pages[$route] = $page($route, !in_array($route, array('/', '/contact/'), true));
$shares($plan($pages), 'listed routes without an opened menu');

// The capture linked a stylesheet for two devices on most routes and wrote it
// inline, once per device, on one; the opened menu's rules are on some only.
$linked = '<link rel="stylesheet" href="/shell.css" media="not all" data-blocks-engine-capture-device-style="desktop tablet" data-blocks-engine-capture-source-media="all">';
$shell = '#top{padding:9px}#end{padding:7px}#site-panel{color:#112233}';
$styled = static function (string $css) use ($routes, $page, $linked): array {
    $pages = array();
    foreach ($routes as $route) {
        $opened = !in_array($route, array('/contact/', '/news/'), true);
        $inline = '';
        foreach (array('desktop', 'tablet') as $device) $inline .= '<style media="not all" data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="all">' . $css . '</style>';
        $styles = ('/contact/' === $route ? $inline . '<style>#fill{position:absolute;inset:0}</style>' : $linked) . (!$opened ? '' : '<style data-blocks-engine-capture-dialog-css="true">#site-panel{--panel-height:500px}</style>');
        $pages[$route] = str_replace('</head>', $styles . '</head>', $page($route, $opened, false, '<div id="fill" class="fill"></div>'));
    }
    return $pages;
};
$shares($plan($styled($shell), array('shell.css' => $shell)), 'one stylesheet linked or inline');
// Other rules under the same tags are another design.
$other = $plan($styled('#top{padding:40px}#end{padding:30px}#site-panel{color:#112233}'), array('shell.css' => $shell));
$assert(array('header') !== array_column($parts($other, 'header'), 'slug') || str_contains(implode('', array_column($other['pages'], 'canonical_block_markup')), '<header'), 'A route with other header rules keeps its own header.');

// The footer's device copy keeps capture marks its source row still has, and
// some routes' own rules keep an empty layer the others drop.
$pages = array();
foreach ($routes as $route) {
    $pages[$route] = str_replace('<p>Example Co.</p>', '<div id="fill" class="fill"></div><p>Example Co.</p>', $page($route, false, true));
    if (in_array($route, array('/contact/', '/news/'), true)) $pages[$route] = str_replace('</head>', '<style>#fill{position:absolute;inset:0}</style></head>', $pages[$route]);
}
$shares($plan($pages), 'device document');

// A header with content of its own is not the shared one.
$pages = array();
foreach ($routes as $route) $pages[$route] = $page($route, '/news/' !== $route, false, '/news/' === $route ? '<p class="alert">Newsroom desk</p>' : '');
$built = $plan($pages);
foreach ($built['templates'] as $template) foreach ($parts($built, 'header') as $part) if (str_contains($template['canonical_block_markup'], '"slug":"' . $part['slug'] . '"')) $assert(!str_contains($part['canonical_block_markup'], 'Newsroom desk'), 'A route\'s own header content stays out of the shared header.');
$held = json_encode(array($built['pages'], $built['template_parts']), JSON_UNESCAPED_SLASHES);
$assert(str_contains((string) $held, 'Newsroom desk'), 'A route\'s own header content is kept.');

echo "shared shell route menu state: ok\n";
