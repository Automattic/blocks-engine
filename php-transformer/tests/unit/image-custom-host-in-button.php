<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A custom element hosting a lone image inside a button lowers like a bare
// image in that button: the button's children are converted as native blocks,
// so the host's image stays a core/image the editor can replace instead of a
// raw-HTML responsive-media companion.
$fixture = (string) file_get_contents(dirname(__DIR__) . '/fixtures/image-custom-host-in-button.html');
$markup = (new HtmlTransformer())->transform($fixture)->toArray()['serialized_blocks'];
if (str_contains($markup, '/responsive-media')) {
    throw new RuntimeException('An image-only custom host inside a button must not become a responsive-media companion.');
}
foreach (array('/media/product.avif', '/media/product-large.avif') as $source) {
    if (1 !== preg_match('#<!-- wp:image (?:(?!<!-- /wp:image -->).)*src="' . preg_quote($source, '#') . '"#s', $markup)) {
        throw new RuntimeException('Missing native core/image for ' . $source);
    }
}
// The captured control keeps its native button box around the editable media.
if (!str_contains($markup, '"blocksEngineControlTagName":"button"')) {
    throw new RuntimeException('The image control lost its native button box.');
}
echo "Image custom host in button regression passed\n";
