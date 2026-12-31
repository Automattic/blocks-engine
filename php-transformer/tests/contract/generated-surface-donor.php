<?php
declare(strict_types=1);

/**
 * Views WordPress generates after an import (new posts and pages, 404s and
 * uncaptured archives) borrow one captured document's stylesheet sequence and
 * root classes (#9379). The emitted functions.php runs here against stubbed
 * WordPress queries.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresentationDonors;

final class WP_Post { public function __construct(public int $ID, public string $post_type, public string $post_name = '') {} }
final class WP_Screen { public string $base = 'post'; }

/** The current request: kind, post type, identity, path and assigned template. */
$current_request = array();
$hooks = $styles = $scripts = array();
function request(string $key): mixed { return $GLOBALS['current_request'][$key] ?? ''; }
function add_filter(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['hooks'][$hook][] = $callback; }
function add_action(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { add_filter($hook, $callback); }
function remove_action(string $hook, string $callback, int $priority = 10): void {}
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function is_singular(?string $type = null): bool { return in_array(request('kind'), array('post', 'page'), true) && (null === $type || $type === request('kind')); }
function is_page(): bool { return 'page' === request('kind'); }
function is_front_page(): bool { return 'front' === request('kind'); }
function is_category(): bool { return 'category' === request('kind'); }
function is_tag(): bool { return false; }
function is_tax(): bool { return false; }
function is_author(): bool { return false; }
function is_date(): bool { return false; }
function get_queried_object(): object { return (object) array('taxonomy' => 'category', 'slug' => 'uncaptured'); }
function get_queried_object_id(): int { return is_singular() ? 7 : 0; }
function get_term_link(object $term): string { return '/category/' . $term->slug . '/'; }
function get_permalink(mixed $id = 0): string { return '/' . request('path') . '/'; }
function wp_make_link_relative(string $url): string { return $url; }
function get_post_type(int $id): string { return request('kind'); }
function get_post_meta(int $id, string $key, bool $single): string { return request('identity'); }
function get_page_uri(mixed $id): string { return request('path'); }
function get_page_template_slug(int $id): string { return request('template'); }
function get_option(string $name): int { return 0; }
function get_theme_file_uri(string $path): string { return $path; }
function get_current_screen(): WP_Screen { return new WP_Screen(); }
function wp_should_load_block_editor_scripts_and_styles(): bool { return $GLOBALS['outer_editor'] ?? false; }
function wp_get_global_styles(): array { return array(); }
function _wp_array_get(array $value, array $path): mixed { return null; }
function wp_parse_url(string $url, int $component = -1): mixed { return parse_url($url, $component); }
function wp_enqueue_style(string $handle, string|false $path = '', mixed ...$rest): void { if (is_string($path) && '' !== $path) $GLOBALS['styles'][] = $path; }
function wp_register_style(mixed ...$arguments): void {}
function wp_add_inline_style(mixed ...$arguments): void {}
function wp_register_script(string $handle, mixed ...$rest): void {}
function wp_enqueue_script(string $handle, mixed ...$rest): void { $GLOBALS['scripts'][] = $handle; }

$assert = static function (bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) throw new RuntimeException($message . (null === $actual ? '' : ' Got: ' . json_encode($actual)));
};
$document = static fn(string $slug): string => '<html class="root-' . $slug . '" data-entry="' . $slug . '"><head><title>' . $slug . '</title><link rel="stylesheet" href="/' . $slug . '.css"><style>.article-design{max-width:720px}.root-' . $slug . ' header{color:#123456}</style></head><body class="body-' . $slug . '"><header><p>Publication</p></header><main><article class="article-design"><h1>' . $slug . '</h1><p class="note-' . $slug . '">Unique body of ' . $slug . '.</p></article></main><footer><p>Footer</p></footer><script>window.own="' . $slug . '";</script></body></html>';
// The reduction of #9379: each entry links one sheet of its own, so no two
// of them load one identical sequence.
$files = array();
foreach (array('index' => 'page', 'first' => 'post', 'second' => 'post', 'third' => 'post', 'about' => 'page', 'contact' => 'page') as $slug => $type) {
    $files[] = array('path' => $slug . '.html', 'metadata' => array('post_type' => $type), 'content' => $document($slug));
    $files[] = array('path' => $slug . '.css', 'content' => '.note-' . $slug . '::before{content:"' . $slug . '"}');
}
$load = static function (array $files): array {
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
    $bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];
    foreach (array_keys($GLOBALS) as $name) if (str_starts_with((string) $name, 'blocks_engine_')) unset($GLOBALS[$name]);
    $GLOBALS['hooks'] = array();
    (static function (string $code): void { eval('?>' . $code); })($bootstrap);
    return $plan;
};
$plan = $load($files);
$identities = array_column($plan['pages'], 'reconciliation_identity', 'source_path');

