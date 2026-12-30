<?php
declare(strict_types=1);

/**
 * A product trail's separator element keeps the space the source put around
 * it, and a crumb that names a section of its page keeps that section. Core
 * paints the separator as `li::after` with a fixed `0 .5em` margin and a fade.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $ok, string $message): void {
    if (! $ok) throw new RuntimeException($message);
};
$compile = static function (string $separatorClass): array {
    $schema = json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Lamp', 'offers' => array('@type' => 'Offer', 'price' => '15.00')));
    $detail = '<html><head><title>Lamp</title><link rel="stylesheet" href="/shop.css"><script type="application/ld+json">' . $schema . '</script></head><body><main>'
        . '<nav aria-label="Breadcrumb"><a href="/index.html#shop">Shop</a><span aria-hidden="true" class="' . $separatorClass . '">/</span>Lamp</nav>'
        . '<h1>Lamp</h1><p class="price">$15.00</p><form action="/cart/add" method="post"><button type="submit">Add to cart</button></form></main></body></html>';
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<html><body><h1>Home</h1><section id="shop"><a href="/items/lamp.html">Lamp</a></section></body></html>',
        'items/lamp.html' => $detail,
        'shop.css' => '.mx-3{margin-inline:calc(var(--spacing) * 3)}',
    )))->toArray();
};
$css = static function (array $result): string {
    $sheets = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if (str_ends_with((string) $write['target_path'], '.css')) $sheets .= (string) ($write['payload']['data'] ?? '') . "\n";
    }
    return $sheets;
};

$result = $compile('mx-3');
$page = array_column($result['source_reports']['wordpress_site_plan']['pages'], null, 'source_path')['items/lamp.html'];
$assert(str_contains($page['canonical_block_markup'], '<!-- wp:breadcrumbs '), 'The trail imports as core/breadcrumbs: ' . $page['canonical_block_markup']);
$assert(1 === preg_match('/li:not\(:last-child\)::after\{margin-left:calc\(var\(--spacing\) \* 3\);margin-right:calc\(var\(--spacing\) \* 3\);opacity:1\}/', $css($result)), 'The separator keeps its authored margins, without Core\'s fade.');
$assert(array(array('label' => 'Shop', 'route' => '/#shop'), array('label' => 'Lamp', 'route' => null)) === ($page['metadata']['commerce_breadcrumb_trail'] ?? null), 'The crumb keeps its section: ' . json_encode($page['metadata']['commerce_breadcrumb_trail'] ?? null));
$assert(str_contains($css($compile('plain')), 'li:not(:last-child)::after{opacity:1}'), 'A separator without margins keeps Core\'s spacing, without its fade.');

echo "commerce-breadcrumb-separator-spacing: ok\n";
