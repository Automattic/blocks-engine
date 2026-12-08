<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// core/image saves aspectRatio and scale as inline styles on the <img>. When a
// source media rule also sets the property, its value must still win below the
// breakpoint, on the front end and in the editor canvas (#8032).
$source = '<style>'
    . '.pano{display:grid;grid-template-columns:1fr;place-items:center;width:100%}'
    . '.pano img{object-fit:cover;aspect-ratio:1.7;grid-area:1/1;width:44%;height:auto}'
    . '@media (max-width:767px){.pano img{aspect-ratio:1.45;width:51%}.pano .b{object-fit:contain}}'
    . '</style><div class="pano">'
    . '<img class="a" src="a.png" width="1536" height="1024" alt="A">'
    . '<img class="b" src="a.png" width="1536" height="1024" alt="B"></div>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$markup = (string) preg_replace('/src="[^"]*"/', 'src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%221536%22 height=%221024%22/%3E"', $result['serialized_blocks']);

$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium'));
if ('' === $chrome) throw new RuntimeException('Browser required for conditioned image crop contract.');
$dir = sys_get_temp_dir() . '/conditioned-image-crop-' . bin2hex(random_bytes(6));
mkdir($dir);
$script = '<script>document.body.dataset.probe=[...document.querySelectorAll("figure img")].map(i=>{const r=i.getBoundingClientRect();'
    . 'return (r.width/r.height).toFixed(2)+":"+getComputedStyle(i).objectFit}).join(",")</script>';
try {
    foreach (array('front end' => '%s', 'editor' => '<div class="editor-styles-wrapper">%s</div>') as $context => $wrapper) {
        file_put_contents($dir . '/test.html', '<!doctype html><body style="margin:0"><style>' . $css . '</style>'
            . sprintf($wrapper, $markup) . $script);
        foreach (array(390 => '1.45:cover,1.45:contain', 1200 => '1.70:cover,1.70:cover') as $width => $expected) {
            $output = (string) shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome)
                . ' --headless --no-sandbox --disable-gpu --user-data-dir=' . escapeshellarg($dir . '/profile')
                . ' --window-size=' . $width . ',800 --dump-dom --virtual-time-budget=1000 '
                . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
            $probe = preg_match('/data-probe="([^"]*)"/', $output, $match) ? $match[1] : 'no probe';
            if ($expected !== $probe) {
                throw new RuntimeException('The ' . $context . ' crop at ' . $width . 'px must follow the source rules (' . $expected . '): ' . $probe);
            }
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "conditioned-image-crop-attributes: ok\n";
