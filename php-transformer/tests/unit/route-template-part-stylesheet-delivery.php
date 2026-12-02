<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// The front page renders a header variant its own template references; every
// other page renders the page template's header. The variant's classes are
// not something every route renders, so the other pages' copies of a shared
// sheet leave the variant's arms out, while the front page keeps them and
// every page keeps the arms of the header and footer all templates render
// (issue #6145, theme_css_weight).
$css = '.lead{font-size:20px}.site-header{display:flex}.site-footer{padding:2rem}.variant-cta{color:#0f3d2e}.lead,.variant-cta:hover{text-decoration:underline}';
for ($i = 0; $i < 120; ++$i) $css .= '.variant-cta-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}';
$document = static fn(string $source, string $slug, string $path, bool $entry): array => array(
    'source_path' => $source,
    'slug' => $slug,
    'post_type' => 'page',
    'entrypoint' => $entry,
    'route' => array('path' => $path),
    'reconciliation_identity' => 'page:' . $source,
    'canonical_block_markup' => '<!-- wp:paragraph {"className":"lead"} --><p class="lead">' . $slug . '</p><!-- /wp:paragraph -->',
    'document_metadata' => array('root_attributes' => array()),
);
$documents = array(
    'index.html' => $document('index.html', 'home', '/', true),
    'menu/index.html' => $document('menu/index.html', 'menu', '/menu/', false),
    'contact/index.html' => $document('contact/index.html', 'contact', '/contact/', false),
);
$variantClasses = 'site-header variant-cta';
for ($i = 0; $i < 120; ++$i) $variantClasses .= ' variant-cta-' . $i;
$parts = array(
    array('slug' => 'header', 'canonical_block_markup' => '<!-- wp:group {"className":"site-header"} --><div class="wp-block-group site-header"></div><!-- /wp:group -->'),
    array('slug' => 'header-variant', 'canonical_block_markup' => '<!-- wp:group {"className":"' . $variantClasses . '"} --><div class="wp-block-group ' . $variantClasses . '"></div><!-- /wp:group -->'),
    array('slug' => 'footer', 'canonical_block_markup' => '<!-- wp:group {"className":"site-footer"} --><div class="wp-block-group site-footer"></div><!-- /wp:group -->'),
);
$template = static fn(string $slug, string $header): array => array('slug' => $slug, 'canonical_block_markup' => '<!-- wp:template-part {"slug":"' . $header . '","area":"header"} /--><!-- wp:post-content /--><!-- wp:template-part {"slug":"footer","area":"footer"} /-->');
$templates = array($template('front-page', 'header-variant'), $template('index', 'header-variant'), $template('page', 'header'));

$split = RouteStylesheetDeliveries::templatePartMarkups($parts, $templates, $documents, '');
$assert(1 === count($split['shared']) && str_contains($split['shared'][0], 'site-footer'), 'Only the footer every document renders stays shared');
$assert(str_contains($split['documents']['index.html'] ?? '', 'variant-cta') && !str_contains($split['documents']['menu/index.html'] ?? 'variant-cta', 'variant-cta'), 'The front page owns the header variant, the other pages the header');

$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/app.css',
    'target_path' => 'assets/website/assets/app.css',
    'path' => 'assets/website/assets/app.css',
    'content' => $css,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source), array_keys($documents)),
));
$shared = implode("\n", array_merge($split['shared'], array_column($templates, 'canonical_block_markup')));
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), '', $split['documents']);
$byTarget = array_column($specialized, null, 'target_path');
$deliveries = $byTarget['assets/website/assets/app.css'][RouteStylesheetDeliveries::FIELD] ?? array();
$assert($css === $byTarget['assets/website/assets/app.css']['content'], 'The shared sheet stays whole for the frame fallback');
foreach (array('menu/index.html', 'contact/index.html') as $source) {
    $target = $deliveries[$source] ?? null;
    $assert(is_string($target) && isset($byTarget[$target]), $source . ': the route is delivered its own copy of the sheet');
    $copy = (string) $byTarget[$target]['content'];
    $assert(!str_contains($copy, 'variant-cta'), $source . ': the copy ships no rule for the header variant its template never renders: ' . substr($copy, 0, 200));
    foreach (array('.lead{', '.site-header{', '.site-footer{', '.lead{text-decoration') as $kept) $assert(str_contains($copy, $kept), $source . ': the copy keeps ' . $kept);
}
$front = isset($deliveries['index.html']) ? (string) $byTarget[$deliveries['index.html']]['content'] : $css;
$assert(str_contains($front, '.variant-cta-119{') && str_contains($front, '.variant-cta:hover'), 'The front page keeps the header variant its template renders');
echo "Route template-part stylesheet delivery passed\n";
