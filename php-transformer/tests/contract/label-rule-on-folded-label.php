<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Choices drawn as a segmented control: the radio is invisible and the label
// is the button. The label folds into the control's block, and the author's
// `label` rules (box, divider, checked state) must still reach it.
$source = '<style>
.sizes{display:grid;grid-template-columns:repeat(2,1fr);width:300px}
.sizes label{position:relative;display:grid;place-items:center;min-height:52px;padding:6px 8px;font-weight:600}
.sizes label+label{border-left:2px solid #123}
.sizes input{position:absolute;inset:0;opacity:0;margin:0}
</style>
<div class="sizes"><label><input type="radio" name="size" value="s">Studio</label><label><input type="radio" name="size" value="1" checked>1 bed</label></div>';
$result = (new HtmlTransformer())->transform($source)->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $a): bool => 'css' === ($a['kind'] ?? '')), 'content'));
$probe = '<script>document.body.dataset.boxes=[...document.querySelectorAll(".sizes label")].map(l=>{const s=getComputedStyle(l);return [Math.round(l.getBoundingClientRect().height),s.fontWeight,s.borderLeftWidth].join(",")}).join(" ")</script>';
$file = tempnam(sys_get_temp_dir(), 'folded-label') . '.html';
$chrome = HeadlessChrome::find(true);
$boxes = static function (string $html) use ($chrome, $file, $probe): string {
    file_put_contents($file, '<!doctype html>' . $html . $probe);
    $output = shell_exec(HeadlessChrome::command($chrome) . ' --dump-dom --virtual-time-budget=1000 ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
    return 1 === preg_match('/data-boxes="([^"]*)"/', (string) $output, $match) ? $match[1] : 'nothing';
};
try {
    $expected = $boxes($source);
    $actual = $boxes('<style>' . $css . '</style>' . $result['serialized_blocks']);
} finally {
    unlink($file);
}
if ('64,600,0px 64,600,2px' !== $expected || $expected !== $actual) {
    throw new RuntimeException('Folded labels must keep the author label rules (' . $expected . '), got ' . $actual . '.');
}
echo "label rule on folded label: passed\n";