$render = static function (array $request): array {
    $GLOBALS['current_request'] = $request;
    $GLOBALS['styles'] = $GLOBALS['scripts'] = array();
    foreach ($GLOBALS['hooks']['wp_enqueue_scripts'] as $callback) $callback();
    $attributes = $GLOBALS['blocks_engine_document_attributes'];
    return array('styles' => $GLOBALS['styles'], 'scripts' => $GLOBALS['scripts'], 'html' => $attributes('html'), 'body' => $attributes('body'));
};
$editor = static function (array $request): array {
    $GLOBALS['current_request'] = $request;
    $GLOBALS['styles'] = array();
    $GLOBALS['post'] = new WP_Post(7, $request['kind']);
    foreach ($GLOBALS['hooks']['enqueue_block_assets'] as $callback) $callback();
    $settings = array();
    foreach ($GLOBALS['hooks']['block_editor_settings_all'] as $callback) $settings = $callback($settings, (object) array('post' => $GLOBALS['post']));
    return array('styles' => $GLOBALS['styles'], 'html' => $settings['blocksEngineDocumentContext']['html'] ?? array());
};
$imported = static fn(string $slug, string $kind): array => array('kind' => $kind, 'identity' => $identities[$slug . '.html'], 'path' => $slug);

// Imported documents keep selecting by identity.
foreach (array('first' => 'post', 'second' => 'post', 'third' => 'post', 'about' => 'page', 'contact' => 'page') as $slug => $kind) {
    $own = $render($imported($slug, $kind));
    $assert(in_array($slug . '.css', array_map('basename', $own['styles']), true), "The imported $slug loads its own sheet.", $own['styles']);
    $assert(1 === count(array_filter($own['styles'], static fn(string $path): bool => in_array(basename($path), array('index.css', 'first.css', 'second.css', 'third.css', 'about.css', 'contact.css'), true))), "The imported $slug loads no other document's sheet.", $own['styles']);
    $assert(in_array('root-' . $slug, explode(' ', $own['html']['class']), true) && $slug === $own['html']['data-entry'], "The imported $slug keeps its own root.", $own['html']);
    $assert(1 === count($own['scripts']), "The imported $slug runs its own script.", $own['scripts']);
}

// Every generated view borrows one document's sequence and root classes.
$views = array(
    'new post' => array(array('kind' => 'post', 'path' => 'fresh'), 'first', 'post'),
    'new page' => array(array('kind' => 'page', 'path' => 'fresh'), 'about', 'page'),
    '404' => array(array('kind' => '404'), 'about', 'page'),
    'search' => array(array('kind' => 'search'), 'about', 'page'),
    'uncaptured archive' => array(array('kind' => 'category'), 'about', 'page'),
);
foreach ($views as $name => [$request, $donor, $kind]) {
    $lent = $render($imported($donor, $kind));
    $view = $render($request);
    $assert($lent['styles'] === $view['styles'], "A $name loads its donor's stylesheet sequence.", $view['styles']);
    $assert($lent['html']['class'] === ($view['html']['class'] ?? null), "A $name carries the root classes that sequence is gated on.", $view['html']);
    $assert(array() === $view['scripts'], "A $name never runs the donor's scripts.", $view['scripts']);
    $assert(!isset($view['html']['data-entry']) && !str_contains($view['body']['class'] ?? '', 'body-'), "A $name never carries the donor's identity.", $view);
}

// The editor shows a new entry the way it will render.
foreach (array('new post', 'new page') as $name) {
    [$request, $donor, $kind] = $views[$name];
    $lent = $editor($imported($donor, $kind));
    $view = $editor($request);
    $assert(in_array($donor . '.css', array_map('basename', $view['styles']), true) && $lent['styles'] === $view['styles'], "The editor gives a $name its donor's sequence.", $view['styles']);
    $assert($lent['html']['class'] === ($view['html']['class'] ?? null) && !isset($view['html']['data-entry']), "The editor gives a $name its donor's root classes only.", $view['html']);
}

