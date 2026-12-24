<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

// A bare source image lowered to core/image gets a synthetic figure, and the
// author's class rule moves onto that figure. On the front end the inline and
// strut figures render as `display:contents`: they have no box, so nothing
// they carry paints. Non-inherited paint (filter, blending, clipping, masks,
// shadows, isolation, animation and its transform origin, opacity) must still
// reach the image, which is the box that renders (#7900, #7963). Where the
// figure keeps a box (a block figure, Gutenberg's selectable figure, an
// authored-carousel slide) it paints them itself and the image must not apply
// them a second time.
$box = static fn (string $fill): string => 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="80" height="80"><rect width="80" height="80" fill="' . $fill . '"/></svg>');
$source = '<!doctype html><html><head><style>body{margin:0}'
    // text-align puts the hero's images on its line: box-less inline figures.
    . '.hero{position:relative;height:260px;background:#fff;text-align:center}'
    . '.shadow{position:absolute;left:20px;top:20px;width:80px;filter:drop-shadow(10px 10px 0 #000)}'
    . '.paint{position:absolute;left:160px;top:20px;width:80px;mix-blend-mode:multiply;clip-path:inset(5px);box-shadow:0 0 0 6px #f00;isolation:isolate;backdrop-filter:blur(2px);mask-image:linear-gradient(#000,#000);opacity:.8}'
    . '.bob{position:absolute;left:300px;top:20px;width:80px;animation:bob 3s ease-in-out infinite;transform-origin:bottom center}'
    // Control: a block image keeps a figure box, which paints its filter.
    . '.boxed{display:block;width:80px;margin:150px 0 0 20px;filter:drop-shadow(10px 10px 0 #000)}'
    // An unaligned inline image keeps its line strut: a box-less strut figure.
    . '.line{padding:20px;background:#fff}.tint{width:60px;filter:drop-shadow(10px 10px 0 #000);opacity:.7}'
    // An authored display on the image must not give its inline figure a
    // box (the figure would paint over the image that relays its paint).
    . '.row{padding:20px;text-align:center;background:#fff}.row .badge{display:inline-block;width:60px;filter:drop-shadow(10px 10px 0 #000)}'
    // Control: core lays out a gallery's image figures as flex boxes.
    . '.pair{text-align:center}.duo{width:60px;filter:drop-shadow(10px 10px 0 #000)}'
    // A link sits between the box-less figure and its image.
    . '.linked{padding:20px;text-align:center;background:#fff}.icon{width:60px;filter:drop-shadow(10px 10px 0 #000);opacity:.9}'
    . '@keyframes bob{50%{transform:rotate(3deg)}}'
    . '</style></head><body><div class="hero">'
    . '<img class="shadow" src="' . $box('#36c') . '" alt="shadow">'
    . '<img class="paint" src="' . $box('#c63') . '" alt="paint">'
    . '<img class="bob" src="' . $box('#3c6') . '" alt="bob">'
    . '<img class="boxed" src="' . $box('#999') . '" alt="boxed">'
    . '</div><div class="line"><img class="tint" src="' . $box('#c3c') . '" alt="strut"></div>'
    . '<div class="row"><img class="badge" src="' . $box('#cc3') . '" alt="badge"><span>Badge</span></div>'
    . '<div class="linked"><a href="/profile"><img class="icon" src="' . $box('#63c') . '" alt="linked"></a></div>'
    . '<div class="pair"><img class="duo" src="' . $box('#3cc') . '" alt="duo"><img class="duo" src="' . $box('#c33') . '" alt="duo"></div></body></html>';
// Control: an authored-carousel slide restores the inline figure's box.
$slides = '';
foreach ( array( '#468', '#684', '#846' ) as $index => $fill ) {
    $slides .= '<div class="carousel-item' . ( 0 === $index ? ' active' : '' ) . '"><img class="slide-img" src="' . $box($fill) . '" alt="slide"></div>';
}
$carouselSource = '<!doctype html><html><head><style>body{margin:0}.carousel{position:relative;width:427px}.carousel-inner{position:relative;overflow:hidden;text-align:center}.carousel-item{position:relative;display:none;float:left;width:100%;margin-right:-100%}.carousel-item.active{display:block}.slide-img{width:80px;filter:drop-shadow(10px 10px 0 #000)}.carousel-control-prev,.carousel-control-next{position:absolute;top:0;bottom:0;width:10%}.carousel-control-prev{left:0}.carousel-control-next{right:0}</style></head><body>'
    . '<main><div id="photos" class="carousel slide" data-bs-ride="carousel"><div class="carousel-inner">' . $slides . '</div><button class="carousel-control-prev" type="button" data-bs-target="#photos" data-bs-slide="prev">Previous</button><button class="carousel-control-next" type="button" data-bs-target="#photos" data-bs-slide="next">Next</button></div></main></body></html>';

