<?php
declare(strict_types=1);

// A button sizes itself to its label, even when it is displayed as a block. The
// summary of the details block that replaces a disclosure button does the same.
// Elements around the button that go with it leave their spacing on the summary.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$html = '<!doctype html><html><head><meta charset="utf-8"><title>Blog</title><style>body{margin:0}'
    . '.btn{display:inline-block;padding:6px 12px;border:1px solid #333;font:16px/24px Arial;text-align:center;background:#fff}'
    . '@media (max-width:767px){.phone{display:inherit}}@media (min-width:768px){.phone{display:none}}'
    . 'p{margin:0}.row{display:flex}.wrapped{flex:1}.head{padding:4px}@media (min-width:380px){.head{padding:10px 6px}}'
    . '.bar{display:flex;height:20px;padding:0 0 8px;width:100%;border:0;font:16px/20px Arial}.plain{padding:5px;border:0;font:16px/20px Arial}'
    . '</style></head><body><main><div class="box"><button class="btn phone" type="button" aria-expanded="false" aria-controls="topics">Topics</button>'
    . '<div id="topics" hidden><p>Ageing</p></div></div><p>After</p>'
    . implode('', array_map(static fn (string $class): string => '<div class="row"><div class="wrapped"><div class="head"><button class="' . $class . '" type="button" aria-expanded="false" aria-controls="' . $class . '">Show</button></div>'
        . '<div id="' . $class . '" role="region" hidden><p>Body</p></div></div></div>', array('bar', 'plain')))
    . '</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
if (! str_contains($result['serialized_blocks'], 'wp:details')) {
    throw new RuntimeException('The disclosure must become a details block.');
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/disclosure-button-width-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    // An iframe gives the exact width: a headless window has a minimum one.
    $frame = static fn (string $page): string => '<iframe width="390" height="600" srcdoc="' . htmlspecialchars($page, ENT_QUOTES) . '"></iframe>';
    file_put_contents($directory . '/fixture.html', '<!doctype html>' . $frame($html) . $frame('<!doctype html><style>' . $css . '</style>' . $result['serialized_blocks']) . '<script>addEventListener("load",()=>{'
        . 'const widths=[...document.querySelectorAll("iframe")].map(f=>f.contentDocument.querySelector(".btn").getBoundingClientRect().width);'
        . 'const heights=[...document.querySelectorAll("iframe")].map(f=>[...f.contentDocument.querySelectorAll(".wrapped")].map(e=>e.getBoundingClientRect().height));'
        . 'document.body.innerHTML="<pre id=measurement>"+JSON.stringify([...widths,...heights])+"</pre>"})</script>');
    exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/fixture.html') . ' 2>/dev/null', $lines);
    if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
        throw new RuntimeException('The browser must report the button widths.');
    }
    [$source, $converted, $sourceHeights, $convertedHeights] = json_decode($matches[1], true);
    if ($source > 100 || abs($source - $converted) > 0.5) {
        throw new RuntimeException('The control must keep its label width: ' . $matches[1]);
    }
    if ($sourceHeights != array(40, 50) || $sourceHeights != $convertedHeights) {
        throw new RuntimeException('The spacing around the control must stay: ' . $matches[1]);
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Disclosure button width passed\n";