// Before its first save a page has no path, which is also the front page's.
$lent = $editor($imported('about', 'page'));
$view = $editor(array('kind' => 'page', 'path' => ''));
$assert($lent['styles'] === $view['styles'], "The editor gives an unsaved page its donor's sequence, not the front page's.", $view['styles']);
$assert($lent['html']['class'] === ($view['html']['class'] ?? null) && !isset($view['html']['data-entry']), "The editor gives an unsaved page its donor's root classes only.", $view['html']);
$lent = $render($imported('about', 'page'));
$view = $render(array('kind' => 'page', 'path' => ''));
$assert($lent['styles'] === $view['styles'] && $lent['html']['class'] === ($view['html']['class'] ?? null) && !isset($view['html']['data-entry']) && !str_contains($view['body']['class'] ?? '', 'body-'), 'A preview of a page without a slug is not the front page.', $view);

// A page known only by its captured route is captured, not generated.
$legacy = $render(array('kind' => 'page', 'path' => 'contact'));
$assert(in_array('contact.css', array_map('basename', $legacy['styles']), true) && !in_array('about.css', array_map('basename', $legacy['styles']), true), 'A captured route without identity keeps its own sheet.', $legacy['styles']);

// Without pages, posts sharing the frame dress a 404, never the front page.
$plan = $load(array_slice($files, 0, 8));
$view = $render(array('kind' => '404'));
$assert(in_array('first.css', array_map('basename', $view['styles']), true) && !in_array('index.css', array_map('basename', $view['styles']), true), 'The front page is never a donor.', $view['styles']);

// Styles gated on a selection script that is never lent would hide the view.
$donors = static fn(array $assets): array => PresentationDonors::identities($assets, $plan['templates'], $plan['template_parts'], $plan['pages']);
$deviceSheet = static fn(string $source): array => array('kind' => 'css', 'content' => 'html:not([' . CaptureEvidence::SELECTED_DOCUMENT . '="mobile"]) .mobile{display:none}', 'scopes' => array(array('kind' => 'post', 'source_path' => $source)));
$identities = array_column($plan['pages'], 'reconciliation_identity', 'source_path');
$assert($identities['first.html'] === $donors($plan['assets'])['post'], 'The first of equally typical posts is the donor.');
$assert($identities['second.html'] === $donors(array_merge($plan['assets'], array($deviceSheet('first.html'))))['post'], 'A document with device-selected styles is never a donor.');

// A base font no captured text shows goes back to captured documents alone. A
// view that borrows a document's design reads the theme's text, and WordPress's
// own editor screen, outside the canvas, keeps its font.
$text = static fn(string $slug): string => '<!doctype html><html><head><title>' . $slug . '</title><link rel="stylesheet" href="/site.css"></head><body><header><p>Publication</p></header><main><h1>' . $slug . '</h1><p>A first paragraph of text about ' . $slug . '.</p></main></body></html>';
$files = array(array('path' => 'site.css', 'content' => 'body{font-family:Georgia,serif;font-size:10px}p{font-family:Verdana,sans-serif;font-size:18px}'));
foreach (array('index' => 'page', 'about' => 'page', 'first' => 'post') as $slug => $type) $files[] = array('path' => $slug . '.html', 'metadata' => array('post_type' => $type), 'content' => $text($slug));
$plan = $load($files);
$identities = array_column($plan['pages'], 'reconciliation_identity', 'source_path');
$contents = array_column($plan['assets'], 'content', 'target_path');
$based = static fn(array $view): bool => array() !== array_filter($view['styles'], static fn(string $path): bool => str_starts_with((string) ($contents[$path] ?? ''), 'body:not('));
foreach (array('about' => 'page', 'first' => 'post') as $slug => $kind) {
    $assert($based($render($imported($slug, $kind))) && $based($editor($imported($slug, $kind))), "The imported $slug keeps the source's base text.");
    $assert(!$based($editor(array('kind' => $kind, 'path' => 'fresh'))), "The editor gives a new $kind the theme's text.");
}
foreach ($views as $name => [$request]) $assert(!$based($render($request)), "A $name reads the theme's text.");
$GLOBALS['outer_editor'] = true;
$assert(!$based($editor($imported('about', 'page'))), 'The base text stays out of the editor screen around the canvas.');

fwrite(STDOUT, "generated-surface-donor: ok\n");
