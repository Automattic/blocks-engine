<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A phone menu whose panel opens below the header. The fixed panel's closed
// state is zero wide and hidden; the source button turns into its close button.
$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$document = static function (string $current, string $extra = '', string $dir = 'rtl'): string {
    $items = '';
    foreach ( array('index' => 'Home', 'about' => 'About', 'visit' => 'Visit') as $slug => $label ) {
        $items .= '<li class="menu-item' . ( $slug === $current ? ' current-menu-item' : '' ) . '"><a href="' . $slug . '.html"' . ( $slug === $current ? ' aria-current="page"' : '' ) . '>' . $label . '</a></li>';
    }
    return '<!doctype html><html dir="' . $dir . '"><head><title>' . $current . '</title><style>*{box-sizing:border-box}body{margin:0;font:16px/1.5 sans-serif}'
        . '.site-head{position:fixed;top:0;left:0;width:100%;height:80px;background:#fff;z-index:100}'
        . '.row{display:flex;align-items:center;justify-content:space-between;height:80px;padding:0 15px}'
        . '.burger{display:none;width:45px;height:45px;border:0;background:#0a5;color:#fff;padding:0}'
        . '.icon{font-family:Icons;font-style:normal;font-size:20px}.icon:before{content:"\f0c9"}'
        . '.menu{display:flex;gap:20px;list-style:none;margin:0;padding:0}.menu a{color:#222;display:block;padding:8px 0}.menu .current-menu-item a{color:#0a5}'
        . 'main{position:relative;z-index:10;height:2000px;padding-top:80px}'
        . '@media(max-width:991px){.burger{display:block}.menu{flex-direction:column}'
        . '.panel{position:fixed;top:80px;right:0;bottom:-80px;width:0;padding:25px;visibility:hidden;z-index:999;overflow:hidden auto;background:#fff}'
        . '.panel.active{width:100%;visibility:visible}}' . $extra . '</style></head><body><header class="site-head"><div class="row"><a class="brand" href="index.html">Brand</a>'
        . '<button class="burger menu-toggle" aria-label="Menu"><i class="icon"></i></button><div class="panel"><nav><ul class="menu">' . $items . '</ul></nav></div></div></header>'
        . '<main><h1>' . $current . '</h1><p>Page ' . $current . '</p></main></body></html>';
};
/** @return array{header: string, css: string, headers: int} */
$compile = static function (array $files, string $entrypoint = 'index.html'): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => $entrypoint, 'files' => $files));
    $plan = $result->toWordPressSitePlanView()['wordpress_site_plan'];
    $headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === $part['area']));
    $css = '';
    foreach ( $result->toArray()['assets'] as $asset ) {
        $css .= 'css' === ( $asset['kind'] ?? '' ) && ! str_contains($asset['path'], 'editor') ? $asset['content'] . "\n" : '';
    }
    return array('header' => $headers[0]['canonical_block_markup'] ?? '', 'css' => $css, 'headers' => count($headers));
};
$panelTop = '--blocks-engine-navigation-panel-top:80px';

$offset = $compile(array('index.html' => $document('index')));
$assert(str_contains($offset['css'], $panelTop), 'The open panel keeps its authored offset below the header.');
$fullScreen = $compile(array('index.html' => $document('index', '@media(max-width:991px){.panel{top:0;bottom:0}}')));
$assert(! str_contains($fullScreen['css'], '--blocks-engine-navigation-panel-top'), 'A full-screen panel keeps the regular overlay.');
$partial = $compile(array('index.html' => $document('index', '@media(max-width:991px){.panel{max-width:300px}}')));
$assert(! str_contains($partial['css'], '--blocks-engine-navigation-panel-top'), 'A panel narrower than the screen is not widened.');

// The offset is not route state.
$pages = array('index.html' => $document('index'), 'about.html' => $document('about'), 'visit.html' => $document('visit'));
$shapes = array();
foreach ( array_keys($pages) as $entrypoint ) {
    $routes = $compile($pages, $entrypoint);
    $assert(1 === $routes['headers'], 'Pages that differ in current item share one header.');
    $assert(str_contains($routes['css'], $panelTop), 'The shared header keeps the panel offset.');
    $shapes[] = preg_replace('/\{\{[^}]*\}\}/', '', $routes['header']);
}
$assert(1 === count(array_unique($shapes)), 'The header markup does not depend on the current item.');

$chrome = HeadlessChrome::find();
if ( '' === $chrome ) {
    echo "navigation-offset-panel: ok\n";
    return;
}

