<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// On a phone the capture's script writes the phone's inline size to the
// heading. The important author rule beat that size in the source, so it must
// not step aside for it as it does for a size the owner sets on the block.
$important = static function (string $deviceStyle, string $root, bool $selected = false): string {
    $inline = htmlspecialchars((string) json_encode(array( 'mobile' => $deviceStyle )), ENT_QUOTES);
    $visibility = $selected ? '<style data-blocks-engine-capture-device-visibility>html[data-blocks-engine-capture-selected-document="mobile"] [data-blocks-engine-capture-device-only="desktop"]{display:none!important}</style>' : '';
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<!doctype html><title>t</title>' . $visibility . '<style>' . $root . '#x h1{font-size:32px !important}</style><main><div id="x"><h1 data-blocks-engine-capture-device-inline="' . $inline . '">Project</h1><p>Text</p></div></main>' ),
    ))->toArray();
    $css = implode("\n", array_column($result['source_reports']['compiled_site']['assets'], 'content'));

    return preg_match('/(?<!\S)' . preg_quote($root, '/') . '#x h1[^{}]*(?=\{font-size:[^}]*important)/', $css, $match) ? $match[0] : 'no rule';
};

$guard = ':where(:not([style*="font-size"]):not([class*="-font-size"]))';
$cases = array(
    array( 'font-size:50px', '', '#x h1', false ),
    array( 'text-align:center', '', '#x h1' . $guard, false ),
    // The script also puts the phone's class on the page root.
    array( 'font-size:50px', '.phone ', '.phone #x h1', false ),
    array( 'text-align:center', '.phone ', '.phone #x h1' . $guard, false ),
    // With live profile selection, the phone's inline size only needs to be
    // overridden on the phone. Elsewhere the block's own size must win.
    array( 'font-size:50px', '', '#x h1' . substr($guard, 0, -1) . ',html[data-blocks-engine-capture-selected-document="mobile"] *)', true ),
    array( 'text-align:center', '', '#x h1' . $guard, true ),
);
foreach ( $cases as [ $deviceStyle, $root, $expected, $selected ] ) {
    $actual = $important($deviceStyle, $root, $selected);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "A phone style of {$deviceStyle} under `{$root}#x h1`: expected {$expected}, got {$actual}." . PHP_EOL);
        exit(1);
    }
}

echo 'Device inline size under an important rule: ' . count($cases) . ' cases passed.' . PHP_EOL;
