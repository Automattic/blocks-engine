<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// #8437: the image has an author width only at the narrow breakpoint.
$html = <<<'HTML'
<!doctype html>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
.post-body .snippet-thumbnail { float:left; max-height:128px; max-width:128px }
.post-body .snippet-thumbnail img { max-width:100% }
@media (max-width: 800px) { .post-body .snippet-thumbnail img { height:20vw; width:20vw; max-height:128px; max-width:128px } }
</style>
<div class="post-body"><div class="snippet-thumbnail">
<img data-blocks-engine-node-id="n1" alt="Image" sizes="(max-width: 800px) 20vw, 128px" src="x.svg" srcset="x.svg 256w, x-w128-h128.svg 128w">
</div></div>
HTML;
$compile = static function (string $source, bool $capture = true, bool $partial = false): array {
    // Observed border-box widths of the listing thumbnail, not the 256w src's
    // intrinsic width. The capture's narrow viewport is 402px, not 390px.
    $viewports = $observations = array();
    foreach (array('mobile' => array(402, 80.390625), 'tablet' => array(768, 128), 'desktop' => array(1440, 128)) as $name => [$viewport, $width]) {
        $viewports[$name] = array('width' => $viewport, 'height' => 900);
        $observations[$name] = array(
            'border_box' => array('x' => 16, 'y' => 72, 'width' => $width, 'height' => $width),
            'used_styles' => array('display' => 'inline', 'width' => $width . 'px', 'max-width' => '100%'),
        );
    }
    if ($partial) {
        unset($observations['desktop']);
    }
    $files = array('index.html' => $source);
    if ($capture) {
        $files['box-tree/index.json'] = json_encode(array(
            'schema' => 'blocks-engine/box-tree/v2',
            'source_path' => 'index.html',
            'source_hash' => hash('sha256', $source),
            'viewports' => $viewports,
            'nodes' => array('n1' => array('children' => array(), 'viewports' => $observations)),
        ), JSON_THROW_ON_ERROR);
    }
    return (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => $files))->toArray();
};

$picture = (string) preg_replace('/(<img[^>]*>)/', '<picture><source media="(max-width: 800px)" srcset="art-direction.svg">$1</picture>', $html);
$density = str_replace('x.svg 256w, x-w128-h128.svg 128w', 'x.svg 2x, x-w128-h128.svg 1x', $html);
foreach (array(
    'no observations' => $compile($html, false),
    'incomplete observations' => $compile($html, true, true),
    'picture source selection' => $compile($picture),
    'density candidates' => $compile($density),
) as $label => $fallback) {
    if (!str_contains($fallback['serialized_blocks'], 'wp:custom/responsive-media')) {
        throw new RuntimeException('Expected responsive-media for ' . $label . '.');
    }
}

$result = $compile($html);
$markup = $result['serialized_blocks'];
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
if (str_contains($markup, 'wp:custom/responsive-media') || !str_contains($markup, '<!-- wp:image ')) {
    throw new RuntimeException('Complete width observations must lower the thumbnail to core/image: ' . $markup);
}
if (!str_contains($markup, 'src="x.svg"') || str_contains($markup, 'srcset') || str_contains($markup, 'x-w128-h128.svg')
    || !str_contains($markup, '"blocksEngineImageSelection":{"src":"x.svg"}')) {
    throw new RuntimeException('The native block must use src and leave candidate generation to WordPress: ' . $markup);
}
if (!preg_match('/(be-inline-geometry-[a-f0-9]{16})/', $markup, $carrier)
    || !str_contains($css, ':root figure.' . $carrier[1] . ' img{width:')) {
    throw new RuntimeException('The native block must carry the observed width rules.');
}

$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    exit(0);
}
$dir = tempnam(HeadlessChrome::tempDirectory(), 'observed-image-');
unlink($dir);
mkdir($dir);
try {
    file_put_contents($dir . '/source.html', $html);
    // Core's content filter can add intrinsic dimensions from the attachment.
    $bound = str_replace('<img ', '<img width="256" height="256" ', $markup);
    file_put_contents($dir . '/imported.html', '<!doctype html><style>' . $css . '</style>' . $bound);
    foreach (array('x.svg' => 256, 'x-w128-h128.svg' => 128) as $file => $size) {
        file_put_contents($dir . '/' . $file, '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '"></svg>');
    }
    $widths = array(390, 768, 1440);
    $page = '<!doctype html>';
    foreach ($widths as $width) {
        foreach (array('source', 'imported') as $side) {
            $page .= '<iframe src="' . $side . '.html" width="' . $width . '" height="500"></iframe>';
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
        [$source, $imported] = array_slice($measured, 2 * $index, 2);
        if (abs($source - $imported) > 1) {
            throw new RuntimeException("Image width at {$viewport}px: source {$source}px, imported {$imported}px.");
        }
    }
} finally {
    foreach (glob($dir . '/*') ?: array() as $path) {
        unlink($path);
    }
    rmdir($dir);
}
echo 'PASS: observed responsive image widths ' . $measurement[1] . "\n";