/** Core's rendered navigation in place of its block comment, with the theme's rule that shows it on phones. */
$render = static function (array $site, string $dir, int $count, string $bodyClass, bool $open): string {
    $items = '';
    for ( $index = 0; $index < $count; $index++ ) {
        $items .= '<li class="wp-block-navigation-item wp-block-navigation-link menu-item"><a class="wp-block-navigation-item__content" href="#">Item</a></li>';
    }
    $header = preg_replace_callback('/<!-- wp:navigation (\{.*?\}) \/-->/s', static function (array $match) use ($items, $open): string {
        $class = json_decode($match[1], true)['className'] ?? '';
        return '<nav class="wp-block-navigation is-responsive is-vertical ' . $class . '" style="gap:20px"><button class="wp-block-navigation__responsive-container-open"><svg width="24" height="24"></svg></button>'
            . '<div class="wp-block-navigation__responsive-container' . ( $open ? ' is-menu-open has-modal-open' : '' ) . '"><div class="wp-block-navigation__responsive-close"><div class="wp-block-navigation__responsive-dialog">'
            . '<button class="wp-block-navigation__responsive-container-close"><svg width="24" height="24"></svg></button><div class="wp-block-navigation__responsive-container-content">'
            . '<ul class="wp-block-navigation__container is-responsive wp-block-navigation ' . $class . '">' . $items . '</ul></div></div></div></div></nav>';
    }, $site['header']);
    $core = (string) file_get_contents(dirname(__DIR__) . '/fixtures/core-navigation-style.css');

    return '<!doctype html><html dir="' . $dir . '"><head><style>' . $core . $site['css'] . '@media(max-width:599px){nav.wp-block-navigation.is-responsive{display:flex!important}}html{scrollbar-width:none}</style></head><body class="' . $bodyClass . '">' . $header . '<main></main></body></html>';
};
$measure = static function (string $html, int $width) use ($chrome): array {
    $temp = tempnam(sys_get_temp_dir(), 'offset-panel-');
    $file = $temp . '.html';
    unlink($temp);
    $script = 'frame.onload=()=>{const d=frame.contentDocument,q=s=>d.querySelector(s),box=s=>{const r=q(s).getBoundingClientRect();return [r.x,r.y,r.width,r.height].map(Math.round)},'
        . 'hit=s=>{const r=q(s).getBoundingClientRect(),e=d.elementFromPoint(r.x+r.width/2,r.y+r.height/2);return !!e&&(q(s)===e||q(s).contains(e))};'
        . 'const p=".wp-block-navigation__responsive-container-content",c=".wp-block-navigation__responsive-container-close",o=".wp-block-navigation__responsive-container-open";'
        . 'const out={panel:box(p),list:box(p+">ul"),item:box(p+" li")[3],link:box(p+" li a")[2],linkLeft:box(p+" li a")[0],close:box(c),opener:box(o),closeHit:hit(c),brandHit:hit(".brand"),closeColor:frame.contentWindow.getComputedStyle(q(c)).color,panelHit:!!d.elementFromPoint(195,700)?.closest(p)};'
        . 'q(o).focus();out.focusable=d.activeElement===q(o);q(p).scrollTop=1e5;out.last=Math.round([...d.querySelectorAll(p+" li")].pop().getBoundingClientRect().bottom);document.body.dataset.result=JSON.stringify(out)};';
    file_put_contents($file, '<!doctype html><body><iframe id="frame" style="border:0;width:' . $width . 'px;height:844px"></iframe><script>' . $script . 'frame.srcdoc=' . json_encode($html, JSON_HEX_TAG | JSON_THROW_ON_ERROR) . ';</script></body>');
    try {
        $output = shell_exec(HeadlessChrome::command($chrome) . ' --virtual-time-budget=3000 --dump-dom --window-size=1500,900 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    } finally {
        unlink($file);
    }
    preg_match('/data-result="([^"]+)"/', (string) $output, $match);
    $result = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);

    return is_array($result) ? $result : throw new RuntimeException('The browser measured the open menu.');
};
// Ancestors that would otherwise become the fixed panel's containing block.
$tied = '.site-head{backdrop-filter:blur(4px)}@media(max-width:991px){.row{transform:translateZ(0)}}';
foreach ( array('rtl', 'ltr') as $dir ) {
    foreach ( array('', $tied) as $extra ) {
        $site = $compile(array('index.html' => $document('index', $extra, $dir)));
        $open = $measure($render($site, $dir, 3, '', true), 390);
        $label = $dir . ( '' === $extra ? '' : ' in a transformed row' ) . ': ' . json_encode($open);
        $assert(array(0, 80, 390, 764) === $open['panel'], 'The panel fills the screen below the header, ' . $label);
        $assert(array(25, 105, 340) === array_slice($open['list'], 0, 3), 'The panel padding insets the list, ' . $label);
        $assert(3 * $open['item'] + 40 === $open['list'][3], 'The list keeps the menu\'s block gap, ' . $label);
        $assert($open['opener'] === $open['close'] && array(45, 45) === array_slice($open['close'], 2), 'The close button takes the menu button\'s box, ' . $label);
        $assert($open['closeHit'] && $open['brandHit'] && $open['panelHit'], 'The header, close button and panel are all on top, ' . $label);
        $assert('rgb(255, 255, 255)' === $open['closeColor'], 'The close icon shows on the button, ' . $label);
    }
}
// The landmark or the list itself can be the panel.
foreach ( array(
    '<nav class="panel"><ul class="menu">' => '</ul></nav></div></header>',
    '<nav><ul class="menu panel">' => '</ul></nav></div></header>',
) as $start => $end ) {
    $html = str_replace(array('<div class="panel"><nav><ul class="menu">', '</ul></nav></div></div></header>'), array($start, $end), $document('index', '', 'ltr'));
    $shape = $measure($render($compile(array('index.html' => $html)), 'ltr', 3, '', true), 390);
    $assert(array(0, 80, 390, 764) === $shape['panel'] && array(25, 105, 340) === array_slice($shape['list'], 0, 3) && $shape['closeHit'], 'The panel is placed for ' . $start . ': ' . json_encode($shape));
}
// The rule that shows the panel states the open box; the closed one differs.
$closedBox = '@media(max-width:991px){.panel{bottom:auto;height:100%;padding:60px 0 0;opacity:0}.panel.active{padding:25px;opacity:1}.panel.wide{background:#fff}}';
$shown = $measure($render($compile(array('index.html' => $document('index', $closedBox))), 'rtl', 3, '', true), 390);
$assert(array(0, 80, 390, 764) === $shown['panel'] && array(25, 105, 340) === array_slice($shown['list'], 0, 3), 'The panel takes its open padding and height: ' . json_encode($shown));
$long = $measure($render($site, 'ltr', 40, '', true), 390);
$assert($long['last'] <= 844 - 25, 'A long menu scrolls to its last item: ' . json_encode($long));
$admin = $measure($render($site, 'ltr', 3, 'admin-bar', true), 700);
$assert(112 === $admin['panel'][1], 'The panel moves down with the admin bar: ' . json_encode($admin));
$phoneAdmin = $measure($render($site, 'ltr', 3, 'admin-bar', true), 390);
$assert(80 === $phoneAdmin['panel'][1], 'A phone admin bar scrolls away, so the panel stays under the fixed header: ' . json_encode($phoneAdmin));
$desktop = $measure($render($site, 'ltr', 3, '', false), 1440);
$assert(0 === $desktop['opener'][2] && 80 > $desktop['list'][1], 'The desktop row stays in the header: ' . json_encode($desktop));

