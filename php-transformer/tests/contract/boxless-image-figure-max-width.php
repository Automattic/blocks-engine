<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An image its source never caps keeps a shrink-to-fit column at least as wide
// as itself, also where the space around the column is narrower.
// Core's `.wp-block-image img{max-width:100%}` removes that contribution, so the
// column takes the width of its text and the image is squeezed into it.
$img = '<img src="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'640\' height=\'452\'/%3E" width="640" height="452" alt="Plate">';
$cases = array(
    'linked image'            => array('', '<div class="line"><a href="/plate">' . $img . '</a></div>', 640),
    'image on its own line'   => array('', '<div>' . $img . '</div>', 640),
    'image the author capped' => array('img{max-width:100%}', '<div class="line"><a href="/plate">' . $img . '</a></div>', null),
);
$core = '.wp-block-image a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}html :where(img[class*=wp-image-]){height:auto;max-width:100%}';
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/boxless-image-max-width-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    foreach ($cases as $name => [$rule, $content, $expected]) {
        $style = '<style>body{margin:0;font:16px/20px sans-serif}.frame{width:400px}.column{display:table}.line{text-align:center}' . $rule . '</style>';
        $source = $style . '<div class="frame"><div class="column"><div>Short text.</div>' . $content . '</div></div>';
        $out = (new HtmlTransformer())->transform($source)->toArray();
        $css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
        $widths = array();
        foreach (array('source' => $source, 'converted' => '<style>' . $core . '</style><style>' . $css . '</style>' . $out['serialized_blocks']) as $side => $page) {
            file_put_contents($dir . '/test.html', '<!doctype html>' . $page
                . '<script>onload=()=>{document.body.dataset.probe=["img",".column"].map(s=>Math.round(document.querySelector(s).getBoundingClientRect().width)).join()}</script>');
            $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
                . ' --window-size=800,600 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
            if (1 !== preg_match('/data-probe="([^"]+)"/', $output, $match)) {
                throw new RuntimeException("{$name}: the {$side} probe did not run.");
            }
            $widths[$side] = $match[1];
        }
        if ($widths['source'] !== $widths['converted'] || (null !== $expected && "{$expected},{$expected}" !== $widths['source'])) {
            throw new RuntimeException("{$name}: image,column widths differ: " . json_encode($widths));
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "boxless image figure max-width: passed\n";
