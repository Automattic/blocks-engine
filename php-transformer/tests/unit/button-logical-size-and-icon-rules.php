<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

/**
 * An icon button keeps a size stated as `inline-size`/`block-size`, and the
 * rules that place its SVG reach the image the SVG is saved as.
 */

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};
$button = '<button class="more" type="button" aria-label="More actions"><svg width="19" height="19" viewBox="0 0 19 19"><path d="M1 1h5v5z"/></svg></button>';
$compile = static function (string $css) use ($button): array {
    $result = (new HtmlTransformer())->transform(
        '<style>button{background:none;border:0;padding:0}.row{display:flex;align-items:center}'
        . '.more{align-items:center;display:flex;justify-content:center}' . $css . '</style><main><div class="row">' . $button . '</div></main>'
    )->toArray();
    $styles = array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''));

    return array(
        (string) ($result['serialized_blocks'] ?? ''),
        implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $styles)),
    );
};
$fits = static fn (string $css): bool => 1 === preg_match('/\.(blocks-engine-control-[a-f0-9]+-0)\.\1>\.wp-block-button__link\{[^}]*width:fit-content/', $css);

foreach (array( 'physical' => 'width:24px;height:24px', 'logical' => 'inline-size:24px;block-size:24px' ) as $name => $size) {
    [$markup, $css] = $compile('.more{' . $size . '}');
    foreach (array( 'width', 'height' ) as $axis) {
        $assert(1 === preg_match('/blocks-engine-layout-child-button-(?:author|conditional)-' . $axis . '/', $markup), "A {$name} size keeps the authored {$axis}. Got: " . $markup);
    }
    $assert(!$fits($css), "A {$name} width is not replaced by the label's own width.");
}
// The restated size outranks the shrink-to-fit default of the same link.
$assert(1 === preg_match('/([^{}]*):not\(\[style\*="[^"]*"\]\)\{[^}]*inline-size:24px/', $css), 'The logical size is restated for the link. Got: ' . $css);

[$markup, $css] = $compile('');
$assert(1 !== preg_match('/blocks-engine-layout-child-button-(?:author|conditional)-(?:width|height)/', $markup) && $fits($css), 'A button without a size still fits its label.');

[$markup, $css] = $compile('@media(max-width:600px){.more{inline-size:24px}}');
$assert(str_contains($markup, 'blocks-engine-layout-child-button-conditional-width'), 'A logical size under a condition is a conditional width. Got: ' . $markup);

[$markup, $css] = $compile('.more svg{position:relative;top:2.5px;left:7px}');
$assert(1 === preg_match('/<button[^>]*><img src="[^"]*inline-svg-/', $markup), 'The icon is saved as an image. Got: ' . $markup);
$assert(0 < preg_match_all('/([^{}]*)\{position:relative;top:2\.5px;left:7px\}/', $css, $rule), 'The icon placement survives.');
$assert(str_contains(implode("\n", $rule[1]), '.wp-block-button__link > img[src*="/inline-svg-"]'), 'The icon placement reaches the saved image. Got: ' . implode("\n", $rule[1]));

echo "button-logical-size-and-icon-rules: ok\n";
