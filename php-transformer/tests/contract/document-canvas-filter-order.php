<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/php-transformer.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentRootContext;

const ABSPATH = '/wordpress/';
const WPINC = 'wp-includes';

function add_filter(string $hook, callable $callback, int $priority = 10): void
{
    $GLOBALS['filters'][$hook][$priority][] = $callback;
}

function apply_filters(string $hook, mixed $value): mixed
{
    $priorities = $GLOBALS['filters'][$hook] ?? array();
    ksort($priorities, SORT_NUMERIC);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as $callback) $value = $callback($value);
    }
    return $value;
}

function add_action(string $hook, callable $callback): void {}
function is_singular(): bool { return true; }
function get_queried_object_id(): int { return 1; }
function get_post_meta(int $id, string $key, bool $single): string { return 'captured-page'; }
function wp_normalize_path(string $path): string { return $path; }
function get_theme_file_path(string $path): string { return '/theme/' . $path; }

eval(DocumentRootContext::bootstrap(array(array(
    'reconciliation_identity' => 'captured-page',
    'document_metadata' => array('body_attributes' => array('data-mode' => 'boxed')),
))));

// Like Jetpack Forms on init, register after the theme and inspect core's canvas.
$sawCoreCanvas = false;
add_filter('template_include', static function (string $template) use (&$sawCoreCanvas): string {
    $sawCoreCanvas = 'template-canvas.php' === basename($template);
    return $template;
});

$template = apply_filters('template_include', ABSPATH . WPINC . '/template-canvas.php');
if (!$sawCoreCanvas) throw new RuntimeException('The later default-priority plugin filter must see the core canvas.');
if (get_theme_file_path('document-canvas.php') !== $template) throw new RuntimeException('The generated filter must still select the document canvas for body attributes.');
fwrite(STDOUT, "Document canvas filter order passed\n");