// A panel the source drops down from its header, over the page or in the
// header's own flow, keeps its own box. The button's class styles only the button.
$dropdown = static fn (string $panel, string $header = '%button%<nav id="menu" class="menu">%links%</nav>'): string => '<!doctype html><html><head><title>Menu</title><style>*{box-sizing:border-box}body{margin:0;font:16px/1.5 sans-serif}'
    . '.site-head{position:relative;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;background:#fff}.brand{line-height:80px}'
    . '.menu{display:flex;gap:20px;margin:0;padding:0;list-style:none}.burger{display:none}'
    . '@media(max-width:700px){.burger{display:block;width:60px;height:40px;padding:0}.menu{display:none;padding:15px;background:#fd9;' . $panel . '}.menu.open{display:grid}}</style></head>'
    . '<body><header class="site-head"><a class="brand" href="#top">Brand</a>' . strtr($header, array( '%button%' => '<button class="burger" aria-label="Menu" aria-expanded="false" aria-controls="menu">Menu</button>', '%links%' => '<a href="#a">One</a><a href="#b">Two</a><a href="#c">Three</a>' )) . '</header><main><h1>Menu</h1></main></body></html>';
foreach ( array(
    'below the header' => array( 'position:absolute;top:100%;left:0;right:0', array(0, 80, 390), 15 ),
    'inset, with a border' => array( 'position:absolute;top:calc(100% + 8px);left:20px;right:20px;border:2px solid #c00', array(20, 88, 350), 17 ),
    'centred by a shift' => array( 'position:absolute;top:90%;left:50%;width:80%;transform:translateX(-50%)', array(39, 72, 312), 15 ),
    'at one edge' => array( 'position:absolute;top:100%;right:10px;width:200px', array(180, 80, 200), 15 ),
    'in the header\'s flow' => array( 'width:100%', array(0, 80, 390), 15 ),
    'fixed' => array( 'position:fixed;top:80px;left:0;right:0', array(0, 80, 390), 15 ),
) as $case => [$declarations, $place, $inset] ) {
    $open = $measure($render($compile(array('index.html' => $dropdown($declarations))), 'ltr', 3, '', true), 390);
    $label = $case . ': ' . json_encode($open);
    $assert($place === array_slice($open['panel'], 0, 3), 'The panel opens where the source puts it, ' . $label);
    $assert($open['list'][3] + 2 * $inset === $open['panel'][3] && 844 / 2 > $open['panel'][3], 'The panel is as tall as its links, ' . $label);
    $assert('fixed' === $case || $open['link'] + 2 * $inset === $open['panel'][2], 'Links fill their row, as in the source grid, ' . $label);
    $assert('fixed' === $case || $open['focusable'], 'Core can hand focus back to the menu button, ' . $label);
    $assert(array(330, 20, 60, 40) === $open['close'] && $open['closeHit'] && $open['brandHit'], 'The header stays in place and in view, ' . $label);
}
$beside = $dropdown('position:absolute;top:100%;right:0;width:200px', '<nav style="position:relative">%button%<ul id="menu" class="menu"><li><a href="#a">One</a></li><li><a href="#b">Two</a></li></ul></nav>');
$beside = $measure($render($compile(array('index.html' => $beside)), 'ltr', 2, '', true), 390);
$assert(array(190, 60, 200) === array_slice($beside['panel'], 0, 3), 'A panel beside its button hangs from their landmark: ' . json_encode($beside));
$scrolling = $measure($render($compile(array('index.html' => $dropdown('position:absolute;top:100%;left:0;right:0;max-height:140px;overflow-y:auto', '%button%<nav id="menu" class="menu">' . str_repeat('<a href="#a">Item</a>', 30) . '</nav>'))), 'ltr', 30, '', true), 390);
$assert(140 === $scrolling['panel'][3] && 220 >= $scrolling['last'], 'A panel of limited height scrolls to its last item: ' . json_encode($scrolling));

