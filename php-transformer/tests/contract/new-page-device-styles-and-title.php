<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

// A page made after the import belongs to no captured document. The capture
// keeps its device sheets inert until a script selects one, so that page needs
// the default device's sheets active and the selection script beside them.
// It also shows its title where captured pages do, even when their document
// title and heading differ in case.
// Two devices that load the same bytes from two files share one link, unless a
// sheet between them also styles the earlier device: moving past it would
// change that device's cascade, or the bytes point at another file. Bytes
// embedded in the sheet point nowhere, so they keep no twins apart.
$assert = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };

$files = array('column.css' => '*{box-sizing:border-box}.container{max-width:1280px;margin:0 auto;padding:0 20px}');
$links = '<link rel="stylesheet" href="/column.css">';
$sheets = array(
    'crossed-mobile' => array('mobile', 'p{color:#a1b2c3}'),
    'desktop-mobile' => array('desktop mobile', 'h1,h2,p{color:#694f23}'),
    'crossed-desktop' => array('desktop', 'p{color:#a1b2c3}'),
    'desktop' => array('desktop', 'h1,h2{color:#5f5bcd}'),
    'mobile' => array('mobile', 'h1,h2{color:#123456}'),
    'twin-mobile' => array('mobile', 'p{margin:7px}'),
    'twin-second-mobile' => array('mobile', 'p{margin:9px}'),
    'twin-desktop' => array('desktop tablet', 'p{margin:7px}'),
    'twin-second-desktop' => array('desktop tablet', 'p{margin:9px}'),
    'embedded-mobile' => array('mobile', $embedded = 'p{margin:11px;background-image:url("data:image/gif;base64,R0lGODlhAQABAAAAACw=")}'),
    'embedded-desktop' => array('desktop tablet', $embedded),
    'reference-mobile' => array('mobile', $reference = 'p{margin:13px;background-image:url(https://example.com/mark.png)}'),
    'reference-desktop' => array('desktop tablet', $reference),
);
foreach ($sheets as $name => [$devices, $css]) {
    $links .= '<link rel="stylesheet" href="/' . $name . '.css" media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">';
    $files[$name . '.css'] = $css;
}
$page = static fn(string $title, string $heading): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title>' . $links
    . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop");</script>'
    . '</head><body><header><nav><a href="/">Home</a><a href="/lamp/">Lamp</a><a href="/chair/">Chair</a></nav></header><main><section><div class="container">' . $heading . '<p>Body text in the shared column of this site.</p></div></section></main><footer><p>Workshop footer</p></footer></body></html>';
$files['index.html'] = $page('Home', '<h2>Welcome to the workshop</h2>');
$files['lamp/index.html'] = $page('brass lamp', '<h1>Brass Lamp</h1>');
$files['chair/index.html'] = $page('oak chair', '<h1>Oak Chair</h1>');

$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);
$contents = array_column($plan['assets'], 'content', 'target_path');
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];

function add_action(string $hook, callable $callback, int $priority = 10): void { if ('wp_enqueue_scripts' === $hook) $GLOBALS['enqueues'][$priority][] = $callback; }
function add_filter(mixed ...$args): void {}
function remove_action(mixed ...$args): void {}
function apply_filters(string $name, mixed $value): mixed { return $value; }
function is_singular(string $type = ''): bool { return '' === $type || 'page' === $type; }
function is_front_page(): bool { return false; }
function is_admin(): bool { return false; }
function get_queried_object_id(): int { return 99; }
function get_post_meta(mixed ...$args): string { return ''; }
function get_post_type(mixed ...$args): string { return 'page'; }
function get_page_uri(mixed ...$args): string { return 'made-after-the-import'; }
function get_page_template_slug(mixed ...$args): string { return ''; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_register_script(string $handle, mixed $source = '', mixed ...$args): void { $GLOBALS['scriptSources'][$handle] = $source; }
function wp_enqueue_script(string $handle): void { $GLOBALS['scripts'][] = $handle; }
function wp_register_style(mixed ...$args): void {}
function wp_add_inline_style(mixed ...$args): void {}
function wp_add_inline_script(mixed ...$args): void {}
function wp_enqueue_style(string $handle, string $uri = '', array $deps = array(), mixed $version = null, string $media = 'all'): void { $GLOBALS['styles'][$uri] = $media; $GLOBALS['handles'][$uri] = $handle; }

$styles = $handles = $scripts = $scriptSources = $enqueues = array();
eval(substr($bootstrap, 5));
[$blocks_engine_stylesheet_attributes, $blocks_engine_stylesheet_attribute_bodies] = $blocks_engine_stylesheet_attribute_tables();
ksort($enqueues);
foreach ($enqueues as $callbacks) foreach ($callbacks as $callback) $callback();

$media = array();
foreach ($styles as $uri => $value) {
    foreach (array('shared' => '#694f23', 'desktop' => '#5f5bcd', 'mobile' => '#123456') as $device => $color) if (str_contains((string) ($contents[$uri] ?? ''), $color)) $media[$device] = $value;
}
ksort($media);
$assert(array('desktop' => 'all', 'mobile' => 'not all', 'shared' => 'all') === $media, "A new page loads the default device's sheets at their source media: " . json_encode($media));
$linked = array();
foreach ($styles as $uri => $value) {
    foreach (array('a1b2c3', 'margin:7px', 'margin:9px', 'margin:11px', 'margin:13px') as $needle) {
        if (str_contains((string) ($contents[$uri] ?? ''), $needle)) $linked[$needle][] = array($value, $blocks_engine_stylesheet_attribute_bodies[$blocks_engine_stylesheet_attributes[$handles[$uri]]]['data-blocks-engine-capture-device-style']);
    }
}
$shared = array(array('all', 'desktop mobile tablet'));
$assert(array('a1b2c3' => array(array('not all', 'mobile'), array('all', 'desktop')), 'margin:7px' => $shared, 'margin:9px' => $shared, 'margin:11px' => $shared, 'margin:13px' => array(array('not all', 'mobile'), array('all', 'desktop tablet'))) === $linked, 'Devices share one link to identical bytes unless their cascade would change: ' . json_encode($linked));
$assert(1 === count($scripts) && isset($scriptSources[$scripts[0]]), 'A new page loads the device-selection script once: ' . json_encode($scripts));

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$assert(str_contains($templates['authored-page'] ?? '', '<!-- wp:post-title'), 'A new page shows its title where captured pages show theirs: ' . ($templates['authored-page'] ?? 'no template'));

echo "new-page-device-styles-and-title contract passed\n";
