<?php
declare(strict_types=1);

/**
 * A store menu links an uncaptured section by absolute URL and marks it
 * `activePage` only on the category route inside that section. The capture
 * holds the menu in its mobile document, kept as markup. The item rests like a
 * relative link would, so every route shares one header.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static fn (bool $marked): string => '<!doctype html><html><body>'
    . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope=""><header><div id="menu"><nav></nav></div></header><main></main></div>'
    . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope=""><header><div><nav><ul><li><div><ul><li>'
    . '<a class="' . ($marked ? 'activePage' : '') . '" href="https://store.example/shop/servers/">Servers</a></li></ul></div></li></ul></nav></div></header><main></main></div></body></html>';
$files = array();
foreach (array( 'index.html' => false, 'policies/index.html' => false, 'dell15thGen/index.html' => true ) as $path => $marked) $files['website/' . $path] = $page($marked);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'website/index.html', 'files' => $files ))->toArray());

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
if (1 !== count($headers) || array() !== ($headers[0]['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('Every route shares one header: ' . json_encode(array_column($headers, 'placement')));

echo "absolute-url-menu-item-resting: passed\n";