// The open rule may name the menu by its tag, and may be all that places it.
$named = static fn (string $page, string $opened, string $selector = 'nav.open'): string => str_replace('.menu.open{', $selector . '{' . $opened, $page);
foreach ( array(
    'unclipped' => $named($dropdown('position:absolute;top:100%;left:0;right:0;clip-path:inset(0 0 100% 0)'), 'clip-path:none;'),
    'moved back' => $named($dropdown('position:absolute;top:100%;left:0;right:0;transform:translateX(110%)'), 'transform:none;'),
    'in the flow' => $named($dropdown('width:100%'), ''),
    'placed on opening' => $named($dropdown(''), 'position:absolute;top:100%;left:0;right:0;'),
    'placed by its header\'s class' => $named($dropdown(''), 'position:absolute;top:100%;left:0;right:0;', '.site-head.open nav'),
    'under a header that is always fixed' => $named(str_replace('.site-head{position:relative;', '.site-head{position:fixed;top:0;left:0;width:100%;', $dropdown('position:absolute;top:100%;left:0;right:0')), '', '.site-head.open nav'),
    'beside another menu shown by its own class' => str_replace(array( '.menu.open{', '<main>' ), array( 'nav.active{display:flex}.menu.open{transform:none;', '<main><nav class="active"><a href="#z">Other</a></nav>' ), $dropdown('position:absolute;top:100%;left:0;right:0;transform:translateX(100%)')),
    'beside a button styled again in a card' => str_replace(array( '<style>', '<main>' ), array( '<style>.card .button{display:flex}body .button{display:inline-flex;height:52px;padding:0 40px;border-radius:99px}', '<main><a class="button" href="#z">Join</a><div class="card"><p>Card</p></div>' ), $named($dropdown('position:absolute;top:100%;left:0;right:0'), '')),
    'a low row, stacked here' => $named($dropdown('position:absolute;top:100%;left:0;right:0'), 'height:64px;max-height:64px;overflow:hidden;', '.menu.open'),
) as $case => $page ) {
    $open = $measure($render($compile(array('index.html' => $page)), 'ltr', 3, '', true), 390);
    $label = $case . ': ' . json_encode($open);
    $assert(array(0, 80, 390) === array_slice($open['panel'], 0, 3) && $open['list'][3] + 30 === $open['panel'][3], 'The panel opens in its open box, ' . $label);
    $assert($open['closeHit'] && $open['brandHit'], 'The header stays in view, ' . $label);
}