$compile = static function (string $html): array {
    $result = (new HtmlTransformer())->transform($html)->toArray();
    // Front-end stylesheets, then the editor-only ones Gutenberg adds.
    $css = array();
    $editorCss = array();
    foreach ( $result['assets'] ?? array() as $asset ) {
        if ( is_array($asset) && 'css' === ($asset['kind'] ?? null) ) {
            if ( 'editor' === ($asset['stylesheet_target'] ?? null) ) {
                $editorCss[] = (string) ($asset['content'] ?? '');
            } else {
                $css[] = (string) ($asset['content'] ?? '');
            }
        }
    }
    foreach ( $result['source_reports']['generated_blocks'] ?? array() as $block ) {
        foreach ( (array) ($block['assets'] ?? array()) as $name => $content ) {
            if ( str_ends_with((string) $name, '.css') ) {
                $css[] = (string) $content;
            }
        }
    }
    return array( (string) $result['serialized_blocks'], implode("\n", $css), implode("\n", $editorCss) );
};
[$markup, $css, $editorCss] = $compile($source);
[$carouselMarkup, $carouselCss] = $compile($carouselSource);

$failures = 0;
$assert = static function (bool $condition, string $message) use (&$failures): void {
    if ( ! $condition ) {
        ++$failures;
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
    }
};

$assert(6 === substr_count($markup, 'blocks-engine-synthetic-image-figure-inline blocks-engine-image"'), 'The hero, badge and gallery images lower to inline figures: ' . $markup);
$assert(2 === preg_match_all('/<figure class="wp-block-image [^"]*\bduo\b[^"]*blocks-engine-synthetic-image-figure-inline/', $markup) && str_contains($markup, 'wp-block-gallery'), 'The image pair lowers to a gallery of inline figures: ' . $markup);
$assert(1 === preg_match('/\.row \.badge\{(?![^}]*display)[^}]*filter:[^}]*\}/', $css) && str_contains($css, '.row .badge:not(:where(.blocks-engine-synthetic-image-figure-inline,.blocks-engine-synthetic-image-figure-strut)){display:inline-block}'), 'The authored display stays off the inline figure.');
$assert(1 === substr_count($markup, 'blocks-engine-synthetic-image-figure-strut blocks-engine-image"'), 'The unaligned image lowers to a strut figure: ' . $markup);
$assert(str_contains($markup, 'class="wp-block-image is-resized boxed blocks-engine-synthetic-image-figure blocks-engine-image"'), 'The block image keeps a figure box: ' . $markup);
$assert(1 === preg_match('/blocks-engine-authored-carousel__track[^"]*"><!-- wp:image [^>]*--><figure class="[^"]*blocks-engine-synthetic-image-figure-inline/', $carouselMarkup), 'A carousel slide image is an inline figure directly in the track: ' . $carouselMarkup);

