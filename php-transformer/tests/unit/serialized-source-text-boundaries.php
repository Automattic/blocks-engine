<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Support\HtmlSerialization;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$transform = static fn (string $html): array => (new HtmlTransformer())->transform($html)->toArray();
$require = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$text = '&lt;sample&gt; &amp; more';
$cases = array(
    'login button' => array('<form><input name="log"><input type="password" name="pwd"><button>Register ' . $text . '</button></form>', 'wp:button', 'Register ' . $text),
    'custom link label' => array('<custom-link href="/docs" aria-label="' . $text . '"></custom-link>', 'wp:button', $text),
    'math expression' => array('<span class="math"><i title="x > y" onfocus="inert">' . $text . '</i><iframe title="omitted"></iframe><!-- omitted --></span>', 'wp:math', '<i title="x &gt; y">' . $text . '</i>'),
    'GET button' => array('<form action="/inventory"><input name="location"><input name="category"><button><strong onfocus="inert">' . $text . '</strong></button></form>', 'wp:button', '<strong>' . $text . '</strong>'),
    'file basename' => array('<a href="/docs/&lt;sample&gt;&amp;.pdf"></a>', 'wp:file', '&lt;sample&gt;&amp;.pdf</a>'),
);
foreach ($cases as $name => [$source, $block, $saved]) {
    $markup = $transform($source)['serialized_blocks'];
    $require(str_contains($markup, $block) && str_contains($markup, $saved), $name . ': expected native block and escaped content: ' . $markup);
    $require(!preg_match('/<sample\b|<iframe\b|\sonfocus=|<!-- omitted -->/', $markup), $name . ': no active label content');
}

$file = $transform('<a href="/docs/&lt;sample&gt;&amp;&quot;.pdf"></a>')['blocks'][0];
$rebuilt = (new BlockFactory())->rebuild($file, $file['attrs']);
$require('core/file' === $rebuilt['blockName'] && str_contains($rebuilt['innerHTML'], '&lt;sample&gt;&amp;&quot;.pdf</a>'), 'File rebuild keeps the derived name escaped.');

$postNav = $transform('<div class="wp-block-post-navigation-link"><a href="/new" rel="next">' . $text . '</a></div>');
$require($text === ($postNav['blocks'][0]['attrs']['label'] ?? null), 'Post navigation label is stored as escaped HTML text.');

$tabs = $transform('<div data-blocks-engine-captured-selectable-set="true">'
    . '<div role="tablist"><button role="tab">' . $text . '</button>'
    . '<button role="tab" data-blocks-engine-tab-label="Two"><span class="label" onfocus="inert">Two</span></button></div>'
    . '<div role="tabpanel"><p>First</p></div><div role="tabpanel"><p>Second</p></div></div>')['serialized_blocks'];
$require(str_contains($tabs, 'wp:tab-list') && str_contains($tabs, $text . '</button>')
    && str_contains($tabs, '<span class="label">Two</span>') && !str_contains($tabs, 'onfocus='), 'Captured labels keep escaped text and passive spans.');

$title = '<wbr> <svg aria-hidden="true"></svg> <!-- sample -->';
$rich = $transform('<p>A <a href="/" title="' . htmlspecialchars($title, ENT_QUOTES) . '">Link</a><wbr> B</p>')['serialized_blocks'];
$document = HtmlSerialization::parseDocument($rich);
$require($title === $document->getElementsByTagName('a')->item(0)?->getAttribute('title')
    && 0 === $document->getElementsByTagName('wbr')->length && 0 === $document->getElementsByTagName('svg')->length
    && 'A Link B' === $document->getElementsByTagName('p')->item(0)?->textContent,
    'RichText removes actual word-break hints without editing attribute values.');

$logo = $transform('<a class="logo" href="/" title="x &gt; y" onfocus="inert"><img src="logo.png" alt=""> Brand</a>')['serialized_blocks'];
$link = HtmlSerialization::parseDocument($logo)->getElementsByTagName('a')->item(0);
$require($link instanceof DOMElement && 'x > y' === $link->getAttribute('title') && '/' === $link->getAttribute('href')
    && !$link->hasAttribute('onfocus') && 1 === $link->getElementsByTagName('img')->length, 'Logo link is built from allowed attributes.');

$settings = array('presentation' => 'slideshow', 'showDots' => true, 'slideCount' => 3, 'sourceDotsMarkup' => '<sample>Dots</sample>');
$show = $transform('<div data-blocks-engine-slideshow="' . htmlspecialchars(json_encode($settings, JSON_THROW_ON_ERROR), ENT_QUOTES) . '">'
    . '<div><p>First slide</p></div><div><p>Second slide</p></div></div>')['serialized_blocks'];
$require(str_contains($show, 'wp:custom/authored-carousel') && str_contains($show, '"slideCount":2')
    && !str_contains($show, 'sourceDotsMarkup') && !str_contains($show, '<sample>'),
    'Carousel accepts supported settings, but derives the slide count and ignores saved markup.');

$refs = '$0 ${1} \\1';
$result = $transform('<h2>Label <svg aria-label="' . $refs . '" class="icon" style="width:20px" viewBox="0 0 10 10"><path d="M0 0h10v10z"></path></svg></h2>');
$image = HtmlSerialization::parseDocument($result['serialized_blocks'])->getElementsByTagName('img')->item(0);
$require($image instanceof DOMElement && $refs === $image->getAttribute('alt') && !str_contains($result['serialized_blocks'], '<svg'), 'Inline image retains literal replacement syntax.');
$require(array('src', 'alt', 'class', 'style') === array_keys(iterator_to_array($image->attributes)), 'Inline image has only its generated attributes.');

$path = 'assets/icons/sample "<>&-->()%.png';
$encoded = 'assets/icons/sample%20%22%3C%3E%26--%3E%28%29%25.png';
$tokens = array(array('token' => 'image', 'target_path' => $path));
$token = '{{wordpress-site-plan:asset:image}}';
$theme = 'https://example.test/theme';
$markup = '<img src="' . $token . '">';
$require('<img src="' . $theme . '/' . $encoded . '">' === WordPressSitePlanResolver::resolveWritePayload($markup, $tokens, $theme, 'patterns/example.php'), 'Markup asset URL encodes path segments.');
foreach (array('background-image' => '../' . $encoded, '--image' => '/theme/' . $encoded) as $property => $url) {
    $css = '.sample { ' . $property . ': url(' . $token . '); }';
    $require(str_replace($token, $url, $css) === WordPressSitePlanResolver::resolveWritePayload($css, $tokens, $theme, 'css/main.css'), 'Stylesheet asset URL encodes path segments: ' . $property);
}

echo "Serialized source text boundaries passed\n";
