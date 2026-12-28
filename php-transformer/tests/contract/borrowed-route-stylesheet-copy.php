<?php
declare(strict_types=1);

/**
 * A store's cart has no captured document, so it borrows the identity of a
 * captured product and loads that product page's sheets. It loads them without
 * the rules only captured content matches, unless it renders one of their
 * classes; the product page keeps every rule. The emitted functions.php runs
 * here against stubbed WordPress queries.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

const PRODUCT = 11;
const CART = 7;
$hooks = $styles = array();
$queried = PRODUCT;
$singular = true;
$printed = false;
$identity = '';
function add_filter(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['hooks'][$hook][] = array($callback, $priority); }
function add_action(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { add_filter($hook, $callback, $priority); }
function remove_action(string $hook, string $callback, int $priority = 10): void {}
// The store lends its product's document to every view without one.
function apply_filters(string $hook, mixed $value): mixed { return 'blocks_engine_document_id' === $hook ? PRODUCT : $value; }
function did_action(string $hook): int { return (int) $GLOBALS['printed']; }
function is_singular(?string $type = null): bool { return $GLOBALS['singular'] && 'post' !== $type; }
function is_front_page(): bool { return false; }
function get_queried_object_id(): int { return $GLOBALS['queried']; }
function get_post_type(int $id): string { return PRODUCT === $id ? 'product' : 'page'; }
function get_post_meta(int $id, string $key, bool $single): string { return PRODUCT === $id && '_blocks_engine_reconciliation_identity' === $key ? $GLOBALS['identity'] : ''; }
function get_page_uri(mixed $id): string { return 'cart'; }
function get_theme_file_uri(string $path): string { return $path; }
function wp_enqueue_style(string $handle, string|false $path = '', mixed ...$rest): void { if (is_string($path) && '' !== $path) $GLOBALS['styles'][] = $path; }
function wp_register_style(mixed ...$arguments): void {}
function wp_add_inline_style(mixed ...$arguments): void {}
function wp_register_script(mixed ...$arguments): void {}
function wp_enqueue_script(mixed ...$arguments): void {}

$assert = static function (bool $condition, string $message, mixed $actual = null): void {
    if (!$condition) throw new RuntimeException($message . (null === $actual ? '' : ' Got: ' . json_encode($actual)));
};

$css = 'body.theme-dark{letter-spacing:1px}.site-title{font-weight:700}p{margin-top:3px}.wc-block-cart{padding:4px}.details a{padding:5px;background:#222}.has-tint{padding:6px}.is-wide{padding:7px}.order-now{text-indent:8px}';
$specs = '';
for ($i = 0; $i < 220; ++$i) {
    $css .= '.spec-' . $i . '{margin-top:' . ($i + 1) . 'px;border-top:2px dotted #' . sprintf('%06x', $i * 7919) . ';padding:' . ($i % 7) . "px}\n";
    $specs .= '<p class="spec-' . $i . '">Detail ' . $i . '</p>';
}
$card = static fn(string $name): string => '<article><a href="/shop/' . strtolower($name) . '.html"><img src="https://example.com/' . strtolower($name) . '.jpg" alt="' . $name . '"><h3>' . $name . '</h3></a><p>From $100</p><button type="button">Add to Cart</button></article>';
$detail = static fn(string $name): string => '<main><div class="columns"><img src="https://example.com/item.jpg" alt=""><div class="details"><h1>' . $name . '</h1><p>From $100</p><button type="button" class="order-now">Add to Cart</button><a class="details-link" role="button" href="/index.html" style="display:inline-block;padding:9px;background:#222">More</a></div></div>' . $specs . '<div class="wc-block-cart has-tint is-wide"><p>Note</p></div></main>';
$document = static fn(string $main, string $sheet): string => '<html><head><title>Example</title><link rel="stylesheet" href="/' . $sheet . '"></head><body class="theme-dark"><header><p class="site-title">Example Org</p></header>' . $main . '<footer><p>Footer</p></footer></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'product.css' => $css,
    'product-phone.css' => $css,
    'second.css' => $css . '.second{margin:9px}',
    'home.css' => 'p{color:#111}',
    'index.html' => $document('<main><h1>Goods</h1><div style="display:grid;grid-template-columns:repeat(2,1fr)">' . $card('Alpha') . $card('Beta') . '</div></main>', 'home.css'),
    'shop/alpha.html' => str_replace('</head>', '<link rel="stylesheet" media="(max-width: 600px)" href="/product-phone.css"></head>', $document($detail('Alpha'), 'product.css')),
    'shop/beta.html' => $document($detail('Beta'), 'second.css'),
)))->toArray()['source_reports']['wordpress_site_plan'];
$writes = array_column($plan['writes'], null, 'target_path');
$pages = array_column($plan['pages'], null, 'source_path');
$assert(!empty($pages['shop/alpha.html']['whole_page_candidates']) && !empty($pages['shop/beta.html']['whole_page_candidates']), 'Fixture captures two product pages');

// The CSS a view loads after rendering $markup, in a fresh request.
$load = static function (?string $markup, int $queried, string $lent = 'shop/alpha.html', bool $singular = true) use ($writes, $pages): string {
    $GLOBALS['hooks'] = $GLOBALS['styles'] = array();
    $GLOBALS['queried'] = $queried;
    $GLOBALS['singular'] = $singular;
    $GLOBALS['identity'] = $pages[$lent]['reconciliation_identity'];
    $GLOBALS['printed'] = false;
    (static function (string $code): void { eval('?>' . $code); })($writes['functions.php']['payload']['data']);
    foreach ($GLOBALS['hooks']['render_block'] ?? array() as [$callback, $priority]) if (null !== $markup && PHP_INT_MAX === $priority) $callback($markup);
    $GLOBALS['printed'] = true;
    foreach ($GLOBALS['hooks']['wp_enqueue_scripts'] as [$callback]) $callback();
    return implode("\n", array_map(static fn(string $path): string => (string) ($writes[$path]['payload']['data'] ?? ''), $GLOBALS['styles']));
};

$cart = '<div class="entry-content"><form class="cart-form"><p>Your cart is empty.</p></form></div>';
$borrowed = $load($cart, CART);
$assert(!str_contains($borrowed, 'text-indent:8px'), 'A product the home page also lists belongs to those two pages, not to the cart');
$assert(!str_contains($borrowed, '.spec-'), 'A cart that borrows the product loads no rule for elements only the product page holds');
foreach (array('letter-spacing:1px' => 'the root', 'font-weight:700' => 'the shared header', 'margin-top:3px' => 'its text', '.wc-block-cart' => 'store blocks', '.has-tint' => 'block supports', '.is-wide' => 'block states') as $rule => $subject) {
    $assert(str_contains($borrowed, $rule), 'A cart keeps the rules for ' . $subject);
}
// A store block can draw a core button in the browser.
preg_match_all('/\.wp-[\w-]+/', $load($cart, PRODUCT), $core);
foreach (array_unique($core[0]) as $class) $assert(str_contains($borrowed, $class), 'A cart keeps the rules for core blocks', $class);
$assert(in_array('.wp-block-button', $core[0], true), 'Fixture ships rules for a core button');
$copies = array_filter(array_keys($writes), static fn(string $path): bool => 1 === preg_match('/^assets\/product.*\.route-[0-9a-f]{12}\.css$/D', $path) && !str_contains($writes[$path]['payload']['data'], '.spec-'));
$assert(1 === count($copies), 'Two links to the same rules share one lighter copy', array_values($copies));
foreach (array(
    'the product page' => $load($cart, PRODUCT),
    'a page holding product content' => $load($cart . '<p class="intro spec-7">Copied</p>', CART),
    'a view without a block template' => $load(null, CART),
    'an archive that renders the product\'s document' => $load($cart, CART, 'shop/alpha.html', false),
    'a page borrowing a document without copies' => $load($cart, CART, 'shop/beta.html'),
) as $view => $loaded) {
    $assert(str_contains($loaded, '.spec-7{') && str_contains($loaded, '.spec-219{') && str_contains($loaded, 'text-indent:8px'), $view . ' loads every rule');
}
echo "Borrowed route stylesheet copy passed\n";
