<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$artifact = require dirname(__DIR__) . '/fixtures/unicode-route-site.php';
$plan = (new ArtifactCompiler())->compile($artifact)->toWordPressSitePlanView()['wordpress_site_plan'];
$pages = array_column($plan['pages'], null, 'source_path');
$operations = array_column(array_filter($plan['operations'], static fn(array $row): bool => 'create_page' === $row['kind']), null, 'source_path');
$routes = array_column($plan['routes'], null, 'source_path');
$navigation = implode("\n", array_merge(array_column($plan['pages'], 'canonical_block_markup'), array_column($plan['template_parts'], 'canonical_block_markup'), array_column($plan['menus'], 'block_markup')));

// These are the literal slugs WordPress saves, not expectations derived from the transformer.
foreach (array(
    'الصور/index.html' => '%d8%a7%d9%84%d8%b5%d9%88%d8%b1',
    '%E5%85%B3%E4%BA%8E/index.html' => '%e5%85%b3%e4%ba%8e',
    'our_team/index.html' => 'our_team',
) as $source => $slug) {
    $path = '/' . $slug;
    $assert($slug === ($pages[$source]['slug'] ?? null) && $slug === ($operations[$source]['slug'] ?? null), "Wrong WordPress post_name for {$source}.");
    // The importer uses the route rows for redirects. The decoded target must
    // still be the source URL path, not a derived template identity.
    $sourcePath = '/' . rawurldecode(dirname($source));
    $assert($path === ($pages[$source]['route']['path'] ?? null) && $path === ($routes[$source]['target_path'] ?? null) && $sourcePath === rawurldecode($path), "Wrong permalink or source route mapping for {$source}.");
    $assert(str_contains($navigation, '"url":"' . $path . '"') || str_contains($navigation, 'href="' . $path . '"'), "Missing navigation href {$path}.");
}
$assert(!str_contains($navigation, '/segment-'), 'Navigation does not name derived ASCII identities.');
$cjk = $pages['%E5%85%B3%E4%BA%8E/index.html'];
$assert('page-segment-52d25a9e30ba' === ($cjk['metadata']['post_meta']['_wp_page_template'] ?? null), 'The CJK page explicitly selects its ASCII template override.');
$assert('page-our_team' === ($pages['our_team/index.html']['route_template'] ?? null), 'The ASCII page keeps its template identity.');
foreach (array_merge($plan['templates'], $plan['template_parts']) as $template) {
    // Native term templates are selected by WordPress using the term slug.
    if (isset($template['taxonomy_archive'])) continue;
    $assert(1 === preg_match('/\A[a-z0-9_-]+\z/', $template['slug']), 'Template identities retain their ASCII grammar.');
}

$termsByName = array_column($plan['taxonomy_entities'], null, 'name');
foreach (array('مکھن' => '%d9%85%da%a9%da%be%d9%86', '茶' => '%e8%8c%b6') as $name => $slug) {
    $term = $termsByName[$name] ?? array();
    $archive = $term['archive'] ?? array();
    $assert('taxonomy_term' === ($term['kind'] ?? null) && $slug === ($term['slug'] ?? null), "Wrong WordPress term slug for {$name}.");
    $assert('/collections/all/' . $slug === ($archive['source_route'] ?? null), "Wrong archive route for {$name}.");
    $assert(str_contains($archive['presentation_markup'] ?? '', $name . ' route content.'), "Missing archive presentation for {$name}.");
}
foreach (array('写真' => '%e5%86%99%e7%9c%9f', "Editor's_Notes" => 'editor-s-notes') as $name => $slug) {
    $term = $termsByName[$name] ?? array();
    $assert($slug === ($term['slug'] ?? null) && !isset($term['archive']), "Wrong slug for declared term without an archive: {$name}.");
}
