<?php
declare(strict_types=1);

/**
 * A figure of a photo and more becomes a group, and only the photo's own
 * figure stays. A `figure img` rule must still reach that photo (#10493).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$photo = '<img src="https://example.com/a.png" width="400" height="300" alt="Portrait">';
$drawing = '<svg viewBox="0 0 50 50"><circle cx="25" cy="25" r="20"/></svg>';
foreach ( array(
    'a descendant rule'   => array( 'figure img', "<figure>{$photo}{$drawing}</figure>", true ),
    'a child rule'        => array( 'figure > img', "<figure>{$photo}{$drawing}</figure>", true ),
    'a class on the type' => array( 'figure.portrait img', "<figure class=\"portrait\">{$photo}{$drawing}</figure>", true ),
    'a photo alone'       => array( 'figure img', "<figure>{$photo}</figure>", false ),
) as $case => [ $selector, $body, $lowered ] ) {
    $html = '<!doctype html><html><head><style>' . $selector . '{border-radius:20px}</style></head><body><main><h1>Radio</h1>' . $body . '<p>After</p></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $result['assets']));
    $marker = 1 === preg_match('/<div class="[^"]*\b(blocks-engine-source-figure-[\w-]+)/', $result['serialized_blocks'], $match) ? $match[1] : '';
    if ( $lowered !== ( '' !== $marker ) || $lowered !== str_contains($styles, ':is(figure,:where(.' . $marker . '))') ) {
        throw new RuntimeException($case . ': ' . $result['serialized_blocks'] . "\n" . $styles);
    }
}
$compile = static function (string $css, string $body): string {
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $body . '</main></body></html>';
    $assets = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray()['assets'];
    return implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $assets));
};
$styles = $compile('li a img.thumb{border-radius:50%}', '<ul><li><a href="https://example.com/">' . str_replace('<img', '<img class="thumb"', $photo) . '</a><p>Text</p></li></ul>');
if ( str_contains($styles, ':isi') || 1 !== preg_match('/:is\(li,:where\(\.blocks-engine-source-li-[\w-]+\)\) :where\(figure\):not\(be-t-0\)\.thumb\S*:has\(> a\)/', $styles) ) {
    throw new RuntimeException('a linked photo in a list item: ' . $styles);
}
$styles = $compile('div img{position:absolute}', "<div class=\"box\">{$photo}<p>Text</p></div>");
preg_match_all('/[^{},]*\.wp-block-image[^{}]*(?=\{[^}]*position:absolute)/', $styles, $rules);
if ( array() === $rules[0] || array() !== array_filter($rules[0], static fn (string $rule): bool => ! str_contains($rule, '.blocks-engine-image')) ) {
    throw new RuntimeException('a rule that reaches images added later: ' . $styles);
}
echo "Images in lowered figures passed.\n";
