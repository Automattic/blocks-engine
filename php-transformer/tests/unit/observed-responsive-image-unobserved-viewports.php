<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// #8880: a width-descriptor image with no author width renders at its `sizes`
// slot. A capture that measured it only at 1440px says nothing about narrower
// viewports, where the source's own `sizes` still sizes it.
$html = <<<'HTML'
<!doctype html>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body{margin:0}.grid{display:grid;grid-template-columns:1fr 1fr;gap:48px;padding:0 20px}img{max-width:100%;vertical-align:middle;display:inline-block}
@media (max-width:767px){.grid{grid-template-columns:1fr}}
</style>
<div class="grid"><div><h1>Title</h1></div><div class="wrap">
<img data-blocks-engine-node-id="n1" src="photo.svg" width="Auto" height="Auto" alt="" srcset="photo-500.svg 500w, photo.svg 1280w" sizes="(max-width: 479px) 48vw, (max-width: 1439px) 49vw, 50vw">
</div></div>
HTML;
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $html,
    'box-tree/index.json' => json_encode(array(
        'schema' => 'blocks-engine/box-tree/v2',
        'source_path' => 'index.html',
        'source_hash' => hash('sha256', $html),
        'viewports' => array('desktop' => array('width' => 1440, 'height' => 900)),
        'nodes' => array('n1' => array('children' => array(), 'viewports' => array('desktop' => array(
            'border_box' => array('x' => 744, 'y' => 0, 'width' => 676, 'height' => 380.25),
            'used_styles' => array('display' => 'inline-block', 'width' => '676px', 'max-width' => '100%'),
        )))),
    ), JSON_THROW_ON_ERROR),
)))->toArray();
$markup = $result['serialized_blocks'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
if (!str_contains($markup, '<!-- wp:image ') || !preg_match('/<img src="([^"]+)"/', $markup, $src)) {
    throw new RuntimeException('The observed image must lower to core/image: ' . $markup);
}

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    exit(0);
}
$dir = tempnam(HeadlessChrome::tempDirectory(), 'observed-image-viewports-');
unlink($dir);
mkdir($dir);
try {
    file_put_contents($dir . '/source.html', $html);
    // Core adds the bound attachment's dimensions to the image.
    $imported = str_replace('<img src="' . $src[1] . '"', '<img src="photo.svg" width="1280" height="720"', $markup);
    file_put_contents($dir . '/imported.html', '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><style>body{margin:0}' . $css . '</style>' . $imported);
    foreach (array('photo.svg' => 1280, 'photo-500.svg' => 500) as $file => $width) {
        file_put_contents($dir . '/' . $file, '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . ($width * 9 / 16) . '"></svg>');
    }
    $widths = array(390, 768, 1440);
    $page = '<!doctype html>';
    foreach ($widths as $width) {
        foreach (array('source', 'imported') as $side) {
            $page .= '<iframe src="' . $side . '.html" width="' . $width . '" height="900"></iframe>';
        }
    }
    $page .= <<<'HTML'
<script>
window.onload = () => {
    const frames = Array.from(document.querySelectorAll('iframe'));
    const images = frames.map(frame => frame.contentDocument.querySelector('img'));
    const settled = () => frames.every((frame, i) => frame.contentWindow.innerWidth === frame.clientWidth
        && images[i]?.complete && images[i].naturalWidth > 0 && images[i].getBoundingClientRect().width > 0);
    const poll = attempt => {
        if (settled()) {
            const pre = document.createElement('pre');
            pre.id = 'widths';
            pre.textContent = JSON.stringify(images.map(image => image.getBoundingClientRect().width));
            document.body.append(pre);
        } else if (attempt < 500) {
            setTimeout(() => poll(attempt + 1), 20);
        }
    };
    poll(0);
};
</script>
HTML;
    file_put_contents($dir . '/measure.html', $page);
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --force-device-scale-factor=1 --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
    if (!preg_match('/<pre id="widths">(.*?)<\/pre>/', $output, $measurement)) {
        throw new RuntimeException('Missing settled browser measurements.');
    }
    $measured = json_decode($measurement[1], true, 512, JSON_THROW_ON_ERROR);
    foreach ($widths as $index => $viewport) {
        [$source, $copy] = array_slice($measured, 2 * $index, 2);
        if (abs($source - $copy) > 1) {
            throw new RuntimeException("Image width at {$viewport}px: source {$source}px, imported {$copy}px.");
        }
    }
} finally {
    foreach (glob($dir . '/*') ?: array() as $path) {
        unlink($path);
    }
    rmdir($dir);
}
echo 'PASS: an image observed at one viewport keeps its source sizes elsewhere ' . $measurement[1] . "\n";
