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
    // A capture with a phone and a desktop document gates every rule to its
    // document; the gate and the source ancestors sit outside the fragment.
    'rule gated to one device' => array(':where([data-be-d="desktop"]) .gutter>', '.card', true),
    'rule gated to listed devices' => array(':where([data-be-d="desktop"],[data-be-d="tablet"]) .gutter>', '.card', true),
    'device gate on an ancestor compound' => array(':where([data-be-d="desktop"]).compact .shop .gutter>', '.card', true),
    'rule below a source ancestor' => array('.shop .gutter>', '.card', true),
    'device-gated rule with a zeroed tag subject' => array(':where([data-be-d="desktop"]) .gutter>', ':where(.card):not(x-t0)', true),
    'device-gated rule for another child' => array(':where([data-be-d="desktop"]) .gutter>', '.aside', false),
    'device-gated rule of another grid' => array(':where([data-be-d="desktop"]) .masonry>', '.card', false),
    'ancestor named like the grid' => array('.gutter .masonry>', '.card', false),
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
// A gate before a wholly zeroed rule stays in front of the zeroed alias.
$zeroed = ':where([data-be-d="desktop"]) :where(.gutter>.card)' . $body;
$css = ListingQueryPresentation::project(array(array('kind' => 'css', 'content' => $zeroed)), array(), $declarations)[0]['content'];
$ok = str_contains($css, ':where([data-be-d="desktop"]) :where(.gutter' . $transport . '.card)');
if (!$ok) $failures[] = 'device-gated zeroed rule: ' . $css;
echo 'device-gated zeroed rule: ' . ($ok ? 'ok' : 'FAIL') . "\n";
// One grid and card can take other classes on another captured device. The
// markup saves the resting ones; the block's metadata lists each device's.
$recorded = static fn(array $classes): string => '<!-- wp:group ' . json_encode(array('metadata' => array('blocksEngineRuntimeAttributes' => array('data-blocks-engine-capture-device-class' => json_encode($classes))))) . ' -->';
$grid = $recorded(array('desktop' => 'grid', 'mobile' => 'stack')) . '<ul class="wp-block-group grid engine"><!-- wp:group --><li class="wp-block-group card">One</li><!-- /wp:group --></ul><!-- /wp:group -->';
$card = $recorded(array('desktop' => 'card', 'mobile' => 'card card--phone')) . '<li class="wp-block-group card">One</li><!-- /wp:group -->';
$swapped = $declarations;
$swapped[0]['payload']['entities'][0]['bindings'][0]['search_block_markup'] = $grid;
$swapped[0]['payload']['entities'][0]['item_template']['block_markup'] = $card;
foreach (array(
    'grid class of another device' => array('.stack', '.card', true),
    'grid and card classes of one other device' => array('.stack', '.card--phone', true),
    'engine class kept beside a device class' => array('.stack.engine', '.card', true),
    'resting grid class' => array('.grid', '.card', true),
    'classes no one device has together' => array('.grid', '.card--phone', false),
    'grid classes no one device has together' => array('.grid.stack', '.card', false),
) as $case => [$parent, $child, $replayed]) {
    $source = $parent . '>' . $child . '{width:100%}';
    $css = ListingQueryPresentation::project(array(array('kind' => 'css', 'content' => $source)), array(), $swapped)[0]['content'];
    $ok = str_starts_with($css, $source) && $replayed === str_contains($css, $parent . $transport . $child) && ($replayed || $css === $source);
    if (!$ok) $failures[] = $case . ': ' . $css;
    echo $case . ': ' . ($ok ? 'ok' : 'FAIL') . "\n";
}
foreach ($failures as $failure) fwrite(STDERR, 'FAIL: ' . $failure . "\n");
exit(array() === $failures ? 0 : 1);
