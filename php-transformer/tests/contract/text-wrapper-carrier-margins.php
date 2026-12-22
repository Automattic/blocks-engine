<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A text wrapper lowered to a group keeps its own box there. The paragraph in
// it only carries the wrapper's inline content, so it must add no margins:
// every text run stays where the source laid it out (#8913).
$source = (string) file_get_contents(dirname(__DIR__) . '/fixtures/text-wrapper-carrier-margins.html');
$result = (new HtmlTransformer())->transform($source)->toArray();
$markup = $result['serialized_blocks'];
foreach (array('<span data-total="20000">20,000</span>+', '$<span data-total="280">280</span>T', '<span data-total="8">8</span>') as $content) {
    if (!str_contains($markup, '<p class="blocks-engine-synthetic-paragraph">' . $content . '</p>')) {
        throw new RuntimeException('The wrapper\'s inner paragraph must be a synthetic carrier: ' . $content . "\n" . $markup);
    }
}

$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    $dir = HeadlessChrome::tempDirectory() . '/text-wrapper-' . bin2hex(random_bytes(6));
    mkdir($dir);
    // Headless Chrome clamps its window to about 500px, so each page renders
    // in an iframe of the exact viewport width and reports its text positions.
    $probe = '<script>addEventListener("load",()=>{const runs=[],walk=document.createTreeWalker(document.querySelector("main"),NodeFilter.SHOW_TEXT);'
        . 'for(let n;n=walk.nextNode();){if(!n.data.trim())continue;const r=document.createRange();r.selectNodeContents(n);const b=r.getBoundingClientRect();runs.push([n.data.trim(),Math.round(b.left),Math.round(b.top)])}'
        . 'runs.push(["page height",0,Math.round(document.querySelector("main").getBoundingClientRect().height)]);parent.postMessage(JSON.stringify(runs),"*")})</script>';
    try {
        file_put_contents($dir . '/source.html', $source . $probe);
        file_put_contents($dir . '/output.html', '<!doctype html><html><head><style>' . $css . '</style></head><body>' . $markup . $probe . '</body></html>');
        foreach (array(390, 768, 1440) as $width) {
            $runs = array();
            foreach (array('source', 'output') as $page) {
                file_put_contents($dir . '/frame.html', '<!doctype html><body style="margin:0"><script>addEventListener("message",e=>{document.body.dataset.runs=e.data})</script>'
                    . '<iframe src="' . $page . '.html" style="width:' . $width . 'px;height:900px;border:0"></iframe></body>');
                $output = shell_exec(HeadlessChrome::command($chrome) . ' --user-data-dir=' . escapeshellarg($dir . '/profile')
                    . ' --window-size=1600,1000 --dump-dom --virtual-time-budget=2000 ' . escapeshellarg('file://' . $dir . '/frame.html') . ' 2>/dev/null');
                preg_match('/data-runs="([^"]+)"/', (string) $output, $match);
                $runs[$page] = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
            }
            if (!is_array($runs['source']) || 10 !== count($runs['source']) || $runs['source'] !== $runs['output']) {
                throw new RuntimeException('Text must keep its source position at ' . $width . "px:\n" . json_encode($runs['source']) . "\n" . json_encode($runs['output']));
            }
        }
    } finally {
        shell_exec('rm -rf ' . escapeshellarg($dir));
    }
}
echo "Text wrapper carrier margins passed\n";
