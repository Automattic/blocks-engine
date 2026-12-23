<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A quote mark and an image share a line only if the space between them fits.
// Their own widths fit the 300px box; with the letter-spaced space they do not,
// so the source wraps the image to a second line.
$source = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Quote</title><style>
body{margin:0}
.box{width:300px}
.quote{font:140px/20px Arial,sans-serif;letter-spacing:40px;text-align:right}
.quote img{width:150px;height:140px;vertical-align:middle}
</style></head><body><main><div class="box"><div class="quote">
 ”
 <img src="/a.png" alt="A">
</div></div></main></body></html>
HTML;
$compile = static function (string $html): array {
    $site = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray()['source_reports']['compiled_site'];
    $css = implode("\n", array_column(array_filter($site['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
    return array($site['pages'][0]['block_markup'], $css);
};
list($markup, $css) = $compile($source);
foreach (array(
    'text, space, image' => array($markup, true),
    'text touching the image' => array($compile(preg_replace('/”\s+</', '”<', $source))[0], false),
    'flex items' => array($compile(str_replace('text-align:right', 'display:flex', $source))[0], false),
) as $case => list($blocks, $gap)) {
    if (!str_contains($blocks, '<!-- wp:image ') || $gap !== str_contains($blocks, 'blocks-engine-synthetic-image-gap')) {
        throw new RuntimeException("{$case}: the image must " . ($gap ? 'keep' : 'not gain') . ' a space before it.');
    }
}

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $heights = array();
    foreach (array('source' => $source, 'compiled' => '<!doctype html><meta charset="utf-8"><style>' . $css . '</style>' . $markup) as $side => $html) {
        $file = tempnam(HeadlessChrome::tempDirectory(), 'text-image-gap-') . '.html';
        // An image that fails to load collapses to its alt text, so load one.
        $html = preg_replace('/(<img\b[^>]*\ssrc=")[^"]*/', '$1data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', $html);
        file_put_contents($file, $html . '<script>document.body.dataset.h=document.querySelector(".quote").getBoundingClientRect().height</script>');
        $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, 'body[data-h]');
        unlink($file);
        preg_match('/data-h="([\d.]+)"/', $dom, $match);
        $heights[$side] = (float) ($match[1] ?? -1);
    }
    if ($heights['source'] <= 0 || abs($heights['source'] - $heights['compiled']) > 0.5) {
        throw new RuntimeException('The image must wrap as in the source: ' . json_encode($heights));
    }
}
echo "text image whitespace gap: ok\n";
