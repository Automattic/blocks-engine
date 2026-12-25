<?php
declare(strict_types=1);

// A button that paints no fill shows its label on the block around it. When
// the source gives that label the colour of the text around it, a text colour
// an owner gives the block reaches the label too. A filled button, or one with
// a colour of its own, keeps the source's colour, and so does a hovered one.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

$measure = static function (string $rules, array $styles): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="tools" data-blocks-engine-node-id="t"><button type="button" id="order" class="picker" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" data-blocks-engine-node-id="b">Order by newest</button><p>Twelve lamps</p></div>'
        . '<p>Outro</p></main><script src="menu.js"></script></body></html>';
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => 'body{color:#333}' . $rules),
        array('path' => 'menu.js', 'kind' => 'js', 'content' => 'document.querySelector("#order").addEventListener("click",function(event){event.currentTarget.setAttribute("aria-expanded","true")});'),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(8, 80, 1424, 400), 'styles' => array('color' => 'rgb(51, 51, 51)')),
            't' => array('box' => array(8, 120, 1424, 200), 'styles' => array('color' => 'rgb(51, 51, 51)')),
            'b' => array('box' => array(8, 120, 200, 40), 'styles' => $styles + array('color' => 'rgb(51, 51, 51)', 'background-color' => 'rgba(0, 0, 0, 0)', 'background-image' => 'none')),
        )),
    )))->toArray();
    $sheet = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css') && ! str_contains($write['target_path'], 'editor')) $sheet .= "\n" . ($write['payload']['data'] ?? '');
    }
    $page = '<!doctype html><style>' . $sheet . '</style>' . $result['serialized_blocks']
        . '<script>const b=document.querySelector("button.picker"),g=b.closest(".tools"),c=()=>getComputedStyle(b).color,r=[c()];g.classList.add("has-text-color");g.style.color="#0b1c10";r.push(c());document.body.innerHTML="<pre id=measurement>"+r.join(" / ")+"</pre>"</script>';
    $file = HeadlessChrome::tempDirectory() . '/unfilled-button-' . getmypid() . '.html';
    file_put_contents($file, $page);
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};
$source = 'rgb(51, 51, 51)';
$edited = 'rgb(11, 28, 16)';
$chevron = array('background-image' => 'url("data:image/svg+xml;base64,PHN2Zy8+")', 'background-repeat' => 'no-repeat', 'background-size' => 'auto');
foreach (array(
    'no fill' => array('.picker{color:#333;background:none}', array(), "$source / $edited"),
    'only an icon behind it' => array('.picker{color:#333;background:none}', $chevron, "$source / $edited"),
    'a more specific rule' => array('main .tools button.picker{color:#333;background:none}', array(), "$source / $edited"),
    'a fill' => array('.picker{color:#333;background:#fff}', array('background-color' => 'rgb(255, 255, 255)'), "$source / $source"),
    'a picture behind it' => array('.picker{color:#333;background:none}', array('background-size' => 'cover') + $chevron, "$source / $source"),
    'its own colour' => array('.picker{color:#06c;background:none}', array('color' => 'rgb(0, 102, 204)'), 'rgb(0, 102, 204) / rgb(0, 102, 204)'),
) as $name => [$rules, $styles, $expected]) {
    $actual = $measure($rules, $styles);
    if ($expected !== $actual) throw new RuntimeException("Button with $name: expected $expected, got $actual");
}
echo "Unfilled button group text colour passed\n";
