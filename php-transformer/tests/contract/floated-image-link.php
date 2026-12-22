<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// The figure around a linked image generates no box, so a link that states its own
// float or clear inline has to carry them itself: text wraps beside it, and it
// starts below an earlier float.
$source = '<style>body{margin:0;font:16px/20px sans-serif}p{margin:0}.early{float:left;width:50px;height:30px}</style>
<div><div class="early">Early</div><div style="text-align:center"><a href="/plate" style="clear:left;float:left;margin-right:10px"><img src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22/%3E" width="100" height="80" alt="Plate"></a></div><p>Beside.</p></div>';
$out = (new HtmlTransformer())->transform($source)->toArray();
$css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$core = '.wp-block-image a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/floated-image-link-' . bin2hex(random_bytes(6));
mkdir($dir);
$boxes = array();
try {
    foreach (array('source' => $source, 'converted' => '<style>' . $core . '</style><style>' . $css . '</style>' . $out['serialized_blocks']) as $side => $page) {
        file_put_contents($dir . '/test.html', '<!doctype html>' . $page
            . '<script>onload=()=>{document.body.dataset.probe=[...document.querySelectorAll("img,p:last-of-type")].map(e=>{const r=e.getBoundingClientRect();return [r.left,r.top]}).join()}</script>');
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
if ('0,30,0,0' !== $boxes['source'] || $boxes['source'] !== $boxes['converted']) {
    throw new RuntimeException('The floated link moved: ' . json_encode($boxes));
}
echo "floated image link: passed\n";
