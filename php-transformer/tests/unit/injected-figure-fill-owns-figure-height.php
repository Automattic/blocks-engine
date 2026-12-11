<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

// Cards whose thumbnail is a padding-bottom crop box holding an absolutely
// positioned image with an inline percentage height. The image keeps that
// height on its leaf, and the injected figure fills the crop box. The
// figure's own geometry must not restate the image's percentage height:
// the fill and geometry rules are equally specific and !important, so the
// result would then depend on rule order. The fill rule is shared by
// sibling cards and registered by the first one, so a later card's geometry
// rule lands after it, and the percentage applies twice (to the figure and
// again to the image inside it).
$card = static fn (string $name, string $top, string $height): string => '<div class="card"><div class="thumb" style="position: relative;padding-bottom: 66.6667%;overflow: hidden">'
    . '<img src="https://example.com/' . $name . '.jpg" alt="' . $name . '" style="position: absolute;object-fit: cover;top: ' . $top . ';left: 0px;width: 100%;height: ' . $height . '"></div><p>Sample Post</p></div>';
$result = (new HtmlTransformer())->transform('<style>.card{width:100px}</style><main>' . $card('first', '0px', '100.14%') . $card('second', '-59px', '154.56%') . '</main>')->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

$assert(2 === preg_match_all('/"height":"(?:100\.14|154\.56)%"/', $result['serialized_blocks']), 'Each image keeps its own percentage height on the leaf.');
$assert(1 === preg_match_all('/\{height:100% !important\}/', $css), 'Both injected figures share one fill rule.');
preg_match_all('/<figure class="([^"]*)"/', $result['serialized_blocks'], $figures);
$assert(2 === count($figures[1]), 'Both images keep their figure.');
foreach ($figures[1] as $index => $className) {
    foreach (preg_split('/\s+/', $className) ?: array() as $class) {
        if (!preg_match('/^be-inline-geometry-[a-f0-9]{16}$/', $class) || !preg_match('/\.' . $class . '\{([^}]*)\}/', $css, $rule)) continue;
        $assert(str_contains($rule[1], 'height:100% !important') || !preg_match('/(?<![\w-])height:/', $rule[1]), 'Figure ' . ($index + 1) . ' takes its height only from the fill, not from the image\'s percentage: .' . $class . '{' . $rule[1] . '}');
    }
    $assert(str_contains($className, 'be-inline-geometry-'), 'Figure ' . ($index + 1) . ' keeps its positioned geometry.');
}
$assert(str_contains($css, 'top:-59px !important'), 'The second figure keeps its source offset.');
