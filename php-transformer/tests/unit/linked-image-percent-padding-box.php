<?php
declare(strict_types=1);

/**
 * A link tile wraps a ratio box (`padding-bottom:75%`) that holds one logo.
 * The percentage resolves against the box's containing block, the 220px
 * link. Folding the link into the image as `figure.box > a > img` makes the
 * row the containing block instead, so the box grows to 75% of the row width
 * and stretches every tile in that row. The link must stay outside the box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$tiles = '<a class="tile" href="https://example.com/a"><div class="frame"><img src="/a.png" alt="Brand A"></div></a>'
    . '<div class="tile"><div class="frame"><img src="/b.png" alt="Brand B"></div></div>';
$css = '.tile{width:220px;aspect-ratio:1.3333;padding:16px 24px;background:#fff}'
    . '.frame{position:relative;overflow:hidden;padding-bottom:75%}'
    . '.frame img{position:absolute;top:0;left:0;width:100%;height:100%;object-fit:contain}';
$cases = array(
    // The link is a flex item, so it is block-level without a display of its own.
    'flex row' => '<style>.row{display:flex;column-gap:16px}' . $css . '</style>',
    // A phone copy may state the row's display only in its own media rule.
    'flex row on phones only' => '<style>@media (max-width:575px){.row{display:flex}}' . $css . '</style>',
);
$class = static fn (string $name): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $name . ' ")';

foreach ( $cases as $name => $style ) {
    $markup = (new HtmlTransformer())->transform($style . '<div class="row">' . $tiles . '</div>', array())->toArray()['serialized_blocks'];
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $markup);
    $xpath = new DOMXPath($document);

    if ( 1 !== $xpath->query('//a[@href="https://example.com/a"][' . $class('tile') . ']//*[' . $class('frame') . ']//img[@alt="Brand A"]')->length
        || 0 !== $xpath->query('//*[' . $class('frame') . ']//a[@href="https://example.com/a"]')->length ) {
        throw new RuntimeException($name . ": the link tile must keep wrapping its ratio box:\n" . $markup);
    }
    // The linked ratio box lowers like the unlinked one beside it.
    $figureClass = static fn (string $alt): string => (string) $xpath->query('//img[@alt="' . $alt . '"]/ancestor::figure[1]/@class')->item(0)?->nodeValue;
    if ( '' === $figureClass('Brand A') || $figureClass('Brand A') !== $figureClass('Brand B') ) {
        throw new RuntimeException($name . ": the linked ratio box must lower like the unlinked one:\n" . $markup);
    }
}

echo "Linked image percent padding box passed\n";
