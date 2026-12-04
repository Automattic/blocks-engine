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

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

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
$compile = static function (string $html): array {
    $css = '.bg{position:relative;width:100%;height:400px;overflow:clip}.media{position:absolute;top:0;left:0;width:100%;height:100%}.image{display:block;width:100%;height:100%}';
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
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

fwrite(STDOUT, "fill-rendition-view-box contract passed\n");
