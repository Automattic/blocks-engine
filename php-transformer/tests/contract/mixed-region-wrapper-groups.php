<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/** @return array{markup: string, blocks: array<int, array<string, mixed>>} */
$transform = static function (string $html): array {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    return array('markup' => (string) $result['serialized_blocks'], 'blocks' => $result['blocks']);
};

/**
 * The ancestry of the first block with this anchor, outermost first.
 *
 * @param array<int, array<string, mixed>> $blocks
 * @return list<array<string, mixed>>
 */
$path = static function (array $blocks, string $anchor) use (&$path): array {
    foreach ($blocks as $block) {
        if ($anchor === ($block['attrs']['anchor'] ?? null)) return array($block);
        $below = $path($block['innerBlocks'] ?? array(), $anchor);
        if (array() !== $below) return array_merge(array($block), $below);
    }
    return array();
};
$hasClass = static fn (array $block, string $class): bool => in_array($class, preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) ?: array(), true);

$styles = '<style>.pad{padding:40px}.side{background:#eee}.widget{border:1px solid red}</style>';
$widgets = array('<div class="widget"><h3>Recent</h3><p>One</p></div>', '<div class="widget"><h3>Archive</h3><p>Two</p></div>');

// A padded div around a region stays editable whatever the region holds: one
// box, which makes an unbroken chain of single children, or two. A plain div
// in the region's place is the control.
foreach (array('aside', 'section', 'article', 'main', 'div') as $tag) {
    foreach (array(1, 2) as $boxes) {
        $case = "{$tag} around {$boxes} box(es)";
        $page = 'main' === $tag ? 'div' : 'main';
        $result = $transform($styles . "<{$page}><div class=\"row\"><div class=\"c\"><h1>Title</h1><p>Body</p></div>\n"
            . "<div class=\"pad\"><{$tag} id=\"sidebar\" class=\"side\">" . implode('', array_slice($widgets, 0, $boxes)) . "</{$tag}></div></div></{$page}>");
        if (str_contains($result['markup'], 'layout-shell')) {
            throw new RuntimeException("A shallow {$case} must not become a layout shell: " . $result['markup']);
        }
        $ancestry = $path($result['blocks'], 'sidebar');
        $region = array_pop($ancestry) ?? array();
        $wrapper = array_pop($ancestry) ?? array();
        if ('core/group' !== ($region['blockName'] ?? '') || $tag !== ($region['attrs']['tagName'] ?? 'div') || ! $hasClass($region, 'side')) {
            throw new RuntimeException("The region must be a core Group with its tag, id and class: {$case}: " . $result['markup']);
        }
        if ('core/group' !== ($wrapper['blockName'] ?? '') || 'div' !== ($wrapper['attrs']['tagName'] ?? 'div') || ! $hasClass($wrapper, 'pad')) {
            throw new RuntimeException("The wrapper must be a core Group with its class: {$case}: " . $result['markup']);
        }
        $inner = array_values(array_filter($region['innerBlocks'], static fn (array $block): bool => 'core/group' === $block['blockName'] && $hasClass($block, 'widget')));
        if ($boxes !== count($inner)) {
            throw new RuntimeException("Every inner box must stay a core Group: {$case}: " . $result['markup']);
        }
    }
}

// Depth counts against the one document budget, whatever tags the chain mixes.
$chain = static function (int $divs, string $tag): string {
    $html = "<{$tag} id=\"region\"><div id=\"box\">" . str_repeat("<p>Text</p>", 12) . "</div></{$tag}>";
    for ($i = $divs - 1; $i >= 0; --$i) $html = "<div id=\"level-{$i}\">{$html}</div>";
    return $html;
};
foreach (array('aside', 'section', 'article', 'main', 'div') as $tag) {
    // Enough paragraphs keep the wrapper-to-content ratio out of it.
    // 17 divs, the region, its box and a paragraph fill the budget of 20.
    $within = $transform($chain(17, $tag));
    if (str_contains($within['markup'], 'layout-shell') || 19 !== count($path($within['blocks'], 'box'))) {
        throw new RuntimeException("A {$tag} chain that fills the nesting budget must stay core Groups: " . $within['markup']);
    }
    $over = $transform($chain(18, $tag));
    if (1 !== substr_count($over['markup'], '<!-- wp:custom/layout-shell ')) {
        throw new RuntimeException("A {$tag} chain over the nesting budget must fold into one shell: " . $over['markup']);
    }
    $dom = new DOMDocument();
    @$dom->loadHTML($over['markup']);
    if (1 !== (new DOMXPath($dom))->query('//div[@id="level-0"]//div[@id="level-17"]/' . $tag . '[@id="region"]/div[@id="box"]')->length) {
        throw new RuntimeException("The folded {$tag} chain must keep its source boxes: " . $over['markup']);
    }
}

// The document's wrapper-to-content ratio still folds a mixed chain that fits
// the nesting budget but holds next to no content.
$sparse = $transform(str_replace(str_repeat('<p>Text</p>', 12), '<p>One</p><p>Two</p>', $chain(17, 'aside')));
if (1 !== substr_count($sparse['markup'], '<!-- wp:custom/layout-shell ')) {
    throw new RuntimeException('A mixed chain over the document wrapper ratio must still fold: ' . $sparse['markup']);
}

echo "Mixed region wrapper groups contract passed.\n";
