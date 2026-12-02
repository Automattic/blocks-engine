<?php
declare(strict_types=1);

/**
 * A storefront product page has no <main>: its body opens with a breadcrumb
 * trail, which lowers to core/navigation, then the product itself, and a
 * footer logo follows it. A page body that carries navigation beside its own
 * content is page content, so the captured header edge ends before it and the
 * product route shares the header.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$chrome = static fn(string $body): string => '<header class="site-header"><a href="/" class="logo">Logo</a><nav><a href="/">Home</a><a href="/shop/">Shop</a><a href="/policies/">Policies</a></nav></header>'
    . '<div class="header-placeholder"></div><div class="body">' . $body . '</div><div class="footer-logo"><p>Neutral Supply</p></div><footer class="site-footer"><p>© Neutral</p></footer>';
$dual = static fn(string $body): string => '<!doctype html><html><head><link rel="stylesheet" href="/site.css"></head><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $chrome($body) . '</div>'
    . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $chrome($body) . '</div></body></html>';
$files = array(
    'site.css' => '.data-blocks-engine-capture-mobile-document{display:none}@media (max-width:600px){.data-blocks-engine-capture-mobile-document{display:block}.data-blocks-engine-capture-desktop-document{display:none}}',
    'index.html' => $dual('<main class="page"><h1>Home</h1><p>Welcome.</p></main>'),
    'policies/index.html' => $dual('<main class="page"><h1>Policies</h1><p>Returns.</p></main>'),
    'shop/backplane/index.html' => $dual('<nav class="breadcrumbs"><ol><li><a href="/">Home</a></li><li><a href="/shop/">Shop</a></li></ol></nav><div class="product"><h1>Backplane</h1><p>In stock.</p></div>'),
);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray());
$header = array_column($plan['template_parts'], null, 'slug')['header'] ?? array();
if (str_contains($header['canonical_block_markup'] ?? '', 'In stock.')) throw new RuntimeException('The product must not join the header part.');
if (array() !== ($header['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('Every route shares the header: ' . json_encode($header['placement']['excluded_template_slugs'] ?? null));

echo "capture-scope-breadcrumb-body-header-edge: passed\n";
