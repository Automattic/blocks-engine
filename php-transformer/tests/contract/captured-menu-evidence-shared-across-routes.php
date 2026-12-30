<?php
declare(strict_types=1);

// A capture opens the phone menu on only some routes. The toggle and panel are
// the site's, so every route with the same toggle and panel gets the working
// menu and one header part. A different panel or toggle keeps its own header.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . substr($detail, 0, 3000) : '') . PHP_EOL);
};
const CLOSE = '<button type="button" class="%s" hidden="" data-blocks-engine-capture-dialog-close="%s" aria-label="Close">Close</button>';
$json = static fn (array $value): string => htmlspecialchars((string) json_encode($value, JSON_THROW_ON_ERROR), ENT_QUOTES);
$items = array('/' => 'Home', '/about/' => 'About', '/work/' => 'Work', '/contact/' => 'Contact');

/** @param array{evidence?:string,number?:int,report?:bool,extra?:string,toggle?:bool,icon?:string,authored?:string,close?:string} $options */
$page = static function (string $route, array $options = array()) use ($items, $json): string {
    $menu = static function (string $class, string $extra = '') use ($items, $route): string {
        $list = '';
        foreach ($items as $href => $label) $list .= '<li class="item' . ($href === $route ? ' current-menu-item' : '') . '"><a href="' . $href . '"' . ($href === $route ? ' aria-current="page"' : '') . '>' . $label . '</a></li>';
        return '<ul class="' . $class . '">' . $list . $extra . '</ul>';
    };
    $kind = $options['evidence'] ?? '';
    $key = 'data-blocks-engine-capture-dialog-' . ($options['number'] ?? 0);
    $inner = '<nav class="sheet-nav">' . $menu('sheet-list', $options['extra'] ?? '') . '</nav>';
    $toggle = ' ' . ($options['authored'] ?? '');
    $panel = '';
    $class = 'sheet';
    // The capture adds a close control after a panel that has none.
    $close = '';
    if ('' !== $kind) {
        if ('none' !== ($options['close'] ?? 'none')) $close = 'include' === $options['close'] ? '<!--#include virtual="/parts/close.html" -->' : sprintf(CLOSE, $options['close'], $key);
        $dropdown = 'dropdown' === $kind ? ' data-blocks-engine-capture-dropdown' : '';
        $opened = array('style' => 'display: block;', 'class' => 'sheet is-open data-blocks-engine-capture-dialog' . $dropdown);
        $toggle = ' aria-controls="' . $key . '" aria-expanded="false" aria-haspopup="' . ('dialog' === $kind ? 'dialog' : 'menu') . '" data-blocks-engine-capture-dialog-trigger="' . $key . '" data-blocks-engine-capture-dialog-panel-state="' . $json(array('html' => $inner) + $opened) . '"';
        $panel = ' id="' . $key . '" hidden="" style="display: block;" data-blocks-engine-capture-observed-placement="true" data-blocks-engine-capture-dialog-panel="' . $key . '" data-blocks-engine-capture-existing-panel="'
            . $json(array('resting' => array('style' => null, 'class' => 'sheet' . $dropdown, 'hidden' => false), 'opened' => $opened)) . '"';
        $class = $opened['class'];
    }
    $button = false === ($options['toggle'] ?? true) ? '' : '<button type="button" class="opener"' . $toggle . '><svg viewBox="0 0 24 24" width="24" height="24"><path d="' . ($options['icon'] ?? 'M4 6h16M4 12h16M4 18h16') . '"></path></svg></button>';
    return '<!doctype html><html><head><meta charset="utf-8"><title>Page ' . $route . '</title><link rel="stylesheet" href="/style.css"></head><body>'
        . '<header class="top"><div class="row"><a href="/" class="brand">Example</a><nav class="wide">' . $menu('wide-list') . '</nav>' . $button . '</div>'
        . '<div class="' . $class . '"' . $panel . '>' . $inner . '</div>' . $close . '</header>'
        . '<main><h1>Page ' . $route . '</h1><p>Copy of ' . $route . '.</p></main><footer class="foot"><p>Example, Main Street 1</p></footer></body></html>';
};
$css = '.top{background:#fff;position:relative}.row{display:flex;justify-content:space-between;padding:16px}.wide-list{display:flex;gap:16px;list-style:none}'
    . '.opener{display:none}.sheet{display:none}@media (max-width:767px){.wide{display:none}.opener{display:block}.sheet{position:absolute;top:100%;left:0;right:0;background:#eee}.sheet.is-open{display:block}}';
