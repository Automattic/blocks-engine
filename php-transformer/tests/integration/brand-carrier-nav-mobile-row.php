<?php
declare(strict_types=1);

// Run with WP-CLI eval 'require "/path/to/brand-carrier-nav-mobile-row.php";'
// in a disposable site. BE_ARTIFACT_PATH is an existing writable evidence
// directory; rendered.html there is the page as WordPress styles it (block
// library, base layout styles, layout support CSS and the transformer's CSS),
// for a browser to measure at 390px (Automattic/blocks-engine#7859,
// Automattic/blocks-engine#7880).
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$source = '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
    . 'body{margin:0;font-family:sans-serif}'
    . 'nav{position:sticky;top:0;background:#4a2e10;display:flex;align-items:center;justify-content:space-between;padding:10px 28px}'
    . '.nav-logo{display:flex;align-items:center;gap:10px;font-size:1.35rem;color:#e8c86b;text-decoration:none}'
    . '.nav-logo img{width:46px;height:46px;object-fit:contain}'
    . '.nav-links{display:flex;gap:20px;list-style:none;margin:0;padding:0}'
    . '.nav-links a{color:#f5e9b8;text-decoration:none;font-weight:700;font-size:.9rem;padding:5px 13px}'
    . '@media(max-width:700px){nav{padding:8px 14px}.nav-links{gap:8px}.nav-links a{padding:4px 8px;font-size:.8rem}}'
    . '</style></head><body>'
    . '<nav><a class="nav-logo" href="#"><img src="logo.png" alt="Mascot" width="52" height="52"> Now Deals PA</a>'
    . '<ul class="nav-links"><li><a href="#c">Categories</a></li><li><a href="#a">About Us</a></li><li><a href="#s">See Inventory</a></li></ul></nav>'
    . '<main><h1>Title</h1></main></body></html>';

$result = (new HtmlTransformer())->transform($source)->toArray();
$rendered = do_blocks($result['serialized_blocks']);
$supports = wp_style_engine_get_stylesheet_from_context('block-supports');
$css = file_get_contents(ABSPATH . WPINC . '/css/dist/block-library/style.css')
    . wp_get_global_stylesheet();
foreach ($result['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? '') && 'editor' !== ($asset['stylesheet_target'] ?? '')) {
        $css .= "\n" . $asset['content'];
    }
}
// Core prints block-support CSS after the theme's stylesheets; keep that order.
$css .= "\n" . $supports;

$failures = array();
if (1 !== preg_match('/<nav class="([^"]*blocks-engine-brand-navigation-carrier[^"]*)"/', $rendered, $carrier)
    || 1 !== preg_match('/(wp-container-core-group-is-layout-[a-f0-9]+)/', $carrier[1], $container)
    || ! str_contains($supports, '.' . $container[1] . '{flex-wrap:nowrap;')
) {
    $failures[] = 'the carrier container renders core flex-wrap:nowrap';
}
// The menu's items lay out in the navigation block itself (its list is
// display:contents), so its container must not keep core's flex-wrap:wrap
// either, or "See Inventory" drops under "Categories" (#7880).
if (1 !== preg_match('/<nav class="((?=[^"]*\bwp-block-navigation\s)(?=[^"]*\bnav-links\s)[^"]*)"/', $rendered, $navigation)
    || 1 !== preg_match('/(wp-container-core-navigation-is-layout-[a-f0-9]+)/', $navigation[1], $navigationContainer)
    || ! str_contains($supports, '.' . $navigationContainer[1] . '{flex-wrap:nowrap;')
) {
    $failures[] = 'the navigation container renders core flex-wrap:nowrap';
}
if (1 !== preg_match('/@media\(max-width:700px\)\{\.wp-block-navigation\.(blocks-engine-navigation-instance-[a-f0-9]{12}-\d+)\{gap:8px\}/', $css, $gap)
    || ! str_contains($rendered, $gap[1])
) {
    $failures[] = 'the breakpoint gap addresses the rendered navigation with two classes';
}

$output = getenv('BE_ARTIFACT_PATH');
if (is_string($output) && is_dir($output)) {
    file_put_contents($output . '/rendered.html', '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>' . $css . '</style></head><body><div class="wp-site-blocks">' . $rendered . '</div></body></html>');
    file_put_contents($output . '/source.html', $source);
}
echo wp_json_encode(array('wordpress' => get_bloginfo('version'), 'failures' => $failures)) . "\n";
if (array() !== $failures) {
    throw new RuntimeException(implode('; ', $failures));
}
