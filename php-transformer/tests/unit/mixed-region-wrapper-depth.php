<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// The same shared ancestry is charged against the document budget whether it
// leads to a region or to a plain div. Exercise normalization through the public API.
foreach (array('section', 'div') as $tag) {
    $html = '<' . $tag . ' id="region"><p>First</p><p>Second</p></' . $tag . '>';
    for ($i = 0; $i < 3; ++$i) {
        $html = '<div id="local-' . $i . '">' . $html . '</div>';
    }
    for ($i = 0; $i < 5; ++$i) {
        $html = '<div><p>Sibling</p>' . $html . '</div>';
    }
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $cursor = $result['blocks'][0];
    for ($i = 0; $i < 5; ++$i) {
        $cursor = $cursor['innerBlocks'][1];
    }
    for ($i = 2; $i >= 0; --$i) {
        if ('core/group' !== ($cursor['blockName'] ?? '') || 'local-' . $i !== ($cursor['attrs']['anchor'] ?? '')) {
            throw new RuntimeException('Ancestry of a ' . $tag . ' must retain native editable boxes within the document budget.');
        }
        $cursor = $cursor['innerBlocks'][0];
    }
    if ('core/group' !== ($cursor['blockName'] ?? '') || $tag !== ($cursor['attrs']['tagName'] ?? 'div') || 'region' !== ($cursor['attrs']['anchor'] ?? '')) {
        throw new RuntimeException('The ' . $tag . ' must keep its own native Group.');
    }
}
// A band led by its region, section > padding div > container div, around
// nested content columns that each hold a sibling paragraph. The region and
// its container boxes stay native even when folding them would meet the depth budget.
$depth = static function (array $blocks) use (&$depth): int {
    $max = 0;
    foreach ($blocks as $block) $max = max($max, 1 + $depth($block['innerBlocks'] ?? array()));
    return $max;
};
foreach (array('section', 'main', 'aside') as $tag) {
    foreach (array(5, 7, 18) as $levels) {
        $inner = '<p>Leaf</p>';
        for ($i = 0; $i < $levels; ++$i) {
            $inner = '<div id="level-' . $i . '"><p>Sibling</p>' . $inner . '</div>';
        }
        $result = (new HtmlTransformer())->transform('<' . $tag . ' id="band"><div id="pad"><div id="container">' . $inner . '</div></div></' . $tag . '>')->toArray();
        $band = $result['blocks'][0] ?? array();
        if ('core/group' !== ($band['blockName'] ?? '')
            || $tag !== ($band['attrs']['tagName'] ?? '')
            || 'pad' !== ($band['innerBlocks'][0]['attrs']['anchor'] ?? '')
            || 'container' !== ($band['innerBlocks'][0]['innerBlocks'][0]['attrs']['anchor'] ?? '')
            || str_contains($result['serialized_blocks'], 'layout-shell')
            || $levels + 4 !== $depth($result['blocks'])) {
            throw new RuntimeException('A ' . $tag . ' band of depth ' . ($levels + 4) . ' must keep native band and container Groups.');
        }
    }
}
// Nested landmarks stay native at the one depth where a shell would just fit
// the branch within the nesting budget.
$inner = '<p>Text</p>';
for ($i = 0; $i < 16; ++$i) {
    $inner = '<div class="level"><p>Text</p>' . $inner . '</div>';
}
$cursor = (new HtmlTransformer())->transform('<main class="page"><article class="regions"><section class="region"><section class="band" style="min-height:33vh">' . $inner . '</section></section></article></main>')->toArray()['blocks'][0];
foreach (array('main', 'article', 'section') as $tag) {
    if ('core/group' !== ($cursor['blockName'] ?? '') || $tag !== ($cursor['attrs']['tagName'] ?? '')) {
        throw new RuntimeException('Nested landmarks over deep content must stay native Groups, got ' . ($cursor['blockName'] ?? 'nothing') . ' for ' . $tag . '.');
    }
    $cursor = $cursor['innerBlocks'][0];
}
echo "Mixed region wrapper depth passed\n";
