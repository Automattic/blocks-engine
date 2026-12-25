<?php
declare(strict_types=1);

// A table's percentage width is a share of the space around it. The figure and
// the table core/table saves are two boxes, and only one may take that share.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$row = '<tbody><tr><td>One session</td><td>60 euro</td></tr></tbody></table>';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Prices</title><style>body{margin:0}main{width:500px}table{width:50%;border-collapse:collapse}.share{width:80%;margin-left:auto}.fixed{width:300px}</style></head><body><main>'
    . '<table class="share">' . $row . '<table style="width:60%">' . $row . '<table>' . $row . '<table class="fixed">' . $row . '</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$file = HeadlessChrome::tempDirectory() . '/tables-' . getmypid() . '.html';
$measured = array();
foreach (array('source' => $html, 'converted' => '<!doctype html><style>.wp-block-table{overflow-x:auto;margin:0 0 1em}.wp-block-table table{border-collapse:collapse;width:100%}' . $css . '</style>' . $result['serialized_blocks']) as $name => $page) {
    file_put_contents($file, $page . '<script>document.body.innerHTML="<pre id=measurement>"+JSON.stringify([...document.querySelectorAll("table")].map(t=>{const b=t.getBoundingClientRect();return [Math.round(b.left),Math.round(b.width)]}))+"</pre>"</script>');
    preg_match('/<pre id="measurement">(.*?)<\/pre>/s', (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement'), $match);
    unlink($file);
    $measured[$name] = $match[1] ?? '';
}
if ('[[100,400],[0,300],[0,250],[0,300]]' !== $measured['source'] || $measured['source'] !== $measured['converted']) {
    throw new RuntimeException('Tables must keep their left edge and width: ' . json_encode($measured));
}
echo "Table percent width passed\n";
