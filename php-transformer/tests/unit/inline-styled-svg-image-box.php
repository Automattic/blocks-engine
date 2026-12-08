<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Css\CssRuleAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// An inline <svg> lowered to core/image keeps its inline box the way an
// <img style> does: position, insets, opacity and z-index move to the figure
// and placement (transform, margins) to the image leaf, each SVG keyed by its
// own declarations (#7858). The SVG itself becomes a standalone image asset
// whose root keeps only what paints inside its viewport (#7900).
//
// The second hero is a flex container, so its clouds lower to box-less
// (display:contents) figures: their image is the box that renders.
$clouds = '<svg style="position:absolute;top:22px;left:5%;opacity:.92;z-index:1" width="150" height="70" viewBox="0 0 150 70" aria-hidden="true"><ellipse cx="75" cy="54" rx="72" ry="26" fill="white"/><ellipse cx="50" cy="40" rx="42" ry="30" fill="white"/></svg>'
    . '<svg style="position:absolute;top:55px;right:8%;opacity:.78;z-index:1" width="108" height="56" viewBox="0 0 108 56" aria-hidden="true"><ellipse cx="54" cy="42" rx="52" ry="18" fill="white"/></svg>'
    . '<svg style="position:absolute;bottom:30px;left:40%;opacity:.5;z-index:2;transform:rotate(-12deg);animation:drift 9s linear infinite" width="90" height="40" viewBox="0 0 90 40"><ellipse cx="45" cy="25" rx="44" ry="14" fill="white"/></svg>'
    . '<svg style="position:absolute;top:150px;left:60%;opacity:.6;z-index:1;color:#fff;fill:currentColor" class="puff" width="80" height="40" viewBox="0 0 80 40" aria-hidden="true"><ellipse cx="40" cy="20" rx="38" ry="18"/></svg>';
$source = '<!doctype html><html><head><style>.hero{position:relative;min-height:300px;background:#7cc}.sky{display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center}</style></head><body>'
    . '<div class="hero">' . $clouds . '<h1>Title</h1></div>'
    . '<div class="hero sky">' . $clouds . '<h1>Title</h1></div>'
    . '</body></html>';
$result = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array('index.html' => $source),
))->toArray();
$markup = (string) $result['serialized_blocks'];
$css = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), array_filter($result['assets'] ?? array(), static fn (mixed $asset): bool => is_array($asset) && 'css' === ($asset['kind'] ?? null))));
$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

// Every declaration a generated class gives an element, keyed by class.
$declarationsFor = static function (string $class) use ($css): string {
    preg_match_all('/([^{}]*)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $declarations = '';
    foreach ( $rules as $rule ) {
        if ( preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $rule[1]) ) {
            $declarations .= $rule[1] . '{' . str_replace(' !important', '', $rule[2]) . '}';
        }
    }
    return $declarations;
};

$assert(8 === preg_match_all('/<figure class="wp-block-image([^"]*)"><img\b/', $markup, $figures), 'Each SVG becomes a core/image figure: ' . $markup);
$expected = array(
    array('position:absolute', 'top:22px', 'left:5%', 'opacity:.92', 'z-index:1'),
    array('position:absolute', 'top:55px', 'right:8%', 'opacity:.78', 'z-index:1'),
    array('position:absolute', 'bottom:30px', 'left:40%', 'opacity:.5', 'z-index:2', 'transform:rotate(-12deg)'),
    array('position:absolute', 'top:150px', 'left:60%', 'opacity:.6', 'z-index:1'),
);
$geometry = array();
foreach ( $figures[1] as $index => $classes ) {
    $carried = '';
    foreach ( preg_split('/\s+/', trim($classes)) ?: array() as $class ) {
        if ( str_starts_with($class, 'be-inline-geometry-') ) {
            $carried .= $declarationsFor($class);
        }
    }
    $geometry[] = $carried;
    foreach ( $expected[$index % 4] ?? array() as $declaration ) {
        $assert(str_contains($carried, $declaration), 'SVG ' . $index . ' keeps ' . $declaration . ': ' . $carried);
    }
}
$assert(4 === count(array_unique(array_slice($geometry, 0, 4))), 'Each SVG gets its own geometry: ' . json_encode($geometry));
$assert(! str_contains($css, 'animation:drift'), 'The source animation stays dropped.');

