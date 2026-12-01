<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Projection restates a source button rule on each control's link, guarded
// so the block's own value wins (`:not(.has-background)`,
// `:not([style*="padding"])`). On the menu page every such link carries its
// own background and padding, so those arms match nothing there: its copy
// of the shared sheet leaves them out. The page whose links carry no own
// value keeps them (issue #6145, theme_css_weight).
$css = '.cta{display:inline-flex}';
for ($i = 0; $i < 40; ++$i) {
    $css .= '.cta.cta-' . $i . '>:where(.wp-block-button__link):not(.has-background):not([style*="background"]){background-color:#0f3d2e;--shade-' . $i . ':1}';
    $css .= '.cta.cta-' . $i . '>:where(.wp-block-button__link):hover:not([style*="padding"]){padding:12px 18px;--pad-' . $i . ':1}';
}
// A link without its own colour keeps the colour arm on the menu page too.
$css .= '.cta.cta-0>:where(.wp-block-button__link):not(.has-text-color){color:#f6efe0}';
$button = static fn(string $classes, string $link): string => '<!-- wp:button {"className":"' . $classes . '"} --><div class="wp-block-button ' . $classes . '">' . $link . '</div><!-- /wp:button -->';
$document = static fn(string $source, string $slug, string $markup): array => array(
    'source_path' => $source,
    'slug' => $slug,
    'post_type' => 'page',
    'route' => array('path' => '/' . $slug . '/'),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => '<!-- wp:buttons --><div class="wp-block-buttons">' . $markup . '</div><!-- /wp:buttons -->',
    'document_metadata' => array('root_attributes' => array()),
);
$menu = $about = '';
for ($i = 0; $i < 40; ++$i) {
    $menu .= $button('cta cta-' . $i, '<a class="wp-block-button__link has-background wp-element-button" style="background-color:#fff;padding-top:0">x</a>');
    $about .= $button('cta cta-' . $i, '<a class="wp-block-button__link wp-element-button">x</a>');
}
$documents = array(
    'menu/index.html' => $document('menu/index.html', 'menu', $menu),
    'about/index.html' => $document('about/index.html', 'about', $about),
);
// A second sheet delivered to the same documents is decided against the
// same markup: each route's copy of it leaves out what its links exclude.
$hover = '.cta{cursor:pointer}';
for ($i = 0; $i < 40; ++$i) $hover .= '.cta.cta-' . $i . '>:where(.wp-block-button__link):focus:not(.has-background){outline-color:#0f3d2e;--focus-' . $i . ':1}';
$sheet = static fn(string $name, string $content): array => array(
    'kind' => 'css',
    'source_path' => 'assets/' . $name,
    'target_path' => 'assets/website/assets/' . $name,
    'path' => 'assets/website/assets/' . $name,
    'content' => $content,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents)),
);
$assets = array($sheet('app.css', $css), $sheet('focus.css', $hover));
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, '', array(), '');
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$assert($css === $byTarget['assets/website/assets/app.css']['content'], 'The shared sheet stays whole for the frame fallback');
$target = $deliveries['menu/index.html'] ?? null;
$assert(is_string($target) && isset($byTarget[$target]), 'The menu page is delivered its own copy of the sheet');
$copy = (string) $byTarget[$target]['content'];
$assert(!str_contains($copy, ':not(.has-background)') && !str_contains($copy, ':not([style*="padding"])'), 'The menu copy ships no arm its links\' own values exclude: ' . substr($copy, 0, 300));
foreach (array('.cta{display:inline-flex}', ':not(.has-text-color){color:#f6efe0}') as $kept) $assert(str_contains($copy, $kept), 'The menu copy keeps ' . $kept . ': ' . $copy);
$about = isset($deliveries['about/index.html']) ? (string) $byTarget[$deliveries['about/index.html']]['content'] : $css;
$assert(str_contains($about, '.cta.cta-39>:where(.wp-block-button__link):not(.has-background)') && str_contains($about, '.cta.cta-39>:where(.wp-block-button__link):hover:not([style*="padding"])'), 'The page whose links carry no own value keeps the guarded arms');
$focus = $byTarget['assets/website/assets/focus.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$assert(isset($focus['menu/index.html'], $byTarget[$focus['menu/index.html']]) && '.cta{cursor:pointer}' === $byTarget[$focus['menu/index.html']]['content'], 'The menu copy of a second sheet ships no arm its links exclude either');
$assert(!isset($focus['about/index.html']), 'The page whose links carry no own value keeps the whole second sheet');
echo "Route excluded-guard stylesheet delivery passed\n";