$input = static function (array $routes) use ($page, $css): array {
    $files = array('style.css' => $css, 'parts/close.html' => sprintf(CLOSE, 'data-blocks-engine-capture-generated-close', 'data-blocks-engine-capture-dialog-3'));
    $captured = array();
    foreach ($routes as $route => $options) {
        $path = ltrim($route . 'index.html', '/');
        $files[$path] = $page($route, $options);
        $components = array();
        if (!empty($options['report'])) {
            $dialog = '<div class="sheet"><p>Observed</p></div>';
            $trigger = array('selector' => 'header button', 'tag' => 'button', 'label' => '', 'dataBindings' => array());
            $components[] = array('selector' => 'header button', 'kind' => 'menu', 'initial' => 'closed', 'status' => 'captured',
                'states' => array(array('id' => 'closed', 'html' => '', 'evidence' => array('status' => 'captured', 'trigger' => $trigger, 'dialog' => array('html' => $dialog, 'htmlBytes' => strlen($dialog), 'htmlTruncated' => false, 'presentation' => 'dropdown')))),
                'transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => 'header button', 'action' => 'click'))));
        }
        $captured[] = array('receipt' => array('url' => 'https://example.test' . $route, 'path' => $path), 'page' => array('sourceUrl' => 'https://example.test' . $route, 'components' => $components));
    }
    $files['capture-receipt.json'] = json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array_column($captured, 'receipt')));
    $files['interaction-states.json'] = json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v3', 'pages' => array_column($captured, 'page')));
    return array('entrypoint' => 'index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files, 'reports' => array('capture-receipt.json', 'interaction-states.json'));
};
/** Header markup => the routes it serves. */
$headers = static function (array $plan): array {
    $parts = array();
    foreach ($plan['template_parts'] as $part) {
        if ('header' !== ($part['area'] ?? null)) continue;
        $sources = array_keys($part['provenance']['sources'] ?? array());
        if (array() === $sources) $sources = $part['placement']['source_paths'] ?? array();
        sort($sources);
        // Dialog trigger ids are hashed from the route that was compiled.
        $parts[preg_replace('/dialog-trigger-[0-9a-f]{16}/', 'dialog-trigger', $part['canonical_block_markup'])] = $sources;
    }
    ksort($parts);
    return $parts;
};
$compile = static fn (array $input): array => $headers((new ArtifactCompiler())->compile($input)->toArray()['source_reports']['wordpress_site_plan']);
$staged = static function (array $input) use ($headers): array {
    $compiler = new ArtifactCompiler();
    $shared = $compiler->prepareShared($input);
    $pages = array();
    foreach ($shared['analysis']['page_ids'] as $id) $pages[$id] = $compiler->preparePage($input, $shared, (string) $id);
    return $headers($compiler->compose($shared, $compiler->compilePreparedPages($shared, $pages))->toArray()['source_reports']['wordpress_site_plan']);
};
$routes = array('/', '/about/');
$all = array('about/index.html', 'index.html');
$shop = array('extra' => '<li class="item"><a href="/shop/">Shop</a></li>');
$opensMenu = static fn (string $markup): bool => str_contains($markup, '"overlayMenu":"mobile"') || str_contains($markup, '"blocksEngineDialog"');

// A route at rest whose header differs only in the link to its own translation
// shares the header that opens, and the switch still links to its translation.
$translated = $input(array('/' => array('evidence' => 'menu', 'number' => 3), '/about/' => array(), '/work/' => array()));
foreach (array('index.html' => '/en/', 'about/index.html' => '/en/about/', 'work/index.html' => '/en/') as $path => $target) {
    $html = str_replace('</nav><button', '</nav><p class="lang"><a href="' . $target . '">Deutsch</a></p><button', $translated['files'][$path]);
    if ('/en/' !== $target || 'index.html' === $path) $html = str_replace('</head>', '<link rel="alternate" hreflang="de" href="' . $target . '"></head>', $html);
    $translated['files'][$path] = str_replace('<html>', '<html lang="en">', $html);
}
foreach (array('en/index.html', 'en/about/index.html') as $path) $translated['files'][$path] = '<!doctype html><html lang="de"><head><title>' . $path . '</title></head><body><main><p>' . $path . '</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile($translated)->toArray()['source_reports']['wordpress_site_plan'];
$shared = $headers($plan);
$assert(1 === count($shared) && str_contains((string) array_key_first($shared), '"overlayMenu":"mobile"'), 'a translated route shares the header that opens its menu', (string) json_encode($shared, JSON_UNESCAPED_SLASHES));
$assert('/en/about' === rtrim((string) (array_column($plan['pages'], null, 'source_path')['about/index.html']['metadata']['alternate_links']['de'] ?? ''), '/'), 'a translated route keeps its own translation');