// The asset is a standalone image document: its root is the image's own
// root, so the source box (position, offsets, opacity, z-index, animation)
// and engine classes must not ride along, or they move the drawing inside
// its own viewport and apply a second time over the figure (#7900). What
// paints inside the viewport stays.
$svgAssets = array_values(array_filter($result['assets'] ?? array(), static fn (mixed $asset): bool => is_array($asset) && 'svg' === ($asset['kind'] ?? null) && str_contains((string) ($asset['path'] ?? ''), '/inline-svg-')));
$assert(4 <= count($svgAssets), 'Each SVG is written as a standalone asset: ' . json_encode(array_column($svgAssets, 'path')));
foreach ( $svgAssets as $index => $asset ) {
    $document = new DOMDocument();
    $assert($document->loadXML((string) $asset['content']), 'Asset ' . $index . ' is a well-formed SVG document.');
    $root = $document->documentElement;
    if ( ! $root instanceof DOMElement ) {
        continue;
    }
    foreach ( array_column(CssRuleAnalyzer::declarationList($root->getAttribute('style')), 'name') as $property ) {
        $assert(1 !== preg_match('/^(?:position|top|right|bottom|left|inset.*|z-index|opacity|transform.*|translate|rotate|scale|margin.*|animation.*|transition.*)$/', $property), 'Asset ' . $index . ' root drops its host box ' . $property . ': ' . $asset['content']);
    }
    foreach ( preg_split('/\s+/', trim($root->getAttribute('class'))) ?: array() as $class ) {
        $assert(1 !== preg_match('/^(?:be-|blocks-engine-)/', $class), 'Asset ' . $index . ' root drops engine class ' . $class . ': ' . $asset['content']);
    }
    $assert('' !== $root->getAttribute('viewBox') && '' !== $root->getAttribute('width'), 'Asset ' . $index . ' keeps its viewport: ' . $asset['content']);
    if ( str_contains((string) $asset['content'], 'puff') ) {
        $assert(str_contains($root->getAttribute('style'), 'color:#fff'), 'Root paint the shapes inherit survives: ' . $asset['content']);
    } else {
        $assert(str_contains((string) $asset['content'], 'fill="white"'), 'Shape paint attributes survive: ' . $asset['content']);
    }
}

