<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A line that holds only breaks has height but no width, so it fits beside a
// float that fills the row instead of dropping below it.
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/break-only-line-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    foreach (array('<br>', '<br><br>', '<span><br></span>') as $line) {
        $source = '<style>body,p{margin:0;font:16px/20px sans-serif}.photo{float:left;width:100%;height:30px}.end{clear:both}</style>'
            . '<div><div class="photo">Photo</div><div>' . $line . '</div><div class="end">End</div></div>';
        $out = (new HtmlTransformer())->transform($source)->toArray();
        $css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
        $tops = array();
        foreach (array('source' => $source, 'converted' => '<style>' . $css . '</style>' . $out['serialized_blocks']) as $side => $page) {
            file_put_contents($dir . '/test.html', '<!doctype html><meta charset="utf-8">' . $page
                . '<script>onload=()=>{document.body.dataset.probe=document.querySelector(".end").getBoundingClientRect().top}</script>');
            $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
                . ' --window-size=800,600 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
            if (1 !== preg_match('/data-probe="([^"]+)"/', $output, $match)) {
                throw new RuntimeException("{$line}: the {$side} probe did not run.");
            }
            $tops[$side] = $match[1];
        }
        if ($tops['source'] !== $tops['converted']) {
            throw new RuntimeException("{$line}: the text below the float starts at a different height: " . json_encode($tops));
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "break-only line beside a float: passed\n";
