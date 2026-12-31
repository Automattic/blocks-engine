<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A card places its arrow itself: at the bottom of a column (`margin-top:auto`)
// and, on a phone, in the third grid column of the first row. The arrow becomes
// an image in a generated paragraph, which had no placement of its own.
$source = '<style>
.cards{display:grid;grid-template-columns:1fr 1fr}
.card{display:flex;flex-direction:column;align-items:start}
.card svg{width:24px;height:24px}
.card h3,.card p{margin:0}
.card .arrow{margin-top:auto}
@media (max-width:600px){
.cards{grid-template-columns:1fr}
.card{display:grid;grid-template-columns:40px 1fr 24px}
.card p{grid-column:2/4}
.card .arrow{grid-column:3;grid-row:1;margin:0}
}
</style>
<div class="cards"><a class="card" href="a.html"><svg class="symbol" viewBox="0 0 24 24"><path d="M2 12h20"/></svg><h3>One</h3><p>Short.</p><svg class="arrow" viewBox="0 0 24 24"><path d="M3 12h17"/></svg></a><a class="card" href="b.html"><svg class="symbol" viewBox="0 0 24 24"><path d="M2 12h20"/></svg><h3>Two</h3><p>Long<br>long<br>long.</p><svg class="arrow" viewBox="0 0 24 24"><path d="M3 12h17"/></svg></a></div>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = (string) $result['serialized_blocks'];
if (1 !== preg_match('/<p class="[^"]*\bblocks-engine-synthetic-svg-paragraph\b[^"]*"><img\b/', $markup)) {
    throw new RuntimeException('The icon SVG must become an image in a synthetic paragraph: ' . $markup);
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$probe = '<script>addEventListener("load",()=>{document.body.dataset.offset=[...document.querySelectorAll(".card")].map(c=>{const a=c.querySelector(".arrow").getBoundingClientRect(),b=c.getBoundingClientRect();return Math.round(a.left-b.left)+","+Math.round(a.top-b.top)+","+Math.round(b.height)}).join(" ")})</script>';
$dir = sys_get_temp_dir() . '/placed-icon-' . bin2hex(random_bytes(6));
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
            throw new RuntimeException('The arrows at ' . $width . 'px must stand where the source has them (' . $expected . '), got ' . $actual . '.');
        }
    }
} finally {
    shell_exec('rm -rf ' . escapeshellarg($dir));
}
echo "placed icon in card: passed\n";
