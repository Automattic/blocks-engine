<?php
declare(strict_types=1);

/**
 * A product trail that starts with an icon-only home link keeps that crumb:
 * the block records its name and icon, and the theme runtime renders both.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $ok, string $message): void {
    if (! $ok) throw new RuntimeException($message);
};
$compile = static function (string $name): array {
    $schema = json_encode(array('@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Lamp', 'offers' => array('@type' => 'Offer', 'price' => '15.00')));
    $detail = '<html><head><title>Lamp</title><style>.icon-home::before{content:"\e001"}</style><script type="application/ld+json">' . $schema . '</script></head><body><main>'
        . '<ol class="breadcrumb"><li><a href="/"' . $name . '><i class="icon icon-home"></i></a></li><li><a href="/shop.html">Shop</a></li><li>Lamp</li></ol>'
        . '<h1>Lamp</h1><p class="price">$15.00</p><form action="/cart/add" method="post"><button type="submit">Add to cart</button></form></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<html><body><h1>Home</h1><a href="/items/lamp.html">Lamp</a></body></html>',
        'shop.html' => '<html><body><h1>Shop</h1></body></html>',
        'items/lamp.html' => $detail,
    )))->toArray()['source_reports']['wordpress_site_plan'];
    return array(array_column($plan['pages'], null, 'source_path')['items/lamp.html'], $plan['writes']);
};

list($page, $writes) = $compile(' title="Home page"');
$trail = $page['metadata']['commerce_breadcrumb_trail'] ?? array();
$assert(array('Home page', 'Shop', 'Lamp') === array_column($trail, 'label') && 'icon icon-home' === ($trail[0]['icon'] ?? null), 'The home icon is the first crumb: ' . json_encode($trail));

$runtime = '';
foreach ($writes as $write) {
    $data = (string) ($write['payload']['data'] ?? '');
    if (preg_match('/\$blocks_engine_breadcrumb_labels = .*?\n\} \);/s', $data, $match)) $runtime = $match[0];
}
$assert('' !== $runtime, 'The theme carries the breadcrumb runtime.');
$filter = null;
function add_filter(string $hook, callable $callback): void { $GLOBALS['filter'] = $callback; }
function is_singular(): bool { return true; }
function get_queried_object_id(): int { return 1; }
function get_post_meta(int $id, string $key, bool $single): string { return $GLOBALS['identity']; }
function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
function home_url(string $path): string { return 'https://example.test' . $path; }
$identity = $page['reconciliation_identity'];
eval($runtime);
$items = $filter(array());
$assert(str_contains($items[0]['label'], '<i class="icon icon-home" aria-hidden="true">') && true === ($items[0]['allow_html'] ?? null) && 'https://example.test/' === $items[0]['url'], 'The runtime renders the home icon: ' . json_encode($items));
$assert(array('label' => 'Lamp') === $items[2], 'The current item keeps its plain label.');

list($page) = $compile('');
$assert(str_contains($page['canonical_block_markup'], 'icon-home') && ! isset($page['metadata']['commerce_breadcrumb_trail']), 'A nameless icon crumb stays in the authored list: ' . $page['canonical_block_markup']);

echo "commerce-breadcrumb-home-icon: ok\n";
