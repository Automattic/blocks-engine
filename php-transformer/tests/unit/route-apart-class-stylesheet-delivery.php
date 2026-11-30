<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Projection restates a rule for every pairing of an element's authored
// classes: `.tab.tab-active-N` styles the one tab another route's markup
// combines. The menu page carries `tab` and each `tab-active-N`, but never
// on one element, so its copy of the shared sheet leaves those arms out
// while it keeps the arms its elements do combine, and the page whose tab
// combines them keeps theirs (issue #6145, theme_css_weight).
$css = '.tab{display:inline-flex}.tab.tab-pill{border-radius:999px}.lead,.tab:where(.tab-active-0)>a{text-decoration:underline}.pill-only{color:red}';
for ($i = 0; $i < 60; ++$i) $css .= '.tab.tab-active-' . $i . '>:where(.wp-block-button__link){padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}';
$button = static fn(string $classes): string => '<!-- wp:button {"className":"' . $classes . '"} --><div class="wp-block-button ' . $classes . '"><a class="wp-block-button__link">x</a></div><!-- /wp:button -->';
$document = static fn(string $source, string $slug, string $markup): array => array(
    'source_path' => $source,
    'slug' => $slug,
    'post_type' => 'page',
    'route' => array('path' => '/' . $slug . '/'),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => '<!-- wp:paragraph {"className":"lead"} --><p class="lead">' . $slug . '</p><!-- /wp:paragraph -->' . $markup,
    'document_metadata' => array('root_attributes' => array()),
);
$menuTabs = $button('tab tab-pill');
$apartClasses = '';
for ($i = 0; $i < 60; ++$i) $apartClasses .= ' tab-active-' . $i;
// Every tab-active-N class sits on the menu page, apart from any `tab`.
$menuTabs .= '<!-- wp:group {"className":"pill-only' . $apartClasses . '"} --><div class="wp-block-group pill-only' . $apartClasses . '"></div><!-- /wp:group -->';
$documents = array(
    'menu/index.html' => $document('menu/index.html', 'menu', $menuTabs),
    'about/index.html' => $document('about/index.html', 'about', $button('tab tab-pill' . $apartClasses)),
);
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents)),
));
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, '', array(), '');
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$assert($css === $byTarget['assets/website/assets/app.css']['content'], 'The shared sheet stays whole for the frame fallback');
$target = $deliveries['menu/index.html'] ?? null;
$assert(is_string($target) && isset($byTarget[$target]), 'The menu page is delivered its own copy of the sheet');
$copy = (string) $byTarget[$target]['content'];
$assert(!str_contains($copy, '.tab.tab-active-'), 'The menu copy ships no arm requiring classes none of its elements combine: ' . substr($copy, 0, 300));
$assert(!str_contains($copy, 'tab-active-0)>a'), 'The menu copy drops the lone arm combining tab and tab-active-0');
foreach (array('.tab{', '.tab.tab-pill{', '.lead{text-decoration', '.pill-only{') as $kept) $assert(str_contains($copy, $kept), 'The menu copy keeps ' . $kept . ': ' . $copy);
$about = isset($deliveries['about/index.html']) ? (string) $byTarget[$deliveries['about/index.html']]['content'] : $css;
$assert(str_contains($about, '.tab.tab-active-59>:where(') && str_contains($about, '.tab:where(.tab-active-0)>a'), 'The page whose tab combines the classes keeps their arms');
echo "Route apart-class stylesheet delivery passed\n";
