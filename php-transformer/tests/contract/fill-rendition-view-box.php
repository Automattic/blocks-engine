<?php
declare(strict_types=1);

/**
 * A captured `fill` rendition is a centered cover crop of a known original,
 * cut for the box at the capture viewport. Where the box takes another aspect
 * the source paints a fresh crop of that original; the import must restore the
 * original's frame around the rendition (`object-view-box`, from the rendered
 * image's width/height) so `cover` keeps it at the original's scale and
 * position instead of cropping and enlarging it a second time
 * (Automattic/blocks-engine#7789, a Wix background image at 768px).
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;

function frvb_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "fill-rendition-view-box: {$message}\n");
        exit(1);
    }
}

$fill = array('containerId' => 'bg', 'displayMode' => 'fill', 'imageData' => array('width' => 1920, 'height' => 1280, 'uri' => 'room.png', 'displayMode' => 'fill', 'focalPoint' => array('x' => 50, 'y' => 50)));
$page = static fn (array $info, string $imageStyle = 'object-fit: cover;width: 100%;height: 100%'): string => '<html><head><link rel="stylesheet" href="s.css"></head><body><main><p>Intro</p>'
    . '<div class="bg"><div class="media"><wow-image id="bgImg" class="image" data-image-info="' . htmlspecialchars((string) json_encode($info), ENT_QUOTES) . '">'
    . '<img alt="Room" style="' . $imageStyle . '" src="/media/room.avif"></wow-image></div></div>'
    . '<p>Outro</p></main></body></html>';
/** @param array<int, array<string, mixed>> $evidence The photo file and captured boxes, when the capture has them. */
$compile = static function (string $html, array $evidence = array()): array {
    $css = '.bg{position:relative;width:100%;height:400px;overflow:clip}.media{position:absolute;top:0;left:0;width:100%;height:100%}.image{display:block;width:100%;height:100%}';
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        ...$evidence,
    )))->toArray();
    $styles = '';
    array_walk_recursive($result, static function (mixed $value) use (&$styles): void {
        if (is_string($value) && str_contains($value, '{')) $styles .= "\n" . $value;
    });
    return array('markup' => (string) $result['serialized_blocks'], 'styles' => $styles);
};
/** The image block's carrier rule, or null. */
$viewBox = static function (array $out): ?string {
    if (1 !== preg_match('/<!-- wp:image \{[^}]*"className":"[^"]*\b(be-inline-geometry-[a-f0-9]+)\b/', $out['markup'], $carrier)) return null;
    return 1 === preg_match('/\.' . preg_quote($carrier[1], '/') . ' img\{object-view-box:([^}]+)\}/', $out['styles'], $rule) ? $rule[1] : null;
};

$out = $compile($page($fill));
frvb_assert(str_contains($out['markup'], '<!-- wp:image ') && ! str_contains($out['markup'], '<!-- wp:html'), 'the rendition must stay a core image: ' . $out['markup']);
$rendition = 'attr(width type(<number>)) / attr(height type(<number>))';
frvb_assert(
    'inset(calc(min(0, 1 - ' . $rendition . ' / (1920 / 1280)) * 50%) calc(min(0, 1 - (1920 / 1280) / (' . $rendition . ')) * 50%))' === $viewBox($out),
    'a centered fill rendition must regain the original frame: ' . var_export($viewBox($out), true)
);

// Fit display, an off-center focal point, a crop, an image component, or an
// image that does not cover its box leave the image a plain cover crop.
$withData = static fn (array $data): array => array_replace($fill, array('imageData' => array_replace($fill['imageData'], $data)));
foreach (array(
    'fit display' => $page(array_replace($withData(array('displayMode' => 'fit')), array('displayMode' => 'fit'))),
    'off-center focus' => $page($withData(array('focalPoint' => array('x' => 20, 'y' => 50)))),
    'crop' => $page($withData(array('crop' => array('x' => 0, 'y' => 0, 'width' => 900, 'height' => 600)))),
    // An image component states its fill only inside imageData and keeps its
    // rendition's aspect: the frame would only resample the same crop.
    'image component' => $page(array('alignType' => 'center', 'containerId' => 'img', 'imageData' => $fill['imageData'])),
    'contain' => $page($fill, 'object-fit: contain;width: 100%;height: 100%'),
    'not full box' => $page($fill, 'object-fit: cover;width: 50%;height: 100%'),
) as $case => $html) {
    $result = $compile($html);
    frvb_assert(null === $viewBox($result) && ! str_contains($result['styles'], 'object-view-box'), $case . ' must not restore a view box');
}

