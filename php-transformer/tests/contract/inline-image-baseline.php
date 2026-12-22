<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An unlinked inline image sits on its line's baseline, so the line is taller than
// the image by the text's descent. Core's `.wp-block-image img{vertical-align:bottom}`
// takes that descent away unless the engine restores the source baseline.
$source = '<style>body{margin:0;font:16px/20px sans-serif}p{margin:0}.line{text-align:center}.top img{vertical-align:top}</style>
<div class="line"><img src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E" width="100" height="80" alt="Plate"></div>
<p>After.</p>
<div class="line top"><img src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E" width="100" height="80" alt="Plate"></div>
<p>End.</p>';
$out = (new HtmlTransformer())->transform($source)->toArray();
$css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$core = '.wp-block-image a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/inline-image-baseline-' . bin2hex(random_bytes(6));
mkdir($dir);
$boxes = array();
try {
    foreach (array('source' => $source, 'converted' => '<style>' . $core . '</style><style>' . $css . '</style>' . $out['serialized_blocks']) as $side => $page) {
        file_put_contents($dir . '/test.html', '<!doctype html>' . $page
            . '<script>onload=()=>{document.body.dataset.probe=[...document.images].map((i,n)=>getComputedStyle(i).verticalAlign+" "+Math.round(document.querySelectorAll("p")[n].getBoundingClientRect().top-i.getBoundingClientRect().bottom)).join()}</script>');
        $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
            . ' --window-size=800,600 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
        if (1 !== preg_match('/data-probe="([^"]+)"/', $output, $match)) {
            throw new RuntimeException("The {$side} probe did not run.");
        }
        $boxes[$side] = $match[1];
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
if ('baseline 5,top 0' !== $boxes['source'] || $boxes['source'] !== $boxes['converted']) {
    throw new RuntimeException('Inline image line boxes differ: ' . json_encode($boxes));
}
echo "inline image baseline: passed\n";
