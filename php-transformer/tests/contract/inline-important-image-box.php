<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An inline `!important` size on an image beats every stylesheet `!important`
// rule. The carrier restating it is a stylesheet rule itself, so it has to
// out-specify the projected author rule (`.fill.wp-block-image>img`).
$image = static fn (string $attributes): string => '<img ' . $attributes . ' alt="Plate" src="data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'900\' height=\'300\'/%3E">';
$cases = array(
    'class rule'       => array('.fill{width:100%!important;max-width:100%!important}', $image('class="fill" style="max-width:300px !important"'), 300),
    'ID rule'          => array('#hero .fill{width:100%!important;max-width:100%!important}', $image('class="fill" style="max-width:300px !important"'), 300),
    'conditional rule' => array('.fill{width:100%}@media(min-width:500px){.fill{max-width:100%!important}}', $image('class="fill" style="max-width:300px !important"'), 300),
    'normal inline'    => array('.fill{width:100%!important;max-width:100%!important}', $image('class="fill" style="max-width:300px"'), 600),
);
$core = '.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/inline-important-image-box-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    foreach ($cases as $name => [$rules, $content, $expected]) {
        $source = '<style>body{margin:0}.frame{width:600px}' . $rules . '</style><div class="frame" id="hero"><div>' . $content . '</div><p>After</p></div>';
        $out = (new HtmlTransformer())->transform($source)->toArray();
        $css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
        foreach (array('source' => $source, 'converted' => '<style>' . $core . '</style><style>' . $css . '</style>' . $out['serialized_blocks']) as $side => $page) {
            file_put_contents($dir . '/test.html', '<!doctype html>' . $page
                . '<script>onload=()=>{document.body.dataset.probe=Math.round(document.querySelector("img").getBoundingClientRect().width)}</script>');
            $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
                . ' --window-size=800,600 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
            if (1 !== preg_match('/data-probe="(\d+)"/', $output, $match)) {
                throw new RuntimeException("{$name}: the {$side} probe did not run.");
            }
            if ($expected !== (int) $match[1]) {
                throw new RuntimeException("{$name}: the {$side} image is {$match[1]}px wide, expected {$expected}px.\n" . $css);
            }
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "inline important image box: passed\n";
