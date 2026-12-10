<?php
declare(strict_types=1);

// A slideshow root with a viewport height lays its track out as a flex column
// item that grows into that height, and every slide is an absolutely
// positioned fill layer. The track's only size is its flex growth, so the
// inserted stage and viewport must keep the root height, or the track and its
// slides collapse and the slideshow paints nothing.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredCarouselBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$slide = static fn (string $alt): string => '<figure class="slideshow-item"><img src="slide.webp" alt="' . $alt . '" width="300" height="300"></figure>';
$source = '<!doctype html><html><head><meta charset="utf-8"><title>Slideshow</title><style>
body{margin:0}
.slideshow{display:flex;flex-direction:column;height:75vh}
.slideshow-list{position:relative;flex-grow:1}
.slideshow-item{position:absolute;top:0;left:0;margin:0;width:100%;height:100%}
.slideshow-item img{position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover}
.slideshow-controls{position:absolute}
</style></head><body><main><div class="slideshow"><div class="slideshow-list">'
    . $slide('Slide one') . $slide('Slide two') . $slide('Slide three')
    . '</div><div class="slideshow-controls"><button aria-label="Previous Slide">&larr;</button><button aria-label="Next Slide">&rarr;</button></div></div><p>After</p></main></body></html>';
// The same square WebP as positioned-carousel-stage.php keeps the page self-contained.
$image = base64_decode('UklGRtoAAABXRUJQVlA4IM4AAACQFgCdASosASwBPm02mUmkIyKhICgAgA2JaW7hd2EbQAnsA99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtWAA/v/rAAAAAAAAAAAAAAAAAA==');
$artwork = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $source,
    'slide.webp' => $image,
)))->toArray();
if (!str_contains($artwork['serialized_blocks'], 'blocks-engine-authored-carousel--positioned-stage')) {
    throw new RuntimeException('A track that grows into the sized root column must carry the sized stage through the inserted wrappers.');
}
$definition = (new AuthoredCarouselBlockGenerator())->definition('custom');
$css = $definition['assets']['style.css'] . "\n" . implode("\n", array_column($artwork['assets'], 'content'));
$inlineImage = static fn (string $markup): string => (string) preg_replace('/src="[^"]*"/', 'src="data:image/webp;base64,' . base64_encode($image) . '"', $markup);
$pages = array(
    'source' => $inlineImage($source),
    'converted' => '<!doctype html><style>body{margin:0}</style>' . $inlineImage('<style>' . $css . '</style>' . $artwork['serialized_blocks']),
);
$probe = '<script>
const image = document.querySelector("img");
const r = image.getBoundingClientRect();
document.body.innerHTML = "<pre id=measurement>" + JSON.stringify({viewport: innerHeight, width: r.width, height: r.height}) + "</pre>";
</script>';
$directory = '/tmp/flex-grown-track-carousel-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    foreach (array(array(1440, 900), array(390, 844)) as [$width, $height]) {
        $measures = array();
        foreach ($pages as $name => $page) {
            file_put_contents($directory . '/' . $name . '.html', str_replace('</body></html>', '', $page) . $probe);
            $chrome = HeadlessChrome::binary();
            $command = HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile')
                . ' --window-size=' . $width . ',' . $height . ' --dump-dom ' . escapeshellarg('file://' . $directory . '/' . $name . '.html') . ' 2>/dev/null';
            $lines = array();
            exec($command, $lines); // macOS Chrome can exit non-zero on teardown after dumping the DOM.
            if (1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
                throw new RuntimeException('Browser must emit slide image geometry.');
            }
            $measures[$name] = json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
        }
        echo 'projected ' . $width . ': ' . json_encode($measures) . "\n";
        $stage = round(0.75 * $measures['source']['viewport']);
        if ($stage !== round($measures['source']['height'])) {
            throw new RuntimeException('The source slide must fill the 75vh slideshow.');
        }
        if (0 >= $measures['converted']['height'] || round($measures['converted']['height']) !== $stage || round($measures['converted']['width']) !== round($measures['source']['width'])) {
            throw new RuntimeException('The converted slide image must keep the source slideshow box instead of collapsing.');
        }
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "PASS flex-grown track carousel stage\n";
