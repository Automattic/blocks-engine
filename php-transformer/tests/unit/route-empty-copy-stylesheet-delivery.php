<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\RouteStylesheetDeliveries;

$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

// Posts render a footer variant only the single template references; pages
// render the page template's footer. A shared sheet holding only the post
// footer's rules is listed on every route. A page's copy of it keeps nothing,
// so the page does not load the sheet at all, rather than falling back to the
// whole sheet; posts keep it (theme_css_weight, see #6145).
$css = '.byline-band{display:flex}.byline-band-cta{color:#0f3d2e}';
for ($i = 0; $i < 120; ++$i) $css .= '.byline-band-cta-' . $i . '{padding:' . $i . 'px;border:1px solid #c9a24d;letter-spacing:' . ($i / 100) . 'px}';
$document = static fn(string $source, string $type, string $slug): array => array(
    'source_path' => $source,
    'slug' => $slug,
    'post_type' => $type,
    'entrypoint' => false,
    'route' => array('path' => '/' . $slug . '/'),
    'reconciliation_identity' => $type . ':' . $source,
    'canonical_block_markup' => '<!-- wp:paragraph {"className":"lead"} --><p class="lead">' . $slug . '</p><!-- /wp:paragraph -->',
    'document_metadata' => array('root_attributes' => array()),
);
$documents = array(
    'about/index.html' => $document('about/index.html', 'page', 'about'),
    'work/index.html' => $document('work/index.html', 'page', 'work'),
    'post/first/index.html' => $document('post/first/index.html', 'post', 'first'),
    'post/second/index.html' => $document('post/second/index.html', 'post', 'second'),
);
$variantClasses = 'byline-band byline-band-cta be-m-3a1ad7a9b6';
for ($i = 0; $i < 120; ++$i) $variantClasses .= ' byline-band-cta-' . $i;
$parts = array(
    array('slug' => 'footer', 'canonical_block_markup' => '<!-- wp:group {"className":"site-footer"} --><div class="wp-block-group site-footer"></div><!-- /wp:group -->'),
    array('slug' => 'footer-post', 'canonical_block_markup' => '<!-- wp:group {"className":"' . $variantClasses . '"} --><div class="wp-block-group ' . $variantClasses . '"></div><!-- /wp:group -->'),
);
$template = static fn(string $slug, string $footer): array => array('slug' => $slug, 'canonical_block_markup' => '<!-- wp:post-content /--><!-- wp:template-part {"slug":"' . $footer . '","area":"footer"} /-->');
$templates = array($template('index', 'footer'), $template('page', 'footer'), $template('single', 'footer-post'));

$split = RouteStylesheetDeliveries::templatePartMarkups($parts, $templates, $documents, '');
$assert(str_contains($split['documents']['post/first/index.html'] ?? '', 'byline-band-cta') && !str_contains($split['documents']['about/index.html'] ?? '', 'byline-band'), 'Posts own the footer variant, pages the footer');

$assets = array(array(
    'kind' => 'css',
    'source_path' => 'assets/chrome.css',
    'target_path' => 'assets/css/chrome.css',
    'path' => 'assets/css/chrome.css',
    'content' => $css,
    'stylesheet_instances' => array_map(static fn(string $source): array => array('source_path' => $source, 'order' => 0, 'media' => ''), array_keys($documents)),
));
$shared = implode("\n", array_merge($split['shared'], array_column($templates, 'canonical_block_markup')));
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), '', $split['documents']);
$byTarget = array_column($specialized, null, 'target_path');
$sheet = $byTarget['assets/css/chrome.css'];
$assert($css === $sheet['content'], 'The shared sheet stays whole');
$loaded = array_column($sheet['stylesheet_instances'], 'source_path');
foreach (array('about/index.html', 'work/index.html') as $source) {
    $assert(!in_array($source, $loaded, true), $source . ': a page whose copy keeps nothing no longer loads the sheet');
    $assert(!isset($sheet[RouteStylesheetDeliveries::FIELD][$source]), $source . ': no copy is delivered in its place');
}
foreach (array('post/first/index.html', 'post/second/index.html') as $source) {
    $assert(in_array($source, $loaded, true), $source . ': a post still loads the sheet');
    $assert(str_contains($byTarget[$sheet[RouteStylesheetDeliveries::FIELD][$source] ?? 'assets/css/chrome.css']['content'], '.byline-band-cta-119{'), $source . ': the post keeps the footer variant rules');
}

// Trunk also proves absence of compiled selectors carried on another route.
// Dropping an empty delivery needs no copy, even below the savings threshold.
$compiledAssets = $assets;
$compiledAssets[0]['content'] = '.be-m-3a1ad7a9b6{display:flex}';
$compiled = RouteStylesheetDeliveries::specialize($compiledAssets, $documents, $shared, array(), '', $split['documents']);
$assert(1 === count($compiled) && $compiledAssets[0]['content'] === $compiled[0]['content'], 'A compiled-only sheet stays whole for routes that load it, without copies');
$assert(array('post/first/index.html', 'post/second/index.html') === array_column($compiled[0]['stylesheet_instances'], 'source_path'), 'A compiled-only sheet drops its empty page deliveries');

// When no route keeps anything, the sheet keeps its instances: dropping all of
// them would turn it into a resource every view loads.
$documents = array_intersect_key($documents, array_flip(array('about/index.html', 'work/index.html')));
$assets[0]['stylesheet_instances'] = array_slice($assets[0]['stylesheet_instances'], 0, 2);
$specialized = RouteStylesheetDeliveries::specialize($assets, $documents, $shared, array(), '', array());
$assert(2 === count(array_column($specialized, null, 'target_path')['assets/css/chrome.css']['stylesheet_instances']), 'A sheet no route keeps anything of keeps its instances');
echo "Route empty-copy stylesheet delivery passed\n";
