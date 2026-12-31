<?php
declare(strict_types=1);

// A link draws a border and a shadow around a photo that clips or masks itself.
// core/image puts the link inside the figure with the photo's classes, where
// the photo's clip would cut the frame. The link keeps its box as a group.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;

$assert = static function (bool $condition, string $message, string $detail): void {
    if (!$condition) throw new RuntimeException($message . "\n" . $detail);
};
$compile = static function (string $link, string $image, string $media): array {
    $html = '<!doctype html><html><head><title>Bakery</title><style>.box{width:90px;height:90px}.box .frame{display:block;height:100%;' . $link . '}.box .photo{width:100%;height:100%;object-fit:cover;' . $image . '}</style></head><body><main><h1>Bakery</h1><div class="box"><a class="frame" href="/cake">' . $media . '</a></div></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'cake.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='))));
    return array($result->toArray()['serialized_blocks'], (string) (new BlockValidityValidator())->validateBlocks($result->toArray()['blocks'])['status']);
};
$photo = '<img class="photo" src="cake.png" alt="Cake" width="90" height="90">';
$picture = '<picture style="display:contents"><source media="(max-width:320px)" srcset="cake.png 1x">' . $photo . '</picture>';
$shadow = 'border:2px solid #333;box-shadow:0 1px 3px #000';
foreach (array('clip' => array('overflow:hidden', $photo), 'mask' => array('mask-image:radial-gradient(#000,transparent)', $photo), 'picture' => array('overflow:hidden', $picture)) as $case => [$style, $media]) {
    [$markup, $validity] = $compile($shadow, $style, $media);
    $assert('pass' === $validity && 1 === substr_count($markup, '<!-- wp:image'), "One valid image ({$case}).", $markup);
    $assert(1 === preg_match('~<!-- wp:group \{[^>]*"className":"frame[ "][^>]*-->\s*<div[^>]*>\s*<!-- wp:image ~', $markup), "The frame is a box around the image ({$case}).", $markup);
    $assert(1 === preg_match('~<!-- wp:image .*?<a[^>]* href="/cake"[^>]*><img~s', $markup) && 1 === substr_count($markup, 'href="/cake"'), "The image keeps the link ({$case}).", $markup);
}
foreach (array('no frame' => array('', 'overflow:hidden'), 'no clip' => array($shadow, 'overflow:visible')) as $case => [$link, $style]) {
    [$markup] = $compile($link, $style, $photo);
    $assert(!str_contains($markup, 'class="wp-block-group frame'), "A plain linked image stays one block ({$case}).", $markup);
}
echo "Framed link around a clipped image: the frame stays whole.\n";
