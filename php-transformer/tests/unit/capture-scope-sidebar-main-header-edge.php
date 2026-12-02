<?php
declare(strict_types=1);

/**
 * A storefront category puts its <main> beside a filter sidebar. Floated panes
 * lower to core/columns, and core/column saves no tag, so the main column keeps
 * its landmark as its List View name. The captured header edge must end at that
 * column: the sidebar's facet nav otherwise reads as more chrome, the header
 * takes in the whole listing, and the category route loses the shared header.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$chrome = static fn(string $body): string => '<div class="announce"><p>Free shipping on every order</p></div>'
    . '<header class="site-header"><a href="/" class="logo">Logo</a><nav><a href="/">Home</a><a href="/laptops/">Laptops</a><a href="/policies/">Policies</a></nav></header>'
    . '<div class="body">' . $body . '</div><div class="footer-logo"><p>Neutral Supply</p></div><footer class="site-footer"><p>© Neutral</p></footer>';
$dual = static fn(string $body): string => '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $chrome($body) . '</div>'
    . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $chrome($body) . '</div></body></html>';
$files = array(
    'site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}.page-sidebar{float:left;width:25%}.page-content{float:right;width:75%}',
    'index.html' => $dual('<main class="page"><h1>Home</h1><p>Welcome.</p></main>'),
    'policies/index.html' => $dual('<main class="page"><h1>Policies</h1><p>Returns.</p></main>'),
    'laptops/index.html' => $dual('<div class="category-banner"><p>Laptops</p></div><div class="page"><aside class="page-sidebar"><nav class="facets"><a href="/laptops/dell/">Dell</a><a href="/laptops/hp/">HP</a></nav></aside><main class="page-content"><p>Laptop grid</p></main></div>'),
);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$header = array_column($plan['template_parts'], null, 'slug')['header'] ?? array();
if (str_contains($header['canonical_block_markup'] ?? '', 'Laptop grid')) throw new RuntimeException('The category listing must not join the header part.');
if (array() !== ($header['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('Every route shares the header: ' . json_encode($header['placement']['excluded_template_slugs']));
foreach ($plan['pages'] as $page) {
    if ('laptops/index.html' !== $page['source_path']) continue;
    if (1 !== preg_match('/<!-- wp:column \{[^}]*"metadata":\{"name":"Main"\}/', (string) $page['canonical_block_markup'])) throw new RuntimeException('The main column keeps its landmark name.');
}

echo "capture-scope-sidebar-main-header-edge: passed\n";
