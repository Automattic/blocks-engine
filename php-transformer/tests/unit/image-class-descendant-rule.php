<?php
declare(strict_types=1);

// `.photo img, img.photo` styles an image that is `.photo` once: an image is
// not its own descendant. core/image saves the class on its figure, so the
// descendant selector must not reach the image inside and apply the rule twice.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$compile = static function (string $body): string {
    $css = '.photo img,img.photo{opacity:.5;mask-image:linear-gradient(#000,transparent)}';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        array('path' => 'index.html', 'content' => '<!doctype html><html><head><title>Photos</title><link rel="stylesheet" href="site.css"></head><body><main>' . $body . '</main></body></html>'),
        array('path' => 'site.css', 'content' => $css),
        array('path' => 'a.png', 'content_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'mime_type' => 'image/png'),
    )))->toArray();

    return implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
};
$assert = static function (bool $ok, string $message): void {
    if (! $ok) {
        throw new RuntimeException($message);
    }
};
$image = '<img%s src="a.png" alt="A" width="200" height="200">';
$guard = '.photo img:not(:where(.photo.wp-block-image > img,.photo.wp-block-image > a > img))';

$css = $compile('<div>' . sprintf($image, ' class="photo"') . '</div>');
$assert(str_contains($css, $guard), 'The image inside its own figure must not take the rule again: ' . $css);

$css = $compile('<div class="photo"><p>Text</p>' . sprintf($image, '') . '</div>');
$assert(str_contains($css, '.photo img') && ! str_contains($css, $guard), 'An image inside another `.photo` keeps the plain rule: ' . $css);

$css = $compile('<div class="photo"><p>Text</p>' . sprintf($image, ' class="photo"') . '</div>');
$assert(! str_contains($css, $guard), 'An image the descendant selector does reach keeps the plain rule: ' . $css);

echo "Image class descendant rule passed\n";
