<?php
declare(strict_types=1);

/**
 * A route override template is cut from its generic template, so it renders
 * the shell that template binds, not every route variant part.
 *
 * Here the shop routes share a header design of their own (a route population
 * part bound to their shared template) and the front page keeps one copy of
 * its chrome per device document (a route variant part bound to front-page).
 * The population part excludes the uncaptured `/shop/` parent's override, so
 * that override becomes a template. Every route variant part then reached it
 * because it was not in their exclusions, and `/shop/` stacked the dominant
 * header and footer with the front page's.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\TemplateSlugs;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$fixture = static fn(string $name): string => (string) file_get_contents(__DIR__ . '/fixtures/route-override-shell-inheritance/' . $name . '.html');
$files = array(
    'index.html' => $fixture('home-device-copies'),
    'about/index.html' => $fixture('page'),
    'cafe/index.html' => $fixture('page'),
    'menu/index.html' => $fixture('page'),
    'shop/one/index.html' => $fixture('shop-item'),
    'shop/two/index.html' => $fixture('shop-item'),
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];

$areas = array_column($plan['template_parts'], 'area', 'slug');
$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$references = static function (string $slug) use ($templates): array {
    preg_match_all('/<!-- wp:template-part \{"slug":"([^"]+)"/', $templates[$slug] ?? '', $matches);
    return $matches[1];
};

foreach (array_keys($templates) as $slug) {
    $bound = array_map(static fn(string $part): ?string => $areas[$part] ?? null, $references((string) $slug));
    foreach (array('header', 'footer') as $area) {
        $assert(count(array_keys($bound, $area, true)) <= 1, "Template {$slug} stacks several {$area} parts: " . implode(', ', $references((string) $slug)));
    }
}

$parents = array_values(array_filter($plan['pages'], static fn(array $page): bool => !empty($page['synthetic'])));
$assert(1 === count($parents), 'The uncaptured /shop/ parent is planned as a page.');
$parentTemplate = TemplateSlugs::forPage($parents[0]);
$parentTemplate = isset($templates[$parentTemplate]) ? $parentTemplate : 'page';
$assert(array('header', 'footer') === $references($parentTemplate), "The /shop/ parent renders the dominant header and footer through {$parentTemplate}: " . implode(', ', $references($parentTemplate)));

foreach ($plan['template_parts'] as $part) {
    if ('route_device_bundle' !== ($part['provenance']['reason'] ?? null)) continue;
    foreach (array_keys($templates) as $slug) {
        $assert('front-page' === $slug || !in_array($part['slug'], $references((string) $slug), true), "Front-page variant {$part['slug']} is rendered by {$slug}.");
    }
}

fwrite(STDOUT, "route override shell inheritance contract passed\n");
