<?php
declare(strict_types=1);

// The last row of a price table holds a smaller table across both columns. Its
// cell must not widen the first column, nor be squeezed into it.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$html = '<!doctype html><html><head><meta charset="utf-8"><title>Prices</title><style>body{margin:0;font:16px/24px Arial}'
    . 'table{border-collapse:collapse}.prices{width:600px}.prices td{padding:12px;border-top:1px solid #ccc;vertical-align:top}.nested{width:95%;margin-left:auto}.nested td{border:0}.prices .flush{padding-left:0;padding-right:0}'
    . '</style></head><body><main><table class="prices"><tbody><tr><td>One session</td><td align="right">60 euro</td></tr>'
    . '<tr><td colspan="2" class="flush"><table class="nested"><tbody><tr><td>Weekly</td><td align="right">50 euro</td></tr></tbody></table></td></tr></tbody></table><p>After</p></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$core = '.wp-block-columns{display:flex}.wp-block-column{flex-grow:1}.wp-block-group{box-sizing:border-box}';
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/layout-table-spanning-row-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    $measured = array();
    foreach (array('source' => $html, 'converted' => '<!doctype html><style>' . $core . $css . '</style>' . $result['serialized_blocks']) as $name => $page) {
        file_put_contents($directory . '/' . $name . '.html', $page . '<script>addEventListener("load",()=>{const boxes={},walker=document.createTreeWalker(document.body,4);while(walker.nextNode()){const text=walker.currentNode.data.trim();if(!/^(One|60|Weekly|50|After)/.test(text))continue;'
            . 'const range=document.createRange();range.selectNodeContents(walker.currentNode);const box=range.getBoundingClientRect();boxes[text]=[Math.round(box.left),Math.round(box.top)]}document.body.innerHTML="<pre id=measurement>"+JSON.stringify(boxes)+"</pre>"})</script>');
        $lines = array();
        exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/' . $name . '.html') . ' 2>/dev/null', $lines);
        if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
            throw new RuntimeException('The browser must report the texts of the ' . $name . ' page.');
        }
        $measured[$name] = json_decode($matches[1], true);
    }
    foreach ($measured['source'] as $text => $position) {
        $converted = $measured['converted'][$text] ?? array(-1, -1);
        if (abs($position[0] - $converted[0]) > 1 || abs($position[1] - $converted[1]) > 2) {
            throw new RuntimeException($text . ' must keep its position: ' . json_encode($measured));
        }
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Layout table spanning row passed\n";
