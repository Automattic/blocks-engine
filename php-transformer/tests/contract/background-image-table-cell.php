<?php
declare(strict_types=1);

// An empty table cell that only paints a background takes no part in the
// baseline of its row. The image that replaces the background must not push the
// row's other cells down to its bottom edge.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Link</title><style>body{margin:0}'
    . '.more a{display:table;font-size:14px;line-height:18px;text-decoration:none}'
    . '.line{height:2px;width:66px;margin-top:22px;background:#111}'
    . '.more span{display:table-cell;vertical-align:middle}'
    . '.link-btn{display:table-cell;width:48px;height:48px;background:url(arrow.png) no-repeat}'
    . '</style></head><body><main><div class="more"><a href="/contact"><div class="line"></div><span>Contact</span><div class="link-btn"></div></a></div><p>After</p></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'arrow.png' => base64_decode(explode(',', $png)[1]))))->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
if (! str_contains($result['serialized_blocks'], 'wp:image')) {
    throw new RuntimeException('The background must become an image block.');
}
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/background-image-table-cell-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    $measured = array();
    foreach (array('source' => $html, 'converted' => '<!doctype html><style>' . $css . '</style>' . preg_replace('/src="[^"]*"/', 'src="' . $png . '"', $result['serialized_blocks'])) as $name => $page) {
        file_put_contents($directory . '/' . $name . '.html', $page . '<script>addEventListener("load",()=>{const top=e=>document.querySelector(e).getBoundingClientRect().top;'
            . 'document.body.innerHTML="<pre id=measurement>"+(top(".line")-top(".more"))+"</pre>"})</script>');
        $lines = array();
        exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/' . $name . '.html') . ' 2>/dev/null', $lines);
        if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
            throw new RuntimeException('The browser must report the line position of the ' . $name . ' page.');
        }
        $measured[$name] = (float) $matches[1];
    }
    if (22.0 !== $measured['source'] || $measured['source'] !== $measured['converted']) {
        throw new RuntimeException('The line must stay 22px below the top of its row: ' . json_encode($measured));
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Background image table cell passed\n";
