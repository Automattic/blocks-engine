<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// Issue #8983: an empty link stretched over an image became a paragraph that
// covered the image block, so a click in the editor never reached the image.
// The image carries the link itself; the paragraph goes.
$assert = static function (bool $ok, string $message, string $detail = ''): void {
    if (!$ok) throw new RuntimeException($message . ('' === $detail ? '' : "\n" . $detail));
    echo "PASS: $message\n";
};
$transform = static function (string $body, string $css = ''): array {
    $result = (new HtmlTransformer())->transform(
        '<!doctype html><html><head><style>.box{position:relative;width:192px}' . $css . '</style></head><body><main><section><h2>Our shop</h2><p>Some intro text.</p>'
        . $body . '</section></main></body></html>'
    )->toArray();
    $sheets = array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? ''));
    return array((string) $result['serialized_blocks'], implode("\n", array_column($sheets, 'content')));
};
$pinned = 'width:100%;height:100%;display:block;position:absolute;top:0;left:0';
$cover = '<a href="https://example.com/home" style="' . $pinned . '"></a>';
$image = '<img src="/media/logo.jpg" alt="Logo">';
$paragraphs = static fn (string $markup): int => substr_count($markup, '<!-- wp:paragraph');
$linkedImage = '/<figure[^>]*><a href="https:\/\/example\.com\/home"[^>]*><img src="\/media\/logo\.jpg"[^>]*\/><\/a><\/figure>/';

foreach (array(
    'an inline image' => array($image . ' ' . $cover, ''),
    'a link before its image' => array($cover . $image, ''),
    'an image that fills its box' => array($image . $cover, '.box{height:192px}.box img{display:block;width:100%;height:100%;object-fit:contain}'),
    'a full-width image centred by a flex box' => array('<div class="row">' . $image . $cover . '</div>', 'img{height:100%}.row{display:flex;height:100%;align-items:center}.row img{width:100%;height:auto}'),
    'an image positioned over the whole box' => array($image . $cover, '.box{height:200px}.box img{position:absolute;inset:0;width:100%;height:100%}'),
    'a class-pinned link' => array($image . '<a class="cover" href="https://example.com/home"></a>', '.cover{position:absolute;inset:0}'),
    'a page whose links change colour on hover' => array($image . $cover, 'a{color:#123;text-decoration:none}a:hover,a:focus{color:#456;background:transparent}'),
) as $case => [$content, $css]) {
    [$markup, $sheet] = $transform('<div class="box">' . $content . '</div>', $css);
    $assert(1 === preg_match($linkedImage, $markup), "$case: the image block owns the link", $markup);
    $assert(1 === $paragraphs($markup), "$case: no paragraph covers the image", $markup);
    $assert(1 === preg_match('/<!-- wp:image \{[^\n]*?"linkDestination":"custom"/', $markup), "$case: the link is a native custom link", $markup);
    $assert(str_contains($markup, 'blocks-engine-stretched-link-carrier'), "$case: the figure stretches the link", $markup);
    $assert(
        str_contains($sheet, ':where(body:not(.editor-styles-wrapper):not(.wp-admin)) .blocks-engine-stretched-link-carrier>a::after{content:"";position:absolute;inset:0}'),
        "$case: the whole covered area stays clickable, on the front end only"
    );
}

[$markup] = $transform('<div class="box"><img src="/media/logo.jpg" alt=""><a href="https://example.com/home" target="_blank" rel="noopener" aria-label="Shop home" style="' . $pinned . '"></a></div>');
$assert(1 === preg_match('/<a href="https:\/\/example\.com\/home" target="_blank" rel="noopener"[^>]*><img[^>]*alt="Shop home"/', $markup), 'target, rel and the accessible name move with the link', $markup);

// The area that shows a source hover tint is the stretched one, not the box behind the image.
[$markup, $sheet] = $transform('<div class="box">' . $image . $cover . '</div>', 'a:hover{background-color:rgba(0,0,0,.1)}');
$assert(1 === preg_match($linkedImage, $markup), 'a hover tint does not keep the link apart', $markup);
$assert(1 === preg_match('/figure\.(be-inline-geometry-[a-f0-9]+)>a::after\{[^}]*background:inherit;/', $sheet, $tint) && str_contains($markup, $tint[1]), 'the stretched area paints the hover tint');

// Anything the image's own link could not reproduce keeps its own block.
foreach (array(
    'a link with text' => array($image . str_replace('></a>', '>Shop</a>', $cover), ''),
    'a link that does not cover the box' => array($image . '<a href="https://example.com/home" style="position:absolute;top:0;left:0;width:40px;height:40px"></a>', ''),
    'a link that paints a tint' => array($image . '<a class="tint" href="https://example.com/home" style="' . $pinned . '"></a>', '.tint{background:rgba(0,0,0,.4)}'),
    'a link that fades on hover' => array($image . $cover, 'a:hover{opacity:.6}'),
    'a link that borders its box on focus' => array($image . $cover, 'a:focus{border:2px solid #c00}'),
    'a link pinned at one viewport only' => array($image . '<a class="cover" href="https://example.com/home"></a>', '.cover{position:absolute;inset:0}@media(max-width:600px){.cover{display:none}}'),
    'a download link' => array($image . str_replace('<a ', '<a download ', $cover), ''),
    'an image positioned over part of the box' => array($image . $cover, '.box{height:200px}.box img{position:absolute;left:30px;top:30px}'),
    'two images' => array($image . '<img src="/media/two.jpg" alt="Two">' . $cover, ''),
    'an image with its own link' => array('<a href="https://example.com/other">' . $image . '</a>' . $cover, ''),
    'a flex item whose margins place it' => array('<div class="row">' . $image . $cover . '</div>', '.row{display:flex;align-items:center}.row img{margin:0 auto}'),
) as $case => [$content, $css]) {
    [$markup] = $transform('<div class="box">' . $content . '</div>', $css);
    $assert(0 === preg_match($linkedImage, $markup), "$case: the image takes no link from it", $markup);
    $assert(1 === preg_match('/href="https:\/\/example\.com\/home"/', $markup), "$case: the link survives", $markup);
}
echo "Overlaid image link passed.\n";
