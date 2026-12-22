<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A figure that lowers to a group keeps its captions where the source put
// them: before, between or after the rest of its content.
$source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/figure-caption-source-order.html');
$markup = (string) (new HtmlTransformer())->transform($source)->toArray()['serialized_blocks'];

$failures = array();
foreach ( array(
    'content after the caption' => array( '<!-- wp:image ', 'The photo credit line.', 'A note under the caption.' ),
    'content after a leading caption' => array( 'The table title.', 'The first row.', 'The second row.' ),
) as $case => $expected ) {
    $positions = array_map(static fn (string $text): int|false => strpos($markup, $text), $expected);
    $sorted = $positions;
    sort($sorted);
    if ( in_array(false, $positions, true) || $sorted !== $positions ) {
        $failures[] = $case . ' must follow source order: ' . $markup;
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo 'PASS: figure-caption-source-order' . PHP_EOL;
