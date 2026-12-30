<?php
declare(strict_types=1);

/**
 * Pages whose copies of one sheet restate the same rules load those rules from
 * one lead sheet, directly ahead of their own copy, on the front end and in the
 * editor. The emitted functions.php runs here against stubbed WordPress queries.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;

class WP_Post { public int $ID = 7; public string $post_type = 'page'; public string $post_name = 'about'; }
class WP_Screen { public string $base = 'post'; }
$hooks = $styles = array();
$uri = 'about';
$GLOBALS['post'] = new WP_Post();
function add_filter(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['hooks'][$hook][] = $callback; }
function add_action(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { add_filter($hook, $callback); }
function remove_action(string $hook, string $callback, int $priority = 10): void {}
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function did_action(string $hook): int { return 1; }
function is_singular(?string $type = null): bool { return 'post' !== $type; }
function is_front_page(): bool { return 'home' === $GLOBALS['uri']; }
function get_option(string $name): int { return 'home' === $GLOBALS['uri'] ? 7 : 0; }
function get_queried_object_id(): int { return 7; }
function get_post_type(int $id): string { return 'page'; }
function get_post_meta(int $id, string $key, bool $single): string { return ''; }
function get_page_uri(mixed $id): string { return $GLOBALS['uri']; }
function get_current_screen(): WP_Screen { return new WP_Screen(); }
function wp_should_load_block_editor_scripts_and_styles(): bool { return false; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_enqueue_style(string $handle, string|false $path = '', mixed ...$rest): void { if (is_string($path) && '' !== $path) $GLOBALS['styles'][$handle] = $path; }
function wp_register_style(mixed ...$arguments): void {}
function wp_add_inline_style(mixed ...$arguments): void {}
function wp_register_script(mixed ...$arguments): void {}
function wp_enqueue_script(mixed ...$arguments): void {}

$assert = static function (bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) throw new RuntimeException($message . (null === $actual ? '' : ' Got: ' . json_encode($actual)));
};

$pages = array('index' => 'home', 'about' => 'about');
// An asset URL is still a token when the rules are separated.
$css = ".panel-0{background:url(photo.png) no-repeat}\n";
for ($i = 0; $i < 120; ++$i) $css .= '.panel-' . $i . '{margin-top:' . ($i + 1) . 'px;padding:' . ($i % 7) . 'px;border-bottom:1px solid #' . sprintf('%06x', $i * 4099) . "}\n";
// Enough of each page's own rules to put a page over its CSS budget.
foreach ($pages as $slug) for ($i = 0; $i < 700; ++$i) $css .= '.' . $slug . '-item-' . $i . '{margin-left:' . ($i + 2) . 'px;outline:2px dotted #' . sprintf('%06x', $i * 7919) . "}\n";
$files = array('site.css' => $css, 'photo.png' => array('path' => 'photo.png', 'kind' => 'asset', 'content_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
foreach ($pages as $file => $slug) {
    $body = '';
    for ($i = 0; $i < 120; ++$i) $body .= '<p class="panel-' . $i . '">Panel ' . $i . '</p>';
    for ($i = 0; $i < 700; ++$i) $body .= '<p class="' . $slug . '-item-' . $i . '">Item ' . $i . '</p>';
    $files[$file . '.html'] = '<html><head><title>' . $slug . '</title><link rel="stylesheet" href="/site.css"></head><body><main>' . $body . '</main></body></html>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
$writes = array_column($plan['writes'], null, 'target_path');
$sheets = array_filter(array_map(static fn(array $write): string => (string) ($write['payload']['data'] ?? ''), $writes), static fn(string $path): bool => str_contains($path, '/site.'), ARRAY_FILTER_USE_KEY);
$assert(3 <= count($sheets), 'Each page has its own copy of the sheet', array_keys($sheets));
$stating = array_keys(array_filter($sheets, static fn(string $sheet): bool => str_contains($sheet, '.panel-100{')));
$assert(1 === count($stating), 'A rule every copy needs is written once', $stating);

(static function (string $code): void { eval('?>' . $code); })($writes['functions.php']['payload']['data']);
foreach ($pages as $file => $slug) {
    $other = 'home' === $slug ? 'about' : 'home';
    $GLOBALS['uri'] = $slug;
    foreach (array('wp_enqueue_scripts' => 'front end', 'enqueue_block_assets' => 'editor') as $hook => $view) {
        $GLOBALS['styles'] = array();
        foreach ($GLOBALS['hooks'][$hook] as $callback) $callback();
        $loaded = array_values(array_filter($GLOBALS['styles'], static fn(string $path): bool => isset($sheets[$path])));
        $assert(2 === count($loaded) && $stating[0] === $loaded[0], "$slug $view: the common rules load directly ahead of its copy", $loaded);
        $assert(str_contains($sheets[$loaded[1]], '.' . $slug . '-item-699') && !str_contains($sheets[$loaded[1]], '.' . $other . '-item-'), "$slug $view: loads its own rules and no other page's");
        if ('front end' !== $view) continue;
        $sequence = array_values(array_filter(array_column(ThemeBootstrap::documentStylesheets($plan, $file . '.html'), 'target_path'), static fn(string $path): bool => isset($sheets[$path])));
        $assert($loaded === $sequence, "$slug: the plan reports the sheets the theme loads", $sequence);
    }
}
echo "Route shared rules passed\n";
