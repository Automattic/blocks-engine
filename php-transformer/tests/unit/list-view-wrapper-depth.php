<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityPolicy;

// Descendant selectors require every source box to survive. Below the public
// editability depth budget those boxes must remain native editable Groups.
$html = '<p>Editable content</p>';
for ($i = 11; $i >= 0; --$i) {
    $html = '<div class="layer-' . $i . '">' . $html . '</div>';
}
$result = (new HtmlTransformer())->transform('<style>.layer-0 p{color:red}</style>' . $html)->toArray();
$height = static function (array $blocks) use (&$height): int {
    $max = 0;
    foreach ($blocks as $block) {
        $max = max($max, 1 + $height($block['innerBlocks'] ?? array()));
    }
    return $max;
};
if (13 !== $height($result['blocks']) || str_contains($result['serialized_blocks'], '/layout-shell')) {
    throw new RuntimeException('A chain within the editability depth budget must remain native.');
}
// Verify source parent-child edges, not just class names somewhere in the
// output: selector projection depends on each box keeping its own identity.
$cursor = $result['blocks'][0];
for ($i = 0; $i < 12; ++$i) {
    if ('core/group' !== ($cursor['blockName'] ?? '')
        || !in_array('layer-' . $i, explode(' ', $cursor['attrs']['className'] ?? ''), true)
        || 1 !== count($cursor['innerBlocks'] ?? array())) {
        throw new RuntimeException('Native wrapper ancestry must preserve each source edge.');
    }
    $cursor = $cursor['innerBlocks'][0];
}
if ('core/paragraph' !== ($cursor['blockName'] ?? '')) {
    throw new RuntimeException('Native wrapper ancestry must terminate at editable content.');
}
$markup = $result['serialized_blocks'];
for ($i = 0; $i < 12; ++$i) {
    if (!str_contains($markup, 'layer-' . $i)) {
        throw new RuntimeException('Shell transport lost a source selector identity.');
    }
}
if (!str_contains($markup, '<!-- wp:paragraph')) {
    throw new RuntimeException('The content must remain a native editable paragraph.');
}
// Shared ancestry counts when a wrapper branches into independently editable
// content trees, but must not impose a second, stricter depth budget.
$branch = '<p>Branch content</p>';
for ($i = 4; $i >= 0; --$i) {
    $branch = '<div id="branch-' . $i . '">' . $branch . '</div>';
}
$html = $branch . str_replace('branch-', 'sibling-', $branch);
for ($i = 4; $i >= 0; --$i) {
    $html = '<div id="ancestor-' . $i . '">' . $html . '</div>';
}
$result = (new HtmlTransformer())->transform($html)->toArray();
if ($height($result['blocks']) > EditabilityPolicy::THRESHOLDS['max_nesting_depth']) {
    throw new RuntimeException('Shared ancestry must count toward the editability depth budget.');
}
foreach (array('ancestor', 'branch', 'sibling') as $prefix) {
    for ($i = 0; $i < 5; ++$i) {
        if (!str_contains($result['serialized_blocks'], 'id="' . $prefix . '-' . $i . '"')) {
            throw new RuntimeException('Branch normalization lost a source wrapper.');
        }
    }
}
if (2 !== substr_count($result['serialized_blocks'], '<!-- wp:paragraph')) {
    throw new RuntimeException('Both branches must retain native editable paragraphs.');
}
// The policy still bounds genuinely deep trees; removing the local eight-level
// cap must not disable compression at the document limit.
$html = '<p>Deep content</p>';
for ($i = 0; $i < 24; ++$i) {
    $html = '<div id="deep-' . $i . '">' . $html . '</div>';
}
$result = (new HtmlTransformer())->transform($html)->toArray();
if ($height($result['blocks']) > EditabilityPolicy::THRESHOLDS['max_nesting_depth']
    || !str_contains($result['serialized_blocks'], '/layout-shell')) {
    throw new RuntimeException('Over-budget chains must still compress.');
}
// Compression is only worth a non-core shell when it brings the tree within
// the budget. Rows that each hold content and a nested row are not a
// foldable chain, so the tree stays over budget however its plain wrapper
// pair is saved: that pair remains native editable Groups.
$html = '<div class="card"><div class="card-body"><p>Leaf content</p></div></div>';
for ($i = 21; $i >= 0; --$i) {
    $html = '<div class="row-' . $i . '"><p>Row ' . $i . '</p>' . $html . '</div>';
}
$result = (new HtmlTransformer())->transform($html)->toArray();
if (str_contains($result['serialized_blocks'], '/layout-shell')) {
    throw new RuntimeException('A wrapper chain whose tree compression cannot bring within budget must stay native: ' . $result['serialized_blocks']);
}
$cursor = $result['blocks'][0];
for ($i = 0; $i < 22; ++$i) {
    $cursor = $cursor['innerBlocks'][1];
}
foreach (array('card', 'card-body') as $class) {
    if ('core/group' !== ($cursor['blockName'] ?? '') || !in_array($class, explode(' ', $cursor['attrs']['className'] ?? ''), true) || 1 !== count($cursor['innerBlocks'] ?? array())) {
        throw new RuntimeException('Each wrapper of the pair must stay its own native Group.');
    }
    $cursor = $cursor['innerBlocks'][0];
}
if ('core/paragraph' !== ($cursor['blockName'] ?? '')) {
    throw new RuntimeException('The wrapper pair must terminate at editable content.');
}
echo "list-view-wrapper-depth: passed\n";
