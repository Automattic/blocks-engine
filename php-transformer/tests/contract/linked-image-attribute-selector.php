<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Blogger reduction from #8567. The source link's attribute is not part of
// core/image's save schema, but its responsive rule must still beat the
// synthetic figure's inline image display.
$source = '<!doctype html><html><head><style>'
    . '@media (max-width:800px){body.item-view .post-body a[imageanchor="1"] img{display:block;margin:0 auto}}'
    . '</style></head><body class="item-view"><div class="post-body">'
    . '<div class="separator" style="clear:both;text-align:center">'
    . '<a href="/media/x.png" imageanchor="1" style="margin-left:1em;margin-right:1em">'
    . '<img src="/media/x.webp" width="640" height="360"></a></div><p>Next</p></div></body></html>';
$out = (new HtmlTransformer())->transform($source)->toArray();
$css = '';
foreach ($out['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? null) && 'editor' !== ($asset['stylesheet_target'] ?? null)) {
        $css .= $asset['content'] . "\n";
    }
}
$markup = $out['serialized_blocks'];
if (!str_contains($markup, '<!-- wp:image') || !str_contains($markup, '<a href="/media/x.png"')) {
    throw new RuntimeException('The linked image must lower to core/image: ' . $markup);
}

$chrome = HeadlessChrome::find(true);
$file = sys_get_temp_dir() . '/linked-image-attribute-' . bin2hex(random_bytes(6)) . '.html';
// Restore the source document's body class around the emitted block fragment.
$probe = '<script>document.body.dataset.imageDisplay=getComputedStyle(document.querySelector("figure a img")).display</script>';
try {
    file_put_contents($file, '<!doctype html><html><head><meta charset="utf-8"><style>' . $css
        . '</style></head><body class="item-view">' . $markup . $probe . '</body></html>');
    foreach (array(768 => 'block', 801 => 'inline') as $width => $expected) {
        $output = (string) shell_exec(HeadlessChrome::command($chrome)
            . ' --hide-scrollbars --window-size=' . $width . ',800 --dump-dom '
            . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        preg_match('/data-image-display="([^"]*)"/', $output, $match);
        $actual = $match[1] ?? 'no browser probe';
        if ($expected !== $actual) {
            throw new RuntimeException("Expected linked image display:$expected at {$width}px, got $actual.");
        }
    }
} finally {
    unlink($file);
}
echo "Linked image attribute selector contract passed.\n";
