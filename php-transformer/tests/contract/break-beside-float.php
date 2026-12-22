<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// The empty line a bare `<br>` leaves sits beside an earlier float. Core clears
// spacers (`.wp-block-spacer{clear:both}`), which would push that line below it.
$source = '<style>body{margin:0;font:16px/20px sans-serif}.thumb{float:left;width:100px;height:100px}.end{clear:both}</style>
<div><div><div class="thumb">Thumb</div></div><br><div class="end">End</div></div>';
$out = (new HtmlTransformer())->transform($source)->toArray();
if (1 !== substr_count($out['serialized_blocks'], '<!-- wp:spacer ')) {
    throw new RuntimeException('The break must become one spacer: ' . $out['serialized_blocks']);
}
$css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$core = '.wp-block-spacer{clear:both}';
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/break-beside-float-' . bin2hex(random_bytes(6));
mkdir($dir);
$boxes = array();
try {
    foreach (array('source' => $source, 'converted' => '<style>' . $core . '</style><style>' . $css . '</style>' . $out['serialized_blocks']) as $side => $page) {
        file_put_contents($dir . '/test.html', '<!doctype html>' . $page
            . '<script>onload=()=>{document.body.dataset.probe=document.querySelector(".end").getBoundingClientRect().top}</script>');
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
if ('100' !== $boxes['source'] || $boxes['source'] !== $boxes['converted']) {
    throw new RuntimeException('The box after the break moved: ' . json_encode($boxes));
}
echo "break beside a float: passed\n";
