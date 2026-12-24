<?php
declare(strict_types=1);

// A collapsed table's border and its cells' borders are one line. core/table
// puts the source classes on a figure around the table, where the same border
// would be a second line and make the table two pixels taller.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$table = static fn (string $class): string => '<table class="' . $class . '"><tbody><tr><th>Name</th><th>Length</th></tr><tr><td>One</td><td>Two</td></tr></tbody></table><p>After</p>';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Tables</title><style>body{margin:0;font:16px/24px Arial}p{margin:0}table{border-collapse:collapse}.grid{width:100%}'
    . '.lined,.lined td,.lined th{border:1px solid #dee2e6}td,th{padding:12px}.framed{border:4px solid #123456}@media print{.grid{border-collapse:collapse!important}}'
    . '</style></head><body><main>' . $table('grid lined') . $table('grid framed') . '</main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
if (2 !== substr_count($result['serialized_blocks'], '<!-- wp:table')) {
    throw new RuntimeException('The tables must become table blocks.');
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$core = '.wp-block-table{overflow-x:auto}.wp-block-table table{border-collapse:collapse;width:100%}.wp-block-table td,.wp-block-table th{border:1px solid;padding:.5em}';
$chrome = HeadlessChrome::find(true);
$directory = HeadlessChrome::tempDirectory();
$measure = '<script>addEventListener("load",()=>{const tops=[...document.querySelectorAll("p")].map(p=>Math.round(p.getBoundingClientRect().top)),cells=[...document.querySelectorAll("th")].map(cell=>Math.round(cell.getBoundingClientRect().left));'
    . 'document.body.innerHTML="<pre id=measurement>"+JSON.stringify({tops,cells})+"</pre>"})</script>';
$measured = array();
foreach (array('source' => $html, 'converted' => '<!doctype html><style>' . $core . $css . '</style>' . $result['serialized_blocks']) as $name => $page) {
    file_put_contents($directory . '/' . $name . '.html', $page . $measure);
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $directory . '/' . $name . '.html', '#measurement');
    if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', (string) $dom, $matches)) {
        throw new RuntimeException('The browser must report the tables of the ' . $name . ' page.');
    }
    $measured[$name] = json_decode($matches[1], true);
}
if ($measured['source'] !== $measured['converted']) {
    throw new RuntimeException('The tables must keep their size: ' . json_encode($measured));
}
echo "Collapsed table border passed\n";