// A sheet, a drawer, or a panel whose open box the closed one does not tell.
$unread = static fn (string $page): string => str_replace('.menu.open{display:grid}', '', $page);
foreach ( array(
    'sheet' => $dropdown('position:absolute;top:0;left:0;right:0;height:100vh'),
    'drawer' => $dropdown('position:absolute;top:60px;left:-100%;width:100%'),
    'drawer past the far edge' => $dropdown('position:absolute;top:60px;left:100%;width:100%'),
    'closed by a clip' => $unread($dropdown('position:absolute;top:100%;left:0;right:0;clip-path:inset(0 0 100% 0)')),
    'closed by a shift' => $unread($dropdown('position:absolute;top:100%;left:0;right:0;transform:translateX(110%)')),
    'sheet placed by its open rule' => $named($dropdown(''), 'position:fixed;inset:0;height:100dvh;'),
    'header that becomes a sheet without being fixed' => str_replace('.menu.open{display:grid}', '.site-head.open{position:absolute;inset:0;height:100dvh}.site-head.open nav{display:grid}', $dropdown('width:100%')),
    'sheet placed by its header\'s class' => $named($dropdown('position:absolute;top:100%;left:0;right:0'), 'position:fixed;inset:0;height:100dvh;', '.site-head.open nav'),
) as $case => $page ) {
    $css = $compile(array('index.html' => $page))['css'];
    $assert(0 === preg_match('/container-content\{position:(?:absolute|relative)/', $css), 'The regular overlay stays: ' . $case);
}
// Core opens every submenu, and only a header that scrolls away lets the page scroll to the last one.
$submenus = $dropdown('position:absolute;top:100%;left:0;right:0', '<nav>%button%<ul id="menu" class="menu">' . str_repeat('<li><a href="#a">Item</a><ul class="sub"><li><a href="#b">Part</a></li><li><a href="#c">Part</a></li></ul></li>', 5) . '</ul></nav>');
$submenus = str_replace('</style>', '@media(max-width:700px){.sub{display:none}}</style>', $submenus);
foreach ( array( 'relative' => true, 'fixed' => false, 'sticky' => false, 'fixed, with a panel that scrolls' => true ) as $case => $drops ) {
    $page = str_replace('.site-head{position:relative;', '.site-head{position:' . strtok($case, ',') . ';top:0;left:0;width:100%;', $submenus);
    $page = str_contains($case, 'scrolls') ? str_replace('.menu.open{', '.menu.open{max-height:300px;overflow-y:auto;', $page) : $page;
    $css = $compile(array('index.html' => $page))['css'];
    $assert($drops === (bool) preg_match('/container-content\{position:absolute/', $css), 'A menu with submenus is reachable to its last link, header ' . $case);
}
// The open class may be one another element has, when the rule is not about that element.
$shared = $dropdown('position:fixed;top:80px;left:0;width:280px', '%button%<nav id="menu" class="menu"><a class="active" href="#a">One</a><a href="#b">Two</a></nav>');
foreach ( array('header>.active', 'header .active') as $opening ) {
    $css = $compile(array('index.html' => str_replace('.menu.open{display:grid}', $opening . '{display:grid;width:100%}', $shared)))['css'];
    $assert(str_contains($css, $panelTop), 'A current link with the open class does not hide the open rule: ' . $opening);
}