// The declared size of an original can be wrong, and the capture can hold the
// whole photo instead of a crop. A crop has the shape of a box it was cut for;
// a file of another shape is no crop, and a frame around it would letterbox it.
$captured = str_replace(array('<wow-image ', '<img '), array('<wow-image data-blocks-engine-node-id="n1" ', '<img data-blocks-engine-node-id="n2" '), $page($fill));
$evidence = static function (int $width, int $height, ?string $html = null) use ($captured): array {
    $chunk = static fn (string $type, string $bytes): string => pack('N', strlen($bytes)) . $type . $bytes . pack('N', crc32($type . $bytes));
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 0, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress(str_repeat(str_repeat("\0", $width + 1), $height))) . $chunk('IEND', '');
    $box = array('box' => array(0, 0, 1440, 400), 'viewports' => array('mobile' => array('box' => array(0, 0, 390, 400))));
    return array(
        array('path' => 'media/room.avif', 'mime_type' => 'image/png', 'content_base64' => base64_encode($png)),
        box_tree_fixture_sidecar('index.html', $html ?? $captured, array('n1' => $box, 'n2' => $box)),
    );
};
foreach (array(
    'a whole photo wider than its declared original' => array(700, 300, false),
    'a whole photo taller than its declared original' => array(300, 400, false),
    'the crop cut for the desktop box' => array(1440, 400, true),
    'a denser crop cut for the phone box' => array(780, 800, true),
) as $case => [$width, $height, $framed]) {
    $result = $compile($captured, $evidence($width, $height));
    frvb_assert(str_contains($result['markup'], '<!-- wp:image '), $case . ' must stay a core image');
    frvb_assert($framed === (null !== $viewBox($result)), $case . ($framed ? ' must regain the original frame' : ' must not be letterboxed by a view box'));
}

// A phone that loads a crop of its own cannot use the size WordPress writes on
// the image, which is the default file's: its frame comes from its own file.
$framing = static function (int $width, int $height) use ($evidence, $captured, $compile): string {
    $offered = preg_replace('~<img [^>]*>~', '<picture data-blocks-engine-capture-device-sources="" style="display:contents"><source media="(max-width:320px)" srcset="/media/room-phone.avif">$0</picture>', $captured);
    [$room, $boxes] = $evidence(1440, 400, $offered);
    [$phone] = $evidence($width, $height);
    $result = $compile($offered, array($room, array('path' => 'media/room-phone.avif') + $phone, $boxes));
    frvb_assert(str_contains($result['markup'], '"sources":[{"media":"(max-width:320px)"') && 1 === preg_match('/ img\{object-view-box:/', $result['styles']), 'both files belong to one framed image: ' . $result['markup']);
    return 1 === preg_match('/@media \(max-width:320px\)\{\.be-inline-geometry-[a-f0-9]+ picture img\{object-view-box:([^}]+)\}\}/', $result['styles'], $rule) ? $rule[1] : '';
};
frvb_assert('inset(calc(min(0, 1 - 0.975 / (1920 / 1280)) * 50%) calc(min(0, 1 - (1920 / 1280) / (0.975)) * 50%))' === $framing(780, 800), 'the phone crop regains the original frame by its own shape: ' . $framing(780, 800));
frvb_assert('none' === $framing(700, 300), 'a whole photo for the phone gets no frame: ' . $framing(700, 300));

// An import compiles page by page and passes media by reference.
[$photo, $boxes] = $evidence(700, 300);
$bytes = (string) base64_decode($photo['content_base64'], true);
$artifact = array('entrypoint' => 'index.html', 'files' => array(
    array('path' => 'index.html', 'content' => $captured),
    array('path' => 's.css', 'kind' => 'css', 'content' => '.bg{position:relative;height:400px}.media{position:absolute;inset:0}.image{display:block;width:100%;height:100%}'),
    array('path' => 'media/room.avif', 'mime_type' => 'image/png', 'payload_reference' => array(
        'schema' => 'blocks-engine/payload-reference/v1', 'id' => 'room', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
    )),
    $boxes,
));
$reader = new class($bytes) implements PayloadReader {
    public function __construct(private readonly string $bytes) {}
    public function read(array $reference): string
    {
        return $this->bytes;
    }
};
$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared($artifact, $reader);
$receipt = $compiler->compilePreparedPage($shared, $compiler->preparePage($artifact, $shared, 'index.html', $reader), $reader);
$staged = $compiler->compose($shared, array($receipt), $reader)->toArray();
frvb_assert(str_contains((string) $staged['serialized_blocks'], '<!-- wp:image '), 'a photo passed by reference must stay a core image');
frvb_assert(! str_contains((string) json_encode($staged), 'object-view-box'), 'a whole photo passed by reference must not be letterboxed by a view box');

fwrite(STDOUT, "fill-rendition-view-box contract passed\n");
