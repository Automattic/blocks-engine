<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

function add_action(string $hook, mixed $callback, int $priority = 10): void
{
    if ('wp_enqueue_scripts' === $hook) $GLOBALS['actions'][$priority][] = $callback;
}

function add_filter(...$args): void {}
function remove_action(...$args): void {}
function is_singular(): bool { return false; }
function is_front_page(): bool { return $GLOBALS['front_page']; }
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_register_style(...$args): void {}
function wp_add_inline_style(...$args): void {}
function wp_add_inline_script(...$args): void {}
function wp_enqueue_style(string $handle, string|false $path = false, array $deps = array(), mixed $version = false, string $media = 'all'): void
{
    $GLOBALS['styles'][$handle] = array($path, $media);
}
function wp_register_script(string $handle, string|false $path): void { $GLOBALS['scripts'][$handle] = $path; }
function wp_enqueue_script(string $handle): void { $GLOBALS['loaded_scripts'][$handle] = $GLOBALS['scripts'][$handle]; }

$head = '<link rel="stylesheet" href="/base.css">';
foreach (array('desktop', 'mobile') as $device) {
    $head .= '<link rel="stylesheet" href="/' . $device . '.css" media="not all" data-blocks-engine-capture-device-style="' . $device . '" data-blocks-engine-capture-source-media="screen">';
}
$document = static function (string $title) use ($head): string {
    return '<!doctype html><html><head><title>' . $title . '</title>'
        . '<style data-blocks-engine-capture-device-visibility>[data-blocks-engine-capture-device-document]{display:none!important}html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}</style>' . $head
        . '<style media="not all" data-blocks-engine-capture-device-style="mobile" data-blocks-engine-capture-source-media="all">.brand{letter-spacing:2px}</style>'
        . '<script data-blocks-engine-capture-device-selection>document.documentElement.dataset.capture = "' . $title . '";</script>'
        . '<script>document.documentElement.dataset.authorScript = "' . $title . '";</script>'
        . '</head><body><header><p class="brand">Example site</p><img src="/logo.png" width="16" height="16" alt="Site logo">'
        . '<div class="picker"><button type="button" aria-expanded="false" aria-controls="details" data-blocks-engine-capture-dialog-trigger="details">Details</button>'
        . '<dialog class="data-blocks-engine-capture-dialog data-blocks-engine-capture-dropdown" id="details" data-blocks-engine-capture-dialog-panel="details"><p>Site details</p></dialog></div>'
        . '</header><main><h1>' . $title . '</h1></main>'
        . '<script data-blocks-engine-capture-device-body>document.body.dataset.capture = "' . $title . '";</script></body></html>';
};
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $document('Home'),
    // The same file can be unconditional on one capture and gated on another.
    'about.html' => str_replace(' media="not all" data-blocks-engine-capture-device-style="desktop" data-blocks-engine-capture-source-media="screen"', '', $document('About')),
    'desktop.css' => '.brand{border-top:7px solid}',
    'mobile.css' => '.brand{border-top:2px solid}',
    'base.css' => '.brand{--brand-spacing:3px}',
    'logo.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true),
)))->toWordPressSitePlanView()['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
$header = array_column($plan['template_parts'], 'canonical_block_markup', 'slug')['header'] ?? '';
if (!preg_match('/src="\{\{wordpress-site-plan:asset:(asset-[a-f0-9]+)\}\}"/', $header, $logo) || !str_contains($header, '"blocksEngineDialog"')) {
    throw new RuntimeException('The fixture must put the image token and native dialog in the shared header.');
}
$pageMarkup = implode("\n", array_column($plan['pages'], 'canonical_block_markup'));
if (str_contains($pageMarkup, $logo[1]) || str_contains($pageMarkup, '"blocksEngineDialog"')) throw new RuntimeException('The fixture must keep the image and dialog out of page content.');
$missing = array();
if (!preg_match('/\$blocks_engine_template_asset_tokens = array \((.*?)\);/s', $bootstrap, $map) || !str_contains($map[1], "'" . WordPressSitePlan::TOKEN_PREFIX . $logo[1] . "}}' => ")) $missing[] = 'header image token';
if (!str_contains($bootstrap, "wp_add_inline_script( 'blocks-engine-dialog',") || !str_contains($bootstrap, "wp_add_inline_style( 'blocks-engine-dialog',")) $missing[] = 'header dialog script and style';

$failures = array();
if (array() !== $missing) $failures[] = 'Missing shared header output: ' . implode(', ', $missing);
foreach (array('device_style_fallbacks', 'device_scripts') as $table) {
    if (!preg_match('/\$blocks_engine_' . $table . ' = (\[[^\n]*\]);/', $bootstrap, $match) || array('index.html') !== array_keys(eval('return ' . $match[1] . ';'))) {
        $failures[] = $table . ' must contain only the reachable entry capture.';
    }
}
if (!preg_match('/\$blocks_engine_style_sequences = (\[[^\n]*\]);/', $bootstrap, $match) || 2 !== count(eval('return ' . $match[1] . ';'))) {
    $failures[] = 'Fallback delivery must reuse the two captured stylesheet sequences.';
}
if (array() !== $failures) throw new RuntimeException(implode("\n", $failures));

eval(substr($bootstrap, 5));
$contents = array_column($plan['assets'], 'content', 'target_path');
ksort($GLOBALS['actions']);
foreach (array(true, false) as $frontPage) {
    $GLOBALS['front_page'] = $frontPage;
    $GLOBALS['styles'] = $GLOBALS['scripts'] = $GLOBALS['loaded_scripts'] = array();
    foreach ($GLOBALS['actions'] as $callbacks) foreach ($callbacks as $callback) $callback();
    $scripts = array_values(array_map(static fn(string $path): string => $contents[$path], array_filter($GLOBALS['loaded_scripts'], 'is_string')));
    $expected = array('document.documentElement.dataset.capture = "Home";', 'document.body.dataset.capture = "Home";');
    if ($frontPage) array_splice($expected, 1, 0, 'document.documentElement.dataset.authorScript = "Home";');
    $route = $frontPage ? 'Captured front page' : 'Uncaptured route';
    if ($scripts !== $expected) throw new RuntimeException($route . ' must load its capture device scripts once: ' . json_encode($scripts));

    $devices = array();
    $visibilitySheets = 0;
    foreach ($GLOBALS['styles'] as $handle => [$path, $media]) {
        $css = $contents[$path] ?? '';
        if (str_contains($css, CaptureEvidence::SELECTED_DOCUMENT)) ++$visibilitySheets;
        if (!str_contains($css, 'border-top:7px') && !str_contains($css, 'border-top:2px') && !str_contains($css, 'letter-spacing:2px')) continue;
        $attributes = $blocks_engine_stylesheet_attribute_bodies[$blocks_engine_stylesheet_attributes[$handle] ?? -1] ?? array();
        $devices[] = array($media, $attributes[CaptureEvidence::DEVICE_STYLE] ?? null, $attributes[CaptureEvidence::SOURCE_MEDIA] ?? null);
    }
    $expectedDevices = array(array('not all', 'desktop', 'screen'), array('not all', 'mobile', 'screen'), array('not all', 'mobile', 'all'));
    sort($expectedDevices);
    sort($devices);
    if ($devices !== $expectedDevices) throw new RuntimeException($route . ' must keep linked and inline device media: ' . json_encode($devices));
    if (1 !== $visibilitySheets) throw new RuntimeException($route . ' must load the stylesheet that hides the unselected device document.');
}

echo "native-route-device-styles contract passed\n";
