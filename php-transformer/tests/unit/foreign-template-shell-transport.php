<?php
declare(strict_types=1);

/**
 * A template the theme did not write (a plugin's block template, such as
 * WooCommerce's shop, product and cart templates, or one created in the Site
 * Editor) references the theme's header as `{"slug":"header"}`, without the
 * shell transport. Core then wraps the part in its own `<header>` box, and an
 * authored element rule such as `header{display:flex;justify-content:space-between}`
 * lays out the part's children (an announcement bar and the source header) as
 * one row. Every reference to a theme part must render the way the theme's
 * own templates render it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$fail = static function (string $message): never { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); };
$style = '<style>body{margin:0}.notice{background:#5a3020;color:#fff;text-align:center;padding:8px}'
    . 'header{display:flex;align-items:center;justify-content:space-between;padding:20px 5%;background:#fbf7f1}'
    . 'nav{display:flex;gap:2vw}.hero{padding:80px 5%}</style>';
$page = static fn(string $title): string => '<html><head><title>' . $title . '</title>' . $style . '</head><body>'
    . '<div class="notice" id="notice">Free shipping on orders over $50</div>'
    . '<header><a class="logo" href="index.html">Kiln Lane</a><nav><a href="index.html">Shop</a><a href="about.html">About</a></nav><a class="bag" href="/cart/">Bag</a></header>'
    . '<main><section class="hero"><h1>' . $title . '</h1><p>Small-batch pottery.</p></section></main>'
    . '<footer><p>Kiln Lane pottery</p></footer></body></html>';
$plan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'class_namespace' => 'kiln-lane', 'files' => array(
    'index.html' => $page('Home'),
    'about.html' => $page('About'),
    // No template references this part, and its wrapper is its only `<header>`.
    'parts/header-sale.html' => '<header><p>Sale ends Sunday</p></header>',
    // The theme's reference is this part's only `<aside>`.
    'parts/sidebar.html' => '<aside><p>Open Tuesday to Saturday</p></aside>',
)))->toWordPressSitePlanView()['wordpress_site_plan'];

$writes = array_column($plan['writes'], 'payload', 'target_path');
$page_template = (string) ($writes['templates/page.html']['data'] ?? '');
// The wrapper each part takes in the theme's own template.
$transport = array();
preg_match_all('/<!-- wp:template-part (\{.*?\}) \/-->/', $page_template, $references);
foreach ($references[1] as $json) {
    $reference = json_decode($json, true);
    $transport[$reference['slug']] = array('tagName' => $reference['tagName'] ?? null, 'className' => $reference['className'] ?? null);
}
foreach (array('header' => 'div', 'footer' => 'div', 'sidebar' => 'aside') as $slug => $tag) if ($tag !== ($transport[$slug]['tagName'] ?? null) || !is_string($transport[$slug]['className'])) $fail("the page template should reference the {$slug} part through a {$tag} transport: " . $page_template);

$GLOBALS['filters'] = array();
function add_filter($hook, $callback, ...$args): void { $GLOBALS['filters'][$hook][] = $callback; }
function add_action(...$args): void {}
function remove_action(...$args): void {}
function get_stylesheet(): string { return 'kiln-lane'; }
eval(preg_replace('/^<\?php\s*/', '', (string) ($writes['functions.php']['data'] ?? '')));
$render = static function (array $attrs, string $name = 'core/template-part'): array {
    $block = array('blockName' => $name, 'attrs' => $attrs, 'innerBlocks' => array(), 'innerHTML' => '', 'innerContent' => array());
    foreach ($GLOBALS['filters']['render_block_data'] ?? array() as $callback) $block = $callback($block);
    return $block['attrs'];
};
// WooCommerce's templates reference the header both ways; WordPress adds the
// active theme to a reference that names none.
foreach (array(
    array(array('slug' => 'header', 'theme' => 'kiln-lane'), array('slug' => 'header', 'theme' => 'kiln-lane') + $transport['header']),
    array(array('slug' => 'header', 'tagName' => 'header'), array('slug' => 'header') + $transport['header']),
    array(array('slug' => 'footer', 'theme' => 'kiln-lane'), array('slug' => 'footer', 'theme' => 'kiln-lane') + $transport['footer']),
    array(array('slug' => 'sidebar'), array('slug' => 'sidebar', 'tagName' => 'aside') + $transport['sidebar']),
    array(array('slug' => 'header', 'className' => ' '), array('slug' => 'header') + $transport['header']),
) as [$foreign, $want]) {
    $attrs = $render($foreign);
    if ($want != $attrs) $fail('a foreign reference to the theme part renders like the theme template: got ' . json_encode($attrs) . ', want ' . json_encode($want));
}

// An author's class styles the wrapper, so the wrapper keeps its box. It is
// still a `div`: an authored `header` rule must not lay it out.
foreach (array(array('slug' => 'header', 'className' => 'my-header'), array('slug' => 'header', 'tagName' => 'header', 'className' => 'my-header')) as $classed) {
    $attrs = $render($classed);
    if (array('slug' => 'header', 'className' => 'my-header', 'tagName' => 'div') != $attrs) $fail('an authored class keeps the box it styles, on a div: ' . json_encode($attrs));
}

// The theme's own references (also with an HTML element picked in the Site
// Editor), parts no theme template references, other themes' parts, parts the
// theme does not ship and other blocks are left as they are.
foreach (array(
    array(array('slug' => 'header') + $transport['header'], 'core/template-part'),
    array(array('slug' => 'header', 'tagName' => 'section') + $transport['header'], 'core/template-part'),
    array(array('slug' => 'header-sale'), 'core/template-part'),
    array(array('slug' => 'header', 'theme' => 'woocommerce/woocommerce'), 'core/template-part'),
    array(array('slug' => 'checkout-header', 'tagName' => 'header'), 'core/template-part'),
    array(array('slug' => 'header'), 'core/group'),
) as [$attrs, $name]) {
    if ($attrs !== $render($attrs, $name)) $fail("{$name} " . json_encode($attrs) . ' must render unchanged');
}

echo "foreign-template-shell-transport: passed\n";
