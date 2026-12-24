<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// core/video wraps the source <video> in a figure. Core's theme styles give it
// a 1em bottom margin the source never had, and `vertical-align:middle` closes
// the descent an inline video leaves below its baseline. Content after the
// video has to start where it did in the source.
$video = static fn (string $attributes = ''): string => '<video ' . $attributes . ' controls src="clip.mp4" poster="poster.svg"></video>';
$base = 'body{margin:0;font:20px/30px Arial}.box{width:320px}.next{height:10px}video{width:100%;height:auto}';
$cases = array(
    'inline video'            => array('', '<div class="box">' . $video() . '</div>'),
    'block video'             => array('.clip{display:block}', '<div class="box">' . $video('class="clip"') . '</div>'),
    'bottom-aligned video'    => array('.clip{vertical-align:bottom}', '<div class="box">' . $video('class="clip"') . '</div>'),
    'video beside a heading'  => array('h2{margin:0}', '<div class="box"><h2>Title</h2>' . $video() . '</div>'),
    'block video with margin' => array('.clip{display:block;margin:0 0 24px}', '<div class="box">' . $video('class="clip"') . '</div>'),
    'flex item video'         => array('.box{display:flex}', '<div class="box">' . $video() . '</div>'),
);
$core = '.wp-block-video{box-sizing:border-box}.wp-block-video video{width:100%;height:auto;vertical-align:middle}.wp-block-video{margin:0 0 1em 0}';
$chrome = HeadlessChrome::find(true);
$dir = sys_get_temp_dir() . '/video-figure-line-spacing-' . bin2hex(random_bytes(6));
$failures = array();
mkdir($dir);
file_put_contents($dir . '/poster.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360"/>');
try {
    foreach ( $cases as $name => [$rules, $content] ) {
        $source = '<style>' . $base . $rules . '</style><main>' . $content . '<div class="next">Next</div></main>';
        $out = (new HtmlTransformer())->transform($source)->toArray();
        $css = implode("\n", array_column(array_filter($out['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
        $tops = array();
        foreach ( array( 'source' => $source, 'converted' => '<style>' . $core . '</style><style>' . $css . '</style>' . $out['serialized_blocks'] ) as $side => $page ) {
            file_put_contents($dir . '/test.html', '<!doctype html>' . $page
                . '<script>onload=()=>{document.body.dataset.probe=document.querySelector(".next").getBoundingClientRect().top.toFixed(1)}</script>');
            $output = (string) shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
                . ' --window-size=800,600 --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
            if ( 1 !== preg_match('/data-probe="([\d.]+)"/', $output, $match) ) {
                throw new RuntimeException("{$name}: the {$side} probe did not run.");
            }
            $tops[ $side ] = (float) $match[1];
        }
        if ( getenv('SHOW_TOPS') ) {
            echo $name . ' ' . json_encode($tops) . "\n";
        }
        if ( abs($tops['source'] - $tops['converted']) > 0.5 ) {
            $failures[] = "{$name}: content after the video starts at {$tops['converted']}px, expected {$tops['source']}px.";
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
if ( array() !== $failures ) {
    throw new RuntimeException(implode("\n", $failures));
}
echo "video figure line spacing: passed\n";
