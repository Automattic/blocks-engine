<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
$photo = '<noscript><img src="tea.jpg" width="300" height="200" alt="Tea"></noscript>';
$cases = array(
    'text in a form'           => array( '<form action="#" method="post"><label>Name<input name="n"></label><noscript>Enable JavaScript.</noscript><button type="submit">Send</button></form>', 0 ),
    'text between paragraphs'  => array( '<p>One</p><noscript><p>Enable JavaScript.</p></noscript><p>Two</p>', 0 ),
    'tracking pixel'           => array( '<p>One</p><noscript><img height="1" width="1" src="https://example.com/tr?id=1"></noscript>', 0 ),
    'photo behind placeholder' => array( '<div><span class="placeholder"></span>' . $photo . '</div>', 1 ),
    'copy of a photo in a box' => array( '<div><div class="frame"><img src="tea.jpg?w=600" width="300" height="200" alt="Tea"></div>' . $photo . '</div>', 1 ),
    'photo beside another'     => array( '<div>' . $photo . '<div class="frame"><img src="cup.jpg" width="300" height="200" alt="Cup"></div></div>', 2 ),
    'copy of a lazy photo'     => array( '<div><img data-src="tea.jpg" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="300" height="200" alt="Tea">' . $photo . '</div>', 1 ),
);
foreach ( $cases as $label => $case ) {
    $markup = (string) ( (new HtmlTransformer())->transform('<main><h1>Tea</h1>' . $case[0] . '</main>')->toArray()['serialized_blocks'] ?? '' );
    if ( str_contains($markup, 'Enable JavaScript') || $case[1] !== substr_count($markup, '<img ') ) {
        ++$failures;
        fwrite(STDERR, "FAIL: {$label}: {$markup}\n");
    }
}
if ( $failures > 0 ) {
    exit(1);
}
echo "Noscript content passed.\n";
