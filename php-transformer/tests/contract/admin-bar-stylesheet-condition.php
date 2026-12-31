<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeBootstrap;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

// Rules that move a fixed bar below the WordPress admin bar need
// `body.admin-bar`, which no visitor's page has: the theme loads them only
// when WordPress shows that bar.
$page = static fn(string $title): string => '<!doctype html><html><head><title>' . $title . '</title><link rel="stylesheet" href="site.css"></head><body>'
    . '<div class="notice-bar">Open on Sundays</div><div class="side-rail">Contents</div><main><h1>' . $title . '</h1><p>' . $title . ' text</p></main></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $page('Harbour'),
    'boats.html' => $page('Boats'),
    'site.css' => '.notice-bar{position:fixed;top:0;left:0}.side-rail{position:sticky;top:12px}main{padding-top:40px}',
)))->toWordPressSitePlanView()['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$writes = array_column($plan['writes'], null, 'target_path');
$bootstrap = $writes['functions.php']['payload']['data'];
$sheets = array_filter($writes, static fn(array $write, string $path): bool => str_ends_with($path, '.css') && str_contains((string) ($write['payload']['data'] ?? ''), '.admin-bar'), ARRAY_FILTER_USE_BOTH);
$assert(1 === count($sheets), 'One sheet holds the admin bar rules: ' . implode(', ', array_keys($sheets)));
$path = (string) array_key_first($sheets);
$css = $sheets[$path]['payload']['data'];
$assert(str_contains($css, 'body.admin-bar .notice-bar') && str_contains($css, 'body.admin-bar .side-rail') && str_contains($css, '@media screen and (max-width:600px){body.admin-bar .notice-bar'), 'It holds both offsets and their phone reset: ' . $css);
$assert('' === trim((string) preg_replace('/(?:@media[^{}]*\{)?[^{}]*\.admin-bar[^{}]*\{[^{}]*\}\}?/', '', $css)), 'It holds no rule a visitor needs: ' . $css);
$enqueues = preg_grep('/' . preg_quote($path, '/') . '/', explode("\n", $bootstrap));
$assert(array() !== $enqueues && $enqueues === preg_grep('/^\s*if \( is_admin_bar_showing\(\)/', $enqueues), 'The theme loads it only when the admin bar shows: ' . implode("\n", $enqueues));

// Its place in the cascade is right after the sheet it came from.
$sequence = array_column(array_filter(ThemeBootstrap::documentStylesheets($plan, 'index.html'), static fn(array $sheet): bool => 'editor' !== $sheet['stylesheet_target']), 'target_path');
$position = array_search($path, $sequence, true);
$source = str_replace('.admin-bar.css', '.css', $path);
$assert(false !== $position && ($source === $path || $source === ($sequence[$position - 1] ?? null)), 'It follows its source sheet: ' . implode(', ', $sequence));

echo "admin-bar-stylesheet-condition: ok\n";
