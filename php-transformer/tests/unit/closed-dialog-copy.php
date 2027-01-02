<?php
declare(strict_types=1);

// A phone menu that opens as a dialog stands in the capture twice: closed where
// the page has it, and open as its button showed it. The header stores the open
// one alone, unless something else can show, name or use the closed one.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? "\n  " . substr($detail, 0, 1500) : '') . PHP_EOL);
};
$runtime = '<script data-blocks-engine-capture-disclosure-runtime="true">' . trim((string) file_get_contents(dirname(__DIR__) . '/fixtures/capture-disclosure-runtime.js')) . '</script>';
$links = '<ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/work/">Work</a></li></ul>';
$drawer = static fn (string $class, string $extra = '') => '<div id="drawer" class="' . $class . '" role="dialog" aria-modal="true"><div id="drawer-body"><nav id="drawer-nav" class="drawer-nav" aria-label="Site">' . $links . '</nav>' . $extra . '</div></div>';

/**
 * The header and the page of each route.
 *
 * @param array{closed?:string, open?:string, opened?:array<string, string>, css?:string, main?:string, after?:string, scripts?:array<string, string>} $case
 * @return array{headers:list<string>, all:string}
 */
$compile = static function (array $case) use ($drawer): array {
    $panel = 'data-blocks-engine-capture-dialog-menu';
    $closed = $drawer('drawer', $case['closed'] ?? '');
    $open = strtr($drawer('drawer is-open', $case['open'] ?? $case['closed'] ?? ''), $case['opened'] ?? array());
    $attribute = static fn (array $value): string => htmlspecialchars((string) json_encode($value, JSON_UNESCAPED_SLASHES), ENT_QUOTES);
    $files = array('style.css' => '.top{padding:16px}.opener{width:26px;height:26px}.drawer{display:none;position:fixed;inset:0;background:#dbe6ff}.drawer.is-open{display:block}' . ($case['css'] ?? ''));
    $routes = $rows = array();
    foreach (array('index.html', 'about/index.html', 'work/index.html') as $path) {
        $files[$path] = '<!doctype html><html><head><title>Page</title><link rel="stylesheet" href="/style.css">' . ($case['scripts'][$path] ?? '') . '</head><body>'
            . '<div data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope=""><header class="top"><a href="/">Example</a>'
            . '<div id="opener" class="opener" role="button" tabindex="0" aria-haspopup="dialog" aria-expanded="false" aria-label="Open the menu" aria-controls="' . $panel . '" data-blocks-engine-capture-dialog-trigger="' . $panel . '"'
            . ' data-blocks-engine-capture-device-only="mobile" data-blocks-engine-capture-dialog-ancestor-unverified="portable-owner-mismatch" data-blocks-engine-capture-dialog-panel-state="' . $attribute(array('html' => $open, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog')) . '"><span></span><span></span></div>'
            . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="' . $panel . '" data-blocks-engine-capture-dialog-panel="' . $panel . '" data-blocks-engine-capture-existing-panel="' . $attribute(array('resting' => array('html' => $closed, 'style' => null, 'class' => 'data-blocks-engine-capture-dialog', 'hidden' => true))) . '">' . $closed . '</div>'
            . '<p class="tagline">Small tagline.</p></header><main><h1>Page ' . $path . '</h1><p>Copy.</p>' . str_replace('{panel}', $panel, $case['main'] ?? '') . '</main></div></body></html>';
        $url = 'https://example.test/' . substr($path, 0, -strlen('index.html'));
        $routes[] = array('url' => $url, 'path' => $path);
        $evidence = array('status' => 'captured', 'trigger' => array('selector' => '#opener', 'tag' => 'div', 'id' => 'opener', 'role' => 'button', 'label' => 'Open the menu', 'dataBindings' => array()),
            'dialog' => array('selector' => '#drawer', 'tag' => 'div', 'id' => 'drawer', 'role' => 'dialog', 'presentation' => 'modal', 'html' => $open, 'htmlBytes' => strlen($open), 'htmlTruncated' => false));
        $rows[] = array('sourceUrl' => $url, 'components' => array(array('selector' => '#opener', 'kind' => 'dialog', 'initial' => 'closed', 'status' => 'captured',
            'states' => array(array('id' => 'closed', 'html' => ''), array('id' => 'open', 'html' => $open, 'evidence' => $evidence)),
            'transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '#opener', 'action' => 'click'))))));
    }
    $files['capture-receipt.json'] = json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $routes));
    $files['interaction-states.json'] = json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v3', 'pages' => $rows));
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files, 'reports' => array('capture-receipt.json', 'interaction-states.json')))->toArray()['source_reports']['wordpress_site_plan'];
    $headers = array_values(array_column(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)), 'canonical_block_markup'));

    return array('headers' => $headers, 'all' => implode("\n", array_merge(array_column($plan['pages'], 'canonical_block_markup'), $headers)));
};
$menus = static fn (string $markup): int => substr_count($markup, '<!-- wp:navigation {"anchor":"drawer-nav"');
$boxes = static fn (string $markup): int => substr_count($markup, '<!-- wp:group {"className":"data-blocks-engine-capture-dialog');
$dialogs = static fn (string $markup): int => substr_count($markup, '"blocksEngineDialog"');

