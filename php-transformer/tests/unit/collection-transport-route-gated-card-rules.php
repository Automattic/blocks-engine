<?php
declare(strict_types=1);

// A source grid pads its cards with a child rule (`.gutter > [class*=col-]`).
// Once a product loop puts transport boxes between grid and card, that rule is
// replayed across them, also when route scoping gated the card compound to the
// routes that load the rule. The grid and card fragments matched here have no
// document root, so the gate must not decide whether the rule reaches the card.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ListingQueryPresentation;

$wrappers = ListingQueryPresentation::COLLECTION_WRAPPERS;
$declarations = array(array('type' => 'product_grids', 'payload' => array('entities' => array(array(
    'bindings' => array(array('search_block_markup' => '<div class="wp-block-group row gutter"><div class="wp-block-group col-4 card">One</div></div>')),
    'item_template' => array('block_markup' => '<div class="wp-block-group col-4 card">One</div>'),
    'collection_layout' => array('wrapper_classes' => $wrappers, 'wrapper_display' => 'contents'),
)))));
$transport = '>:where(.' . $wrappers['collection'] . ')>:where(.' . $wrappers['items'] . ')>:where(.' . $wrappers['item'] . ')>';
$body = '{padding-right:10px;padding-left:10px}';

$failures = array();
foreach (array(
    'ungated' => array('.gutter>', '[class*=col-]', true),
    'card gated to one route set' => array('.gutter>', '[class*=col-]:where(:root.be-rs-6499afc6 *)', true),
    'card gated away from a route set' => array('.gutter>', '[class*=col-]:where(:root:not(.be-rs-6499afc6) *)', true),
    'card gated to listed routes' => array('.gutter>', '[class*=col-]:where(:root:is(.be-r-1a2b3c4d,.be-r-5e6f7a8b) *)', true),
    'gated rule for another child' => array('.gutter>', '.aside:where(:root.be-rs-6499afc6 *)', false),
    'gated rule of another grid' => array('.masonry>', '[class*=col-]:where(:root.be-rs-6499afc6 *)', false),
) as $case => [$parent, $child, $replayed]) {
    $source = $parent . $child . $body;
    $assets = ListingQueryPresentation::project(array(array('kind' => 'css', 'content' => $source)), array(), $declarations);
    $css = $assets[0]['content'];
    // The alias keeps the gate: it applies on the routes the source rule did.
    $alias = substr($parent, 0, -1) . $transport . $child;
    $ok = str_starts_with($css, $source) && $replayed === str_contains($css, $alias) && ($replayed || $css === $source);
    if (!$ok) $failures[] = $case . ': ' . $css;
    echo $case . ': ' . ($ok ? 'ok' : 'FAIL') . "\n";
}
foreach ($failures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . "\n");
exit(array() === $failures ? 0 : 1);
