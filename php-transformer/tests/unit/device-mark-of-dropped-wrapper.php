<?php
/**
 * A device mark on a link or wrapper that gets no block of its own moves to the
 * block of its content. Otherwise every device shows every device's copy.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$message}\n");
    }
};
$gate = '<style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="desktop"] [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="desktop"]){display:none!important}</style>';
$css = '<style>.k{position:relative}.btn{display:inline-block;padding:9px;background:red}</style>';
$blocks = static fn (string $body, string $head): string => (string) (new HtmlTransformer())->transform('<html><head>' . $head . $css . '</head><body><main><p>Before</p>' . $body . '<h3>After</h3></main></body></html>')->toArray()['serialized_blocks'];
$only = 'data-blocks-engine-capture-device-only="mobile"';
$image = '<img alt="A" src="/media/a.avif" style="width:248px;height:100px">';

foreach ( array(
    'a linked image'            => "<a href=\"/p/\" {$only}>{$image}</a>",
    'an image in a linked box'  => "<a href=\"/p/\" {$only}><div class=\"k\">{$image}</div></a>",
    'an image in a plain box'   => "<div {$only}>{$image}</div>",
    'an image in a kept box'    => "<div class=\"k\" {$only}>{$image}</div>",
    'a paragraph'               => "<div {$only}><p>t</p></div>",
    'a heading'                 => "<div {$only}><h2>t</h2></div>",
    'a list'                    => "<div {$only}><ul><li>t</li></ul></div>",
    'a video'                   => "<div {$only}><video src=\"/a.mp4\" controls></video></div>",
    'a linked box of text'      => "<a href=\"/p/\" {$only}><div class=\"k\"><p>t</p></div></a>",
) as $case => $body ) {
    $selected = $blocks($body, $gate);
    // The class is named in the block's attributes and on its saved root.
    $assert(2 === substr_count($selected, 'blocks-engine-device-only-mobile'), "{$case} is marked once: {$selected}");
    $assert(! str_contains($selected, 'class=""'), "{$case} keeps no empty class: {$selected}");
    $assert(1 === substr_count($blocks($body, ''), '"blockVisibility"'), "{$case} is marked once as core block visibility");
}

$hidden = $blocks("<a href=\"/p/\" data-blocks-engine-capture-device-hide=\"mobile\">{$image}</a>", $gate);
$assert(str_contains($hidden, 'blocks-engine-device-hide-mobile'), 'a hide mark moves too: ' . $hidden);

$button = $blocks("<div class=\"k\" {$only}><a class=\"btn\" href=\"/p/\">Call</a></div>", $gate);
$assert(str_contains($button, 'href="/p/"') && str_contains($button, '>Call</a>'), 'a button in a marked box keeps its link and label: ' . $button);

$shared = $blocks("<div>{$image}<div {$only}><p>t</p></div></div>", $gate);
$assert(1 === preg_match('/<!-- wp:image (\{.*?\}) -->/', $shared, $attributes) && ! str_contains($attributes[1], 'device-only'), 'a neighbour of the marked box is not marked: ' . $shared);

if ( $failures > 0 ) {
    exit(1);
}
echo "device mark of a dropped wrapper ok\n";
