<?php
declare(strict_types=1);

// An image the author hides on phones stays hidden, whatever other rules style
// it. The block display that lets an image fill its figure is a default: a rule
// that never mentions display must not restate it above `display:none`. Shown
// again with `display:inherit`, it takes its source parent's display.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Icons</title><style>'
    . '.icon img{height:80px;width:80px}'
    . '@media (max-width:767px){.icon img{display:none}}'
    . 'main .row .icon img{opacity:.5}'
    . '@media (max-width:767px){.phone{display:inherit}}@media (min-width:768px){.phone{display:none}}'
    . '</style></head><body><main><div class="row"><div class="icon"><img src="' . $png . '" alt="Icon"></div><p>Text</p></div>'
    . '<div class="row"><img class="photo" src="' . $png . '" width="60" height="60" alt="Photo"></div>'
    . '<div class="row"><img class="phone" src="' . $png . '" width="50" height="50" alt="Phone"><p>Text</p></div></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$markup = '<style>' . $css . '</style>' . preg_replace('/src="[^"]*"/', 'src="' . $png . '"', $result['serialized_blocks']);
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/image-display-authored-hidden-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    // An iframe gives the exact width: a headless window has a minimum one.
    $frame = static fn (int $width): string => '<iframe width="' . $width . '" height="600" srcdoc="' . htmlspecialchars('<!doctype html>' . $markup, ENT_QUOTES) . '"></iframe>';
    file_put_contents($directory . '/fixture.html', '<!doctype html>' . $frame(390) . $frame(1200) . '<script>addEventListener("load",()=>{'
        . 'const heights=[...document.querySelectorAll("iframe")].map(f=>[...f.contentDocument.querySelectorAll("img")].map(i=>i.getBoundingClientRect().height));'
        . 'document.body.innerHTML="<pre id=measurement>"+JSON.stringify(heights)+"</pre>"})</script>');
    exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/fixture.html') . ' 2>/dev/null', $lines);
    if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
        throw new RuntimeException('The browser must report the image heights.');
    }
    if ('[[0,60,50],[80,60,0]]' !== $matches[1]) {
        throw new RuntimeException('The icon must be hidden at 390px and 80px tall at 1200px, beside a 60px photo, and the 50px phone image only at 390px: ' . $matches[1]);
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Image display authored hidden passed\n";
