<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// Grid tracks and boxes narrower than their container start at the inline
// start edge: the right one in a right-to-left page. The authored page states
// its column as physical left and right margins, so a page authored after the
// import must get the captured pages' column on the side their direction puts
// it. The same pages left to right keep their column.
$style = 'body,h1,p{margin:0}main{display:block}.shell{width:min(1152px,100% - 40px);margin-inline:auto}'
    . '.lead{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,3fr);gap:52px}'
    . '.capped{max-width:500px;margin:0 10px 0 30px}.pushed{width:300px;margin-left:auto;margin-right:20px}'
    . '.first{grid-column:1}.second{grid-column:2}.css-rtl{direction:rtl}@media(max-width:700px){.first,.second{grid-column:auto}.lead{grid-template-columns:1fr}.capped{max-width:300px}}';
$text = '<h1>%1$s</h1><p>Body text of the %1$s page, long enough to wrap in its own column.</p>';
$grid = '<div class="shell lead"><div>' . $text . '</div><div><img src="/a.png" alt=""></div></div>';
$placed = '<div class="shell lead"><div class="second">' . $text . '</div><div class="first"><img src="/a.png" alt=""></div></div>';
$capped = '<div class="shell"><div class="capped">' . $text . '</div></div>';
$pushed = '<div class="shell"><div class="pushed">' . $text . '</div></div>';
// Left and right margins at 390px and 1440px.
$cases = array(
    'grid, ltr' => array('dir="ltr"', '', $grid, array(20, 20), array(144, 856)),
    'grid, no direction' => array('', '', $grid, array(20, 20), array(144, 856)),
    'grid, rtl' => array('dir="rtl"', '', $grid, array(20, 20), array(856, 144)),
    'grid, rtl from CSS' => array('', 'class="css-rtl"', $grid, array(20, 20), array(856, 144)),
    'grid, ltr region of an rtl page' => array('dir="rtl"', 'dir="ltr"', $grid, array(20, 20), array(144, 856)),
    'placed track, ltr' => array('dir="ltr"', '', $placed, array(20, 20), array(636, 144)),
    'placed track, rtl' => array('dir="rtl"', '', $placed, array(20, 20), array(144, 636)),
    'capped box, ltr' => array('dir="ltr"', '', $capped, array(50, 40), array(174, 766)),
    'capped box, rtl' => array('dir="rtl"', '', $capped, array(60, 30), array(786, 154)),
    'box pushed right, rtl' => array('dir="rtl"', '', $pushed, array(50, 40), array(976, 164)),
);

$page = static fn(string $root, string $main, string $title, string $body): string => '<!doctype html><html ' . $root . '><head><title>' . $title . '</title><style>' . $style . '</style></head><body>'
    . '<header><nav><a href="/">Home</a><a href="/one/">One</a><a href="/two/">Two</a></nav></header><main ' . $main . '>' . sprintf($body, $title) . '</main><footer><p>Footer</p></footer></body></html>';
/** Used value of a margin: `Npx` or `clamp(Apx,calc(Bvw + Cpx),Dpx)`. */
$used = static function (string $margin, int $viewport): ?float {
    if (1 === preg_match('/^(-?[\d.]+)px$/', $margin, $match)) return (float) $match[1];
    if (1 !== preg_match('/^clamp\(([\d.]+)px,calc\((-?[\d.]+)vw \+ (-?[\d.]+)px\),([\d.]+)px\)$/', $margin, $match)) return null;
    return max((float) $match[1], min((float) $match[2] * $viewport / 100 + (float) $match[3], (float) $match[4]));
};
$failures = array();
$rendered = array();
foreach ($cases as $name => [$root, $main, $body, $phone, $desktop]) {
    $compiled = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
        'index.html' => $page($root, $main, 'Home', '<h1>%1$s</h1><p>Welcome.</p>'),
        'one/index.html' => $page($root, $main, 'One', $body),
        'two/index.html' => $page($root, $main, 'Two', $body),
    )))->toArray();
    $templates = array_column($compiled['source_reports']['wordpress_site_plan']['templates'], 'canonical_block_markup', 'slug');
    if (1 !== preg_match('/<div class="wp-block-group" style="margin-right:([^;"]+);margin-left:([^;"]+)">/', $templates['authored-page'] ?? '', $match)) {
        $failures[] = "{$name}: the authored page has no column";
        continue;
    }
    foreach (array(390 => $phone, 1440 => $desktop) as $viewport => $expected) {
        $actual = array($used($match[2], $viewport), $used($match[1], $viewport));
        if (null === $actual[0] || null === $actual[1] || abs($actual[0] - $expected[0]) > 0.1 || abs($actual[1] - $expected[1]) > 0.1) {
            $failures[] = "{$name} at {$viewport}px: left and right margins " . json_encode($actual) . ', expected ' . json_encode($expected);
        }
    }
    $rendered[$name] = array(
        'source' => $page($root, $main, 'One', $body),
        'authored' => '<!doctype html><html ' . $root . '><style>body,p{margin:0}</style><body><main ' . $main . '>' . $match[0] . '<p>New page text.</p></div></main></body></html>',
    );
}

// The browser places the new page's text where it places the captured page's.
$chrome = HeadlessChrome::find();
if ('' !== $chrome) {
    $file = HeadlessChrome::tempDirectory() . '/authored-page-rtl-' . bin2hex(random_bytes(6)) . '.html';
    $script = '<script>const pages=' . json_encode($rendered, JSON_THROW_ON_ERROR | JSON_HEX_TAG) . ';(async()=>{const boxes={};for(const [name,pair] of Object.entries(pages)){boxes[name]={};for(const width of [390,1440]){boxes[name][width]={};for(const kind in pair){'
        . 'const frame=document.createElement("iframe");frame.style.cssText=`width:${width}px;height:900px;border:0`;frame.srcdoc=pair[kind];const loaded=new Promise(r=>frame.onload=r);document.body.append(frame);await loaded;'
        . 'const {left,width:w}=frame.contentDocument.querySelector("main p").getBoundingClientRect();boxes[name][width][kind]=[left,w];frame.remove()}}}document.body.dataset.boxes=JSON.stringify(boxes)})()</script>';
    try {
        file_put_contents($file, '<!doctype html><body>' . $script . '</body>');
        $dom = HeadlessChrome::domWhenPresent($chrome, 'file://' . $file, 'body[data-boxes]', array('--window-size=1500,1000'));
    } finally {
        @unlink($file);
    }
    preg_match('/data-boxes="([^"]+)"/', $dom, $match);
    foreach (json_decode(html_entity_decode($match[1], ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR) as $name => $viewports) {
        foreach ($viewports as $viewport => $box) {
            if (abs($box['source'][0] - $box['authored'][0]) > 0.5 || abs($box['source'][1] - $box['authored'][1]) > 0.5) $failures[] = "{$name} at {$viewport}px in the browser: left and width " . json_encode($box);
        }
    }
}
if (array() !== $failures) {
    fwrite(STDERR, "FAIL: a new page must take the captured column on the side its direction puts it\n" . implode("\n", $failures) . "\n");
    exit(1);
}
echo "authored-page-rtl-column: passed\n";
