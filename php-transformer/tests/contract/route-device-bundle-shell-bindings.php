<?php
declare(strict_types=1);

/**
 * A route whose header keeps one copy per device document, and differs from
 * the dominant header, still leaves post content when the header carries a
 * runtime binding (#7946).
 *
 * Every route here renders a desktop and a mobile header with a cart link.
 * `/shop/` and `/deals/` condense their header, so they fall out of the
 * dominant cluster and are offered a route variant part. That part refused
 * any header with a binding, so both routes kept their header copies in
 * content and their template rendered no header at all. The cart bindings
 * have to move into the route variant part with the header, as they do for
 * the dominant part, and the second route joins the first route's part.
 */

require getenv('BLOCKS_ENGINE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$fixture = static fn(string $name): string => (string) file_get_contents(__DIR__ . '/fixtures/route-device-bundle-shell-bindings/' . $name . '.html');
$files = array(
    'index.html' => $fixture('page'),
    'about/index.html' => $fixture('page'),
    'cafe/index.html' => $fixture('page'),
    'shop/index.html' => $fixture('page-condensed'),
    'deals/index.html' => $fixture('page-condensed'),
);
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray()['source_reports']['wordpress_site_plan'];
WordPressSitePlan::assertValid($plan);

$pages = array_column($plan['pages'], null, 'source_path');
foreach (array_keys($files) as $sourcePath) {
    $markup = (string) ($pages[$sourcePath]['canonical_block_markup'] ?? '');
    $assert(!str_contains($markup, '"tagName":"header"') && !str_contains($markup, '<header'), "{$sourcePath} keeps a header copy in its content.");
}

$variants = array_values(array_filter($plan['template_parts'], static fn(array $part): bool => 'header' === $part['area'] && 'route_device_bundle' === ($part['provenance']['reason'] ?? null)));
$assert(1 === count($variants), 'The condensed header is one route variant part: ' . count($variants));
$variant = $variants[0];
$assert(array('deals/index.html', 'shop/index.html') === array_keys($variant['provenance']['sources']), 'The route variant part comes from both condensed routes: ' . implode(', ', array_keys($variant['provenance']['sources'])));
$assert(1 === preg_match_all('/class="[^"]*\bis-condensed\b[^"]*blocks-engine-editor-anchor-SITE_HEADER[ "]/', (string) $variant['canonical_block_markup']) && 1 === preg_match_all('/class="[^"]*\bis-condensed\b[^"]*blocks-engine-editor-anchor-SITE_HEADER--data-blocks-engine-capture-mobile[ "]/', (string) $variant['canonical_block_markup']), 'The route variant part holds the desktop and mobile copies of the condensed header.');

$templates = array_column($plan['templates'], 'canonical_block_markup', 'slug');
$rendering = array_keys(array_filter($templates, static fn(string $markup): bool => str_contains($markup, '"slug":"' . $variant['slug'] . '"')));
$assert(1 === count($rendering), 'One template renders the condensed header variant: ' . implode(', ', $rendering));

// Each cart link binding is anchored where its markup now lives.
$bindings = array();
foreach ($plan['runtime_declarations'] as $declaration) {
    if ('cart_links' !== ($declaration['type'] ?? '')) continue;
    foreach ($declaration['payload']['entities'] as $entity) foreach ($entity['bindings'] as $binding) $bindings[] = (string) ($binding['source_path'] ?? '');
}
$counts = array_count_values($bindings);
$assert(2 === ($counts[$variant['source_path']] ?? 0), 'The route variant part binds its two cart links once: ' . json_encode($counts));
$assert(2 === ($counts['wordpress-site-plan/shared/header#header'] ?? 0), 'The dominant header keeps its two cart links: ' . json_encode($counts));
$assert(!isset($counts['shop/index.html']) && !isset($counts['deals/index.html']), 'No cart link binds to route content: ' . json_encode($counts));
$assert(4 === count($bindings), 'Each route binds no cart link of its own: ' . json_encode($counts));

fwrite(STDOUT, "route device bundle shell bindings contract passed\n");