// Pixels, not boxes: render the source and the output, the output loading
// each asset from its own file as WordPress serves an uploaded image, and
// compare what each cloud paints inside its box, and its effective opacity.
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ( '' !== $chrome && function_exists('imagecreatefrompng') ) {
    $directory = sys_get_temp_dir() . '/svg-image-box-' . bin2hex(random_bytes(6));
    mkdir($directory . '/assets/materialized-svg', 0777, true);
    $written = array();
    try {
        foreach ( $svgAssets as $asset ) {
            file_put_contents($written[] = $directory . '/assets/materialized-svg/' . basename((string) $asset['path']), (string) $asset['content']);
        }
        // Effective opacity multiplies every rendered box up the tree; a
        // display:contents box renders nothing, so its opacity does not count.
        $probe = static fn (string $selector): string => '<script>addEventListener("load",()=>{const opacity=e=>{let o=1;for(let n=e;n;n=n.parentElement){const c=getComputedStyle(n);if("contents"!==c.display)o*=+c.opacity}return o};'
            . 'document.body.dataset.boxes=JSON.stringify([...document.querySelectorAll(' . json_encode($selector) . ')].map(e=>{const r=e.getBoundingClientRect(),c=e.closest(".hero").getBoundingClientRect(),f=e.closest("figure"),b=f&&"contents"!==getComputedStyle(f).display?f:e;'
            . 'return [r.x-c.x,r.y-c.y,r.width,r.height,getComputedStyle(b).position,opacity(e),r.x,r.y,"IMG"!==e.tagName||e.naturalWidth>0]}))});</script>';
        $pages = array(
            array($source, '.hero > svg'),
            array('<!doctype html><html><head><style>' . $css . '</style></head><body>' . $markup . '</body></html>', '.hero img'),
        );
        $boxes = array();
        $images = array();
        foreach ( $pages as $side => [$html, $selector] ) {
            $file = $written[] = $directory . '/page-' . $side . '.html';
            file_put_contents($file, str_replace('</body>', $probe($selector) . '</body>', $html));
            $chromeRun = HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size=1200,900 --virtual-time-budget=1000 ';
            $output = shell_exec($chromeRun . '--dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            preg_match('/data-boxes="([^"]+)"/', (string) $output, $match);
            $boxes[] = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
            $png = $written[] = $directory . '/page-' . $side . '.png';
            shell_exec($chromeRun . '--screenshot=' . escapeshellarg($png) . ' ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
            $images[] = is_file($png) ? imagecreatefrompng($png) : false;
        }
        $assert(is_array($boxes[0]) && is_array($boxes[1]) && 8 === count($boxes[0]) && 8 === count($boxes[1]), 'Chrome measures the source and compiled artwork: ' . json_encode($boxes));
        $assert(false !== $images[0] && false !== $images[1], 'Chrome renders both pages.');
        foreach ( $boxes[0] ?? array() as $index => $box ) {
            $out = $boxes[1][$index] ?? null;
            if ( ! is_array($out) ) {
                continue;
            }
            $label = ($index < 4 ? 'Block' : 'Flex') . ' hero cloud ' . ($index % 4) . ': ';
            $assert(true === $out[8], $label . 'the asset loads from its file.');
            foreach ( array(0, 1, 2, 3) as $axis ) {
                $assert(abs($box[$axis] - $out[$axis]) <= 2, $label . 'keeps its source rect: ' . json_encode(array($box, $out)));
            }
            $assert('absolute' === $out[4], $label . 'stays out of flow: ' . json_encode($out));
            $assert(abs($box[5] - $out[5]) < 0.01, $label . 'keeps its effective opacity ' . $box[5] . ', got ' . $out[5]);
            if ( false === $images[0] || false === $images[1] ) {
                continue;
            }
            // The share of its box the cloud paints (brighter than the sky),
            // and the mean channel difference from the source pixels.
            $painted = array(0, 0);
            $difference = 0;
            $width = max(1, (int) round($box[2]));
            $height = max(1, (int) round($box[3]));
            for ( $y = 0; $y < $height; ++$y ) {
                for ( $x = 0; $x < $width; ++$x ) {
                    $pixels = array();
                    foreach ( array($box, $out) as $side => $rect ) {
                        $rgb = imagecolorat($images[$side], (int) round($rect[6]) + $x, (int) round($rect[7]) + $y);
                        $pixels[$side] = array(($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255);
                        $painted[$side] += $pixels[$side][0] > 160 ? 1 : 0;
                    }
                    $difference += (abs($pixels[0][0] - $pixels[1][0]) + abs($pixels[0][1] - $pixels[1][1]) + abs($pixels[0][2] - $pixels[1][2])) / 3;
                }
            }
            $area = $width * $height;
            $assert($painted[0] > $area * 0.2, $label . 'the source paints its cloud: ' . round($painted[0] / $area, 3));
            $assert(abs($painted[0] - $painted[1]) <= $area * 0.02, $label . 'paints ' . round($painted[1] / $area, 3) . ' of its box, source ' . round($painted[0] / $area, 3));
            $assert($difference / $area <= 4, $label . 'mean pixel difference ' . round($difference / $area, 2) . ' exceeds 4');
        }
    } finally {
        foreach ( $written as $path ) {
            @unlink($path);
        }
        foreach ( array('/assets/materialized-svg', '/assets', '') as $suffix ) {
            @rmdir($directory . $suffix);
        }
    }
}

if ( $failures > 0 ) exit(1);
fwrite(STDOUT, "Inline-styled SVG image box passed.\n");
