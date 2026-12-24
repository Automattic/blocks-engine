<?php
declare(strict_types=1);

// A Bootstrap collapse row pads its header around a button that has no padding.
// The accordion heading replaces that header, so it must be as tall, also
// where the heading's own line is taller than the button, and the author's bare
// heading rules must not size it instead. A box that changes with the viewport
// must change at the same width.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$card = static fn (int $number): string => '<div class="card"><div class="card-header"><h2 class="title"><button class="toggle" type="button" aria-expanded="false" aria-controls="panel-' . $number . '">Row ' . $number . '</button></h2></div>'
    . '<div id="panel-' . $number . '" hidden><p>Answer</p></div></div>';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Questions</title><style>body{margin:0;font:16px/24px Arial}h2{padding:20px 0;margin:0 0 .5rem;font-size:16px}'
    . '.card-header{padding:.75rem 0;margin-bottom:-1px}.card .card-header h2{padding:0;margin-top:7px}.title{margin-bottom:0!important}'
    . '.tall h2{font-size:32px;line-height:1.2}.toggle{display:inline-block;vertical-align:middle;width:100%;padding:0;border:0;background:none;font:16px/24px Arial;text-align:left}'
    . '.wide .card-header h2{padding:4px 0 4px 10px}@media (min-width:700px){.wide .card-header h2{padding:20px 0 20px 60px}}'
    . '</style></head><body><main><div class="list">' . $card(1) . $card(2) . '</div><div class="list tall">' . $card(3) . $card(4) . '</div><div class="list wide">' . $card(5) . $card(6) . '</div><p>After</p></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
if (! str_contains($result['serialized_blocks'], 'wp:accordion-heading')) {
    throw new RuntimeException('The rows must become an accordion.');
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$core = '.wp-block-accordion-heading__toggle{font:inherit;border:none;padding:1em 0;display:flex;width:100%}.wp-block-accordion-heading__toggle-icon{display:none}.wp-block-accordion-panel{display:none}';
$chrome = HeadlessChrome::find(true);
$directory = sys_get_temp_dir() . '/accordion-header-box-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    foreach (array(600, 900) as $width) {
        $measured = array();
        foreach (array('source' => $html, 'converted' => '<!doctype html><style>' . $core . $css . '</style>' . $result['serialized_blocks']) as $name => $page) {
            file_put_contents($directory . '/' . $name . '.html', $page . '<script>addEventListener("load",()=>{const boxes=[...document.querySelectorAll("button")].map(button=>button.getBoundingClientRect()),tops=boxes.map(box=>box.top),gaps=[tops[0],tops[1]-tops[0],tops[3]-tops[2],tops[5]-tops[4],boxes[4].left];'
                . 'document.body.innerHTML="<pre id=measurement>"+JSON.stringify(gaps.map(Math.round))+"</pre>"})</script>');
            $lines = array();
            exec(HeadlessChrome::command($chrome) . ' --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --window-size=' . $width . ',900 --dump-dom ' . escapeshellarg('file://' . $directory . '/' . $name . '.html') . ' 2>/dev/null', $lines);
            if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
                throw new RuntimeException('The browser must report the toggles of the ' . $name . ' page.');
            }
            $measured[$name] = json_decode($matches[1], true);
        }
        foreach ($measured['source'] as $index => $gap) {
            // A pixel for the fonts' baseline inside the source's line.
            if (abs($gap - $measured['converted'][$index]) > 1) {
                throw new RuntimeException('The rows must keep their positions: ' . $width . 'px ' . json_encode($measured));
            }
        }
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Accordion header box passed\n";
