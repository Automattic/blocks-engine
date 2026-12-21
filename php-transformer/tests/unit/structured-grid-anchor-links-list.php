<?php
declare(strict_types=1);

/**
 * A `links` list whose anchors lay out a `<span>` and a `<small>` as grid
 * columns is a list of structured rows, not a menu: core/navigation would fold
 * both columns into one label. Outside a navigation landmark it keeps its
 * source `<ul>`, anchors and children (#8231).
 *
 * Inside a `<nav>` the same list is a menu and stays core/navigation; Core
 * folds the children into one `wp-block-navigation-item__label` span, so the
 * label must leave layout (`display:contents`) to keep the children the
 * anchor's own grid items. A block anchor's label keeps its box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$list = '<ul class="links"><li><a href="mailto:hello@example.com"><span>Email</span><small>hello@example.com</small></a></li>'
    . '<li><a href="https://www.behance.net/"><span>Behance</span><small>behance.net</small></a></li></ul>';
$styles = static fn (string $anchorDisplay): string => '.links{list-style:none;padding:0;margin:0}.links a{display:' . $anchorDisplay . ';grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:center}.links small{font-size:14px}';

// Outside a navigation landmark: the source list and its span/small children survive.
$html = '<!DOCTYPE html><html><head><style>' . $styles('grid') . '</style></head><body>' . $list . '</body></html>';
$serialized = (string) ((new HtmlTransformer())->transform($html, array( 'source' => 'website/contact.html' ))->toArray()['serialized_blocks'] ?? '');
if ( str_contains($serialized, 'wp:navigation') ) {
    throw new RuntimeException('Structured grid anchors outside a nav must not lower to navigation labels: ' . $serialized);
}
if ( ! str_contains($serialized, '<!-- wp:list') || ! str_contains($serialized, '<ul class="wp-block-list links">') ) {
    throw new RuntimeException('The links list must keep its source <ul>: ' . $serialized);
}
foreach ( array(
    '<a href="mailto:hello@example.com"><span>Email</span><small>hello@example.com</small></a>',
    '<a href="https://www.behance.net/"><span>Behance</span><small>behance.net</small></a>',
) as $anchor ) {
    if ( ! str_contains($serialized, $anchor) ) {
        throw new RuntimeException('Anchor columns must stay the anchor\'s own span/small children: ' . $serialized);
    }
}

// Inside a navigation landmark: still core/navigation, label leaves layout for grid/flex anchors.
$compile = static function (string $anchorDisplay) use ($list, $styles): array {
    $html = '<!DOCTYPE html><html><head><link rel="stylesheet" href="s.css"></head><body><main><h2>Find me</h2>'
        . '<nav aria-label="Contact">' . $list . '</nav></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html, 's.css' => $styles($anchorDisplay) ) ))
        ->toWordPressSitePlanView()['wordpress_site_plan'];
    $css = '';
    foreach ( $plan['assets'] ?? array() as $asset ) {
        $css .= is_string($asset['content'] ?? null) ? $asset['content'] : '';
    }
    return array( (string) ($plan['pages'][0]['canonical_block_markup'] ?? ''), $css );
};

$labelContents = '/\.blocks-engine-navigation-anchor-[a-f0-9]+-\d+[^{}]*>\.wp-block-navigation-item__label\{display:contents\}/';

[ $markup, $grid ] = $compile('grid');
if ( ! str_contains($markup, 'wp:navigation') ) {
    throw new RuntimeException('A links list inside <nav> must stay core/navigation: ' . $markup);
}
if ( 1 !== preg_match($labelContents, $grid) ) {
    throw new RuntimeException('A grid anchor\'s navigation label must not become its only grid item: ' . $grid);
}

[ , $block ] = $compile('block');
if ( 1 === preg_match($labelContents, $block) ) {
    throw new RuntimeException('A block anchor\'s navigation label must keep its box: ' . $block);
}

echo "structured-grid-anchor-links-list: passed\n";
