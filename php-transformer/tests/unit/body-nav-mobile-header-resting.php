<?php
declare(strict_types=1);

/**
 * Each capture holds a desktop and a mobile document. A category route marks
 * its section `activePage` and carries a breadcrumb navigation in its desktop
 * body, ahead of the mobile header's menu. The mobile menu still pairs with
 * the other routes' copies and rests, so every route shares one header.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$page = static function (bool $category): string {
    $header = '<header><div><nav><ul><li><div><ul><li><a class="' . ($category ? 'activePage' : '') . '" href="/shop/index.html">Shop</a></li></ul></div></li></ul></nav></div></header>';
    $body = '<main>' . ($category ? '<nav class="breadcrumbs"><a href="/index.html">Home</a> / <a href="/shop/index.html">Shop</a></nav>' : '') . '<p>Body</p></main>';
    return '<!doctype html><html><body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-document-scope="">' . $header . $body . '</div>'
        . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-document-scope="">' . $header . $body . '</div></body></html>';
};
$files = array();
foreach (array( 'index.html' => false, 'policies/index.html' => false, 'servers/index.html' => true ) as $path => $category) $files['website/' . $path] = $page($category);
$plan = (new WordPressSitePlan())->fromCompilerResult((new ArtifactCompiler())->compile(array( 'entrypoint' => 'website/index.html', 'files' => $files ))->toArray());

$headers = array_values(array_filter($plan['template_parts'], static fn (array $part): bool => 'header' === ($part['area'] ?? null)));
if (1 !== count($headers) || array() !== ($headers[0]['placement']['excluded_template_slugs'] ?? array())) throw new RuntimeException('Every route shares one header: ' . json_encode(array_column($headers, 'placement')));

echo "body-nav-mobile-header-resting: passed\n";
