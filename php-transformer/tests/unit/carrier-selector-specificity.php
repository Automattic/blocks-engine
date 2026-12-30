<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/*
 * A row of inline leaves gets a carrier paragraph, and author selectors get a
 * copy that reaches through it. The copy must not outrank what its source
 * loses to: `*{padding:0}` was beating `.brand{padding:…}` on every link that
 * sits in a carrier.
 */
$html = '<style>*{margin:0;padding:0}.brand{display:flex;gap:10px;padding:6px 8px 16px}.row{display:flex;gap:8px}.row small{color:red}</style>'
    . '<aside><a class="brand" href="/a.html"><img src="logo.png" alt=""><span>Drift<b>lane</b></span></a></aside>'
    . '<div class="row"><span>Board</span> <small>drag cards</small></div>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode('', array_column($result['assets'], 'content'));

if (! str_contains($css, 'inline-layout-carrier') || 1 === preg_match('/(?<!:where\()p\.blocks-engine-inline-layout-carrier\s*>\s*(?:a\s*>\s*)?\*/', $css)) {
    fwrite(STDERR, "A universal reset outranks class rules inside a carrier paragraph:\n" . $css . "\n");
    exit(1);
}
echo "carrier-selector-specificity: ok\n";
