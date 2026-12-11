<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Reduced from a one-page site import (issue #8366). An inline icon SVG sits
// alone above a heading, and a type rule gives it a bottom margin. The SVG
// becomes an image in a synthetic paragraph. The margin must still grow the
// icon's line box, or every heading below the icon moves up by the margin.
// The bigger margin under the media condition must follow too.
$source = '<style>
.cell{padding:20px 0 0}
.cell svg{width:26px;height:26px;fill:none;stroke:#333;margin-bottom:18px}
.cell h3{font-size:21px;margin:0 0 6px}
@media (max-width:600px){.cell svg{margin-bottom:30px}}
</style>
<div class="cell"><svg viewBox="0 0 24 24"><path d="M2 12h20"/></svg><h3>First item</h3><p>Short text.</p></div>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
if (1 !== preg_match('/<p class="[^"]*\bblocks-engine-synthetic-svg-paragraph\b[^"]*"><img\b/', $markup)) {
    throw new RuntimeException('The icon SVG must become an image in a synthetic paragraph: ' . $markup);
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$probe = '<script>const c=document.querySelector(".cell");document.body.dataset.offset=String(Math.round(c.querySelector("h3").getBoundingClientRect().top-c.getBoundingClientRect().top))</script>';
$dir = sys_get_temp_dir() . '/synthetic-svg-paragraph-margins-' . bin2hex(random_bytes(6));
mkdir($dir);
mkdir($dir . '/assets');
foreach ($result['assets'] as $asset) {
    if ('svg' === ($asset['kind'] ?? '') && isset($asset['path'], $asset['content'])) {
        @mkdir(dirname($dir . '/' . $asset['path']), 0777, true);
        file_put_contents($dir . '/' . $asset['path'], (string) $asset['content']);
    }
}
$chrome = HeadlessChrome::find(true);
$offset = static function (string $file, int $width) use ($chrome, $dir): string {
    $output = shell_exec(HeadlessChrome::command($chrome)
        . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
        . ' --window-size=' . $width . ',800 --dump-dom --virtual-time-budget=1000 '
        . escapeshellarg('file://' . $dir . '/' . $file) . ' 2>/dev/null');
    return 1 === preg_match('/data-offset="([^"]*)"/', (string) $output, $match) ? $match[1] : 'nothing';
};
try {
    file_put_contents($dir . '/source.html', '<!doctype html>' . $source . $probe);
    file_put_contents($dir . '/import.html', '<!doctype html><style>' . $css . '</style>' . $markup . $probe);
    foreach (array(1440, 500) as $width) {
        $expected = $offset('source.html', $width);
        $actual = $offset('import.html', $width);
        if ('nothing' === $expected || $expected !== $actual) {
            throw new RuntimeException('Heading offset below the icon at ' . $width . 'px must match the source (' . $expected . 'px), got ' . $actual . 'px.');
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "synthetic svg paragraph image margins: passed\n";
