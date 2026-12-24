<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A figure can hold more than one figcaption; the browser renders each as its
// own block. core/image keeps one caption, so the figure lowers as a group
// and every caption keeps its line box (a ZWJ-only caption still paints one)
// and only the author's margins (#8879).
$source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/figure-multiple-captions.html');
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
$css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)), 'content'));

$failures = array();
if ( ! str_contains($markup, 'The photo credit line.') || ! str_contains($markup, ">\u{200D}</p>") ) {
    $failures[] = 'Both captions are kept: ' . $markup;
}
if ( ! str_contains($markup, '<!-- wp:image ') ) {
    $failures[] = 'The image stays native core/image: ' . $markup;
}

$chrome = HeadlessChrome::find();
if ( '' !== $chrome ) {
    // Core's figure and image defaults that the compiled CSS must override.
    $core = ':where(figure){margin:0 0 1em}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
    $dir = tempnam(HeadlessChrome::tempDirectory(), 'figure-captions-');
    unlink($dir);
    mkdir($dir);
    try {
        file_put_contents($dir . '/source.html', $source);
        file_put_contents($dir . '/compiled.html', '<!doctype html><style>' . $core . "\n" . $css . '</style>' . $markup);
        file_put_contents($dir . '/measure.html', '<!doctype html><iframe src="source.html" width="1000" height="600"></iframe><iframe src="compiled.html" width="1000" height="600"></iframe><script>
window.onload = () => {
    const tops = [...document.querySelectorAll("iframe")].map(frame => {
        const paragraphs = [...frame.contentDocument.querySelectorAll("p")];
        const at = text => paragraphs.find(p => p.textContent === text).getBoundingClientRect().top;
        return at("After the photo.") - at("Before the photo.");
    });
    const report = document.createElement("pre");
    report.id = "tops";
    report.textContent = JSON.stringify(tops);
    document.body.append(report);
};
</script>');
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
        if ( ! preg_match('/<pre id="tops">(.*?)<\/pre>/', $output, $measurement) ) {
            $failures[] = 'Missing browser measurements.';
        } else {
            [$sourceTop, $compiledTop] = json_decode($measurement[1], true, 512, JSON_THROW_ON_ERROR);
            if ( abs($sourceTop - $compiledTop) > 1 ) {
                $failures[] = 'The content after the figure starts ' . $compiledTop . 'px below the content before it, source ' . $sourceTop . 'px.';
            }
        }
    } finally {
        foreach ( glob($dir . '/*') ?: array() as $path ) {
            unlink($path);
        }
        rmdir($dir);
    }
}

if ( array() !== $failures ) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo 'PASS: figure-multiple-captions' . PHP_EOL;
