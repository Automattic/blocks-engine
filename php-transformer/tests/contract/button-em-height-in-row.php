<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// In a row a button's height moves to its wrapper. In `em` it counts from the
// button's own font size, also where a media rule changes that size.
$source = '<style>
body{margin:0;font-size:20px}
header{display:flex;align-items:center;gap:10px}
.btn{display:inline-flex;align-items:center;justify-content:center;height:3em;padding:0 1em;background:#f52}
.a{font-size:10px}
@media(max-width:9000px){.a{font-size:12px}}
</style><header><span>Logo</span><a class="btn a" href="x">Book</a></header>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$chrome = HeadlessChrome::find(true);
$file = tempnam(sys_get_temp_dir(), 'button-em') . '.html';
$heights = static function (string $html) use ($chrome, $file): string {
    file_put_contents($file, '<!doctype html>' . $html . '<script>document.body.dataset.box=[...document.querySelectorAll("header a")].map(a=>{const s=getComputedStyle(a);return Math.round(a.getBoundingClientRect().height)+"/"+s.fontSize}).join(" ")</script>');
    $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    return 1 === preg_match('/data-box="([^"]*)"/', (string) $output, $match) ? $match[1] : 'nothing';
};
try {
    $expected = $heights($source);
    $actual = $heights('<style>' . $css . '</style>' . $result['serialized_blocks']);
} finally {
    unlink($file);
}
if ('36/12px' !== $expected || $expected !== $actual) {
    throw new RuntimeException('A button in a row must keep its height (' . $expected . '), got ' . $actual . '.');
}
echo "button em height in row: passed\n";
