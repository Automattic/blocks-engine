<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A browser puts 1em above and below a figure and 40px beside it. Core's image
// block sets its own figure margins, so a figure the author leaves alone needs
// the browser's restated; one the author spaces does not.
$cases = array(
    'no margin rule' => array( '', true ),
    'one side set' => array( 'figure{margin-bottom:20px}', true ),
    'reset' => array( '*{margin:0}', false ),
    'own margin' => array( 'figure{margin:0 auto}', false ),
);
foreach ( $cases as $name => [ $css, $expected ] ) {
    $result = ( new HtmlTransformer() )->transform('<html><head><style>' . $css . '</style></head><body><main><figure><img src="a.jpg" width="200" height="150" alt="Bag"><figcaption>Bag</figcaption></figure></main></body></html>')->toArray();
    if ( $expected !== ( 1 === preg_match('/<figure class="[^"]*blocks-engine-lowered-figure\b/', $result['serialized_blocks']) ) ) {
        throw new RuntimeException("$name:\n" . $result['serialized_blocks']);
    }
}

echo "Figure browser margins passed\n";
