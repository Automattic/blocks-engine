<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// The width models the capture's responsive image. Overflow keeps the host
// independently measurable instead of letting it fold into the image figure.
$source = <<<'HTML'
<!doctype html>
<style>
.header-widget { font: 16px Arial, sans-serif; overflow: hidden; }
.header-widget img { width: 28vw; height: auto; }
</style>
<div class="header-widget"><a class="header-image-wrapper" href="/"><img src="logo.svg" width="403" height="403"></a></div>
HTML;
$logo = '<svg xmlns="http://www.w3.org/2000/svg" width="403" height="403"></svg>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $source, 'logo.svg' => $logo),
))->toArray();
$markup = $result['serialized_blocks'];
if (!str_contains($markup, '<!-- wp:image ')) {
    throw new RuntimeException('The linked image must lower to native core/image.');
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === $asset['kind']), 'content'));
$chrome = HeadlessChrome::find();
if ('' === $chrome) {
    return;
}

$core = '.wp-block-image a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
$compiled = '<!doctype html><style>' . $core . "\n" . $css . '</style>' . $markup;
$dir = tempnam(HeadlessChrome::tempDirectory(), 'inline-image-');
unlink($dir);
mkdir($dir);
try {
    file_put_contents($dir . '/logo.svg', $logo);
    file_put_contents($dir . '/source.html', $source);
    file_put_contents($dir . '/compiled.html', $compiled);
    $page = '<!doctype html>';
    $widths = array(390, 768, 1440);
    foreach ($widths as $width) {
        foreach (array('source', 'compiled') as $side) {
            $page .= '<iframe src="' . $side . '.html" width="' . $width . '" height="500"></iframe>';
        }
    }
    $page .= <<<'HTML'
<script>
window.onload = () => {
    const frames = Array.from(document.querySelectorAll('iframe'));
    const poll = () => {
        const measurements = frames.map(frame => {
            const host = frame.contentDocument.querySelector('.header-widget');
            const image = host?.querySelector('img');
            if (frame.contentWindow.innerWidth !== frame.clientWidth || !image?.complete
                || !image.naturalWidth || !image.getBoundingClientRect().width) return null;
            return host.getBoundingClientRect().height;
        });
        if (measurements.includes(null)) {
            setTimeout(poll, 20);
            return;
        }
        const report = document.createElement('pre');
        report.id = 'heights';
        report.textContent = JSON.stringify(measurements);
        document.body.append(report);
    };
    poll();
};
</script>
HTML;
    file_put_contents($dir . '/measure.html', $page);
    $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
    if (!preg_match('/<pre id="heights">(.*?)<\/pre>/', $output, $measurement)) {
        throw new RuntimeException('Missing browser container heights.');
    }
    $heights = json_decode($measurement[1], true, 512, JSON_THROW_ON_ERROR);
    foreach (array(113, 219, 407) as $i => $expected) {
        [$sourceHeight, $compiledHeight] = array_slice($heights, $i * 2, 2);
        if (abs($sourceHeight - $expected) > 1 || abs($compiledHeight - $sourceHeight) > 1) {
            throw new RuntimeException('Container height mismatch at ' . $widths[$i] . 'px; source/compiled pairs: ' . $measurement[1]);
        }
    }
} finally {
    foreach (glob($dir . '/*') ?: array() as $path) {
        unlink($path);
    }
    rmdir($dir);
}
echo 'PASS: linked inline image source/compiled height pairs: ' . $measurement[1] . "\n";
