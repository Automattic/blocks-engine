<?php
declare(strict_types=1);

// A slideshow track with its own height whose slides are absolutely
// positioned fill layers (height:100%, every child out of flow) has slides as
// tall as the track. The active slide is put back in flow; it must still fill
// the sized track, or it collapses to 0px and anything placed against its
// height (a caption at top:50%, a fill image) moves to the top or vanishes.

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\AuthoredCarouselBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$slide = static fn (string $name, string $state): string => '<div class="gallery-item" style="' . $state . '"><img src="slide.webp" alt="Slide ' . $name . '" width="300" height="300"><div class="gallery-caption"><p>Caption ' . $name . '</p></div></div>';
$source = '<!doctype html><html><head><meta charset="utf-8"><title>Gallery</title><style>
body{margin:0}
.gallery-list{position:relative}
.gallery-item{position:absolute;top:0;left:0;width:100%;height:100%;margin:0}
.gallery-item img{position:absolute;top:0;left:0;width:100%;height:100%;object-fit:cover}
.gallery-caption{position:absolute;left:0;width:100%;top:50%;transform:translateY(-50%);text-align:center;font-size:40px}
.gallery-controls{display:flex}
</style></head><body><main><div class="gallery"><div class="gallery-list" style="height:720px">'
    . $slide('one', 'opacity:1;z-index:2;visibility:visible') . $slide('two', 'opacity:0;visibility:hidden') . $slide('three', 'opacity:0;visibility:hidden')
    . '</div><div class="gallery-controls"><button aria-label="Previous Slide">&larr;</button><button aria-label="Next Slide">&rarr;</button></div></div><p>After</p></main></body></html>';
// The same square WebP as positioned-carousel-stage.php keeps the page self-contained.
$image = base64_decode('UklGRtoAAABXRUJQVlA4IM4AAACQFgCdASosASwBPm02mUmkIyKhICgAgA2JaW7hd2EbQAnsA99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtk5D32ych77ZOQ99snIe+2TkPfbJyHvtWAA/v/rAAAAAAAAAAAAAAAAAA==');
$artwork = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => $source,
    'slide.webp' => $image,
)))->toArray();
if (!str_contains($artwork['serialized_blocks'], 'blocks-engine-authored-carousel--slideshow')) {
    throw new RuntimeException('The sized gallery must convert to a slideshow carousel.');
}
$definition = (new AuthoredCarouselBlockGenerator())->definition('custom');
$css = $definition['assets']['style.css'] . "\n" . implode("\n", array_column($artwork['assets'], 'content'));
$directory = '/tmp/sized-track-fill-slide-carousel-' . bin2hex(random_bytes(6));
mkdir($directory);
try {
    foreach (array(1440, 390) as $width) {
        $markup = preg_replace('/src="[^"]*"/', 'src="data:image/webp;base64,' . base64_encode($image) . '"', '<style>' . $css . '</style>' . $artwork['serialized_blocks']);
        $document = '<!doctype html><style>body{margin:0;width:' . $width . 'px}</style>' . $markup . '<script>
const track = document.querySelector(".blocks-engine-authored-carousel__track");
const caption = [...track.querySelectorAll("p")].find(p => p.textContent === "Caption one");
const box = el => { const r = el.getBoundingClientRect(); return {top: r.top, height: r.height}; };
document.body.innerHTML = "<pre id=measurement>" + JSON.stringify({track:box(track),slide:box(track.children[0]),image:box(track.querySelector("img")),caption:box(caption)}) + "</pre>";
</script>';
        file_put_contents($directory . '/fixture.html', $document);
        $chrome = getenv('CHROME_PATH') ?: '/usr/bin/google-chrome';
        $command = HeadlessChrome::tmpdirPrefix() . escapeshellarg($chrome) . ' --headless --no-sandbox --disable-gpu --no-proxy-server --user-data-dir=' . escapeshellarg($directory . '/profile')
            . ' --window-size=' . $width . ',800 --dump-dom ' . escapeshellarg('file://' . $directory . '/fixture.html') . ' 2>/dev/null';
        $lines = array();
        exec($command, $lines, $exitCode);
        if (0 !== $exitCode || 1 !== preg_match('/<pre id="measurement">(.*?)<\/pre>/s', implode("\n", $lines), $matches)) {
            throw new RuntimeException('Browser must emit carousel geometry.');
        }
        $measure = json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR);
        echo 'projected ' . $width . ': ' . json_encode($measure) . "\n";
        if (720 !== (int) $measure['track']['height'] || 720 !== (int) $measure['slide']['height'] || 720 !== (int) $measure['image']['height']) {
            throw new RuntimeException('The active slide and its fill image must fill the 720px track instead of collapsing to 0px.');
        }
        $captionCenter = $measure['caption']['top'] + $measure['caption']['height'] / 2 - $measure['track']['top'];
        if (abs($captionCenter - 360) > 2) {
            throw new RuntimeException('The caption must stay centered on the slide at top:50%, not at the slide top.');
        }
    }
} finally {
    exec('rm -rf ' . escapeshellarg($directory));
}
echo "PASS sized track fill slide carousel\n";
