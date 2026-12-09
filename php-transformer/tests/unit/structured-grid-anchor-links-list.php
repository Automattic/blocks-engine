<?php
declare(strict_types=1);

/**
 * A `links` list whose anchors lay out a `<span>` and a `<small>` as grid
 * columns lowers to core/navigation, and Core folds both children into one
 * `wp-block-navigation-item__label` span. The label must leave layout
 * (`display:contents`) so the children stay the anchor's own grid items and
 * keep their columns and gap (#8231).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $anchorDisplay): string {
    $css = '.links{list-style:none;padding:0;margin:0}.links a{display:' . $anchorDisplay . ';grid-template-columns:minmax(0,1fr) auto;gap:12px;align-items:center}.links small{font-size:14px}';
    $html = '<!DOCTYPE html><html><head><link rel="stylesheet" href="s.css"></head><body><main><h2>Find me</h2>'
        . '<ul class="links"><li><a href="mailto:hello@example.com"><span>Email</span><small>hello@example.com</small></a></li>'
        . '<li><a href="https://www.behance.net/"><span>Behance</span><small>behance.net</small></a></li></ul></main></body></html>';
    $plan = (new ArtifactCompiler())->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html, 's.css' => $css ) ))
        ->toWordPressSitePlanView()['wordpress_site_plan'];
    $css = '';
    foreach ( $plan['assets'] ?? array() as $asset ) {
        $css .= is_string($asset['content'] ?? null) ? $asset['content'] : '';
    }
    return $css;
};

$labelContents = '/\.blocks-engine-navigation-anchor-[a-f0-9]+-\d+[^{}]*>\.wp-block-navigation-item__label\{display:contents\}/';

$grid = $compile('grid');
if ( 1 !== preg_match($labelContents, $grid) ) {
    throw new RuntimeException('A grid anchor\'s navigation label must not become its only grid item: ' . $grid);
}

// A block anchor never laid its children out: Core's label stays a box.
$block = $compile('block');
if ( 1 === preg_match($labelContents, $block) ) {
    throw new RuntimeException('A block anchor\'s navigation label must keep its box: ' . $block);
}

echo "structured-grid-anchor-links-list: passed\n";
