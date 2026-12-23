<?php
declare(strict_types=1);

// An accordion shown only on phones swaps two icon font glyphs with its state,
// inside a phone media query. The label keeps both, so core's own icon must not
// appear beside them, and the label stays where the phone rules align it.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$card = static fn (int $number): string => '<div class="card"><h2><button class="toggle" type="button" aria-expanded="false" aria-controls="panel-' . $number . '">Row ' . $number
    . ' <i class="icon up"></i> <i class="icon down"></i></button></h2><div id="panel-' . $number . '" hidden><p>Answer</p></div></div>';
$html = '<!doctype html><html><head><meta charset="utf-8"><title>Questions</title><style>body{margin:0;font:16px/24px Arial}h2{margin:0;font-size:16px}.list{display:none}'
    . '.toggle{padding:0;border:0;background:none;font:16px/24px Arial;text-align:center}.icon{float:right;font-style:normal}.up:before{content:"U"}.down:before{content:"D"}'
    . '@media(max-width:576px){.list{display:block}.toggle{width:100%;text-align:left}.toggle[aria-expanded=false] .up,.toggle[aria-expanded=true] .down{display:none}}'
    . '</style></head><body><main><p>Before</p><div class="list">' . $card(1) . $card(2) . '</div></main></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
if (! str_contains($result['serialized_blocks'], 'wp:accordion-heading') || str_contains($result['serialized_blocks'], 'toggle-icon')) {
    throw new RuntimeException('The rows must become an accordion without a second icon.');
}
$css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$core = '.wp-block-accordion-heading__toggle{font:inherit;border:none;padding:1em 0;display:flex;width:100%;text-align:inherit;background:none}.wp-block-accordion-heading__toggle-title{flex:1}.wp-block-accordion-panel{display:none}';
$directory = sys_get_temp_dir() . '/accordion-own-icons-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    $measured = array();
    $markup = str_replace('class="wp-block-accordion-heading__toggle"', 'class="wp-block-accordion-heading__toggle" aria-expanded="false"', $result['serialized_blocks']);
    foreach (array('source' => $html, 'converted' => '<!doctype html><style>' . $core . $css . '</style>' . $markup) as $name => $page) {
        file_put_contents($directory . '/' . $name . '.html', $page . '<script>addEventListener("load",()=>{const lefts=[],walker=document.createTreeWalker(document.body,4);while(walker.nextNode()){if(!/^\s*Row/.test(walker.currentNode.data))continue;'
            . 'const range=document.createRange();range.selectNodeContents(walker.currentNode);lefts.push(Math.round(range.getClientRects()[0].left))}'
            . 'const icons=[...document.querySelectorAll("i")].filter(icon=>icon.getClientRects().length).map(icon=>[getComputedStyle(icon,"::before").content,Math.round(icon.getBoundingClientRect().right)]);'
            . 'document.body.innerHTML="<pre id=measurement>"+btoa(JSON.stringify([lefts,icons]))+"</pre>"})</script>');
        $frame = $directory . '/' . $name . '-frame.html';
        file_put_contents($frame, '<!doctype html><iframe src="' . $name . '.html" style="width:390px;height:600px;border:0"></iframe><script>addEventListener("load",()=>setTimeout(()=>{document.body.innerHTML=frames[0].document.body.innerHTML},100))</script>');
        $lines = array();
        exec(HeadlessChrome::command(HeadlessChrome::find(true)) . ' --no-proxy-server --allow-file-access-from-files --virtual-time-budget=2000 --user-data-dir=' . escapeshellarg($directory . '/profile') . ' --dump-dom ' . escapeshellarg('file://' . $frame) . ' 2>/dev/null', $lines);
        if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
            throw new RuntimeException('The browser must report the rows of the ' . $name . ' page.');
        }
        $measured[$name] = base64_decode($matches[1]);
    }
    if ('[[0,0],[["\\"D\\"",390],["\\"D\\"",390]]]' !== $measured['source'] || $measured['source'] !== $measured['converted']) {
        throw new RuntimeException('The label and its one visible icon must keep their places: ' . json_encode($measured));
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "Accordion own icons passed\n";
