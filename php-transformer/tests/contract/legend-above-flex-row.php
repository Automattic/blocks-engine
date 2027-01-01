<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// A browser keeps a legend out of its fieldset's row or grid: it has the whole
// width, and no gap follows. The paragraph that replaces it must do the same.
$rule = static function (string $fieldset, string $legend = 'margin-bottom:.6rem'): string {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' =>
        "<!doctype html><html><head><style>fieldset,p{margin:0;padding:0;border:0}.c{{$fieldset}}.c legend{{$legend}}</style></head><body><main><p>Hi</p><fieldset class=\"c\"><legend>Pick one of these</legend><input type=\"radio\" name=\"a\" id=\"x\"><label for=\"x\">One</label><input type=\"radio\" name=\"a\" id=\"y\"><label for=\"y\">Two</label></fieldset></main></body></html>",
    )))->toArray();
    if (1 !== preg_match('/<p class="([^"]*)">Pick one of these/', $result['serialized_blocks'], $paragraph)) throw new RuntimeException('No legend paragraph: ' . $result['serialized_blocks']);
    $css = implode("\n", array_column(array_filter($result['assets'], static fn(array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));

    return 1 === preg_match('/\b(be-inline-geometry-[a-f0-9]+)\b/', $paragraph[1], $carrier) && 1 === preg_match('/\.' . $carrier[1] . '\s*\{([^}]*)\}/', $css, $found) ? $found[1] : '';
};
$whole = ' !important;margin-bottom:calc(.6rem - .5rem) !important';
foreach (array(
    array('flex:0 0 100%' . $whole, 'display:flex;flex-wrap:wrap;gap:.5rem'),
    array('grid-column:1/-1' . $whole, 'display:grid;grid-template-columns:1fr 1fr;gap:.5rem 1rem'),
    // A floated legend is an ordinary item; a single row has no place above it.
    array('', 'display:flex;flex-wrap:wrap;gap:.5rem', 'float:left;margin-bottom:.6rem'),
    array('', 'display:flex;gap:.5rem'),
    array('', 'display:block'),
) as $case) {
    [$expected, $fieldset] = $case;
    $found = $rule($fieldset, $case[2] ?? 'margin-bottom:.6rem');
    if ($expected !== $found) throw new RuntimeException("$fieldset: expected '$expected', got '$found'");
}
echo "legend above flex row: passed\n";
