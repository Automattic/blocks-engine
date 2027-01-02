<?php
declare(strict_types=1);

/**
 * A browser gives the last `<br>` of a text no line of its own, but RichText
 * pads a value that ends in one, so the editor showed an empty line the page
 * does not have. That break goes. Breaks that show stay, and of two at the end
 * the empty line between them stays as a zero-width space (#11217).
 *
 * Each case: source, the text expected of its first text block. The text shows
 * each break as `|`, a zero-width space as `~` and an image as `[img]`.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$image = '<img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7" alt="" width="20" height="30">';
$floated = str_replace('<img', '<img style="float:left"', $image);
$cases = array(
    // The last break shows nothing.
    'heading' => array('<h1>When to come<br></h1>', 'When to come'),
    'paragraph' => array('<p>When to come<br></p>', 'When to come'),
    'list item' => array('<ul><li>When to come<br></li></ul>', 'When to come'),
    'list item before a list' => array('<ul><li>When to come<br><ul><li>Inner</li></ul></li></ul>', 'When to come'),
    'inside an inline' => array('<p><mark>When to come<br></mark></p>', 'When to come'),
    'inside nested inlines' => array('<h2><span style="color:red"><strong>When to come<br></strong></span></h2>', 'When to come'),
    'after an inline' => array('<p><span style="color:red">When to come</span><br></p>', 'When to come'),
    'white space behind' => array("<p>When to <b>come<br> </b>\n <!-- note --> </p>", 'When to come'),
    'empty inline behind' => array('<p>When to come<br><span> </span></p>', 'When to come'),
    'after an earlier line' => array('<p>When<br>to come<br></p>', 'When|to come'),
    'padded inline' => array('<p><span style="padding:0 9px;background:red">When to come<br></span></p>', 'When to come'),
    'after an inline-block' => array('<p>When <span style="display:inline-block;padding:4px">to come</span><br></p>', 'When to come'),
    'end of an inline-block' => array('<p>When <span style="display:inline-block;padding:4px">to come<br></span></p>', 'When to come'),
    'text beside a float' => array('<p>' . $floated . 'When to come<br></p>', '[img]When to come'),
    'positioned ::after' => array('<h2 class="line">When to come<br></h2>', 'When to come'),
    'text before a block' => array('<div>When <b>to</b> come<br><p>Next</p></div>', 'When to come'),
    'text of a flex item' => array('<div style="display:flex">When to come<br></div>', 'When to come'),
    // Its inline is taller than the text, and so is the line it ends.
    'alone in an inline' => array('<p>When to come<span style="font-size:40px"><br></span></p>', 'When to come~'),
    // One empty line shows, not two.
    'two breaks' => array('<p>When to come<br><br></p>', 'When to come|~'),
    'two breaks in inlines' => array('<p>When to come<b><br></b><i style="font-size:30px"><br></i></p>', 'When to come|~'),
    'three breaks in a list item' => array('<ul><li>When to come<br><br> <br></li></ul>', 'When to come||~'),
    'two breaks before a block' => array('<div>When to come<br><br><p>Next</p></div>', 'When to come|~'),
    // The break shows.
    'text behind' => array('<p>When<br>to come</p>', 'When|to come'),
    'no-break space behind' => array('<p>When to come<br>&nbsp;</p>', "When to come|\u{00A0}"),
    'image behind' => array('<p>When to come<br>' . $image . '</p>', 'When to come|[img]'),
    'floated image behind' => array('<p>When to come<br>' . $floated . '</p>', 'When to come|[img]'),
    'inline-block behind' => array('<p>When to come<br><span style="display:inline-block;width:20px;height:30px;background:red"></span></p>', 'When to come|'),
    'generated box behind' => array('<p class="more">When to come<br></p>', 'When to come|'),
    'text behind the paragraph' => array('<div><p style="display:inline">When to come<br></p><p style="display:inline">Next</p></div>', 'When to come|'),
    'clearing break' => array('<p>' . $floated . 'When to come<br style="clear:both"></p>', '[img]When to come|'),
    'kept white space' => array('<p style="white-space:pre-wrap">When to come<br> </p>', 'When to come| '),
    'kept line endings' => array("<p style=\"white-space:pre\">When to come<br>\n</p>", "When to come|\n"),
    // The break is the line.
    'break only' => array('<p><br></p>', '~'),
    'break only in an inline' => array('<p><b><br></b></p>', '~'),
    'two breaks only' => array('<p><br><br></p>', '~|~'),
    'break beside a float' => array('<p>' . $floated . '<br></p>', '[img]|'),
);
$css = 'body{font:16px/24px serif;width:600px}p,h1,h2,ul{margin:0}.line{position:relative}.line::after{content:"";position:absolute;left:0;bottom:0;width:20px;height:2px;background:red}.more::after{content:"more"}';
$failures = array();
$pages = array();
foreach ( $cases as $label => [$source, $expected] ) {
    $result = (new HtmlTransformer())->transform('<!doctype html><html><head><style>' . $css . '</style></head><body><main>' . $source . '</main></body></html>')->toArray();
    $markup = (string) $result['serialized_blocks'];
    $sheets = array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null));
    $pages[$label] = array( 'source' => $source, 'css' => $css, 'markup' => $markup, 'converted' => implode("\n", array_column($sheets, 'content')) );
    $text = 1 === preg_match('/<(p|h[1-6]|li)\b[^>]*>(.*?)(?:<\/\1>|<!-- |<ul\b)/s', $markup, $match) ? $match[2] : '';
    $text = strip_tags((string) preg_replace(array( '/<br\b[^>]*>/', '/<img\b[^>]*>/' ), array( '|', '[img]' ), $text));
    $text = str_replace("\u{200B}", '~', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ( $expected !== $text ) {
        $failures[] = $label . ': expected ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ', got ' . json_encode($text, JSON_UNESCAPED_UNICODE) . "\n" . $markup;
    }
    if ( 'pass' !== ($result['source_reports']['wp_block_validity']['status'] ?? '') ) {
        $failures[] = $label . ': the blocks are not valid';
    }
}
// The browser test measures the same cases.
if ( isset($argv[1]) ) {
    file_put_contents($argv[1], json_encode(array( 'cases' => $pages ), JSON_THROW_ON_ERROR));
}
if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "last line break: passed\n";
