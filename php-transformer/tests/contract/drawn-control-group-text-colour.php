<?php
declare(strict_types=1);

// A dialog opener drawn with an icon converts to core groups. Its label keeps
// the source's colour until an owner gives a block around it a text colour,
// which then reaches the label through the opener's own colour. A colour the
// source set around the opener lost to the label's and still does.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/fixtures/published-control-boxes.php';
require_once dirname(__DIR__) . '/fixtures/captured-components.php';

$measure = static function (string $rules, string $box = ''): string {
    $key = 'data-blocks-engine-capture-dialog-0';
    $panel = '<div class="sheet"><h2>Join us</h2><p>Book here.</p></div>';
    $html = '<!doctype html><html><head><style>.cta{display:inline-block;padding:9px;background:#a9825b}' . $rules . '</style></head><body><main><h1>Workshops</h1><p>Intro</p>'
        . '<div class="slot"' . $box . '><p>Six places</p><a class="cta" role="button" tabindex="0" aria-label="Take part" aria-haspopup="dialog" aria-expanded="false" aria-controls="' . $key . '" data-blocks-engine-capture-dialog-trigger="' . $key . '">'
        . '<span class="box"><span class="caption">Take part</span><span class="icon" aria-hidden="true"><svg viewBox="0 0 10 10" width="10" height="10" xmlns="http://www.w3.org/2000/svg"><path d="M0 0h10v10z"/></svg></span></span></a></div>'
        . '<div class="data-blocks-engine-capture-dialog" role="dialog" aria-modal="true" hidden id="' . $key . '" data-blocks-engine-capture-dialog-panel="' . $key . '">' . $panel . '</div></main></body></html>';
    $state = array(
        'status' => 'captured',
        'trigger' => array('selector' => 'main a', 'tag' => 'a', 'label' => 'Take part', 'ariaHaspopup' => 'dialog'),
        'dialog' => array('selector' => '.sheet', 'tag' => 'div', 'presentation' => 'modal', 'html' => $panel, 'htmlBytes' => strlen($panel), 'htmlTruncated' => false),
    );
    $result = (new ArtifactCompiler())->compile(array('entry_path' => 'website/index.html', 'files' => array(
        array('path' => 'website/index.html', 'content' => $html),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))))),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => captured_components(array($state))))))),
    )))->toArray();
    $sheet = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css') && ! str_contains($write['target_path'], 'editor')) $sheet .= "\n" . ($write['payload']['data'] ?? '');
    }
    $markup = published_control_boxes($result['serialized_blocks'], true);
    $page = '<!doctype html><style>a:where(:not(.wp-element-button)){color:#0000ee}</style><style>' . $sheet . '</style>' . $markup
        . '<script>const l=document.querySelector("a.cta .caption"),g=l.closest(".slot"),c=()=>getComputedStyle(l).color,r=[c()];g.classList.add("has-text-color");g.style.color="#0b1c10";r.push(c());document.body.innerHTML="<pre id=measurement>"+r.join(" / ")+"</pre>"</script>';
    $file = HeadlessChrome::tempDirectory() . '/drawn-control-' . getmypid() . '.html';
    file_put_contents($file, $page);
    $dom = (string) HeadlessChrome::domWhenPresent(HeadlessChrome::find(true), 'file://' . $file, '#measurement');
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};
$source = 'rgb(246, 240, 229)';
$edited = 'rgb(11, 28, 16)';
$label = '.cta .caption{color:#f6f0e5;font-weight:700}';
foreach (array(
    'the label' => array('.cta{color:#000}' . $label, "$source / $edited"),
    'the label by id' => array('.cta{color:#000}main .cta .caption:not(#other){color:#f6f0e5}', "$source / $edited"),
    'the control' => array('.cta{color:#f6f0e5}', "$source / $edited"),
    'the label inside a box imported with a colour' => array('.cta{color:#000}' . $label, "$source / $source", ' style="color:#c00"'),
) as $name => $case) {
    $actual = $measure($case[0], $case[2] ?? '');
    if ($case[1] !== $actual) throw new RuntimeException("Colour set on $name: expected $case[1], got $actual");
}
echo "Drawn control group text colour passed\n";
