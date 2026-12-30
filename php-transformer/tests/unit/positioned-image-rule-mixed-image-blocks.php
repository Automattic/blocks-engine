<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// One `.box img` rule pins images inside padding-bottom ratio boxes. The first
// image becomes a core/image block, so its figure takes the positioned box.
// The second (a w-descriptor srcset with no display width) stays an <img> in a
// responsive-media block, so the authored arm stays for it. That arm must not
// also reach the core/image figure's own <img>: an absolute leaf leaves its
// figure with no in-flow content, the figure collapses to 0px and the image
// disappears.
$html = '<style>.box{overflow:hidden;padding-bottom:75%;position:relative}.box img{left:0;position:absolute;top:0}.pic{height:auto;width:100%}</style>'
    . '<main><div class="box"><img class="pic" src="https://example.com/a.png" width="400" height="300" alt=""></div>'
    . '<div class="box"><img src="https://example.com/a.png" srcset="https://example.com/a.png 400w, https://example.com/b.png 800w" sizes="50vw" alt=""></div></main>';
$result = (new HtmlTransformer())->transform($html)->toArray();
$markup = (string) $result['serialized_blocks'];
$assert(str_contains($markup, '<!-- wp:image') && str_contains($markup, 'responsive-media'), 'The page holds both a core/image block and a responsive-media image.');

$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$arms = array();
preg_match_all('/([^{}]+)\{([^{}]*position:absolute[^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
foreach ($rules as $rule) {
    foreach (CssStylesheetTransformer::splitSelectorList($rule[1]) ?? array() as $arm) {
        $arms[] = trim($arm);
    }
}
$figureArm = array_filter($arms, static fn (string $arm): bool => str_starts_with($arm, '.box') && str_ends_with($arm, ':where(.wp-block-image)'));
$assert(array() !== $figureArm, 'The core/image figure takes the positioned box: ' . implode(' | ', $arms));
$imageArms = array_values(array_filter($arms, static fn (string $arm): bool => str_starts_with($arm, '.box img')));
$assert(array() !== $imageArms, 'The responsive-media image keeps the authored positioned arm: ' . implode(' | ', $arms));
foreach ($imageArms as $arm) {
    $assert(str_contains($arm, ':not(:where(.wp-block-image > img,.wp-block-image > a > img))'), 'The authored img arm stays off core/image leaves: ' . $arm);
}

echo "Positioned image rule with mixed image blocks: passed\n";
