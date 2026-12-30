<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$transform = static fn (string $body): string => (new HtmlTransformer())->transform(
    '<!doctype html><html><head><style>.t{font:20px/1.4em sans-serif}ul,ol{padding-left:1.3em}</style></head><body>' . $body . '</body></html>',
    array( 'source' => 'index.html' )
)->serializedBlocks;

$items = '';
foreach ( array( 'one' => 'First sheet', 'two' => 'Second sheet', 'three' => 'Third sheet' ) as $file => $label ) {
    $items .= '<li style="line-height:normal"><h2 class="t" style="font-size:16px;line-height:normal"><a href="/files/' . $file . '.pdf" target="_blank">' . $label . '</a></h2></li>';
}

// A list of downloads in the page's content is not a menu: it keeps its list,
// its items, and the heading that sets each line's height.
foreach ( array( 'main' => 'ul', 'article' => 'ol' ) as $region => $list ) {
    $markup = $transform("<$region><h1>Songs</h1><div><$list>$items</$list></div></$region>");
    $assert(! str_contains($markup, 'wp:navigation'), "A $list of linked headings in $region is not navigation.");
    $assert(1 === preg_match("/<$list\\b/", $markup) && 3 === preg_match_all('/<li\b/', $markup), "The $list keeps its three items.");
    $assert(3 === preg_match_all('/<h2 class="wp-block-heading t" style="font-size:16px;line-height:normal"><a href="[^"]+" target="_blank">/', $markup), "Each $list item keeps its heading, line height and link target.");
}

// The same list is still a menu in the header or in a menu landmark.
$assert(str_contains($transform("<header><div><ul>$items</ul></div></header><main><p>Text</p></main>"), 'wp:navigation'), 'A header list of linked headings is navigation.');
$assert(str_contains($transform("<main><nav><ul>$items</ul></nav><p>Text</p></main>"), 'wp:navigation'), 'A list of linked headings in a nav is navigation.');

fwrite(STDOUT, "content-list-of-linked-headings contract passed\n");