// The emitted relay: zero-weight `inherit` on the image of each box-less
// figure kind, outside Gutenberg and outside a carousel track.
$relayed = array( 'opacity', 'filter', 'backdrop-filter', 'mix-blend-mode', 'isolation', 'clip-path', 'mask', 'box-shadow', 'animation', 'transform-origin' );
$relay = static function (string $css): ?array {
    preg_match_all('/([^{}]*)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    foreach ( $rules as $rule ) {
        if ( str_contains($rule[2], 'filter:inherit') ) {
            return array( trim($rule[1]), $rule[2] );
        }
    }
    return null;
};
$rule = $relay($css);
$assert(null !== $rule, 'A paint relay rule is emitted.');
if ( null !== $rule ) {
    foreach ( $relayed as $property ) {
        $assert(1 === preg_match('/(?:^|;)' . preg_quote($property, '/') . ':inherit(?:;|$)/', $rule[1]), 'The relay carries ' . $property . ': ' . $rule[1]);
    }
    $assert(str_starts_with($rule[0], ':where(') && str_ends_with($rule[0], ')>img'), 'The relay is zero-weight and reaches only the figure\'s own image: ' . $rule[0]);
    foreach ( array( 'blocks-engine-synthetic-image-figure-inline', 'blocks-engine-synthetic-image-figure-strut' ) as $figure ) {
        $assert(str_contains($rule[0], '.' . $figure . ':not(.editor-styles-wrapper *)'), 'The relay covers ' . $figure . ' outside the editor: ' . $rule[0]);
    }
    $assert(substr_count($rule[0], ':not(.wp-block-gallery *)') === 2, 'A gallery image figure keeps its own paint: ' . $rule[0]);
    $assert(! str_contains($rule[0], 'blocks-engine-synthetic-flex-image-figure') && ! str_contains($rule[0], 'authored-carousel'), 'The relay names only the box-less figures it needs: ' . $rule[0]);
}
$assert(! str_contains($css, '>img{opacity:inherit}'), 'Opacity joins the shared relay rather than a rule of its own.');
$carouselRule = $relay($carouselCss);
$assert(null !== $carouselRule && str_contains($carouselRule[0], ':not(.blocks-engine-authored-carousel__track>*)'), 'A carousel slide figure keeps its own paint: ' . json_encode($carouselRule));

