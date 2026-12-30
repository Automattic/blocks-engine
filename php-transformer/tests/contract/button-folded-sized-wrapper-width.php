<?php
declare(strict_types=1);

// A link that fills a sized, offset wrapper converts to a core/buttons block
// that takes the wrapper's place. The block then has the wrapper's size: were
// it to keep the link's `100%`, it would span the row, still be offset, and
// draw its centred label far from where the source did.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

$chrome = HeadlessChrome::find(true);
$measure = static function (string $page, int $width) use ($chrome): string {
    $file = HeadlessChrome::tempDirectory() . '/folded-sized-button-' . getmypid() . '.html';
    file_put_contents($file, '<!doctype html>' . $page . '<script>const a=document.querySelector("a[href=\"/give/\"]"),r=document.createRange();r.selectNodeContents(document.createTreeWalker(a,4).nextNode());'
        . 'const f=b=>[b.x,b.y,b.width,b.height].map(Math.round).join(","),m="link "+f(a.getBoundingClientRect())+" label "+f(r.getBoundingClientRect()).split(",")[0];'
        . 'document.body.innerHTML="<pre id=measurement>"+m+"</pre>"</script>');
    $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, '#measurement', array('--window-size=' . $width . ',900'));
    unlink($file);
    return 1 === preg_match('~<pre id="measurement">([^<]*)</pre>~', $dom, $match) ? $match[1] : $dom;
};

$shared = 'body{margin:0;font:16px/1.4 sans-serif}.mesh{display:grid;grid-template-columns:100%}'
    . '.mesh>[id="cta"]{position:relative;left:40px;grid-area:1/1/2/2;justify-self:start;align-self:start}'
    . '.btn{display:block;width:100%;height:100%;background:#839;color:#fe2;font:16px/1.4 sans-serif;text-align:center;text-decoration:none}';
foreach (array(
    'an id rule' => '#cta{width:143px;height:51px}',
    'a class rule' => '.cta{width:143px;height:51px}',
    'a narrow-screen rule' => '#cta{width:143px;height:51px}@media(max-width:800px){#cta{width:160px;height:42px;left:20px}}',
) as $name => $size) {
    $css = $size . $shared;
    $body = '<header><p>Head</p></header><main><section><p>Intro</p><div class="mesh" data-blocks-engine-node-id="m"><div id="cta" class="cta" data-blocks-engine-node-id="w">'
        . '<a class="btn" href="/give/" data-blocks-engine-node-id="a">Donate</a>'
        . '</div></div><p>Outro</p></section></main>';
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body>' . $body . '</body></html>';
    $box = array(40, 100, 143, 51);
    $sized = array('width' => '143px', 'height' => '51px');
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(0, 100, 1440, 51), 'styles' => array('display' => 'grid')),
            'w' => array('box' => $box, 'styles' => $sized + array('position' => 'relative', 'left' => '40px', 'justify-self' => 'start', 'align-self' => 'start')),
            'a' => array('box' => $box, 'styles' => $sized + array('background-color' => 'rgb(136, 51, 153)')),
        )),
    )))->toArray();
    if (1 !== preg_match('/<div id="cta" class="wp-block-buttons[ "]/', $result['serialized_blocks'])) {
        throw new RuntimeException("With $name the button block takes its wrapper's place: " . $result['serialized_blocks']);
    }
    $sheet = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] as $write) {
        if (str_ends_with($write['target_path'], '.css') && ! str_contains($write['target_path'], 'editor')) $sheet .= "\n" . ($write['payload']['data'] ?? '');
    }
    foreach (array(600, 1200) as $width) {
        $position = static fn (string $measured): string => preg_replace('/^(link \d+),\d+/', '$1', $measured) ?? $measured;
        $source = $position($measure('<style>' . $css . '</style>' . $body, $width));
        $converted = $position($measure('<style>' . $sheet . '</style>' . $result['serialized_blocks'], $width));
        if ($source !== $converted) $failures[] = "With $name at {$width}px: expected $source, got $converted";
    }
}
if (isset($failures)) throw new RuntimeException(implode("\n", $failures));
echo "Button in a folded sized wrapper passed\n";
