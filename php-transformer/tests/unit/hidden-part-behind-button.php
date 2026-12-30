<?php
declare(strict_types=1);

/** A part of the page that only a button's dropped script shows opens as a block, or stays readable. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$pair = static fn (int $n): string => '<h2><button type="button" aria-expanded="false" aria-controls="a' . $n . '">Question ' . $n . '</button></h2><div id="a' . $n . '" hidden><p>Answer ' . $n . '.</p></div>';
$button = '<button type="button" aria-expanded="false" aria-controls="m">More</button>';
$part = '<div id="m" hidden><p>More text.</p></div>';

$failures = 0;
foreach ( array(
    // Page body => number of blocks that open, and whether a part outside them stays hidden.
    'question in main'         => array( '<main><h1>Cafe</h1>' . $pair(1) . '<p>After</p></main>', 1, false ),
    'two questions in main'    => array( '<main><h1>Cafe</h1>' . $pair(1) . $pair(2) . '</main>', 2, false ),
    'two questions in section' => array( '<main><section>' . $pair(1) . $pair(2) . '</section></main>', 2, false ),
    'read more'                => array( '<main><p>Open daily.</p>' . $button . $part . '<p>After</p></main>', 1, false ),
    'part further down'        => array( '<main><div>' . $button . '</div><p>One.</p>' . $part . '</main>', 0, false ),
    'rule reads the place'     => array( '<style>main>h2{color:#c00}</style><main><h1>Cafe</h1>' . $pair(1) . '</main>', 0, false ),
    'menu in the header'       => array( '<header>' . $button . '<div id="m" hidden><a href="/a">A</a> <a href="/b">B</a></div></header><main><p>Text</p></main>', 0, true ),
    'hidden without a button'  => array( '<main><p>One.</p>' . $part . '</main>', 0, true ),
    'dialog'                   => array( '<main><p>One.</p>' . $button . '<div id="m" role="dialog" hidden><p>More text.</p></div></main>', 0, true ),
) as $case => [$body, $opens, $hidden] ) {
    $markup = ( new HtmlTransformer() )->transform('<!doctype html><html lang="en"><head><title>T</title></head><body>' . $body . '</body></html>')->toArray()['serialized_blocks'];
    $actual = array( preg_match_all('/<!-- wp:(?:details|accordion-item)\b/', $markup), 1 === preg_match('/<!-- wp:(?!accordion-panel)[^>]*"hidden":/', $markup) );
    if ( array( $opens, $hidden ) !== $actual ) {
        fwrite(STDERR, 'FAIL ' . $case . ': ' . json_encode($actual) . "\n" . $markup . PHP_EOL);
        ++$failures;
    }
}
if ( 0 < $failures ) {
    exit(1);
}
echo "hidden part behind a button: passed\n";