foreach (array('dialog', 'menu', 'dropdown') as $kind) foreach (array(false, true) as $report) {
    $case = $kind . ($report ? ' with an interaction report' : '');
    $evidence = array('evidence' => $kind, 'number' => 3, 'report' => $report);
    // What the evidenced route gets on its own is the expected output.
    $alone = $compile($input(array_fill_keys($routes, $evidence)));
    $working = (string) array_key_first($alone);
    $assert(array($all) === array_values($alone) && $opensMenu($working), $case . ': the evidenced header opens its menu', $working);
    $assert(!str_contains($working, 'current-menu-item'), $case . ': no route is current in the shared header', $working);

    $one = $input(array('/' => array(), '/about/' => $evidence));
    foreach (array('inline' => $compile, 'staged' => $staged) as $driver => $run) {
        $shared = $run($one);
        $assert($alone === $shared, $case . ', ' . $driver . ': every route shares the evidenced header', json_encode(array_values($shared)));
    }
}

// Shell identity compares the resting panel and toggle markup, regardless of
// evidence kind or report. Keep one case per way that identity can differ.
$evidence = array('evidence' => 'menu', 'number' => 3);
$two = $compile($input(array('/' => array(), '/about/' => $evidence, '/work/' => array('number' => 7) + $evidence)));
$sameIds = $compile($input(array('/' => array(), '/about/' => $evidence, '/work/' => $evidence)));
$assert($sameIds === $two && array(array('about/index.html', 'index.html', 'work/index.html')) === array_values($two), 'generated panel ids are not a difference', json_encode(array_values($two)));

foreach (array('a panel with another item' => $shop, 'a missing toggle' => array('toggle' => false), 'another toggle' => array('icon' => 'M12 5v14M5 12h14')) as $change => $options) {
    $split = $compile($input(array('/' => array(), '/about/' => $evidence, '/work/' => $options)));
    $expected = $compile($input(array('/' => $evidence, '/about/' => $evidence, '/work/' => $options)));
    $assert($expected === $split && in_array($all, $split, true) && in_array(array('work/index.html'), $split, true), $change . ' keeps its own header', json_encode(array_values($split)));
}

// Two toggles that open different panels, each evidenced on one route.
$opens = $compile($input(array('/' => array(), '/about/' => $evidence, '/work/' => $evidence + $shop, '/contact/' => $shop)));
$expected = $compile($input(array('/' => $evidence, '/about/' => $evidence, '/work/' => $evidence + $shop, '/contact/' => $evidence + $shop)));
$assert($expected === $opens && 2 === count($opens) && in_array($all, $opens, true) && count(array_filter(array_keys($opens), $opensMenu)) === 2, 'toggles that open different panels split, and both menus work', json_encode(array_values($opens)));

// The close control the capture generated is evidence too; one the site wrote is not.
$generatedClose = array('evidence' => 'dialog', 'number' => 3, 'close' => 'data-blocks-engine-capture-generated-close');
$alone = $compile($input(array_fill_keys($routes, $generatedClose)));
foreach (array('inline' => $generatedClose, 'include' => array('close' => 'include') + $generatedClose) as $source => $evidence) {
    $shared = $compile($input(array('/' => array(), '/about/' => $evidence)));
    $assert(array($all) === array_values($alone) && $alone === $shared, 'generated close, ' . $source . ': every route shares the evidenced header', json_encode(array_values($shared)));
}
$own = $compile($input(array('/' => array(), '/about/' => array('evidence' => 'dialog', 'number' => 3, 'close' => 'sheet-close'))));
$assert(!in_array($all, $own, true), 'a close control only one route has is a difference', json_encode(array_values($own)));

// The source may have written some of the popup attributes itself.
foreach (array('aria-expanded="false"', 'aria-haspopup="menu"') as $authored) {
    $resting = array('authored' => $authored);
    $evidence = array('evidence' => 'menu', 'number' => 3);
    $shared = $compile($input(array('/' => $resting, '/about/' => $evidence)));
    $assert(array($all) === array_values($shared) && str_contains((string) array_key_first($shared), '"overlayMenu":"mobile"'), 'authored ' . $authored . ' still matches', json_encode(array_values($shared)));
}

if (0 < $failures) exit(1);
echo "captured-menu-evidence-shared-across-routes: ok\n";
