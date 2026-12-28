<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// On a phone the capture's script writes the phone's inline size to the
// heading. The important author rule beat that size in the source, so it must
// not step aside for it as it does for a size the owner sets on the block.
$important = static function (string $deviceStyle, string $root): string {
    $inline = htmlspecialchars((string) json_encode(array( 'mobile' => $deviceStyle )), ENT_QUOTES);
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<!doctype html><title>t</title><style>' . $root . '#x h1{font-size:32px !important}</style><main><div id="x"><h1 data-blocks-engine-capture-device-inline="' . $inline . '">Project</h1><p>Text</p></div></main>' ),
    ))->toArray();
    $css = implode("\n", array_column($result['source_reports']['compiled_site']['assets'], 'content'));

    return preg_match('/(?<!\S)' . preg_quote($root, '/') . '#x h1[^{}]*(?=\{font-size:[^}]*important)/', $css, $match) ? $match[0] : 'no rule';
};

$guard = ':where(:not([style*="font-size"]):not([class*="-font-size"]))';
$cases = array(
    array( 'font-size:50px', '', '#x h1' ),
    array( 'text-align:center', '', '#x h1' . $guard ),
    // The script also puts the phone's class on the page root.
    array( 'font-size:50px', '.phone ', '.phone #x h1' ),
    array( 'text-align:center', '.phone ', '.phone #x h1' . $guard ),
);
foreach ( $cases as [ $deviceStyle, $root, $expected ] ) {
    $actual = $important($deviceStyle, $root);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "A phone style of {$deviceStyle} under `{$root}#x h1`: expected {$expected}, got {$actual}." . PHP_EOL);
        exit(1);
    }
}

echo 'Device inline size under an important rule: ' . count($cases) . ' cases passed.' . PHP_EOL;
