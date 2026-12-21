<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\BootstrapStyles;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// Load the default (desktop) device's sheets at their source media before
// device selection runs. Without this fallback the editor shows the authored
// type and colors while the front end can fall back to browser defaults.
$sheets = array('desktop mobile' => '#694f23', 'desktop' => '#5f5bcd', 'mobile' => '#123456');
$links = '';
$files = array();
foreach ($sheets as $devices => $color) {
    $name = str_replace(' ', '-', $devices) . '.css';
    $links .= '<link rel="stylesheet" href="' . $name . '" media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">';
    $files[$name] = 'h1{color:' . $color . '}';
}
$page = static fn (string $title): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport"><title>' . $title . '</title>' . $links
    . '<script data-blocks-engine-capture-device-selection="">(function(){var key=\'desktop\';document.documentElement.setAttribute(\'data-blocks-engine-capture-selected-document\',key);var s=document.querySelectorAll(\'[data-blocks-engine-capture-device-style]\');for(var j=0;j<s.length;j++){var n=s[j];if(n.getAttribute(\'data-blocks-engine-capture-device-style\').split(/\\s+/).indexOf(key)===-1)continue;var c=n.cloneNode(true);c.setAttribute(\'media\',n.getAttribute(\'data-blocks-engine-capture-source-media\'));c.removeAttribute(\'data-blocks-engine-capture-device-style\');n.after(c);}})();</script>'
    . '</head><body><main><h1>' . $title . '</h1><p>Neutral content</p></main></body></html>';
$files['index.html'] = $page('Home');
$files['about/index.html'] = $page('About');
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$contents = array_column($plan['assets'], 'content', 'target_path');
$sequences = BootstrapStyles::registry($bootstrap, 'blocks_engine_style_sequences');
if (array() === $sequences) throw new RuntimeException('Expected routed front-end stylesheet sequences');
foreach ($sequences as $index => $sequence) {
    $media = array();
    foreach ($sequence as [$path, $styleMedia, $attributes]) {
        foreach ($sheets as $devices => $color) if (str_contains((string) ($contents[$path] ?? ''), $color)) $media[$devices] = $styleMedia;
    }
    $expected = array('desktop mobile' => 'all', 'desktop' => 'all', 'mobile' => 'not all');
    ksort($media);
    ksort($expected);
    if ($expected !== $media) throw new RuntimeException("Front end loads the default device's sheets at their source media (sequence $index): " . json_encode($media));
}

// Simulate a capture selector activating the mobile links and setting its
// document marker. The emitted guard must retire only the desktop fallback,
// leaving the shared and mobile sheets that the capture selected alone.
function add_filter(...$args): void {}
function remove_action(...$args): void {}
function add_action(string $hook, callable $callback): void {
    if ('wp_head' === $hook) $GLOBALS['headCallbacks'][] = $callback;
}
function wp_print_inline_script_tag(string $script): void { $GLOBALS['deviceStyleGuard'] = $script; }

eval(substr($bootstrap, 5));
foreach ($headCallbacks ?? array() as $callback) $callback();
if (!isset($deviceStyleGuard)) throw new RuntimeException('Expected a fallback guard in the front-end head');

foreach ($sequences as $sequence) {
    $links = array();
    foreach ($sequence as [, $media, $attributes]) {
        if (isset($attributes['data-blocks-engine-capture-device-style'])) $links[] = array('media' => $media, 'attributes' => $attributes);
    }
    $test = 'const links = ' . json_encode($links, JSON_THROW_ON_ERROR) . ';' . <<<'JS'

const assert = require('node:assert/strict');
const device = 'data-blocks-engine-capture-device-style';
const source = 'data-blocks-engine-capture-source-media';
const selection = 'data-blocks-engine-capture-selected-document';
const head = {};
let selected = null;
let apply;
let ready;
const desktop = links.find(link => link.attributes[device] === 'desktop');
const mobile = links.find(link => link.attributes[device] === 'mobile');
const shared = links.find(link => link.attributes[device] === 'desktop mobile');
for (const link of links) link.getAttribute = name => link.attributes[name];
global.document = {
    documentElement: { getAttribute: name => name === selection ? selected : null },
    head: { querySelectorAll: selector => {
        assert.equal(selector, `link[${device}~="desktop"][${source}]`);
        return [desktop, shared];
    } },
    addEventListener: (event, callback) => { assert.equal(event, 'DOMContentLoaded'); ready = callback; },
};
global.MutationObserver = class {
    constructor(callback) { apply = callback; }
    observe(target, options) {
        assert.equal(target, document.documentElement);
        assert.deepEqual(options, { attributes: true, attributeFilter: [selection] });
    }
};
JS;
    $test .= "\n" . $deviceStyleGuard . "\n" . <<<'JS'
ready();
assert.equal(desktop.media, 'all');
selected = 'desktop';
apply();
assert.equal(desktop.media, 'all');
selected = 'mobile';
mobile.media = mobile.attributes[source];
apply();
assert.deepEqual([desktop.media, shared.media, mobile.media], ['not all', 'all', 'all']);
JS;
    passthru('node -e ' . escapeshellarg($test), $status);
    if (0 !== $status) throw new RuntimeException('The fallback must not override the capture device selector');
}

echo "frontend-device-gated-style-media contract passed\n";
