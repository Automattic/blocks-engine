<?php
declare(strict_types=1);

/**
 * Site builders emit `<ul><li><p>text</p></li></ul>` (rich-text lists). When
 * the box tree proves each paragraph renders as its item's own text (no box
 * of its own, the item's content box and text styles at every captured
 * viewport) and removing it changes no author rule's reach, the list is a
 * native core/list, not a Group per item wrapping a Paragraph:
 *
 * - A paragraph captured with its own margins keeps the structural form.
 * - A paragraph whose text styles differ from its item's keeps it.
 * - A rule that reaches the paragraph's content through the paragraph
 *   (`li p em`) keeps it.
 * - Without box-tree evidence the paragraph's box is unproven and stays.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function btlip_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "box-tree-list-item-paragraph: {$message}\n");
        exit(1);
    }
}

$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main><p>Intro</p>'
    . '<div class="rt" data-blocks-engine-node-id="rt"><ul data-blocks-engine-node-id="list">'
    . "\n" . '<li data-blocks-engine-node-id="li1"><p data-blocks-engine-node-id="p1">Alpha item</p></li>'
    . "\n" . '<li data-blocks-engine-node-id="li2"><p data-blocks-engine-node-id="p2">Beta <em data-blocks-engine-node-id="em">item</em></p></li>'
    . "\n" . '<li data-blocks-engine-node-id="li3"><p data-blocks-engine-node-id="p3"><span style="font-style:italic" data-blocks-engine-node-id="sp">[Gamma]</span></p></li>'
    . "\n" . '</ul></div><p>Outro</p></main></body></html>';
$text = array('color' => 'rgb(10, 20, 30)', 'font-family' => 'serif', 'font-size' => '16px', 'line-height' => '20px', 'text-align' => 'start', 'text-decoration-line' => 'none');
$nodes = array(
    'rt' => array('box' => array(100, 100, 800, 60), 'styles' => $text),
    'list' => array('box' => array(100, 100, 800, 60), 'styles' => $text + array('padding-left' => '20px')),
    'li1' => array('box' => array(120, 100, 780, 20), 'styles' => $text + array('display' => 'list-item')),
    'p1' => array('box' => array(120, 100, 780, 20), 'styles' => $text),
    'li2' => array('box' => array(120, 120, 780, 20), 'styles' => $text + array('display' => 'list-item')),
    'p2' => array('box' => array(120, 120, 780, 20), 'styles' => $text),
    'li3' => array('box' => array(120, 140, 780, 20), 'styles' => $text + array('display' => 'list-item')),
    'p3' => array('box' => array(120, 140, 780, 20), 'styles' => $text),
    'sp' => array('box' => array(120, 140, 60, 20), 'styles' => array('display' => 'inline', 'font-style' => 'italic') + $text),
    'em' => array('box' => array(160, 120, 30, 20), 'styles' => array('display' => 'inline', 'font-style' => 'italic') + $text),
);
$css = '.rt p{margin:0}.rt ul{margin:0;padding-left:20px}.rt li{color:#0a141e}';
$compile = static function (string $css, ?array $nodes) use ($html): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
    );
    if (null !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$isList = static fn (string $markup): bool => str_contains($markup, '<!-- wp:list ') || str_contains($markup, '<!-- wp:list -->');
$isStructural = static fn (string $markup): bool => str_contains($markup, '"tagName":"li"');

// 1. Render-neutral item paragraphs lower to a native list.
$markup = $compile($css, $nodes);
btlip_assert($isList($markup), 'render-neutral item paragraphs should lower to core/list: ' . $markup);
btlip_assert(3 === substr_count($markup, '<!-- wp:list-item'), 'each item should be a native list item: ' . $markup);
btlip_assert(! $isStructural($markup) && ! str_contains($markup, '"tagName":"ul"'), 'no group should stand in for the list or its items: ' . $markup);
btlip_assert(1 === preg_match('/<li[^>]*>Alpha item<\/li>/', $markup), 'the paragraph should become the item\'s own text: ' . $markup);
btlip_assert(1 === preg_match('/<li[^>]*>Beta <em[^>]*>item<\/em><\/li>/', $markup), 'item inline formatting should survive: ' . $markup);
// A styled span wrapping a whole item keeps its style on the item, even where
// the item's own rule only defers to its parent (`font-style: inherit`).
$inheriting = $compile($css . '.rt li{font-style:inherit}', $nodes);
btlip_assert(1 === preg_match('/<li[^>]*style="[^"]*font-style:italic[^"]*"[^>]*>\[Gamma\]<\/li>/', $inheriting), 'a whole-item italic span should stay italic over an inheriting item rule: ' . $inheriting);

// 2. A paragraph with captured margins keeps the structural form.
$margined = $nodes;
foreach (array('p1', 'p2') as $id) $margined[$id]['styles'] += array('margin-top' => '16px', 'margin-bottom' => '16px');
btlip_assert($isStructural($compile($css, $margined)), 'a paragraph with its own margins should keep the structural item form');

// 3. A paragraph whose text styles differ from its item's keeps it.
$restyled = $nodes;
foreach (array('p1', 'p2') as $id) $restyled[$id]['styles']['font-size'] = '18px';
btlip_assert($isStructural($compile($css . '.rt li p{font-size:18px}', $restyled)), 'a paragraph with its own text styles should keep the structural item form');

// 4. A rule reaching the paragraph's content through the paragraph keeps it.
btlip_assert($isStructural($compile($css . '.rt li p em{letter-spacing:1px}', $nodes)), 'a rule that reaches content through the paragraph should keep it');

// 5. A rule giving the paragraph a generated box keeps it.
btlip_assert($isStructural($compile($css . '.rt li p:before{content:"-"}', $nodes)), 'a paragraph with a generated box should keep it');

// 6. Without box-tree evidence the paragraph stays.
btlip_assert($isStructural($compile($css, null)), 'without evidence the paragraph should keep the structural item form');

echo "box-tree-list-item-paragraph: ok\n";
