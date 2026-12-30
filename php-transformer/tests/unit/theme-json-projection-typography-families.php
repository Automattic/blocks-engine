<?php
declare(strict_types=1);

/**
 * Unit tests for theme.json typography-family projection.
 *
 * Plain-PHP test script in the style of tests/unit/theme-json-projection-blockgap-optin.php —
 * no PHPUnit. Source typography is routinely declared through custom properties
 * (`body{font-family:var(--font-sans)}`, `h1,h2,h3,h4,h5,h6{font-family:var(--font-serif)}`
 * defined by `:root{--font-sans:…;--font-serif:…}`) and, in Tailwind v4 output,
 * nested inside `@layer base`. The projection must resolve those references,
 * register the captured families as settings.typography.fontFamilies — including
 * class-scoped stacks that never project as Global Styles — and set body versus
 * heading styles.typography.fontFamily from global-element capture evidence.
 * Duplicate resolved stacks collapse to one preset; unused custom properties
 * never register. Otherwise the generated theme cannot represent the source
 * typefaces in the block editor even though the frontend renders them through
 * the copied author CSS.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ThemeJsonProjection;

$failures = 0;
$passes   = 0;

$assert = static function (bool $condition, string $message, string $detail = '') use (&$failures, &$passes): void {
    if ( $condition ) {
        ++$passes;
        return;
    }

    ++$failures;
    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
};

$project = static fn( array $assets ): array => ( new ThemeJsonProjection() )->project( $assets );

$cssAsset = static fn( string $css, string $path = 'assets/styles.css' ): array => array( 'kind' => 'css', 'source_path' => $path, 'content' => $css );

// ---------------------------------------------------------------------------
// 1. Body and heading families declared through custom properties inside a
//    cascade layer project into settings.typography.fontFamilies and the
//    matching styles.typography.fontFamily values.
// ---------------------------------------------------------------------------
$projection = $project( array( $cssAsset(
    '@layer base{:root{--font-sans:"Inter",system-ui,sans-serif;--font-serif:"Cormorant Garamond",Georgia,serif}'
    . 'body{color:#111;font-family:var(--font-sans)}'
    . 'h1,h2,h3,h4,h5,h6{font-family:var(--font-serif);letter-spacing:-.02em;font-weight:500}}'
) ) );
$theme = $projection['theme'];
$families = $theme['settings']['typography']['fontFamilies'] ?? array();
$assert(
    2 === count( $families ) && array( 'Cormorant Garamond', 'Inter' ) === array_column( $families, 'name' ),
    '1: both captured families register as settings.typography.fontFamilies with readable names',
    json_encode( $families )
);
$stackByPrimaryFamily = array();
foreach ( $families as $family ) {
    $stackByPrimaryFamily[ str_contains( (string) $family['fontFamily'], 'Inter' ) ? 'body' : 'heading' ] = (string) $family['fontFamily'];
}
$assert(
    '"Inter",system-ui,sans-serif' === ( $stackByPrimaryFamily['body'] ?? '' ) && '"Cormorant Garamond",Georgia,serif' === ( $stackByPrimaryFamily['heading'] ?? '' ),
    '1b: the registered fontFamily stacks are the resolved source stacks, not var() tokens',
    json_encode( $stackByPrimaryFamily )
);
$bodyFamily = (string) ( $theme['styles']['typography']['fontFamily'] ?? '' );
$assert(
    str_starts_with( $bodyFamily, 'var:preset|font-family|' ) && str_contains( $projection['presets']['font-family'][ $stackByPrimaryFamily['body'] ] ?? '', preg_replace( '/^var:preset\|font-family\|/', '', $bodyFamily ) ),
    '1c: the body style references the Inter family preset',
    $bodyFamily
);
foreach ( array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ) as $element ) {
    $headingFamily = (string) ( $theme['styles']['elements'][ $element ]['typography']['fontFamily'] ?? '' );
    $expectedSlug  = (string) ( $projection['presets']['font-family'][ $stackByPrimaryFamily['heading'] ] ?? '' );
    $assert(
        'var:preset|font-family|' . $expectedSlug === $headingFamily && 'var:preset|font-family|' . $expectedSlug !== $bodyFamily,
        "1d: $element styles reference the heading family preset",
        $headingFamily
    );
}

// ---------------------------------------------------------------------------
// 2. The projected typography survives the theme.json JSON round trip without
//    leaking an unresolved var() token anywhere.
// ---------------------------------------------------------------------------
$encoded = json_decode( (string) json_encode( $theme, JSON_UNESCAPED_SLASHES ), true );
$assert(
    is_array( $encoded['settings']['typography']['fontFamilies'] ?? null ) && is_string( $encoded['styles']['typography']['fontFamily'] ?? null ),
    '2: the projected typography round-trips through theme.json JSON'
);
$assert(
    ! str_contains( (string) json_encode( $encoded ), 'var(--' ),
    '2b: no unresolved var() reference reaches the generated theme.json',
    (string) json_encode( $encoded )
);

// ---------------------------------------------------------------------------
// 3. A font-family that stays unresolved after variable expansion is never
//    projected, not even as a literal var() token.
// ---------------------------------------------------------------------------
$unresolved = $project( array( $cssAsset( 'body{font-family:var(--missing-font)}' ) ) )['theme'];
$assert(
    ! isset( $unresolved['settings']['typography'] ) && ! isset( $unresolved['styles']['typography']['fontFamily'] ),
    '3: an unresolvable font var() projects nothing',
    json_encode( $unresolved['styles'] ?? null )
);

// ---------------------------------------------------------------------------
// 4. A conditional (media) font-family override keeps the property source-owned
//    as a style while the used stacks still register as editor-facing families.
// ---------------------------------------------------------------------------
$conditional = $project( array( $cssAsset(
    ':root{--font-body:"Lora",serif}body{font-family:var(--font-body)}@media (max-width:600px){body{font-family:Georgia,serif}}'
) ) )['theme'];
$assert(
    ! isset( $conditional['styles']['typography']['fontFamily'] ),
    '4: a media-conditioned family override blocks style projection of that property',
    json_encode( $conditional['styles']['typography'] ?? null )
);
$assert(
    array( 'Lora', 'Georgia' ) === array_column( $conditional['settings']['typography']['fontFamilies'] ?? array(), 'name' ),
    '4b: used stacks still register as editor-facing families',
    json_encode( $conditional['settings']['typography']['fontFamilies'] ?? null )
);

// ---------------------------------------------------------------------------
// 5. The same target and property declared under two different cascade layers
//    stays source-owned because layer priority decides the winner.
// ---------------------------------------------------------------------------
$layered = $project( array( $cssAsset(
    'body{font-family:Georgia,serif}@layer base{body{font-family:var(--font-body)}}:root{--font-body:"Lora",serif}'
) ) )['theme'];
$assert(
    ! isset( $layered['styles']['typography']['fontFamily'] ),
    '5: cross-layer font-family conflicts stay authored-CSS owned',
    json_encode( $layered['styles']['typography'] ?? null )
);

// ---------------------------------------------------------------------------
// 6. CSS-wide keywords carry style values but never register as presets.
// ---------------------------------------------------------------------------
$keywords = $project( array( $cssAsset(
    'h1{font-size:inherit}h2{font-size:inherit}a{color:inherit}button{color:inherit}'
) ) )['theme'];
$assert(
    array() === ( $keywords['settings']['typography']['fontSizes'] ?? array() ) && array() === ( $keywords['settings']['color']['palette'] ?? array() ),
    '6: CSS-wide keywords never become editor-facing presets',
    json_encode( array( $keywords['settings']['typography']['fontSizes'] ?? null, $keywords['settings']['color']['palette'] ?? null ) )
);
$assert(
    'inherit' === ( $keywords['styles']['elements']['h1']['typography']['fontSize'] ?? null ),
    '6b: the keyword still projects as the literal style value it resolves to'
);

// ---------------------------------------------------------------------------
// 7. @font-face rules backed by an already-materialized woff2 asset attach as
//    fontFace records on the family preset that names the typeface; remote
//    sources stay authored-CSS owned.
// ---------------------------------------------------------------------------
$facedProjection = $project( array(
    $cssAsset( '@font-face{font-family:"Lora";font-style:normal;font-weight:400;src:url(fonts/lora.woff2) format("woff2");unicode-range:U+0000-00FF,U+0131}@font-face{font-family:Lora;font-style:italic;font-weight:400;src:url(fonts/lora-italic.woff2);unicode-range:U+0100-024F}@font-face{font-family:"Remote";src:url(https://fonts.example.test/remote.woff2)}body{font-family:Lora,serif}h1{font-family:"Remote",serif}' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/lora.woff2', 'target_path' => 'assets/fonts/lora.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/lora-italic.woff2', 'target_path' => 'assets/fonts/lora-italic.woff2', 'mime_type' => 'font/woff2' ),
) );
$faced    = $facedProjection['theme'];
$families = $faced['settings']['typography']['fontFamilies'] ?? array();
$lora = null;
foreach ( $families as $family ) {
    if ( 'Lora' === ( $family['name'] ?? '' ) ) {
        $lora = $family;
    }
}
$assert(
    is_array( $lora ) && array(
        array( 'family' => 'Lora', 'src' => 'file:./assets/fonts/lora.woff2', 'fontStyle' => 'normal', 'fontWeight' => '400' ),
        array( 'family' => 'Lora', 'src' => 'file:./assets/fonts/lora-italic.woff2', 'fontStyle' => 'italic', 'fontWeight' => '400' ),
    ) === array_map( static fn( array $face ): array => array_intersect_key( $face, array_flip( array( 'family', 'src', 'fontStyle', 'fontWeight' ) ) ), $lora['fontFace'] ?? array() ),
    '7: materialized woff2 faces attach to the Lora family preset',
    json_encode( $lora ?? null )
);
$assert(
    array('U+0000-00FF, U+0131', 'U+0100-024F') === array_column($lora['fontFace'] ?? array(), 'unicodeRange'),
    '7a: theme.json keeps each materialized face restricted to its authored Unicode subsets'
);
$remote = null;
foreach ( $families as $family ) {
    if ( str_contains( (string) ( $family['fontFamily'] ?? '' ), 'Remote' ) ) {
        $remote = $family;
    }
}
$assert(
    is_array( $remote ) && ! isset( $remote['fontFace'] ),
    '7b: a remote font source never becomes a fontFace record',
    json_encode( $remote ?? null )
);
$assert(
    'var:preset|font-family|' . ( $facedProjection['presets']['font-family']['Lora,serif'] ?? '' ) === ( $faced['styles']['typography']['fontFamily'] ?? null ),
    '7c: the body style still references the family preset that owns the faces',
    json_encode( $faced['styles']['typography'] ?? null )
);

// 7e. A face theme.json registers is not shipped again in the source
//     stylesheet: WordPress prints it on every document, so the stylesheet copy
//     is only weight. Its font-display travels into theme.json. A face theme.json
//     restates only in part (a fallback src, a conditional block) or cannot
//     register (a remote file) stays in the stylesheet.
$registeredCss = '@font-face{font-family:"Lora";font-style:normal;font-weight:400;font-display:swap;src:url(fonts/lora.woff2) format("woff2");unicode-range:U+0000-00FF,U+0131}'
    . '@font-face{font-family:Lora;font-style:italic;font-weight:400;src:url(fonts/lora-italic.woff2) format("woff2"),url(fonts/lora-italic.woff) format("woff")}'
    . '@media print{@font-face{font-family:Lora;font-style:normal;font-weight:700;src:url(fonts/lora-bold.woff2)}}'
    . '@font-face{font-family:"Remote";src:url(https://fonts.example.test/remote.woff2)}'
    . 'body{font-family:Lora,serif}h1{font-family:"Remote",serif}';
$registeredProjection = $project( array(
    $cssAsset( $registeredCss ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/lora.woff2', 'target_path' => 'assets/fonts/lora.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/lora-italic.woff2', 'target_path' => 'assets/fonts/lora-italic.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/lora-bold.woff2', 'target_path' => 'assets/fonts/lora-bold.woff2', 'mime_type' => 'font/woff2' ),
) );
$registeredFaces = array();
foreach ( $registeredProjection['theme']['settings']['typography']['fontFamilies'] ?? array() as $family ) {
    foreach ( $family['fontFace'] ?? array() as $face ) $registeredFaces[ $face['src'] ] = $face;
}
$deliveredCss = (string) ( $registeredProjection['assets'][0]['content'] ?? '' );
$assert(
    'swap' === ( $registeredFaces['file:./assets/fonts/lora.woff2']['fontDisplay'] ?? null ),
    '7e: the authored font-display travels with the face into theme.json',
    json_encode( $registeredFaces )
);
$assert(
    ! str_contains( $deliveredCss, 'fonts/lora.woff2' ) && strlen( $deliveredCss ) === ( $registeredProjection['assets'][0]['bytes'] ?? null ),
    '7f: a face theme.json registers is removed from the delivered stylesheet',
    $deliveredCss
);
$assert(
    str_contains( $deliveredCss, 'fonts/lora-italic.woff' ) && str_contains( $deliveredCss, '@media print{@font-face{font-family:Lora;font-style:normal;font-weight:700;src:url(fonts/lora-bold.woff2)}}' )
        && str_contains( $deliveredCss, 'remote.woff2' ) && str_ends_with( $deliveredCss, 'body{font-family:Lora,serif}h1{font-family:"Remote",serif}' ),
    '7g: faces theme.json restates only in part, conditional faces, remote faces and every style rule stay in the stylesheet',
    $deliveredCss
);

// Missing descriptors use the CSS @font-face default without changing declared weights.
$defaultWeightProjection = $project( array(
    $cssAsset( '@font-face{font-family:Variable;src:url(fonts/variable.woff2)}@font-face{font-family:Variable;font-weight:700;src:url(fonts/variable-bold.woff2)}body{font-family:Variable}' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/variable.woff2', 'target_path' => 'assets/fonts/variable.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/variable-bold.woff2', 'target_path' => 'assets/fonts/variable-bold.woff2', 'mime_type' => 'font/woff2' ),
) );
$defaultWeightFaces = array();
foreach ( $defaultWeightProjection['theme']['settings']['typography']['fontFamilies'] ?? array() as $family ) {
    foreach ( $family['fontFace'] ?? array() as $face ) $defaultWeightFaces[] = $face['fontWeight'] ?? null;
}
$assert( array( 'auto', '700' ) === $defaultWeightFaces, '7d: absent font-weight projects as auto while explicit weight remains unchanged', json_encode( $defaultWeightFaces ) );

// 7h. A variable-font service lists one face per weight, all naming the same
//     file and subset. theme.json restates such an unbroken run as one weight
//     range, still removing every stylesheet copy; a broken run, whose
//     in-between weight would match differently, keeps its separate faces.
$variableFace = static fn( string $family, string $style, int $weight, string $file, string $range ): string => '@font-face{font-family:"' . $family . '";font-style:' . $style . ';font-weight:' . $weight . ';font-display:swap;src:url(fonts/' . $file . ') format("woff2");unicode-range:' . $range . '}';
$variableCss = '';
foreach ( array( 300, 400, 500 ) as $weight ) {
    $variableCss .= $variableFace( 'Jost', 'normal', $weight, 'jost.woff2', 'U+0000-00FF' ) . $variableFace( 'Jost', 'normal', $weight, 'jost-ext.woff2', 'U+0100-024F' );
}
$variableCss .= $variableFace( 'Jost', 'italic', 300, 'jost-italic.woff2', 'U+0000-00FF' ) . $variableFace( 'Jost', 'italic', 500, 'jost-italic.woff2', 'U+0000-00FF' );
$variableProjection = $project( array(
    $cssAsset( $variableCss . 'body{font-family:Jost,sans-serif}' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/jost.woff2', 'target_path' => 'assets/fonts/jost.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/jost-ext.woff2', 'target_path' => 'assets/fonts/jost-ext.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/jost-italic.woff2', 'target_path' => 'assets/fonts/jost-italic.woff2', 'mime_type' => 'font/woff2' ),
) );
$variableFaces = array_map(
    static fn( array $face ): string => $face['fontStyle'] . ' ' . $face['fontWeight'] . ' ' . $face['src'],
    $variableProjection['theme']['settings']['typography']['fontFamilies'][0]['fontFace'] ?? array()
);
$assert(
    array(
        'normal 300 500 file:./assets/fonts/jost.woff2',
        'normal 300 500 file:./assets/fonts/jost-ext.woff2',
        'italic 300 file:./assets/fonts/jost-italic.woff2',
        'italic 500 file:./assets/fonts/jost-italic.woff2',
    ) === $variableFaces,
    '7h: an unbroken run of per-weight faces of one file registers as one weight-range face per subset',
    json_encode( $variableFaces )
);
$assert(
    'body{font-family:Jost,sans-serif}' === ( $variableProjection['assets'][0]['content'] ?? null ),
    '7i: every per-weight stylesheet face theme.json restates is still removed',
    (string) ( $variableProjection['assets'][0]['content'] ?? '' )
);

// 7i2. A range face renders a requested 560 as 560, where separate 500, 600 and
//      700 faces render it at 600. The run collapses only while no stylesheet
//      or inline style can request a weight between two of its hundreds.
$runCss = '';
foreach ( array( 500, 600, 700 ) as $weight ) $runCss .= $variableFace( 'Jost', 'normal', $weight, 'jost.woff2', 'U+0000-00FF' );
$runWeights = static function ( string $css, string $markup = '' ) use ( $runCss, $cssAsset ): array {
    $theme = ( new ThemeJsonProjection() )->project( array(
        $cssAsset( $runCss . 'body{font-family:Jost,sans-serif}' . $css ),
        array( 'kind' => 'font', 'source_path' => 'assets/fonts/jost.woff2', 'target_path' => 'assets/fonts/jost.woff2', 'mime_type' => 'font/woff2' ),
    ), markups: array( $markup ) )['theme'];
    return array_values( array_unique( array_column( array_merge( ...array_column( $theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFace' ) ), 'fontWeight' ) ) );
};
foreach ( array(
    'literal' => array( 'h1{font-weight:560}' ),
    'important in a condition' => array( '@media(min-width:600px){h1{font-weight:650 !important}}' ),
    'nested rule' => array( '.a{color:red;& b{font-weight:560}}' ),
    'one of several custom property values' => array( ':root{--w:600}.x{--w:560}h1{font-weight:var(--w)}' ),
    'chained custom property' => array( ':root{--a:var(--b);--b:560}h1{font-weight:var(--a)}' ),
    'fallback' => array( 'h1{font-weight:var(--w,560)}' ),
    'registered initial value' => array( '@property --w{syntax:"<number>";inherits:true;initial-value:560}h1{font-weight:var(--w)}' ),
    'undefined custom property' => array( 'h1{font-weight:var(--w)}' ),
    'calculation' => array( 'h1{font-weight:calc(500 + 60)}' ),
    'shorthand' => array( 'h1{font:italic 560 2rem/1.1 Jost,serif}' ),
    'shorthand custom property' => array( ':root{--f:560 2rem/1.1 Jost}h1{font:var(--f)}' ),
    'shorthand calculated weight' => array( 'h1{font:calc(560) 2rem Jost}' ),
    'keyframes' => array( '@keyframes grow{from{font-weight:500}to{font-weight:700}}' ),
    'weight transition' => array( 'a{transition:font-weight .2s}' ),
    'style attribute' => array( '', '<p style="color:red;font-weight:560">A</p>' ),
    'inline custom property' => array( 'h1{font-weight:var(--w,600)}', "<h1 style='--w:560'>A</h1>" ),
    'SVG attribute' => array( '', '<svg><text font-weight="560">A</text></svg>' ),
) as $name => $case ) {
    $weights = $runWeights( ...$case );
    $assert( array( '500', '600', '700' ) === $weights, "7i2: separate faces stay when a weight between them can be requested: {$name}", json_encode( $weights ) );
}
foreach ( array(
    'whole hundreds and keywords' => array( 'h1{font-weight:600}b{font-weight:bolder}i{font-weight:inherit!important}', '<p style="font-weight:700">A</p>' ),
    'weights outside the run' => array( 'h1{font-weight:450}h2{font-weight:850}' ),
    'custom properties' => array( ':root{--w:600}.x{--w:700}h1{font-weight:var(--w,var(--v,500))}' ),
    'shorthands' => array( ':root{--s:2rem}h1{font:600 var(--s)/1.15 Jost}h2{font:700 calc(1rem + 1vw)/1 Jost}h3{font:16px / 550 Jost}a{font:inherit}i{font:0/0 a}' ),
    'variation settings' => array( 'h1{font-variation-settings:"wght" 560}' ),
    'other transitions and unrelated text' => array( 'a{transition:color .2s,font-size .2s}/* h1{font-weight:560} */', '<p>font-weight:560</p>' ),
) as $name => $case ) {
    $weights = $runWeights( ...$case );
    $assert( array( '500 700' ) === $weights, "7i3: the run still collapses: {$name}", json_encode( $weights ) );
}

