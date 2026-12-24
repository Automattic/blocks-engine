<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An image with `width:100%` inside a shrink-to-fit frame shows at its natural
// width, limited to the column. core/image keeps no frame, so the percentage
// must not stretch the image across the figure. A block frame still fills.
// An inline frame also stood on the figure's line, so `text-align` still
// places the image, and the line keeps its height.
$source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/figure-shrink-to-fit-frame.html');
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
$css = implode("\n", array_column(array_filter($result['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)), 'content'));

$failures = array();
foreach ( array( 'Narrow' => 'auto', 'Wide' => 'auto', 'Filled' => '100%', 'End' => 'auto', 'Block' => 'auto', 'Top' => 'auto' ) as $alt => $width ) {
    if ( 1 !== preg_match('/<img [^>]*alt="' . $alt . '" style="width:' . $width . '[;"]/', $markup) ) {
        $failures[] = $alt . ' image must be saved with width:' . $width . ': ' . $markup;
    }
}

$chrome = HeadlessChrome::find();
if ( '' !== $chrome ) {
    // Core's figure and image defaults that the compiled CSS must override.
    $core = ':where(figure){margin:0 0 1em}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
    $dir = tempnam(HeadlessChrome::tempDirectory(), 'figure-fit-');
    unlink($dir);
    mkdir($dir);
    try {
        file_put_contents($dir . '/source.html', $source);
        file_put_contents($dir . '/compiled.html', '<!doctype html><style>' . $core . "\n" . $css . '</style>' . $markup);
        file_put_contents($dir . '/measure.html', '<!doctype html>' . implode('', array_map(static fn (int $width): string => '<iframe src="source.html" width="' . $width . '" height="600"></iframe><iframe src="compiled.html" width="' . $width . '" height="600"></iframe>', array( 1000, 400 ))) . '<script>
window.onload = () => {
    const boxes = [...document.querySelectorAll("iframe")].map(frame => [...frame.contentDocument.images].map(image => {
        const box = image.getBoundingClientRect();
        return [box.left, box.top, box.width, box.height].map(Math.round).join(" ");
    }));
    const report = document.createElement("pre");
    report.id = "boxes";
    report.textContent = JSON.stringify(boxes);
    document.body.append(report);
};
</script>');
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --allow-file-access-from-files --hide-scrollbars --timeout=20000 --dump-dom ' . escapeshellarg('file://' . $dir . '/measure.html') . ' 2>/dev/null');
        if ( ! preg_match('/<pre id="boxes">(.*?)<\/pre>/', $output, $measurement) ) {
            $failures[] = 'Missing browser measurements.';
        } else {
            foreach ( array_chunk(json_decode($measurement[1], true, 512, JSON_THROW_ON_ERROR), 2) as [$sourceBoxes, $compiledBoxes] ) {
                if ( $sourceBoxes !== $compiledBoxes ) {
                    $failures[] = 'Image boxes (left top width height) are ' . json_encode($compiledBoxes) . ', source ' . json_encode($sourceBoxes) . '.';
                }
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
echo 'PASS: figure-shrink-to-fit-frame' . PHP_EOL;
