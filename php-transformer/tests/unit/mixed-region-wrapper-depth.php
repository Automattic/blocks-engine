<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// The same shared ancestry must not apply a local semantic-region budget
// to ordinary div chains. Exercise normalization through the public API.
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
    if ('section' === $tag) {
        if (!str_ends_with($cursor['blockName'] ?? '', '/layout-shell')
            || array('div', 'div', 'div') !== array_column($cursor['attrs']['wrappers'] ?? array(), 'tagName')
            || 'section' !== ($cursor['innerBlocks'][0]['attrs']['tagName'] ?? '')) {
            throw new RuntimeException('Mixed region ancestry must compress containers without losing the native section.');
        }
    } else {
        for ($i = 2; $i >= 0; --$i) {
            if ('core/group' !== ($cursor['blockName'] ?? '') || 'local-' . $i !== ($cursor['attrs']['anchor'] ?? '')) {
                throw new RuntimeException('Ordinary div ancestry must retain native editable boxes within the document budget.');
            }
            $cursor = $cursor['innerBlocks'][0];
        }
    }
}
// A semantic-only region chain stays native groups even when the content it
// holds is deeper than the nesting budget: depth is diagnostic, and folding
// the regions into a layout shell would only hide their landmarks.
$html = '<p>Text</p>';
for ($i = 0; $i < 16; ++$i) {
    $html = '<div class="level"><p>Text</p>' . $html . '</div>';
}
$html = '<main class="page"><article class="regions"><section class="region"><section class="band" style="min-height:33vh">' . $html . '</section></section></article></main>';
$cursor = (new HtmlTransformer())->transform($html)->toArray()['blocks'][0];
foreach (array('main' => 'page', 'article' => 'regions', 'section' => 'region') as $tag => $class) {
    if ('core/group' !== ($cursor['blockName'] ?? '') || $tag !== ($cursor['attrs']['tagName'] ?? '') || $class !== ($cursor['attrs']['className'] ?? '')) {
        throw new RuntimeException('A semantic region chain over deep content must stay native core/group blocks, got ' . ($cursor['blockName'] ?? 'nothing') . '.');
    }
    $cursor = $cursor['innerBlocks'][0];
}
echo "Mixed region wrapper depth passed\n";