// Pixels and computed style: render the source, the front end, the front end
// in Gutenberg's editor wrapper, and a carousel. For each image and paint
// property, count the rendered boxes from the image up to its section that
// apply a non-initial value: the source paints each once, on the image. The
// output must paint it once too (0 drops it, 2 applies it twice).
$chrome = getenv('CHROME_PATH') ?: trim((string) shell_exec('command -v chromium || command -v google-chrome || true'));
if ( '' !== $chrome && function_exists('imagecreatefrompng') ) {
    $directory = sys_get_temp_dir() . '/boxless-figure-paint-' . bin2hex(random_bytes(6));
    mkdir($directory, 0777, true);
    $written = array();
    $probe = '<script>addEventListener("load",()=>{const initial={filter:"none",mixBlendMode:"normal",clipPath:"none",maskImage:"none",boxShadow:"none",backdropFilter:"none",isolation:"auto",animationName:"none",opacity:"1"};'
        . 'document.body.dataset.paint=JSON.stringify([...document.querySelectorAll("img")].map(i=>{const paint={};for(const p in initial){const boxes=[];'
        . 'for(let n=i;n&&n!==document.body;n=n.parentElement){const c=getComputedStyle(n);if("contents"!==c.display&&c[p]!==initial[p])boxes.push([n.tagName,c[p]]);if(n.matches(".hero,.line,.row,.linked,.pair,.carousel-inner"))break}paint[p]=boxes}'
        . 'const r=i.getBoundingClientRect(),f=i.closest("figure");return {alt:i.alt,paint,img:{filter:getComputedStyle(i).filter,animation:getComputedStyle(i).animationName+" "+getComputedStyle(i).animationDuration,origin:getComputedStyle(i).transformOrigin},figure:f?getComputedStyle(f).display:"-",rect:[r.left,r.top,r.right,r.bottom]}}))});</script>';
    $render = static function (string $name, string $html) use ($chrome, $directory, $probe, &$written): array {
        $file = $written[] = $directory . '/' . $name . '.html';
        file_put_contents($file, str_replace('</body>', $probe . '</body>', $html));
        $run = HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --hide-scrollbars --force-device-scale-factor=1 --window-size=1200,900 --virtual-time-budget=1000 ';
        $output = shell_exec($run . '--dump-dom ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        preg_match('/data-paint="([^"]+)"/', (string) $output, $match);
        $png = $written[] = $directory . '/' . $name . '.png';
        shell_exec($run . '--screenshot=' . escapeshellarg($png) . ' ' . escapeshellarg('file://' . $file) . ' 2>/dev/null');
        $measured = json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), true);
        return array( is_array($measured) ? $measured : array(), is_file($png) ? imagecreatefrompng($png) : false );
    };
    // Core's block library lays out a gallery's image figures as flex boxes.
    $core = '.wp-block-gallery.has-nested-images figure.wp-block-image{display:flex}';
    $page = static fn (string $css, string $body): string => '<!doctype html><html><head><style>body{margin:0}' . $core . $css . '</style></head><body>' . $body . '</body></html>';
    try {
        [$sourcePaint, $sourcePng] = $render('source', $source);
        [$outputPaint, $outputPng] = $render('output', $page($css, $markup));
        [$editorPaint] = $render('editor', $page($css . $editorCss, '<div class="editor-styles-wrapper">' . $markup . '</div>'));
        [$carouselPaint] = $render('carousel', $page($carouselCss, $carouselMarkup));
        $assert(9 === count($sourcePaint) && 9 === count($outputPaint) && 9 === count($editorPaint), 'Chrome measures every image: ' . json_encode(array( $sourcePaint, $outputPaint, $editorPaint )));

        foreach ( $sourcePaint as $index => $image ) {
            $out = $outputPaint[$index] ?? null;
            $editor = $editorPaint[$index] ?? null;
            if ( ! is_array($out) || ! is_array($editor) ) {
                continue;
            }
            $label = $image['alt'] . ': ';
            $boxless = ! in_array($image['alt'], array( 'boxed', 'duo' ), true);
            $assert($boxless === ('contents' === $out['figure']), $label . 'front-end figure display is ' . $out['figure']);
            foreach ( $image['paint'] as $property => $boxes ) {
                $assert(count($boxes) <= 1 && ( array() === $boxes || 'IMG' === $boxes[0][0] ), $label . 'the source paints ' . $property . ' on the image: ' . json_encode($boxes));
                $expected = array_column($boxes, 1);
                $assert($expected === array_column($out['paint'][$property], 1), $label . $property . ' paints ' . json_encode($out['paint'][$property]) . ' on the front end, source ' . json_encode($boxes));
                $assert($expected === array_column($editor['paint'][$property], 1), $label . $property . ' paints ' . json_encode($editor['paint'][$property]) . ' in the editor, source ' . json_encode($boxes));
            }
            if ( $boxless ) {
                $assert($image['img'] === $out['img'], $label . 'the image itself paints and animates like the source: ' . json_encode(array( $image['img'], $out['img'] )));
            }
            // Gutenberg's figure is a box: it paints, so its image must not.
            $assert('contents' !== $editor['figure'] && 'none' === $editor['img']['filter'] && str_starts_with($editor['img']['animation'], 'none'), $label . 'the editor image does not repeat its figure paint: ' . json_encode($editor));
        }
        foreach ( $carouselPaint as $image ) {
            $assert('block' === $image['figure'] && 1 === count($image['paint']['filter']) && 'FIGURE' === $image['paint']['filter'][0][0] && 'none' === $image['img']['filter'], 'A carousel slide paints its filter once, on its figure: ' . json_encode($image));
        }

        // The drop shadow itself: an opaque square shadowed 10px right and
        // down paints black just past its bottom right corner.
        if ( false !== $sourcePng && false !== $outputPng ) {
            foreach ( $sourcePaint as $index => $image ) {
                if ( ! in_array($image['alt'], array( 'shadow', 'boxed', 'strut', 'badge', 'linked', 'duo' ), true) || ! isset($outputPaint[$index]) ) {
                    continue;
                }
                $shadow = array();
                foreach ( array( array( $sourcePng, $image['rect'] ), array( $outputPng, $outputPaint[$index]['rect'] ) ) as [$png, $rect] ) {
                    $rgb = imagecolorat($png, (int) round($rect[2]) + 5, (int) round($rect[3]) + 5);
                    $shadow[] = max(($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255);
                }
                $assert($shadow[0] < 80, $image['alt'] . ': the source paints its drop shadow: ' . $shadow[0]);
                $assert(abs($shadow[0] - $shadow[1]) <= 8, $image['alt'] . ': the output paints the same drop shadow pixels: ' . json_encode($shadow));
            }
        }
    } finally {
        foreach ( $written as $path ) {
            @unlink($path);
        }
        @rmdir($directory);
    }
}

if ( $failures > 0 ) exit(1);
fwrite(STDOUT, "Box-less image figure paint passed.\n");
