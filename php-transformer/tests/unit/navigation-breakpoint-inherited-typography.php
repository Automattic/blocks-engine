<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\CssCascade;

// The per-instance link rule outranks the menu's own breakpoint rules, so it
// must resolve to the source's link size at every width.
$cases = array(
    // Issue #5254: links inherit a size the nav changes at a breakpoint.
    'inherited from the nav' => array(
        'nav{font-size:12px}@media(max-width:600px){nav{font-size:10px}}',
        array( 1440 => '12px', 390 => '10px' ),
    ),
    // A later rule under another condition must not hide an earlier variant.
    'separate breakpoints' => array(
        'nav a{font-size:15px}@media (min-width:1051px){nav a{font-size:17px}}@media (761px <= width < 1051px){nav a{font-size:16px}}@media (max-width:450px){nav a{font-size:14px}}',
        array( 1440 => '17px', 768 => '16px', 600 => '15px', 390 => '14px' ),
    ),
    'narrower breakpoint returns to the resting size' => array(
        'nav a{font-size:15px}@media(max-width:1000px){nav a{font-size:13px}}@media(max-width:600px){nav a{font-size:15px}}',
        array( 1440 => '15px', 768 => '13px', 390 => '15px' ),
    ),
    'wider breakpoint is more specific' => array(
        'nav a{font-size:15px}@media(max-width:1000px){header nav a{font-size:13px}}@media(max-width:600px){nav a{font-size:12px}}',
        array( 1440 => '15px', 768 => '13px', 390 => '13px' ),
    ),
    'condition stated again later' => array(
        'nav a{font-size:15px}@media(max-width:1000px){nav a{font-size:13px}}@media(max-width:600px){nav a{font-size:12px}}@media(max-width:1000px){nav a{font-size:14px}}',
        array( 1440 => '15px', 768 => '14px', 390 => '14px' ),
    ),
    'nearer box wins over a later rule on the nav' => array(
        'nav{font-size:15px}@media(max-width:1000px){nav a{font-size:13px}}@media(max-width:600px){nav{font-size:12px}}',
        array( 1440 => '15px', 768 => '13px', 390 => '13px' ),
    ),
    'properties ranked in opposite orders' => array(
        'nav a{font-size:15px;letter-spacing:1px}@media(max-width:1000px){nav a{font-size:13px}header nav a{letter-spacing:2px}}@media(max-width:600px){nav a{letter-spacing:3px}header nav a{font-size:12px}}',
        array( 1440 => '15px', 768 => '13px', 390 => '12px' ),
        array( 1440 => '1px', 768 => '2px', 390 => '2px' ),
    ),
);

$failures = array();
foreach ( $cases as $name => $case ) {
    $html = '<!doctype html><html><head><style>nav{display:flex;gap:30px}' . $case[0] . '</style></head><body><header><a href="#">Brand</a><nav><a href="#one">One</a><a href="#two">Two</a><a href="#three">Three</a></nav></header><main><p>Body</p></main></body></html>';
    $result = (new HtmlTransformer())->transform($html, array())->toArray();
    $css = implode("\n", array_column($result['assets'], 'content'));
    foreach ( array( 'font-size' => $case[1], 'letter-spacing' => $case[2] ?? array() ) as $property => $expected ) {
        $actual = array_fill_keys(array_keys($expected), '');
        (new CssStylesheetTransformer())->visitStyleRules($css, static function (string $prelude, string $body, array $conditions) use (&$actual, $property): void {
            if ( ! str_contains($prelude, 'blocks-engine-navigation-instance-') || ! str_contains($prelude, '.wp-block-navigation-item__content') || ! preg_match('/' . $property . ':([^;}]+)/', $body, $match) ) {
                return;
            }
            foreach ( array_keys($actual) as $width ) {
                foreach ( $conditions as $condition ) {
                    if ( ! preg_match('/^@media\s*(.+)$/is', $condition, $media) || ! CssCascade::mediaConditionApplies($media[1], (float) $width) ) {
                        continue 2;
                    }
                }
                $actual[ $width ] = trim($match[1]);
            }
        });
        if ( $expected !== $actual ) {
            $failures[] = $name . ': ' . $property . ' resolves to ' . json_encode($actual) . ', expected ' . json_encode($expected);
        }
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode("\nFAIL: ", $failures) . "\n");
    exit(1);
}
echo "navigation breakpoint inherited typography passed\n";
