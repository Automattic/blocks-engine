<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// WordPress enqueues the block style variation sheet at priority 1, before any
// theme callback, and that sheet depends on `global-styles`. Replays the
// generated theme's hooks over a small copy of that queue: a view with a style
// variation must print Global Styles after the source sheets, as other views do.
$plan = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="style.css"></head><body><main><h1>Fresh bread</h1><p>Baked daily.</p></main></body></html>',
        'style.css' => 'html,body{background:0 0}main{padding:12px}',
    ),
))->sourceReports['wordpress_site_plan'];
$bootstrap = '';
foreach ($plan['writes'] as $write) {
    if ('functions.php' === $write['target_path']) $bootstrap = $write['payload']['data'];
}

$hooks = $queue = array();
$core = array('wp_enqueue_block_style_variation_styles' => 'block-style-variation-styles', 'wp_enqueue_global_styles' => 'global-styles');
function add_action(string $hook, mixed $callback, int $priority = 10): bool
{
    global $hooks;
    if ('wp_enqueue_scripts' === $hook) $hooks[$priority][] = $callback;
    return true;
}
function remove_action(string $hook, mixed $callback, int $priority = 10): bool
{
    global $hooks;
    $index = 'wp_enqueue_scripts' === $hook ? array_search($callback, $hooks[$priority] ?? array(), true) : false;
    if (false === $index) return false;
    unset($hooks[$priority][$index]);
    return true;
}
add_action('wp_enqueue_scripts', 'wp_enqueue_block_style_variation_styles', 1);
add_action('wp_enqueue_scripts', 'wp_enqueue_global_styles');

// Only the hook statements and the priority of the source sheets' callback
// matter here, so the callbacks themselves stay unexecuted.
preg_match_all("/^(?:if \\( )?(?:add|remove)_action\\( 'wp_enqueue_scripts', '[^\\n]*;\$|^add_action\\( 'wp_enqueue_scripts', static function \\(\\): void \\{\\n.*?^\\}, (\\d+) \\);\$/ms", $bootstrap, $statements, PREG_SET_ORDER);
$sources = 0;
foreach ($statements as $statement) {
    if (!isset($statement[1])) eval($statement[0]);
    elseif (str_contains($statement[0], 'wp_enqueue_style(')) {
        add_action('wp_enqueue_scripts', 'source-styles', (int) $statement[1]);
        ++$sources;
    }
}
if (0 === $sources) throw new RuntimeException('The generated theme must enqueue its source sheets');

ksort($hooks);
foreach ($hooks as $callbacks) foreach ($callbacks as $callback) {
    $handle = $core[$callback] ?? $callback;
    // Core's dependency: the variation sheet pulls Global Styles in first.
    if ('block-style-variation-styles' === $handle) $queue[] = 'global-styles';
    $queue[] = $handle;
}
$queue = array_values(array_unique($queue));
if (!in_array('block-style-variation-styles', $queue, true)) throw new RuntimeException('Block style variations must stay enqueued');
if (array_search('source-styles', $queue, true) > array_search('global-styles', $queue, true)) {
    throw new RuntimeException('Global Styles must print after the source sheets: ' . implode(', ', $queue));
}
if (array_search('global-styles', $queue, true) > array_search('block-style-variation-styles', $queue, true)) throw new RuntimeException('Variations must print after Global Styles');

echo "block style variation keeps global styles order passed\n";
