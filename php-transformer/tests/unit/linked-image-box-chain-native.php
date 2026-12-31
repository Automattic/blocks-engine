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

// A class on the link keeps it outside the box only when the source uses that
// class to lay out the link or to reach what is inside it. A link that is a
// block of its own leaves that box behind as a group with the class.
foreach (array(
    '.thumb:hover{color:red}' => false,
    'a{margin:0;border:0;outline:0;background:0 0;vertical-align:baseline;cursor:pointer}.thumb{color:red;text-decoration:none}' => false,
    '.thumb{opacity:0}' => true,
    '.thumb{display:block}' => 'group',
    '.thumb .frame{height:50px}' => true,
    '.thumb .frame img{border-radius:4px}' => true,
) as $css => $outside) {
    $owned = (new HtmlTransformer())->transform(str_replace(array('<a href', '</style>'), array('<a class="thumb" href', $css . '</style>'), $html))->toArray()['serialized_blocks'];
    @$document->loadHTML($owned);
    $xpath = new DOMXPath($document);
    $frame = 'div[contains(concat(" ",normalize-space(@class)," ")," frame ")]';
    $link = 'a[@href="/work/one/" and contains(@class,"thumb")]';
    if ('group' === $outside) {
        if (str_contains($owned, '/layout-shell') || 1 !== $xpath->query('//div[contains(concat(" ",normalize-space(@class)," ")," thumb ")]/' . $frame . '//figure/a[@href="/work/one/"]/img[@src="one.jpg"]')->length) {
            throw new RuntimeException('The box of the link for ' . $css . "\n" . $owned);
        }
        continue;
    }
    if (1 !== $xpath->query($outside ? '//' . $link . '/' . $frame . '//img[@src="one.jpg"]' : '//' . $frame . '//figure/' . $link . '/img[@src="one.jpg"]')->length) {
        throw new RuntimeException('Link position for ' . $css . "\n" . $owned);
    }
}
echo "Linked image box chain native regression passed\n";
