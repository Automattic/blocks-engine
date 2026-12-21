<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher;
use Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

// Auto margins center the box that carries the source image's width. A rule
// that sizes the image itself (`img` subject) sizes the leaf inside a
// full-width figure, so its margins belong on the leaf. A rule whose subject
// moved onto the synthetic figure (a class on the image) sizes the figure; the
// leaf fills it, so its margins, auto included, stay on the figure (#7879).
$runtime = new Runtime();
foreach (array(
    array('leaf', '<style>.widget img{display:block;width:200px;margin:0 auto}</style><div class="widget"><img src="/logo.png"></div>'),
    array('leaf', '<div><img src="/logo.png" style="display:block;width:200px;margin:0 auto"></div>'),
    array('leaf', '<div><a href="/home"><img src="/logo.png" style="display:block;width:200px;margin-left:auto;margin-right:auto"></a></div>'),
    array('leaf', '<style>.widget img{display:block;width:200px;margin-inline:auto}</style><div class="widget"><img src="/logo.png"></div>'),
    array('figure', '<style>.worm{width:clamp(90px,14vw,155px);margin:0 auto 16px;display:block}</style><div class="card"><img class="worm" src="/logo.png" alt=""></div>'),
    array('figure', '<style>.worm{display:block;width:200px;margin-left:auto;margin-right:auto}</style><div class="card"><img class="worm" src="/logo.png" alt=""></div>'),
) as [$owner, $html]) {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    $markup = $result['serialized_blocks'];
    if (1 !== substr_count($markup, '<!-- wp:image') || str_contains($markup, '<!-- wp:html')
        || array() !== ($runtime->validateBlockSerialization($markup)['findings'] ?? array())
        || $markup !== $runtime->serializeBlocks($runtime->parseBlocks($markup))) {
        throw new RuntimeException('Expected one valid editable image with stable serialization');
    }
    $document = new DOMDocument();
    @$document->loadHTML($markup);
    $image = $document->getElementsByTagName('img')->item(0);
    $figure = $document->getElementsByTagName('figure')->item(0);
    $leafMargin = false;
    $figureMargin = false;
    foreach ($result['assets'] as $asset) {
        if ('css' !== ($asset['kind'] ?? '')) continue;
        (new CssStylesheetTransformer())->visitStyleRules($asset['content'], static function (string $prelude, string $body) use ($image, $figure, &$leafMargin, &$figureMargin): void {
            if (!preg_match('/(?:^|;)\s*margin(?:-[a-z-]+)?\s*:[^;]*auto/', $body)) return;
            foreach (CssStylesheetTransformer::splitSelectorList($prelude) ?? array() as $selector) {
                $parsed = CssSelectorMatcher::parse($selector);
                $leafMargin = $leafMargin || CssSelectorMatcher::matches($image, $parsed)['matches'];
                $figureMargin = $figureMargin || CssSelectorMatcher::matches($figure, $parsed)['matches'];
            }
        });
    }
    $expected = 'leaf' === $owner ? array(true, false) : array(false, true);
    if (array($leafMargin, $figureMargin) !== $expected || str_contains($markup, 'margin-left:auto')) {
        throw new RuntimeException('Auto margins must center the ' . $owner . ' that carries the image width: ' . $html . ' leaf=' . (int) $leafMargin . ' figure=' . (int) $figureMargin . ' ' . $markup);
    }
}

// Rendered: centered block images keep their source left edges at a phone
// and a tablet width, both where the figure carries the width (`.worm`) and
// where the leaf does inside a full-width figure (`.leaf img`).
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ('' !== $chrome) {
    $source = '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>'
        . 'body{margin:0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:36px;max-width:920px;margin:0 auto;padding:16px}'
        . '.card{text-align:center}.worm{width:clamp(90px,14vw,155px);margin:0 auto 16px;display:block}'
        . '.leaf img{width:120px;margin:0 auto 12px;display:block}'
        . '</style></head><body><div class="grid">'
        . '<div class="card"><img class="worm" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="10" height="10" alt=""><h3>One</h3></div>'
        . '<div class="card"><img class="worm" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="10" height="10" alt=""><h3>Two</h3></div>'
        . '<div class="card leaf"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" width="10" height="10" alt=""><h3>Three</h3></div>'
        . '</div></body></html>';
    $result = (new HtmlTransformer())->transform($source)->toArray();
    $css = implode("\n", array_column(array_filter($result['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
    // Core's figure and image defaults, unlayered, so a lost author margin shows.
    $core = ':where(figure){margin:0 0 1em}.wp-block-image img{box-sizing:border-box;height:auto;max-width:100%;vertical-align:bottom}';
    $dir = sys_get_temp_dir() . '/image-auto-margin-' . bin2hex(random_bytes(6));
    mkdir($dir);
    // Headless Chrome clamps its window to about 500px, so each page renders
    // in an iframe of the exact viewport width and reports its boxes back.
    $probe = '<script>addEventListener("load",()=>parent.postMessage(JSON.stringify([...document.querySelectorAll("img")].map(i=>{const r=i.getBoundingClientRect();return [Math.round(r.left),Math.round(r.top),Math.round(r.width)]})),"*"))</script>';
    try {
        file_put_contents($dir . '/source.html', $source . $probe);
        file_put_contents($dir . '/output.html', '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}' . $core . '</style><style>' . $css . '</style></head><body>' . $result['serialized_blocks'] . $probe . '</body></html>');
        foreach (array(390, 768) as $width) {
            $boxes = array();
            foreach (array('source', 'output') as $page) {
                file_put_contents($dir . '/frame.html', '<!doctype html><body style="margin:0"><script>addEventListener("message",e=>{document.body.dataset.boxes=e.data})</script>'
                    . '<iframe src="' . $page . '.html" style="width:' . $width . 'px;height:900px;border:0"></iframe></body>');
                $output = shell_exec(HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome)
                    . ' --headless --no-sandbox --disable-gpu --user-data-dir=' . escapeshellarg($dir . '/profile')
                    . ' --window-size=1000,1000 --dump-dom --virtual-time-budget=2000 '
                    . escapeshellarg('file://' . $dir . '/frame.html') . ' 2>/dev/null');
                preg_match('/data-boxes="([^"]+)"/', (string) $output, $match);
                $boxes[$page] = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
            }
            if (!is_array($boxes['source']) || !is_array($boxes['output']) || 3 !== count($boxes['source']) || 3 !== count($boxes['output'])) {
                throw new RuntimeException('Chrome must measure three source and three output images at ' . $width . ': ' . json_encode($boxes));
            }
            foreach ($boxes['source'] as $index => $box) {
                foreach (array(0, 2) as $axis) {
                    if (abs($box[$axis] - $boxes['output'][$index][$axis]) > 2) {
                        throw new RuntimeException('Image ' . $index . ' must keep its source box at ' . $width . 'px: ' . json_encode($boxes) . "\n" . $css);
                    }
                }
            }
        }
    } finally {
        shell_exec('rm -rf ' . escapeshellarg($dir));
    }
}
echo "Image auto-margin centering passed\n";
