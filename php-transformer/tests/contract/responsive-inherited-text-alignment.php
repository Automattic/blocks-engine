<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A centred row whose text cell switches to left alignment at a breakpoint.
// Lifting the row's resting `center` onto the generated paragraph as
// `has-text-align-center` would freeze the narrow-viewport value and silence
// the cell's media rule at wide viewports.
$fixture = static function (string $cellRules): string {
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Footer</title><style>'
        . '.row{display:flex;flex-wrap:wrap;align-items:center;text-align:center;max-width:1200px;margin:0 auto}'
        . '.cell{flex:1 1 100%;color:#999;font-size:14px}'
        . '@media (min-width:1024px){.cell{flex-basis:0%}}'
        . $cellRules
        . '</style></head><body><footer><section><div class="row">'
        . '<div class="cell"><div class="details"><p style="margin:0"><span>Copyright notice text</span></p></div></div>'
        . '<div class="cell"></div>'
        . '</div></section></footer></body></html>';
};

$failures = array();
foreach ( array(
    'responsive cell' => array( '@media (min-width:1024px){.details{text-align:left}}', false ),
    'static cell control' => array( '.details{font-weight:400}', true ),
) as $case => [$rules, $expectLift] ) {
    $markup = (string) (( new HtmlTransformer() )->transform($fixture($rules))->toArray()['serialized_blocks'] ?? '');
    if ( 1 !== preg_match('/<!-- wp:paragraph(?: (\{.*?\}))? -->\s*<p\b([^>]*)>/', $markup, $match) ) {
        $failures[] = "$case: paragraph is present\n$markup";
        continue;
    }
    $attrs = json_decode($match[1] ?? '{}', true) ?? array();
    $lifted = 'center' === ($attrs['style']['typography']['textAlign'] ?? '') && str_contains($match[2], 'has-text-align-center');
    if ( $expectLift !== $lifted ) {
        $failures[] = $case . ': ' . ( $expectLift ? 'inherited centre is lifted' : 'resting centre is not frozen over the responsive rule' ) . "\n$markup";
    }
    if ( ! $expectLift && 1 !== preg_match('/@media[^{]*min-width:\s*1024px[^{]*\{[^}]*text-align:\s*left/', (string) json_encode(( new HtmlTransformer() )->transform($fixture($rules))->toArray(), JSON_UNESCAPED_SLASHES)) ) {
        $failures[] = "$case: responsive left alignment stays in the generated stylesheet";
    }
}

// A sheet the capture limits to one device keeps its authored media, so its
// rules carry no condition. A heading only the phone sheet centres stays where
// the desktop sheet leaves it; one every device centres is still lifted.
$sheet = static fn (string $devices, string $css): string => '<style media="not all" data-blocks-engine-capture-device-style="' . $devices . '" data-blocks-engine-capture-source-media="all">' . $css . '</style>';
foreach ( array(
    'phone sheet centres' => array( $sheet('desktop', '#box{width:600px}') . $sheet('mobile', '#box *{text-align:center !important}'), false ),
    'every sheet centres' => array( $sheet('desktop', '#box *{text-align:center}') . $sheet('mobile', '#box *{text-align:center}'), true ),
) as $case => [$sheets, $expectLift] ) {
    $markup = (string) (( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<!doctype html><html lang="en"><head><title>Trips</title>' . $sheets
            . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop")</script></head>'
            . '<body><main><div id="box"><h2 style="font-size:40px">Travel together</h2></div></main></body></html>' ),
    ))->toArray()['serialized_blocks'] ?? '');
    if ( ! str_contains($markup, 'Travel together</h2>') || $expectLift !== str_contains($markup, 'has-text-align-center') ) {
        $failures[] = $case . ': ' . ( $expectLift ? 'the shared centre is lifted' : 'the centre of one device is not frozen for all' ) . "\n$markup";
    }
}

// The phone sheet repeats a paragraph's inline centre as important. That sheet
// does not load on other devices, so the block still has to state the centre.
// An important rule with another value does override the inline one.
foreach ( array(
    'phone sheet repeats the inline centre' => array( $sheet('mobile', '#credit *{text-align:center !important}'), true ),
    'every sheet overrides the inline centre' => array( '<style>#credit *{text-align:left !important}</style>', false ),
) as $case => [$sheets, $expectCentre] ) {
    $page = static fn (string $title): string => '<!doctype html><html lang="en"><head><title>' . $title . '</title>' . $sheet('desktop', '#credit{width:600px}') . $sheets
        . '<script data-blocks-engine-capture-device-selection="">document.documentElement.setAttribute("data-blocks-engine-capture-selected-document","desktop")</script></head>'
        . '<body><main><h1>' . $title . '</h1><p>About ' . $title . '</p></main><footer><div id="credit"><p style="text-align:center"><span>Credit line</span></p></div></footer></body></html>';
    $plan = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => $page('Home'), 'trips.html' => $page('Trips') ),
    ))->toArray()['source_reports']['wordpress_site_plan'];
    $parts = implode("\n", array_column($plan['template_parts'], 'canonical_block_markup'));
    if ( 1 !== preg_match('/<!-- wp:paragraph(?: (\{.*?\}))? -->\s*<p\b([^>]*)>(?:(?!<\/p>).)*Credit line/s', $parts, $match) ) {
        $failures[] = "$case: the shared footer holds the paragraph\n$parts";
        continue;
    }
    $attrs = json_decode($match[1] ?: '{}', true) ?? array();
    $centred = 'center' === ( $attrs['style']['typography']['textAlign'] ?? '' ) && str_contains($match[2], 'has-text-align-center');
    if ( $expectCentre !== $centred ) {
        $failures[] = $case . ': ' . ( $expectCentre ? 'the paragraph states its centre' : 'the paragraph does not state the hidden centre' ) . "\n$parts";
    }
}

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo "Responsive inherited text alignment contracts passed.\n";
