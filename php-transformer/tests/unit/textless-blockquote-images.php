<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/*
 * Hand-made pages indent images with a bare blockquote. A blockquote with
 * images but no visible text keeps its images as native core/image blocks
 * inside core/quote instead of vanishing. Only a blockquote that holds nothing
 * visible is still dropped.
 */
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$compile = static function (string $page): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => '<html><body><p>Home</p><a href="gallery.html">Gallery</a></body></html>',
        'gallery.html' => $page,
    )))->toArray();
    $pages = array_column($result['source_reports']['compiled_site']['pages'] ?? array(), 'block_markup', 'source_path');
    return array($result['status'], $pages['gallery.html'] ?? '');
};
$images = static fn(string $markup): int => preg_match_all('/<!-- wp:image\b/', $markup);

[$status, $markup] = $compile('<html><body><blockquote><img src="one.jpg"></blockquote></body></html>');
$assert('success' === $status, 'An image-only blockquote page compiles.');
$assert(str_contains($markup, '<!-- wp:quote') && 1 === $images($markup) && str_contains($markup, 'src="one.jpg"'), 'An image-only blockquote keeps its image as core/image: ' . $markup);

[$status, $markup] = $compile('<html><body><blockquote><div><img src="one.jpg"></div></blockquote></body></html>');
$assert('success' === $status && 1 === $images($markup), 'A wrapped image inside a textless blockquote is kept: ' . $markup);

[$status, $markup] = $compile('<HTML><BODY><BLOCKQUOTE><P ALIGN=CENTER><IMG SRC="one.jpg" WIDTH="504" HEIGHT="529"><HR WIDTH="46%"></P><P ALIGN=CENTER><IMG SRC="two.jpg" WIDTH="556" HEIGHT="741"></BLOCKQUOTE></BODY></HTML>');
$assert('success' === $status, 'An images-and-rule blockquote page compiles.');
$assert(2 === $images($markup) && str_contains($markup, 'src="one.jpg"') && str_contains($markup, 'src="two.jpg"'), 'Both images stay native core/image blocks: ' . $markup);
$assert(!str_contains($markup, '<!-- wp:custom/') && !str_contains($markup, '<!-- wp:html'), 'The images are not wrapped in a custom or raw HTML block: ' . $markup);

[$status, $markup] = $compile('<html><body><h1>Title</h1><blockquote><img src="one.jpg"></blockquote></body></html>');
$assert('success' === $status && str_contains($markup, '<!-- wp:heading') && 1 === $images($markup), 'A page with other content keeps the blockquote image: ' . $markup);

[$status, $markup] = $compile('<html><body><h1>Title</h1><blockquote> <span></span> </blockquote></body></html>');
$assert('success' === $status && !str_contains($markup, '<!-- wp:quote'), 'A blockquote with nothing visible still produces nothing: ' . $markup);

[$status, $markup] = $compile('<html><body><blockquote><p>Hi</p><img src="one.jpg"></blockquote></body></html>');
$assert('success' === $status && str_contains($markup, '<!-- wp:quote') && str_contains($markup, '<p>Hi</p>') && 1 === $images($markup), 'A blockquote with text and an image is unchanged: ' . $markup);

echo "Textless blockquote images passed\n";
