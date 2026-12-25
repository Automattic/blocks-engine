<?php
declare(strict_types=1);

/**
 * Issue #9859: core/media-text pads its content element (`0 8%`). A two-column
 * source row has no such element, so the import paints only the padding the
 * source's text column has, once.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if ( ! $condition ) {
        throw new RuntimeException($message . ( '' === $detail ? '' : "\n" . $detail ));
    }
};

$row = '.about .container{display:flex;justify-content:space-between;align-items:center}.about .container .div_text{width:67%}.div_img{width:30%}'
    . '@media (max-width:992px){.about .container{flex-direction:column}.about .container .div_text{width:100%}}';
$text = '<div class="div_text"><h2>Title</h2><p>Text</p></div>';
$bare = '<div><h2>Title</h2><p>Text</p></div>';
$media = '<div class="div_img"><img src="a.jpg" alt=""></div>';
$core = '<div class="wp-block-media-text"><figure class="wp-block-media-text__media"><img src="a.jpg" alt=""></figure><div class="wp-block-media-text__content"><p>One</p><p>Two</p></div></div>';
$reset = '.wp-block-media-text:where(.blocks-engine-media-text-source-padding)>.wp-block-media-text__content{padding:0}';

// `block`: the row becomes core/media-text. `reset`: core's padding is cancelled.
$cases = array(
    'media on the right' => array( 'css' => $row, 'html' => $text . $media, 'block' => true, 'reset' => true, 'contains' => 'has-media-on-the-right' ),
    'media on the left' => array( 'css' => $row, 'html' => $media . $text, 'block' => true, 'reset' => true ),
    'padding on the column class stays with the column' => array( 'css' => $row . '.div_text{padding:10px 20px}', 'html' => $text . $media, 'block' => true, 'reset' => true, 'contains' => '__content"><!-- wp:group {"className":"div_text ' ),
    'inline padding stays with the column' => array( 'css' => $row, 'html' => $media . '<div style="padding:10px"><h2>Title</h2><p>Text</p></div>', 'block' => true, 'reset' => true, 'contains' => 'padding-top:10px;padding-right:10px;padding-bottom:10px;padding-left:10px' ),
    // These rules find the column by its place in the row, which the content
    // element would take: the row keeps its own two boxes.
    'padding through a child combinator' => array( 'css' => $row . '.container>.div_text{padding:10px}', 'html' => $text . $media, 'block' => false, 'reset' => false ),
    'padding through a sibling combinator' => array( 'css' => $row . '.container>*+*{padding:10px}', 'html' => $media . $bare, 'block' => false, 'reset' => false ),
    'padding through a position at one breakpoint' => array( 'css' => $row . '@media (max-width:600px){.container :nth-child(2){padding:10px}}', 'html' => $media . $bare, 'block' => false, 'reset' => false ),
    'a zero through a child combinator changes nothing' => array( 'css' => $row . '.container>.div_text{padding:0}', 'html' => $text . $media, 'block' => true, 'reset' => true ),
    // A right-to-left row stays a group, which core does not pad.
    'right to left' => array( 'css' => $row, 'html' => $text . $media, 'dir' => 'rtl', 'block' => false, 'reset' => false ),
    'core markup laid out by core keeps core padding' => array( 'css' => '', 'html' => $core, 'block' => true, 'reset' => false ),
    'core markup whose page states the padding' => array( 'css' => '.wp-block-media-text{display:grid;grid-template-columns:50% 1fr}.wp-block-media-text>.wp-block-media-text__content{padding:0 8%}', 'html' => $core, 'block' => true, 'reset' => true, 'contains' => 'padding-right:8%' ),
);

foreach ( $cases as $name => $case ) {
    $result = ( new HtmlTransformer() )->transform('<!doctype html><html dir="' . ( $case['dir'] ?? 'ltr' ) . '"><head><style>' . $case['css'] . '</style></head><body><section class="about"><div class="container">' . $case['html'] . '</div></section></body></html>')->toArray();
    $markup = (string) $result['serialized_blocks'];
    $assert($case['block'] === str_contains($markup, '<!-- wp:media-text'), $name . ': the row ' . ( $case['block'] ? 'becomes' : 'does not become' ) . ' core/media-text.', $markup);
    $assert(! isset($case['contains']) || str_contains($markup, $case['contains']), $name . ': the markup carries ' . ( $case['contains'] ?? '' ) . '.', $markup);

    // Ahead of the author's rules, so one of the same weight still wins, and
    // in both the editor and the front end.
    $sheets = array_filter($result['assets'], static fn (array $asset): bool => str_contains((string) ( $asset['content'] ?? '' ), $reset));
    $assert(( $case['reset'] ? 1 : 0 ) === count($sheets), $name . ': core\'s content padding is ' . ( $case['reset'] ? 'cancelled once.' : 'left alone.' ));
    foreach ( $sheets as $sheet ) {
        $assert('before-author' === $sheet['stylesheet_placement'] && 'both' === $sheet['stylesheet_target'], $name . ': the reset precedes author CSS in the editor and on the front end.');
    }
}

echo "media-text source padding ok\n";