// Close keeps the colour the source draws its button in. The box behind a
// see-through header cannot be read from it.
$over = '.site-head{position:absolute;top:0;left:0;right:0;background:none;color:#fed}body{background:#fff}';
$bar = static fn (string $css, string $inside = '<i></i>'): string => str_replace(
    array( '</style>', 'aria-controls="menu">Menu<' ),
    array( $over . '.burger{background:none;border:0}' . $css . '</style>', 'aria-controls="menu">' . $inside . '<' ),
    $dropdown('position:absolute;top:100%;left:0;right:0')
);
foreach ( array(
    'bars with their own colour' => array( $bar('.burger i{display:block;width:24px;height:2px;background:#fed}'), 'rgb(255, 238, 221)' ),
    'bars in the inherited text colour' => array( $bar('.burger{color:inherit}.burger i{display:block;width:24px;height:2px;background:currentColor}'), 'rgb(255, 238, 221)' ),
    'bars in a button\'s default colour' => array( $bar('.burger i{display:block;width:24px;height:2px;background:currentColor}'), 'rgb(0, 0, 0)' ),
    'a word' => array( $bar('.burger{color:#fed}', 'Menu'), 'rgb(255, 238, 221)' ),
    'a drawing' => array( $bar('.burger{color:#fed}', '<svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor"><path d="M3 6h18M3 12h18"/></svg>'), 'rgb(255, 238, 221)' ),
    'a drawing painted on its shape' => array( $bar('.site-head{background:#111}', '<svg viewBox="0 0 24 24" width="24" height="24"><path stroke="#fed" stroke-width="2" d="M3 6h18M3 12h18"/></svg>'), 'rgb(255, 238, 221)' ),
    'a drawing painted by a rule for its shape' => array( $bar('.site-head{background:#111}.burger path{fill:#fed}', '<svg viewBox="0 0 24 24" width="24" height="24"><path d="M3 6h18v2H3z"/></svg>'), 'rgb(255, 238, 221)' ),
    'a drawing in the button\'s text colour' => array( $bar('.burger{color:#fed}', '<svg viewBox="0 0 24 24" width="24" height="24"><path fill="currentColor" d="M3 6h18v2H3z"/></svg>'), 'rgb(255, 238, 221)' ),
    'a drawing on a shape in the header\'s colour' => array( $bar('.site-head{background:#fff}', '<svg viewBox="0 0 24 24" width="24" height="24" fill="none"><rect width="24" height="24" fill="white"/><path stroke="#123" stroke-width="2" d="M3 6h18M3 12h18"/></svg>'), 'rgb(17, 34, 51)' ),
    'a disc behind lines in the header\'s colour' => array( $bar('.site-head{background:#fff}', '<svg viewBox="0 0 24 24" width="24" height="24" fill="none"><circle cx="12" cy="12" r="12" fill="#123"/><path stroke="#fff" stroke-width="2" d="M6 9h12M6 15h12"/></svg>'), 'rgb(17, 34, 51)' ),
    'a drawing cut by a mask' => array( $bar('', '<svg viewBox="0 0 24 24" width="24" height="24"><defs><clipPath id="c"><rect fill="#00f" width="24" height="24"/></clipPath></defs><path fill="#fed" d="M3 6h18v2H3z"/></svg>'), 'rgb(255, 238, 221)' ),
    'bars on a faint disc' => array( $bar('.burger b{display:block;width:40px;height:40px;background:rgba(0,0,255,.08)}.burger i{display:block;width:24px;height:2px;background:#fed}', '<b></b><i></i>'), 'rgb(255, 238, 221)' ),
    'bars that cannot be read, on a dark header' => array( $bar('.site-head{background:#111}.burger:before{content:"";display:block;width:24px;height:2px;background:#fff}', ''), 'rgb(255, 238, 221)' ),
) as $case => [$page, $color] ) {
    $open = $measure($render($compile(array('index.html' => $page)), 'ltr', 3, '', true), 390);
    $assert($color === $open['closeColor'], 'Close is drawn in the source\'s colour, ' . $case . ': ' . json_encode($open));
}

// Boxes inside the panel keep insetting the links.
foreach ( array(
    'on the list' => array( '<nav id="menu" class="menu"><ul style="list-style:none;margin:0;padding:6px var(--side) 18px">%links%</ul></nav>', 15 + 20 ),
    'on a box around the list' => array( '<nav id="menu" class="menu"><div style="padding:6px 12px 18px"><ul style="list-style:none;margin:0;padding:0 8px">%links%</ul></div></nav>', 15 + 20 ),
) as $case => [$menu, $inset] ) {
    $page = $dropdown('position:absolute;top:100%;left:0;right:0', '%button%' . str_replace('%links%', '<li><a href="#a">One</a></li><li><a href="#b">Two</a></li>', $menu));
    $open = $measure($render($compile(array('index.html' => str_replace('</style>', ':root{--side:clamp(20px,4.5vw,64px)}</style>', $page))), 'ltr', 2, '', true), 390);
    $assert($inset === $open['linkLeft'], 'The links keep their inset, ' . $case . ': ' . json_encode($open));
}
echo "navigation-offset-panel: ok\n";
