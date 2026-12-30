<?php
declare(strict_types=1);

/**
 * core/table saves a <caption> as a plain <figcaption>, so rules naming the
 * caption by tag, class or place must follow it there (#10491).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

foreach ( array(
    'a caption rule'               => array( 'caption{font:900 34px Georgia,serif;padding-bottom:24px}', '', '>figcaption:not(be-t-0){font:900 34px Georgia,serif;padding-bottom:24px}', true ),
    'a phone rule'                 => array( '@media(max-width:600px){.hours caption{color:red}}', '', '>figcaption:not(be-t-0):not(.be-c-0){color:red}', true ),
    'a class that hides it'        => array( '.quiet{position:absolute;clip:rect(0 0 0 0)}', ' class="quiet"', '>figcaption:not(.be-c-0){position:absolute;clip:rect(0 0 0 0)}', true ),
    'inline style'                 => array( '', ' style="color:red"', '>figcaption{color:red!important}', true ),
    'the hidden attribute'         => array( '', ' hidden', '>figcaption{display:none}', true ),
    'the browser centres it'       => array( '', '', '>figcaption{text-align:center}', true ),
    'not over a narrower table'    => array( 'table{width:300px}', '', '>figcaption{text-align:center}', false ),
) as $case => [ $css, $attributes, $expected, $present ] ) {
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><h1>Shop</h1><table class="hours"><caption' . $attributes . '>Opening hours</caption>'
        . '<tr><th>Tuesday</th><td>10 to 6</td></tr><tr><th>Friday</th><td>10 to 8</td></tr></table></main></body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with($asset['path'], '.css') ? (string) $asset['content'] : '', $result['assets']));
    if ( $present !== str_contains($styles, $expected) ) {
        throw new RuntimeException($case . ': ' . ( $present ? 'missing ' : 'unexpected ' ) . $expected . "\n" . $styles);
    }
}
echo "Table caption author rules passed.\n";
