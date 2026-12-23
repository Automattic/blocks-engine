<?php
declare(strict_types=1);

// An image in an authored figure is inline unless the author says otherwise:
// its vertical margins size the line it sits on instead of collapsing with the
// figure's neighbours, and the figure's text alignment places it.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Post</title><style>body{margin:0;font:16px/24px Arial}p{margin:0}'
    . '.image{margin:0;text-align:center}.image img{margin:15px 0}'
    . '</style></head><body><main><p>Before</p><figure class="image"><img src="' . $png . '" width="200" height="100" alt="Photo"></figure><p>After</p></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$core = '.wp-block-image>a,.wp-block-image>figure>a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/figure-inline-image-margin-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    $measured = array();
    foreach (array('source' => $html, 'converted' => '<!doctype html><style>' . $core . $css . '</style>' . preg_replace('/src="[^"]*"/', 'src="' . $png . '"', $result['serialized_blocks'])) as $name => $page) {
        file_put_contents($directory . '/' . $name . '.html', $page . '<script>addEventListener("load",()=>{const image=document.querySelector("img").getBoundingClientRect(),figure=document.querySelector("figure").getBoundingClientRect();'
            . 'document.body.innerHTML="<pre id=measurement>"+JSON.stringify([image.left,image.top,figure.top,figure.height].map(Math.round))+"</pre>"})</script>');
        $lines = array();
        exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/' . $name . '.html') . ' 2>/dev/null', $lines);
        if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
            throw new RuntimeException('The browser must report the boxes of the ' . $name . ' page.');
        }
        $measured[$name] = $matches[1];
    }
    if ($measured['source'] !== $measured['converted']) {
        throw new RuntimeException('The image and its figure must keep their boxes: ' . json_encode($measured));
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Figure inline image margin passed\n";
