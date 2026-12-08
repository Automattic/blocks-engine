<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Reduced page from #8031. core/image saves a linked image as
// `figure.logo > a.footer-brand > img`, the reverse of the source nesting, so
// author rules that reach the image through its link (`.footer-brand .logo`)
// must follow the saved structure: the logo renders 136px wide (122px below
// 768px) like the source, on the front end and in the editor.
$image = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22348%22 height=%22228%22/%3E';
$source = '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0}'
    . '.footer-brand{display:inline-block}'
    . '.footer-brand .logo{width:136px;height:auto}'
    . '@media (max-width:767px){.footer-brand .logo{width:122px}}'
    . '</style></head><body><footer><div>'
    . '<a class="footer-brand" href="/"><img class="logo" src="logo.png" width="348" height="228" alt="Home"></a>'
    . '<p>About us<br>Local by design.</p>'
    . '</div></footer></body></html>';

$result = (new HtmlTransformer())->transform($source)->toArray();
$css = $editorCss = '';
foreach ($result['assets'] as $asset) {
    if ('css' !== ($asset['kind'] ?? null)) continue;
    if ('editor' === ($asset['stylesheet_target'] ?? null)) $editorCss .= $asset['content'] . "\n";
    else $css .= $asset['content'] . "\n";
}
$markup = str_replace('src="logo.png"', 'src="' . $image . '"', (string) $result['serialized_blocks']);
if (!str_contains($markup, '><a href="/" class="footer-brand')) {
    throw new RuntimeException('The linked logo must lower to a core/image figure around its link: ' . $markup);
}

$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v google-chrome || command -v chromium'));
if ('' === $chrome) throw new RuntimeException('Browser required for linked image link ancestry contract.');
$dir = sys_get_temp_dir() . '/linked-image-ancestry-' . bin2hex(random_bytes(6));
mkdir($dir);
// Core's block library styles for a linked image.
$core = '.wp-block-image a{display:inline-block}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}:where(figure){margin:0 0 1em}';
$probe = '<script>const r=document.querySelector("img").getBoundingClientRect();document.body.dataset.size=Math.round(r.width)+"x"+Math.round(r.height)</script>';
$pages = array(
    'source' => str_replace(array('src="logo.png"', '</body>'), array('src="' . $image . '"', $probe . '</body>'), $source),
    'front end' => '<!doctype html><html><head><style>body{margin:0}' . $core . $css . '</style></head><body>' . $markup . $probe . '</body></html>',
    'editor' => '<!doctype html><html><head><style>body{margin:0}' . $core . $css . $editorCss . '</style></head><body><div class="editor-styles-wrapper">' . $markup . '</div>' . $probe . '</body></html>',
);
try {
    foreach (array(1200 => '136x89', 390 => '122x80') as $width => $expected) {
        foreach ($pages as $name => $html) {
            $file = $dir . '/' . str_replace(' ', '-', $name) . '.html';
            file_put_contents($file, $html);
            $output = (string) shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome)
                . ' --headless --no-sandbox --disable-gpu --hide-scrollbars --user-data-dir=' . escapeshellarg($dir . '/profile')
                . ' --window-size=' . $width . ',800 --dump-dom --virtual-time-budget=1000 '
                . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            $size = preg_match('/data-size="([^"]*)"/', $output, $match) ? $match[1] : 'no probe';
            if ($expected !== $size) {
                throw new RuntimeException('The linked logo renders ' . $size . ' instead of ' . $expected . ' in the ' . $name . ' at ' . $width . "px.\n" . $markup . "\n" . $css);
            }
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "linked-image-link-ancestry: ok\n";
