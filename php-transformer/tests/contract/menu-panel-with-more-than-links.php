<?php
declare(strict_types=1);

// A phone menu panel that also holds a sign-in button is more than a menu. The
// native navigation overlay carries links only, so such a panel stays whole as
// one dialog. The capture reports the opened menu on some routes and not on
// others; every route still gets the same header.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;

$failures = 0;
$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures): void {
    if ($condition) return;
    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . substr($detail, 0, 2000) : '') . PHP_EOL);
};
$key = 'data-blocks-engine-capture-dialog-3';
$menu = '<nav class="drawer-nav" aria-label="Site"><ul><li><a href="/">Home</a></li><li><a href="/about/">About</a></li><li><a href="/work/">Work</a></li></ul></nav>';
$listbox = '<script data-blocks-engine-capture-listbox-runtime="true">document.querySelectorAll("[data-blocks-engine-capture-listbox-trigger]").forEach(function(t){t.addEventListener("click",function(){t.setAttribute("aria-expanded","true");});});</script>';
$page = static function (string $extra, string $scripts = '', bool $scoped = false) use ($key, $menu): string {
    $inner = '<div class="drawer" role="dialog" aria-modal="true">' . $extra . $menu . '</div>';
    $resting = htmlspecialchars((string) json_encode(array('resting' => array('html' => $inner, 'style' => null, 'class' => null, 'hidden' => true))), ENT_QUOTES);
    $header = '<header class="top"><a href="/">Example</a><div id="opener" class="opener" role="button" tabindex="0" aria-haspopup="dialog" aria-expanded="false" aria-label="Menu" aria-controls="' . $key . '" data-blocks-engine-capture-dialog-trigger="' . $key . '"><span></span><span></span></div>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden="" id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '" data-blocks-engine-capture-existing-panel="' . $resting . '">' . $inner . '</div></header>';
    $body = $header . '<main><h1>Page</h1><p>Copy.</p></main>';
    return '<!doctype html><html><head><title>Page</title><link rel="stylesheet" href="/style.css"></head><body>' . ($scoped ? '<div data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $body . '</div>' : $body) . $scripts . '</body></html>';
};
$input = static function (array $pages, array $reported) use ($menu): array {
    $dialog = '<div class="drawer">' . $menu . '</div>';
    $trigger = array('selector' => '#opener', 'tag' => 'div', 'label' => 'Menu', 'dataBindings' => array());
    $component = array('selector' => '#opener', 'kind' => 'dialog', 'initial' => 'closed', 'status' => 'captured',
        'states' => array(array('id' => 'closed', 'html' => '', 'evidence' => array('status' => 'captured', 'trigger' => $trigger, 'dialog' => array('html' => $dialog, 'htmlBytes' => strlen($dialog), 'htmlTruncated' => false)))),
        'transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '#opener', 'action' => 'click'))));
    $files = array('style.css' => '.top{padding:16px}.opener{width:26px;height:26px}.drawer{position:fixed;inset:0;background:#dbe6ff}');
    $receipt = $rows = array();
    // A second state keeps an unreported route in the report, as a real capture does.
    $other = $component;
    $other['selector'] = $other['states'][0]['evidence']['trigger']['selector'] = '#absent';
    foreach ($pages as $path => $html) {
        $files[$path] = $html;
        $url = 'https://example.test/' . substr($path, 0, -strlen('index.html'));
        $receipt[] = array('url' => $url, 'path' => $path);
        $rows[] = array('sourceUrl' => $url, 'components' => array(in_array($path, $reported, true) ? $component : $other));
    }
    $files['capture-receipt.json'] = json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => $receipt));
    $files['interaction-states.json'] = json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v3', 'pages' => $rows));
    return array('entrypoint' => 'index.html', 'provenance' => array('source_url' => 'https://example.test/'), 'files' => $files, 'reports' => array('capture-receipt.json', 'interaction-states.json'));
};
/** @return array{headers:list<string>, all:string} */
$compile = static function (array $input): array {
    $plan = (new ArtifactCompiler())->compile($input)->toArray()['source_reports']['wordpress_site_plan'];
    $headers = array_column(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)), 'canonical_block_markup');
    return array('headers' => array_values($headers), 'all' => implode("\n", array_merge(array_column($plan['pages'], 'canonical_block_markup'), $headers)));
};
$projected = static function (array $input): array {
    $files = array();
    foreach ($input['files'] as $path => $content) $files[] = array('path' => $path, 'content' => $content);
    $out = array();
    foreach ((new CapturedDialogProjector())->project($files)['files'] as $file) {
        if (str_ends_with($file['path'], 'index.html')) $out[$file['path']] = preg_match('~<header.*</header>~s', (string) $file['content'], $match) ? $match[0] : '';
    }
    return $out;
};

$signIn = '<button type="button" class="sign-in">Sign in</button>';
$pages = array('index.html' => $page($signIn), 'about/index.html' => $page($signIn), 'work/index.html' => $page($signIn));
$plan = $compile($input($pages, array('index.html')));
$assert(1 === count($plan['headers']), 'routes share one header whichever of them the report names', (string) count($plan['headers']) . "\n" . implode("\n\n", $plan['headers']));
$assert(str_contains($plan['headers'][0] ?? '', 'Sign in') && str_contains($plan['headers'][0] ?? '', '"blocksEngineDialog"') && str_contains($plan['headers'][0] ?? '', 'drawer-nav'), 'the open menu keeps its sign-in button beside its links', $plan['all']);
$assert(!str_contains($plan['all'], 'native-navigation-toggle'), 'a links-only overlay does not replace the panel', $plan['all']);

// The capture's list picker drives other controls, so it does not keep the
// menu of a device document on the capture's own wiring.
$scoped = array('index.html' => $page($signIn, '', true), 'about/index.html' => $page($signIn, $listbox, true));
$headers = $projected($input($scoped, array('index.html')));
$assert(1 === count(array_unique($headers)) && str_contains($headers['index.html'], 'data-blocks-engine-captured-dialog="true"'), 'a list picker elsewhere on the page leaves the menu alone', implode("\n\n", $headers));
$driver = str_replace('data-blocks-engine-capture-listbox-trigger', 'data-blocks-engine-capture-dialog-trigger', $listbox);
$headers = $projected($input(array('index.html' => $page($signIn, $driver, true)), array('index.html')));
$assert(str_contains($headers['index.html'], 'data-blocks-engine-capture-dialog-panel'), 'a script that names the dialog wiring keeps it', $headers['index.html']);

// A panel with nothing but its links and a close button is a menu.
foreach (array('no other content' => '', 'a close button' => '<button type="button" aria-label="Close menu">Close menu</button>') as $case => $extra) {
    $headers = $projected($input(array('index.html' => $page($extra)), array()));
    $assert(str_contains($headers['index.html'], 'data-blocks-engine-capture-dialog-panel'), 'the navigation conversion keeps a panel with ' . $case, $headers['index.html']);
}

if ($failures > 0) exit(1);
fwrite(STDOUT, "Menu panels that hold more than links stay whole.\n");
