<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Projection restates one source rule once per route group, gating each
// variant on the route root (`:root:not(.be-r-…)`, `:root:is(.be-r-…)`).
// A route's copy writes its decided gates out, which leaves several variants
// spelling the same arm (or a zero-weight restriction of a plain arm a later
// variant ships) with the same declarations. Only the last copy can decide a
// value, so the earlier ones are dead weight on every route
// (issue #6145, theme_css_weight).
$body = '{font-size:var(--wp--preset--font-size--small,.75rem);line-height:1rem}';
$css = ':where(:root:not(.be-r-aaaa1111)) .text-xs:not(:where(.blocks-engine-role-control)),:where(:root:not(.be-r-aaaa1111)) .inline-flex:where(.blocks-engine-role-control)>:where(.wp-block-button__link)' . $body
    . '.text-xs' . $body
    . ':where(:root:not(.be-r-aaaa1111)) .text-xs:not(:where(.blocks-engine-role-control,.ml-auto)),.inline-flex:where(.blocks-engine-role-control)>:where(.wp-block-button__link),:where(:root:is(.be-r-aaaa1111)) .text-xs:not(:where(.blocks-engine-role-control))' . $body
    . 'button.menu-toggle{margin:0}button.menu-toggle,input,h1{margin:0}';
// Rules the other route alone matches give each route its own copy.
for ($i = 0; $i < 100; ++$i) $css .= ':where(:root:is(.be-r-aaaa1111)) .tone-' . $i . '{padding:' . $i . 'px;letter-spacing:' . ($i / 100) . 'px}';
$document = static fn(string $source, string $path, string $root): array => array(
    'source_path' => $source,
    'post_type' => 'page',
    'route' => array('path' => $path),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => '<!-- wp:paragraph {"className":"text-xs"} --><p class="text-xs">Text</p><!-- /wp:paragraph -->',
    'document_metadata' => array('root_attributes' => array('class' => $root)),
);
$documents = array(
    'index.html' => $document('index.html', '/', 'be-r-aaaa1111'),
    'contact/index.html' => $document('contact/index.html', '/contact/', 'be-r-bbbb2222'),
);
$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array(array('source_path' => 'index.html'), array('source_path' => 'contact/index.html')),
));
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents);
$byTarget = array_column($specialized, null, 'target_path');
$target = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD]['contact/index.html'] ?? null;
$assert(is_string($target) && isset($byTarget[$target]), 'The ungated route is delivered its own copy of the sheet');
$copy = (string) $byTarget[$target]['content'];

$arms = array();
(new CssStylesheetTransformer())->visitStyleRules($copy, static function (string $selector, string $declarations) use (&$arms): void {
    foreach (CssStylesheetTransformer::splitSelectorList($selector) ?? array() as $arm) $arms[] = trim($arm) . '{' . trim($declarations) . '}';
});
$repeated = array_keys(array_filter(array_count_values($arms), static fn(int $count): bool => $count > 1));
$assert(array() === $repeated, 'The route copy ships each arm and declaration block once: ' . implode(' | ', $repeated));
$assert(!str_contains($copy, '.text-xs:not(:where(.blocks-engine-role-control)),'), 'An arm a later rule relaxes with the same declarations is not shipped: ' . $copy);
$assert(1 === substr_count($copy, 'button.menu-toggle'), 'A later rule restating an arm with the same declarations ships it alone: ' . $copy);
// Arms no later rule restates stay, in their cascade position.
foreach (array('.text-xs' . $body, '.text-xs:not(:where(.blocks-engine-role-control,.ml-auto))', 'button.menu-toggle,input,h1{margin:0}') as $kept) {
    $assert(str_contains($copy, $kept), 'The route copy keeps ' . $kept . ': ' . $copy);
}
echo "Route restated-arm stylesheet delivery passed\n";
