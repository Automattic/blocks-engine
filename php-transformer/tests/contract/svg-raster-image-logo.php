<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Reduced from a live static-site import (issue #8023). The brand logo is an
// SVG that wraps a raster <image> behind a colour-matrix filter. A lowered
// SVG renders as its own image document, which never fetches an external
// <image href>, so the artifact embeds the raster and the SVG lowers to a
// native linked core/image. The logo must paint inside the link at 88px.
$chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
// A solid green 4x4 RGB PNG: the filter maps green to full alpha.
$png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 4, 4, 8, 2, 0, 0, 0))
    . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\x00\xff\x00", 4), 4)))
    . $chunk('IEND', '');
$html = '<!doctype html><html><head><title>Brand</title><style>.brand{display:flex}.brand .logo{width:88px;height:auto}</style></head><body>
<header><a class="brand" href="/" aria-label="Home">
  <svg class="logo" viewBox="0 0 348 228" width="348" height="228" aria-hidden="true">
    <defs><filter id="f1" x="0" y="0" width="100%" height="100%">
      <feColorMatrix type="matrix" values="1 0 0 0 0  0 1 0 0 0  0 0 1 0 0  0 2.5 0 0 -0.35"></feColorMatrix>
    </filter></defs>
    <image href="logo.png" width="348" height="228" filter="url(#f1)"></image>
  </svg>
</a></header><main><h1>Home</h1></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html, 'logo.png' => $png)))->toArray();
$markup = (string) $result['serialized_blocks'];
if (str_contains($markup, '<!-- wp:html') || 1 !== preg_match('#<!-- wp:image [^>]*\blogo\b.*?<a href="/"><img src="([^"]+\.svg)"#s', $markup, $match)) {
    throw new RuntimeException('The raster-backed SVG logo must lower to a linked core/image, not core/html: ' . $markup);
}
$dir = sys_get_temp_dir() . '/svg-raster-image-logo-' . bin2hex(random_bytes(6));
mkdir($dir);
$css = '';
foreach ($result['assets'] as $asset) {
    if ('css' === ($asset['kind'] ?? '')) {
        $css .= (string) $asset['content'] . "\n";
    } elseif ($match[1] === ($asset['path'] ?? null)) {
        if (!str_contains((string) $asset['content'], 'href="data:image/png;base64,')) {
            throw new RuntimeException('The materialized logo must embed its raster: ' . $asset['content']);
        }
        @mkdir($dir . '/' . dirname($asset['path']), 0777, true);
        file_put_contents($dir . '/' . $asset['path'], (string) $asset['content']);
    }
}
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium'));
if ('' === $chrome) throw new RuntimeException('Browser required for the SVG raster logo contract.');
try {
    file_put_contents($dir . '/test.html', '<!doctype html><style>' . $css . '</style>'
        . '<style>.wp-block-image img{max-width:100%;height:auto}</style>' . $markup
        . '<script>window.onload=function(){var i=document.querySelector("a[href=\'/\']>img"),c=document.createElement("canvas");'
        . 'c.width=c.height=8;var x=c.getContext("2d");x.drawImage(i,0,0,8,8);var p=x.getImageData(4,4,1,1).data;'
        . 'document.body.dataset.logo=i.getBoundingClientRect().width+":"+p[1]+":"+p[3]}</script>');
    $output = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome)
        . ' --headless --no-sandbox --disable-gpu --allow-file-access-from-files --user-data-dir=' . escapeshellarg($dir . '/profile')
        . ' --window-size=1280,800 --dump-dom --virtual-time-budget=2000 '
        . escapeshellarg('file://' . $dir . '/test.html') . ' 2>/dev/null');
    if (1 !== preg_match('/data-logo="([^"]*)"/', (string) $output, $logo) || '88:255:255' !== $logo[1]) {
        throw new RuntimeException('The logo must paint its green raster at 88px (width:green:alpha), got ' . ($logo[1] ?? 'nothing') . '.');
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "svg raster image logo: passed\n";
