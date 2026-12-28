<?php
/**
 * A sheet the capture limits to phones does not decide the desktop's styles.
 *
 * A builder's phone page can realign every text with an important rule. The
 * browser never applies it on a desktop, so the author's own alignment stands
 * there. Markup only phones show still reads its own sheet.
 */
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$page = static fn (string $devices, string $wrapper): string => '<!doctype html><html><head>'
    . '<style data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">#t *{text-align:left!important}</style></head><body><main>'
    . '<div id="t"' . $wrapper . '><h2 style="text-align:center"><a href="/news">News</a></h2></div><p>After</p></main></body></html>';

$failures = array();
foreach ( array(
    'a phone sheet, shared markup' => array( 'mobile', '', true ),
    'a phone sheet, desktop document' => array( 'mobile', ' data-blocks-engine-capture-device-document="desktop"', true ),
    'a phone sheet, phone-only markup' => array( 'mobile', ' data-blocks-engine-capture-device-only="mobile"', false ),
    'a desktop sheet, shared markup' => array( 'desktop mobile', '', false ),
) as $case => list( $devices, $wrapper, $centered ) ) {
    $blocks = ( new HtmlTransformer() )->transform($page($devices, $wrapper))->toArray()['serialized_blocks'];
    if ( $centered !== str_contains($blocks, 'has-text-align-center') ) {
        $failures[] = $case . ': heading must ' . ( $centered ? '' : 'not ' ) . "be centered\n" . $blocks;
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "device sheet cascade: ok\n";