// Stored once: the dialog, its button and the button's name stay.
$photo = '<img src="/photo.jpg" alt="Photo" width="40" height="40">';
$field = '<input type="text" name="search" aria-label="Search">';
foreach (array(
    'a menu' => array(),
    'a menu with a picture' => array('closed' => $photo),
    'a rule that only the dialog needs' => array('css' => '#drawer{padding:12px}#drawer-body>.drawer-nav{letter-spacing:3px}'),
    // Another control keeps the capture's script on one route: still one header.
    'a route that keeps the capture script' => array('scripts' => array('work/index.html' => $runtime)),
) as $name => $case) {
    $plan = $compile($case);
    $header = $plan['headers'][0] ?? '';
    $assert(1 === count($plan['headers']), $name . ': every route shares one header', (string) count($plan['headers']));
    $assert(1 === $menus($header) && 1 === $dialogs($header) && 0 === $boxes($header), $name . ': the header stores the menu once, in the dialog', $menus($header) . ' menus, ' . $dialogs($header) . " dialogs\n" . $header);
    $assert(1 === $menus((string) strstr($header, '"blocksEngineDialog"')), $name . ': the menu that stays is the one that opens', $header);
    $assert(str_contains($header, '{"id":"opener"') && str_contains($header, 'Open the menu') && str_contains($header, 'Small tagline.'), $name . ': the button and what stands beside the menu stay', $header);
}

// Each of these still needs the closed box, or may.
foreach (array(
    'a wider screen shows the box in the page' => array('css' => '@media (min-width:800px){.top>[role="dialog"]{display:block}}'),
    'the open dialog says something else' => array('opened' => array('Work' => 'Projects')),
    'the open dialog links elsewhere' => array('opened' => array('/work/' => '/projects/')),
    'the open dialog shows another picture' => array('closed' => $photo, 'open' => str_replace('photo.jpg', 'other.jpg', $photo)),
    'the open dialog has another field' => array('closed' => $field, 'open' => str_replace('"search"', '"query"', $field)),
    'a second button opens the box' => array('main' => '<a href="#{panel}" data-blocks-engine-capture-dialog-trigger="{panel}">All pages</a>'),
    'a control names a part of the box' => array('main' => '<button type="button" aria-controls="drawer-body">Menu body</button>'),
    'a link leads into the box' => array('main' => '<a href="#drawer-nav">To the menu</a>'),
    'a rule places what follows the box' => array('css' => '.top>[role="dialog"]+.tagline{margin-top:40px}'),
    'a rule counts the boxes of the header' => array('css' => '.top>:nth-child(4){margin-top:40px}'),
    'a script uses a part of the box' => array('scripts' => array_fill_keys(array('index.html', 'about/index.html', 'work/index.html'), '<script>document.addEventListener("scroll",function(){document.querySelector("#drawer-body").classList.add("moved");});</script>')),
    'a script finds the menu by its class' => array('scripts' => array_fill_keys(array('index.html', 'about/index.html', 'work/index.html'), '<script>document.addEventListener("scroll",function(){document.querySelector("header nav.drawer-nav").classList.add("moved");});</script>')),
) as $name => $case) {
    $plan = $compile($case);
    $assert(0 < $boxes($plan['all']) && 0 < $dialogs($plan['all']), $name . ': the closed box stays beside the dialog', $boxes($plan['all']) . ' boxes, ' . $dialogs($plan['all']) . " dialogs\n" . $plan['all']);
}

if ($failures > 0) exit(1);
echo "closed-dialog-copy: ok\n";
