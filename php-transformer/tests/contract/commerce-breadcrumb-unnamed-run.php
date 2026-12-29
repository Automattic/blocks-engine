<?php
declare(strict_types=1);

/**
 * A product trail can be a plain run of links and separators that no class or
 * label calls a breadcrumb, beside other tools in its landmark. It still ends
 * at the page's own heading, so it imports as the live trail and the product's
 * name does not become fixed text in its template.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$failures = array();
$assert = static function (bool $ok, string $message) use (&$failures): void {
    if (! $ok) $failures[] = $message;
};
$compile = static function (string $trail): array {
    $schema = json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Lamp', 'offers' => array('@type' => 'Offer', 'price' => '15.00')));
    $detail = '<html><head><title>Lamp</title><link rel="stylesheet" href="/shop.css"><script type="application/ld+json">' . $schema . '</script></head><body><main>'
        . '<nav class="tools"><div class="grow"><div>' . $trail . '</div></div><div class="pager"><svg viewBox="0 0 16 16" width="16" height="16"><path d="M2 2h12v12z"/></svg></div></nav>'
        . '<h1>Lamp</h1><p class="price">$15.00</p><form action="/cart/add" method="post"><button type="submit">Add to cart</button></form></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<html><body><h1>Home</h1><a href="/items/lamp.html">Lamp</a></body></html>',
        'items/lamp.html' => $detail,
        'shop.css' => '.tools{display:flex}.grow{flex:1 1 0}.tools .crumb,.tools .mark{color:#345678;letter-spacing:3px}.tools .mark{word-spacing:5px}.tools a:not([href]){opacity:.6}',
    )))->toArray()['source_reports']['wordpress_site_plan'];
    $css = '';
    foreach ($plan['writes'] as $write) {
        if (str_ends_with((string) $write['target_path'], '.css')) $css .= (string) ($write['payload']['data'] ?? '') . "\n";
    }
    return array(array_column($plan['pages'], null, 'source_path')['items/lamp.html'], $css);
};
// Whether a rule for one of Core's parts carries a declaration.
$paints = static fn (string $css, string $part, string $declaration): bool =>
    1 === preg_match('/' . preg_quote('.wp-block-breadcrumbs ' . $part, '/') . '[^{}]*\{[^}]*' . $declaration . '/', $css);

[$page, $css] = $compile('<a href="/index.html" class="crumb">Home</a><span class="mark"> / </span><a class="crumb" aria-disabled="true">Lamp</a>');
$markup = $page['canonical_block_markup'];
$assert(1 === substr_count($markup, '<!-- wp:breadcrumbs '), 'The run imports as one core/breadcrumbs block: ' . $markup);
$assert(array(array('label' => 'Home', 'route' => '/'), array('label' => 'Lamp', 'route' => null)) === ($page['metadata']['commerce_breadcrumb_trail'] ?? null), 'The trail keeps its labels and routes.');
$assert(! str_contains($markup, '>Lamp</a>') && ! str_contains($markup, '>Home</a>'), 'No crumb stays fixed text.');
$assert(str_contains($markup, 'grow') && str_contains($markup, 'pager'), 'The landmark keeps its layout and the tools beside the trail.');
$assert($paints($css, 'li:not(:last-child)>a', 'letter-spacing:3px'), "The crumb rule addresses Core's links, however deep another product's trail is.");
$assert($paints($css, 'li:last-child>span', 'letter-spacing:3px'), "The crumb rule addresses Core's current item.");
$assert($paints($css, 'li:last-child>span', 'opacity:\.6'), "The unlinked label's rule addresses Core's current item.");
$assert($paints($css, 'li:not(:last-child)', 'word-spacing:5px'), "The separator's rule addresses Core's separator.");

$spaced = static fn (string $css): bool => 1 === preg_match('/\.wp-block-breadcrumbs\.[\w-]+ li:not\(:last-child\)::after\{[^}]*content:" " var\(--separator[^}]*white-space:pre/', $css);
$assert($spaced($css), 'The separator keeps the spaces the source draws around it.');
[, $css] = $compile('<a href="/index.html" class="crumb">Home</a><span class="mark">/</span><a class="crumb">Lamp</a>');
$assert(! $spaced($css), 'A separator without spaces gains none.');

// A run that ends on another label is not known to be this page's trail.
[$page] = $compile('<a href="/index.html">Home</a><span> / </span><a>Sale</a>');
$assert(! str_contains($page['canonical_block_markup'], 'wp:breadcrumbs'), 'A run that does not end at the page heading stays as authored.');
[$page] = $compile('<a href="/index.html">Home</a><span> / </span><a href="/items/lamp.html">Lamp</a>');
$assert(! str_contains($page['canonical_block_markup'], 'wp:breadcrumbs'), 'A run whose last label is a link stays as authored.');

if (array() !== $failures) {
    fwrite(STDERR, "FAIL commerce-breadcrumb-unnamed-run:\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}
echo "commerce-breadcrumb-unnamed-run: ok\n";
