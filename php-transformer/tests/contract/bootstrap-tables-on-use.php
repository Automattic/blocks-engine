<?php
declare(strict_types=1);

/**
 * functions.php runs on every request, also those that print no page. Its
 * large tables (editor styles, stylesheet attributes, template assets,
 * published class names) are built by the first caller that reads them, and
 * each part of it starts with a heading that names its feature.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
};
$filters = array();
function add_action(string $hook, mixed $callback, int $priority = 10): void { $GLOBALS['actions'][$hook][] = $callback; }
function add_filter(string $hook, mixed $callback, int $priority = 10): void { $GLOBALS['filters'][$hook][] = $callback; }
function remove_action(mixed ...$args): bool { return false; }
function get_theme_file_uri(string $path): string { return 'https://example.test/theme/' . $path; }
function get_stylesheet(): string { return 'example'; }

$header = '<header><img src="mark.svg" alt="Mark" width="40" height="40"><a href="index.html">Home</a></header>';
$page = static fn(string $title): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title><link rel="stylesheet" href="base.css"><link rel="alternate stylesheet" title="Night" href="night.css"></head><body>' . $header . '<main><h1 class="lead">' . $title . '</h1></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'class_namespace' => 'example', 'files' => array(
    'index.html' => $page('First'), 'second.html' => $page('Second'),
    'base.css' => '.lead{color:#123456}', 'night.css' => '.lead{color:#fedcba}',
    'mark.svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 4"><path d="M0 0h4v4z"/></svg>',
)))->toArray()['source_reports']['wordpress_site_plan'];
$bootstrap = array_column($plan['writes'], null, 'target_path')['functions.php']['payload']['data'];

$before = array_keys(get_defined_vars());
eval(substr($bootstrap, 5));
$loaded = array_diff(array_keys(get_defined_vars()), $before);
foreach (array('presentation_files', 'presentation_replay', 'presentation_sequence', 'stylesheet_attributes', 'stylesheet_attribute_bodies', 'template_asset_tokens', 'template_attachment_ids') as $table) {
    $assert(!in_array('blocks_engine_' . $table, $loaded, true), "Loading the theme does not build its $table table.");
}

[$attributes, $bodies] = $blocks_engine_stylesheet_attribute_tables();
$assert(array() !== $attributes && in_array('Night', array_column($bodies, 'title'), true), 'The attribute table is there for the first link that needs it.');
$handle = array_key_first($attributes);
foreach ($filters['css_do_concat'] as $concat) {
    $assert(false === $concat(true, $handle) && true === $concat(true, 'another-style'), 'A stylesheet with attributes stays out of a combined file.');
}
$sequence = $blocks_engine_presentation_styles();
$assert(array() !== $sequence && isset($sequence[0]['target_path'], $sequence[0]['handle']), 'The editor still gets its styles.');

$assert('plain markup' === $blocks_engine_resolve_template_assets('plain markup'), 'Content without a token is returned as it is.');
[$tokens] = $blocks_engine_template_asset_tables();
$token = (string) array_key_first($tokens);
$assert(str_starts_with($blocks_engine_resolve_template_assets("<img src=\"$token\">"), '<img src="https://example.test/theme/assets/'), 'A token still becomes its theme file.');

$headings = preg_match_all('~^/\* Theme runtime: ([a-z ]+)\. \*/$~m', $bootstrap, $found);
$assert($headings > 3 && in_array('stylesheets', $found[1], true) && $found[1] === array_values(array_unique($found[1])), 'Each part of the bootstrap names its feature once.');
fwrite(STDOUT, "bootstrap-tables-on-use: ok\n");