// 7j. WordPress registers every fontFace of a preset under the preset stack's
//     first family. A fallback family's face on that preset would load its file
//     as the primary family: a weight the primary family's faces do not cover
//     (900 beyond a 500-800 face) then renders in the fallback typeface. Only
//     the primary family's faces attach; a fallback face no preset leads stays
//     in the stylesheet under its own family name.
$fallbackProjection = $project( array(
    $cssAsset(
        '@font-face{font-family:Display;font-style:normal;font-weight:500 800;src:url(fonts/display.woff2) format("woff2")}'
        . '@font-face{font-family:Text;font-style:normal;font-weight:300 900;src:url(fonts/text.woff2) format("woff2")}'
        . '@font-face{font-family:Spare;font-style:normal;font-weight:400;src:url(fonts/spare.woff2) format("woff2")}'
        . 'body{font-family:Text,sans-serif}h1{font-family:Display,Text,sans-serif}h2{font-family:Accent,Spare,serif}'
    ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/display.woff2', 'target_path' => 'assets/fonts/display.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/text.woff2', 'target_path' => 'assets/fonts/text.woff2', 'mime_type' => 'font/woff2' ),
    array( 'kind' => 'font', 'source_path' => 'assets/fonts/spare.woff2', 'target_path' => 'assets/fonts/spare.woff2', 'mime_type' => 'font/woff2' ),
) );
$facesByPreset = array();
foreach ( $fallbackProjection['theme']['settings']['typography']['fontFamilies'] ?? array() as $family ) {
    $facesByPreset[ (string) $family['fontFamily'] ] = array_column( $family['fontFace'] ?? array(), 'src' );
}
$assert(
    array( 'file:./assets/fonts/display.woff2' ) === ( $facesByPreset['Display,Text,sans-serif'] ?? null )
        && array( 'file:./assets/fonts/text.woff2' ) === ( $facesByPreset['Text,sans-serif'] ?? null )
        && array() === ( $facesByPreset['Accent,Spare,serif'] ?? null ),
    '7j: a preset registers only the faces of its stack\'s first family, never a fallback family\'s',
    json_encode( $facesByPreset )
);
$assert(
    str_contains( (string) ( $fallbackProjection['assets'][0]['content'] ?? '' ), '@font-face{font-family:Spare;' ),
    '7k: a fallback face no preset registers stays in the delivered stylesheet',
    (string) ( $fallbackProjection['assets'][0]['content'] ?? '' )
);

// ---------------------------------------------------------------------------
// 8. Class-scoped typography never projects as Global Styles. The used stack
//    still registers as an editor-facing family so it is selectable.
// ---------------------------------------------------------------------------
$bare = $project( array( $cssAsset( '.card{font-family:Georgia,serif}' ) ) )['theme'];
$assert(
    ! isset( $bare['styles']['typography'] ),
    '8: class-scoped typography never projects as styles.typography',
    json_encode( $bare['styles'] ?? null )
);
$assert(
    array( 'Georgia' ) === array_column( $bare['settings']['typography']['fontFamilies'] ?? array(), 'name' )
        && 'Georgia,serif' === ( $bare['settings']['typography']['fontFamilies'][0]['fontFamily'] ?? null ),
    '8b: a class-scoped used stack still registers as a fontFamilies preset',
    json_encode( $bare['settings']['typography']['fontFamilies'] ?? null )
);

// ---------------------------------------------------------------------------
// 9. Three source families with one duplicate resolved stack produce two
//    deduplicated entries. An unused custom property does not register. Slugs
//    are deterministic. Global Styles stay limited to the body capture.
// ---------------------------------------------------------------------------
$multiCss = ':root{--font-body:"Inter", ui-sans-serif, system-ui, sans-serif;--font-display:"Inter Tight", ui-sans-serif, system-ui, sans-serif;--font-heading:"Inter Tight", ui-sans-serif, system-ui, sans-serif;--font-unused:"Never Used", serif}'
    . 'body{font-family:var(--font-body)}'
    . '.font-display{font-family:var(--font-display)}'
    . '.font-heading{font-family:var(--font-heading)}';
$multiProjection = $project( array( $cssAsset( $multiCss ) ) );
$multi = $multiProjection['theme'];
$multiFamilies = $multi['settings']['typography']['fontFamilies'] ?? array();
$assert(
    2 === count( $multiFamilies ) && array( 'Inter Tight', 'Inter' ) === array_column( $multiFamilies, 'name' ),
    '9: three used families with one duplicate stack register two presets',
    json_encode( $multiFamilies )
);
$assert(
    '"Inter Tight", ui-sans-serif, system-ui, sans-serif' === ( $multiFamilies[0]['fontFamily'] ?? null )
        && '"Inter", ui-sans-serif, system-ui, sans-serif' === ( $multiFamilies[1]['fontFamily'] ?? null ),
    '9b: registered stacks are the resolved source stacks, not var() tokens',
    json_encode( $multiFamilies )
);
$assert(
    ! in_array( 'Never Used', array_column( $multiFamilies, 'name' ), true ),
    '9c: an unused custom property does not register as a font family'
);
$bodyFamily = (string) ( $multi['styles']['typography']['fontFamily'] ?? '' );
$assert(
    'var:preset|font-family|' . ( $multiProjection['presets']['font-family']['"Inter", ui-sans-serif, system-ui, sans-serif'] ?? '' ) === $bodyFamily,
    '9d: the body style still references the Inter family preset',
    $bodyFamily
);
$assert(
    ! isset( $multi['styles']['elements'] ),
    '9e: class-scoped families do not project as element styles',
    json_encode( $multi['styles'] ?? null )
);
$repeat = $project( array( $cssAsset( $multiCss ) ) );
$assert(
    array_column( $multiFamilies, 'slug' ) === array_column( $repeat['theme']['settings']['typography']['fontFamilies'] ?? array(), 'slug' )
        && json_encode( $multiFamilies ) === json_encode( $repeat['theme']['settings']['typography']['fontFamilies'] ?? array() ),
    '9f: registered family slugs are deterministic across repeated projection',
    json_encode( array_column( $repeat['theme']['settings']['typography']['fontFamilies'] ?? array(), 'slug' ) )
);

// ---------------------------------------------------------------------------
// 10. A third distinct used stack (mono) registers beside body and display.
// ---------------------------------------------------------------------------
$withMono = $project( array( $cssAsset(
    $multiCss . '.font-mono{font-family:var(--font-mono)}:root{--font-mono:"JetBrains Mono", ui-monospace, SFMono-Regular, monospace}'
) ) )['theme'];
$withMonoFamilies = $withMono['settings']['typography']['fontFamilies'] ?? array();
$assert(
    3 === count( $withMonoFamilies ) && array( 'Inter Tight', 'Inter', 'JetBrains Mono' ) === array_column( $withMonoFamilies, 'name' ),
    '10: a third distinct used stack registers beside the deduplicated pair',
    json_encode( $withMonoFamilies )
);
$assert(
    ! isset( $withMono['styles']['elements'] )
        && str_starts_with( (string) ( $withMono['styles']['typography']['fontFamily'] ?? '' ), 'var:preset|font-family|' ),
    '10b: registering the extra family does not add competing element styles',
    json_encode( $withMono['styles'] ?? null )
);

// Equal-specificity unconditional definitions follow source order, but
// conditional, selector-dependent and route-dependent values remain ambiguous.
$override = ':root{--body-font:"Arno Pro",Georgia,serif}';
$initial = ':root{--body-font:"Space Grotesk",sans-serif}body{font-family:var(--body-font)}';
$framework = ':root{--fw-font:system-ui,sans-serif}body{font-family:var(--fw-font)}';
foreach ( array(
    'later :root override' => array( $cssAsset( $initial ), $cssAsset( $override, 'assets/fonts.css' ) ),
    'same stylesheet override' => array( $cssAsset( $initial . $override ) ),
    'same rule override' => array( $cssAsset( ':root{--body-font:serif;--body-font:"Arno Pro",Georgia,serif}body{font-family:var(--body-font)}' ) ),
    'framework body rule first' => array( $cssAsset( $framework, 'assets/framework.css' ), $cssAsset( $initial ), $cssAsset( $override, 'assets/fonts.css' ) ),
    'literal body rules' => array( $cssAsset( 'body{font-family:system-ui,sans-serif}body{font-family:"Arno Pro",Georgia,serif}' ) ),
) as $name => $assets ) {
    $theme = $project( $assets )['theme'];
    $families = array_column( $theme['settings']['typography']['fontFamilies'] ?? array(), 'fontFamily', 'slug' );
    $slug = str_replace( 'var:preset|font-family|', '', $theme['styles']['typography']['fontFamily'] ?? '' );
    $assert( '"Arno Pro",Georgia,serif' === ( $families[$slug] ?? null ), $name, json_encode( $theme ) );
}
foreach ( array(
    'different selector' => array( $cssAsset( $initial . str_replace( ':root', 'html', $override ) ) ),
    'scoped selector' => array( $cssAsset( $initial . str_replace( ':root', '.article', $override ) ) ),
    'conditional override' => array( $cssAsset( $initial . '@media(min-width:600px){' . $override . '}' ) ),
    'layered override' => array( $cssAsset( $initial . '@layer base{' . $override . '}' ) ),
    'route-dependent override' => array( $cssAsset( $initial ), array_merge( $cssAsset( $override ), array( 'scopes' => array( array( 'kind' => 'document', 'source_path' => 'about.html' ) ) ) ) ),
    'conditional body' => array( $cssAsset( 'body{font-family:serif}@media(min-width:600px){body{font-family:"Arno Pro",Georgia,serif}}' ) ),
) as $name => $assets ) {
    $theme = $project( $assets )['theme'];
    $assert( ! isset( $theme['styles']['typography']['fontFamily'] ), $name, json_encode( $theme ) );
}

if ( $failures > 0 ) {
    fwrite(STDERR, "ThemeJsonProjection typography-family unit tests: {$failures} failed, {$passes} passed\n");
    exit(1);
}

fwrite(STDOUT, "ThemeJsonProjection typography-family unit tests: {$passes} passed\n");
