<?php
declare(strict_types=1);

/**
 * A view no captured document owns (a cart, an account page, a page made after
 * the import) loads the shared sheet without the rules only the captured
 * documents' elements match, unless it renders one of their classes. The
 * emitted functions.php runs here against stubbed WordPress queries.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$hooks = $styles = array();
$front = $printed = false;
function add_filter(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { $GLOBALS['hooks'][$hook][] = array($callback, $priority); }
function add_action(string $hook, mixed $callback, int $priority = 10, int $arguments = 1): void { add_filter($hook, $callback, $priority); }
function remove_action(string $hook, string $callback, int $priority = 10): void {}
function apply_filters(string $hook, mixed $value): mixed { return $value; }
function did_action(string $hook): int { return (int) $GLOBALS['printed']; }
function is_singular(?string $type = null): bool { return 'post' !== $type; }
function is_front_page(): bool { return $GLOBALS['front']; }
function get_queried_object_id(): int { return 7; }
function get_post_type(int $id): string { return 'page'; }
function get_post_meta(int $id, string $key, bool $single): string { return ''; }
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

$css = 'body.theme-dark{letter-spacing:1px}.site-title{font-weight:700}p{margin-top:3px}.wc-block-cart{padding:4px}';
// Rules any view can use make the copy larger than what one view saves by it.
for ($i = 0; $i < 80; ++$i) $css .= '@media (min-width:' . (300 + $i) . 'px){p{padding-left:' . ($i % 40) . 'px;border-left:' . ($i % 9 + 1) . 'px solid #' . sprintf('%06x', $i * 31) . "}}\n";
$cards = '';
for ($i = 0; $i < 90; ++$i) {
    $css .= '.feature-' . $i . '{margin-top:' . ($i + 1) . 'px;border-top:2px dotted #' . sprintf('%06x', $i * 7919) . ';padding:' . ($i % 7) . "px}\n";
    $cards .= '<p class="feature-' . $i . '">Feature ' . $i . '</p>';
}
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'site.css' => $css,
    'index.html' => '<html><head><title>Example</title><link rel="stylesheet" href="/site.css"></head><body class="theme-dark"><header><p class="site-title">Example Org</p></header><main>' . $cards . '<div class="wc-block-cart"><p>Cart</p></div></main><footer><p>Footer</p></footer></body></html>',
)))->toArray()['source_reports']['wordpress_site_plan'];
$writes = array_column($plan['writes'], null, 'target_path');

// The CSS a view loads after rendering $markup, in a fresh request.
$load = static function (?string $markup, bool $onFront = false) use ($writes): string {
    $GLOBALS['hooks'] = $GLOBALS['styles'] = array();
    $GLOBALS['front'] = $onFront;
    $GLOBALS['printed'] = false;
    (static function (string $code): void { eval('?>' . $code); })($writes['functions.php']['payload']['data']);
    // The filters of other features read block data this markup does not carry.
    foreach ($GLOBALS['hooks']['render_block'] ?? array() as [$callback, $priority]) if (null !== $markup && PHP_INT_MAX === $priority) $callback($markup);
    $GLOBALS['printed'] = true;
    foreach ($GLOBALS['hooks']['wp_enqueue_scripts'] as [$callback]) $callback();
    return implode("\n", array_map(static fn(string $path): string => (string) ($writes[$path]['payload']['data'] ?? ''), $GLOBALS['styles']));
};

$cart = '<div class="entry-content"><form class="cart-form"><p>Your cart is empty.</p></form></div>';
$store = $load($cart);
$assert(!str_contains($store, '.feature-'), 'A cart page loads no rule for elements only the front page holds');
foreach (array('letter-spacing:1px' => 'the root', 'font-weight:700' => 'the shared header', 'margin-top:3px' => 'its text', '.wc-block-cart' => 'blocks drawn in the browser') as $rule => $subject) {
    $assert(str_contains($store, $rule), 'A cart page keeps the rules for ' . $subject);
}
foreach (array('the front page' => $load($cart, true), 'a page holding copied content' => $load($cart . '<p class="intro feature-7">Copied</p>'), 'a view without a block template' => $load(null)) as $view => $loaded) {
    $assert(str_contains($loaded, '.feature-7') && str_contains($loaded, '.feature-89'), $view . ' loads every rule');
}
$sheets = array_column(array_filter($plan['assets'], static fn(array $asset): bool => 'css' === $asset['kind']), 'content', 'target_path');
foreach ($plan['assets'] as $asset) if (isset($asset['stylesheet_deliveries'][''])) [$whole, $copy] = array(strlen($asset['content']), strlen($sheets[$asset['stylesheet_deliveries']['']]));
$assert(isset($copy) && $whole - $copy < $copy, 'Fixture writes a copy larger than one view saves by it', array($whole ?? null, $copy ?? null));
echo "Unowned view stylesheet copy passed\n";
