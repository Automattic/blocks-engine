<?php
/**
 * WordPress draws a solid border on every element whose inline style names a
 * border width. An inline width one device has without any border style draws
 * nothing in the source, so the record restored for that device says so.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$record = static function (string $css, string $mobile): string {
    $inline = htmlspecialchars((string) json_encode(array('mobile' => $mobile)), ENT_QUOTES);
    $markup = (string) (new HtmlTransformer())->transform('<html><head><style>.card{padding:4px;background:#eee}' . $css . '</style></head><body><main><div class="card" style="border-width:0px" data-blocks-engine-capture-device-inline="' . $inline . '"><h2>One</h2><p>Two</p></div></main></body></html>')->toArray()['serialized_blocks'];
    return 1 === preg_match('/"data-blocks-engine-capture-device-inline":("(?:[^"\\\\]|\\\\.)*")/', $markup, $match) ? (string) (json_decode((string) json_decode($match[1]), true)['mobile'] ?? '') : 'no record: ' . $markup;
};
foreach ( array(
    'a width without a style draws nothing'  => array('', 'border-width: 1px', true),
    'one side without a style draws nothing' => array('', 'color:red;border-top-width:1px;', true),
    'an author style keeps the border'       => array('.card{border-style:solid}', 'border-width: 1px', false),
    'an inline style keeps the border'       => array('', 'border-width:1px;border-style:dashed', false),
    'no width needs no statement'            => array('', 'color:red', false),
) as $case => [$css, $mobile, $stated] ) {
    $actual = $record($css, $mobile);
    if ( $stated !== str_contains($actual, 'border-style:none') || str_contains($actual, 'no record') ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$case}: {$actual}\n");
    }
}
if ( $failures > 0 ) {
    exit(1);
}
echo "device inline border without style ok\n";
