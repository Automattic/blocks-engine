<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Each row: CSS, canvas, script, then the expected result: `omitted`, `group`
// (with the natural size its box keeps) or `canvas` (the generated block).
$layer = '.fx{position:absolute;inset:0;filter:blur(4px)}';
$cases = array(
    'out of flow'                    => array( $layer, '<canvas class="fx" width="940" height="529"></canvas>', '', 'omitted' ),
    'fixed inline'                   => array( '', '<canvas class="fx" style="position:fixed;top:0"></canvas>', '', 'omitted' ),
    'without a box'                  => array( '.fx{display:none;background:red}', '<canvas class="fx"></canvas>', '', 'omitted' ),
    'out of flow, reset border'      => array( '*{border-width:0;border-style:solid}' . $layer, '<canvas class="fx"></canvas>', '', 'omitted' ),
    'out of flow at one width only'  => array( '@media (min-width:800px){.fx{position:absolute}}', '<canvas class="fx"></canvas>', '', 'group', '300x150' ),
    'in flow with attributes'        => array( '', '<canvas class="fx" width="640" height="320"></canvas>', '', 'group', '640x320' ),
    'in flow with the default size'  => array( '', '<canvas class="fx" width="wide" aria-hidden="true"></canvas>', '', 'group', '300x150' ),
    'painted by CSS'                 => array( $layer . '.fx{background:#123456}', '<canvas class="fx" width="64" height="32"></canvas>', '', 'group', '64x32' ),
    'painted by border longhands'    => array( $layer . '.fx{border-style:solid;border-width:2px}', '<canvas class="fx" width="64" height="32"></canvas>', '', 'group', '64x32' ),
    'painted by a type selector'     => array( 'canvas{position:absolute;box-shadow:0 0 4px red}', '<canvas class="fx" width="64" height="32"></canvas>', '', 'group', '64x32' ),
    'targeted by a script'           => array( $layer, '<canvas class="fx" id="stage"></canvas>', 'document.getElementById("stage").getContext("2d").fillRect(0,0,9,9);', 'canvas' ),
    'named through a page helper'    => array( $layer, '<canvas class="fx" id="stage"></canvas>', 'const $=(s)=>document.querySelector(s);draw($("#stage"));function draw(c){c.getContext("2d").fillRect(0,0,9,9)}', 'canvas' ),
    'class through a page helper'    => array( $layer, '<canvas class="fx"></canvas>', 'const $=(s)=>document.querySelector(s);draw($(".frame .fx"));function draw(c){c.getContext("2d").fillRect(0,0,9,9)}', 'canvas' ),
    'script draws on its own canvas' => array( $layer, '<canvas class="fx"></canvas>', 'const c=document.createElement("canvas");c.getContext("2d").fillRect(0,0,9,9);', 'omitted' ),
    'with fallback text'             => array( $layer, '<canvas class="fx">Sales by month</canvas>', '', 'canvas' ),
    'with an accessible name'        => array( $layer, '<canvas class="fx" aria-label="Sales by month"></canvas>', '', 'canvas' ),
);

$failures = array();
foreach ( $cases as $name => $case ) {
    [$css, $canvas, $script, $expected] = $case;
    $html = '<!doctype html><html><head><style>' . $css . '</style></head><body><main><h1>Title</h1><div class="frame">'
        . $canvas . '<p>Beside</p></div></main>' . ( '' === $script ? '' : '<script>' . $script . '</script>' ) . '</body></html>';
    $result = ( new ArtifactCompiler() )->compile(array( 'entrypoint' => 'index.html', 'files' => array( 'index.html' => $html ) ))->toArray();
    $markup = (string) ($result['serialized_blocks'] ?? '');
    $styles = implode("\n", array_map(static fn (array $asset): string => str_ends_with((string) ($asset['path'] ?? ''), '.css') ? (string) ($asset['content'] ?? '') : '', $result['assets'] ?? array()));

    $box = 1 === preg_match('/<!-- wp:group \{[^>]*\} --><div class="wp-block-group fx [^"]*?blocks-engine-empty-canvas-box-(\d+x\d+)[^"]*"[^>]*><\/div>/', $markup, $matches) ? $matches[1] : '';
    $actual = str_contains($markup, '/canvas ') ? 'canvas' : ( '' !== $box ? 'group' : ( str_contains($markup, 'fx') ? 'other' : 'omitted' ) );
    $inert = array_values(array_filter($result['diagnostics'] ?? array(), static fn (array $row): bool => 'runtime_canvas' === ($row['code'] ?? '') && true === ($row['inert'] ?? null)));
    [$width, $height] = explode('x', ($case[4] ?? '') . 'x');

    $checks = array(
        "is $expected, got $actual" => $expected === $actual,
        'keeps its natural size'    => $box === ($case[4] ?? '')
            && ( '' === $box || str_contains($styles, ".blocks-engine-empty-canvas-box-$box){display:inline;content:url(") && str_contains($styles, "width='$width' height='$height'") ),
        'reports only an inert canvas' => ( 'canvas' === $expected ? 0 : 1 ) === count($inert),
        'author rules reach the group' => 'painted by a type selector' !== $name || ( str_contains($styles, 'subject-tag-canvas') && str_contains($markup, 'subject-tag-canvas') ),
        'counts no loss'            => 'success' === ($result['status'] ?? '') && ( 'canvas' === $expected || array() === ($result['fallbacks'] ?? array()) ),
    );
    foreach ( $checks as $check => $passed ) {
        if ( ! $passed ) {
            $failures[] = "FAIL [$name] $check\n$markup";
        }
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}
echo 'Inert canvas contract: ' . count($cases) . " cases passed\n";
