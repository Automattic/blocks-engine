<?php
declare(strict_types=1);

/**
 * A bold or italic run keeps its tag, so a rule that styles the tag still
 * draws its box. The colour format inside must not draw it again (#10430).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$run = static function (string $css): string {
    $html = '<style>' . $css . '</style><main><h1>Home</h1><p class="brand"><b class="name">Dina</b> homes</p></main>';
    $markup = (string) ( ( new HtmlTransformer() )->transform($html, array( 'static_site' => true ))->toArray()['serialized_blocks'] ?? '' );

    return 1 === preg_match('/<b>.*?<\/b>/s', $markup, $match) ? $match[0] : $markup;
};

foreach ( array(
    'a tag rule draws the box'               => array( '.brand b{background:#ffd03b;padding:8px 13px}', '/#ffd03b|padding/', false ),
    'also when it changes on phones'         => array( '.brand b{padding:9px}@media(max-width:600px){.brand b{padding:2px}}', '/padding/', false ),
    'its text colour stays an editable format' => array( '.brand b{background:#ffd03b;color:#c00}', '/<mark[^>]*color:#c00/', true ),
    'a class the tag loses moves to the format' => array( '.name{background:#ffd03b;padding:8px 13px}', '/<mark[^>]*#ffd03b;padding:8px 13px/', true ),
) as $case => [ $css, $pattern, $expected ] ) {
    $markup = $run($css);
    if ( $expected !== ( 1 === preg_match($pattern, $markup) ) ) {
        throw new RuntimeException($case . ': ' . $markup);
    }
}
echo "Format tag box painted once passed.\n";
