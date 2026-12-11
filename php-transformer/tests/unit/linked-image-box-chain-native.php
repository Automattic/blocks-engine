<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A card thumbnail link wraps a presentation box around an image-only custom
// host. The link has no identity of its own, so like a link straight around
// the host it belongs to the editable core/image, and the box between them
// stays a native container instead of a generated layout shell around both.
$html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/linked-image-box-chain.html');
$markup = (new HtmlTransformer())->transform($html)->toArray()['serialized_blocks'];
if (str_contains($markup, '/layout-shell') || str_contains($markup, '/responsive-media') || str_contains($markup, '<!-- wp:html')) {
    throw new RuntimeException('A link around a box holding one image must not leave a generated wrapper block.');
}
if (1 !== substr_count($markup, '<!-- wp:image ')) {
    throw new RuntimeException('Expected one editable native image.');
}
$document = new DOMDocument();
@$document->loadHTML($markup);
$xpath = new DOMXPath($document);
if (1 !== $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," frame ")]/div[contains(concat(" ",normalize-space(@class)," ")," photo ")]/figure/a[@href="/work/one/" and @target="_self" and @rel="noreferrer"]/img[@src="one.jpg"]')->length) {
    throw new RuntimeException('The box and the host must stay in source order around the linked native image.');
}

// A link with its own identity can scope author rules to the box inside it,
// so it keeps sitting outside that box.
$owned = (new HtmlTransformer())->transform(str_replace('<a href', '<a class="thumb" href', $html))->toArray()['serialized_blocks'];
@$document->loadHTML($owned);
$xpath = new DOMXPath($document);
if (1 !== $xpath->query('//a[@href="/work/one/" and contains(@class,"thumb")]/div[contains(concat(" ",normalize-space(@class)," ")," frame ")]//img[@src="one.jpg"]')->length) {
    throw new RuntimeException('A link with identity must keep wrapping the box it scopes.');
}
echo "Linked image box chain native regression passed\n";
