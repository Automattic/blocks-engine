<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// On a phone the capture's script writes the phone's inline size to the
// heading. The important author rule beat that size in the source, so it must
// not step aside for it as it does for a size the owner sets on the block.
$important = static function (string $deviceStyle): string {
    $inline = htmlspecialchars((string) json_encode(array( 'mobile' => $deviceStyle )), ENT_QUOTES);
    $result = ( new ArtifactCompiler() )->compile(array(
        'entrypoint' => 'index.html',
        'files' => array( 'index.html' => '<!doctype html><title>t</title><style>#x h1{font-size:32px !important}</style><main><div id="x"><h1 data-blocks-engine-capture-device-inline="' . $inline . '">Project</h1><p>Text</p></div></main>' ),
    ))->toArray();
    $css = implode("\n", array_column($result['source_reports']['compiled_site']['assets'], 'content'));

    return preg_match('/(?<!\S)#x h1[^{}]*(?=\{font-size:[^}]*important)/', $css, $match) ? $match[0] : 'no rule';
};

$cases = array(
    'font-size:50px' => '#x h1',
    'text-align:center' => '#x h1:where(:not([style*="font-size"]):not([class*="-font-size"]))',
);
foreach ( $cases as $deviceStyle => $expected ) {
    $actual = $important($deviceStyle);
    if ( $expected !== $actual ) {
        fwrite(STDERR, "A phone style of {$deviceStyle}: expected {$expected}, got {$actual}." . PHP_EOL);
        exit(1);
    }
}

echo 'Device inline size under an important rule: 2 cases passed.' . PHP_EOL;
