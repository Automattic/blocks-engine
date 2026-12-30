<?php
declare(strict_types=1);

/**
 * A page script can size an image from its parent and write the result as
 * inline pixels (`width:700px;height:933px`). The capture freezes the values
 * from the capture viewport, but the box tree shows the image filling its
 * parent's content box at every viewport. The image imports at `100%` on
 * each axis whose pixel length the evidence contradicts, not at the frozen
 * size, which would crop or overflow at narrower widths.
 *
 * Without such evidence, or when the image keeps its pixel size at every
 * viewport, the authored pixel size stays.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function ipfps_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "image-parent-filled-pixel-size: {$message}\n");
        exit(1);
    }
}

$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m"><h1>Lookbook</h1>'
    . '<div class="tile" data-blocks-engine-node-id="t"><div class="frame" data-blocks-engine-node-id="f">'
    . '<img src="photo.jpg" alt="Photo" style="width:700px;height:933px;object-fit:cover" data-blocks-engine-node-id="i">'
    . '</div></div><p>After</p></main></body></html>';
$css = '.tile{max-width:700px}.frame{aspect-ratio:3/4;overflow:hidden}.frame img{display:block;max-width:100%}';

/** @param array<string, array<string, mixed>> $nodes */
$image = static function (array $nodes) use ($html, $css): array {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
    );
    if (array() !== $nodes) $files[] = box_tree_fixture_sidecar('index.html', $html, $nodes);
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
    ipfps_assert(1 === preg_match('/<!-- wp:image (\{.*?\}) -->(.*?)<!-- \/wp:image -->/s', $markup, $match), 'expected a core/image block: ' . $markup);
    $attrs = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    ipfps_assert(1 === preg_match('/<img[^>]*style="([^"]*)"/', $match[2], $style), 'expected an inline image style: ' . $match[2]);
    return array('width' => $attrs['width'] ?? null, 'height' => $attrs['height'] ?? null, 'style' => $style[1]);
};
$boxes = static fn (array $desktop, array $mobile): array => array('viewports' => array('desktop' => array('box' => $desktop), 'mobile' => array('box' => $mobile)));

// 1. The image tracks its parent: 700×933 at desktop, 390×520 at mobile.
$tracking = array(
    'm' => array(),
    't' => $boxes(array(0, 40, 700, 933), array(0, 40, 390, 520)),
    'f' => $boxes(array(0, 40, 700, 933), array(0, 40, 390, 520)),
    'i' => $boxes(array(0, 40, 700, 933), array(0, 40, 390, 520)),
);
$fluid = $image($tracking);
ipfps_assert('100%' === $fluid['width'] && '100%' === $fluid['height'], 'a parent-filling image should import at 100% × 100%: ' . json_encode($fluid));
ipfps_assert(! str_contains($fluid['style'], '700px') && ! str_contains($fluid['style'], '933px'), 'the frozen pixel size should not reach the image: ' . $fluid['style']);

// 2. Only the axis the evidence contradicts fills: width clamps, height stays.
$clamped = $tracking;
$clamped['t'] = $boxes(array(0, 40, 700, 933), array(0, 40, 390, 933));
$clamped['f'] = $boxes(array(0, 40, 700, 933), array(0, 40, 390, 933));
$clamped['i'] = $boxes(array(0, 40, 700, 933), array(0, 40, 390, 933));
$widthOnly = $image($clamped);
ipfps_assert('100%' === $widthOnly['width'] && '933px' === $widthOnly['height'], 'only the contradicted axis should fill: ' . json_encode($widthOnly));

// 3. An image that keeps its pixel size at every viewport keeps it.
$fixed = $tracking;
$fixed['t'] = $boxes(array(0, 40, 700, 933), array(0, 40, 700, 933));
$fixed['f'] = $boxes(array(0, 40, 700, 933), array(0, 40, 700, 933));
$fixed['i'] = $boxes(array(0, 40, 700, 933), array(0, 40, 700, 933));
$kept = $image($fixed);
ipfps_assert('700px' === $kept['width'] && '933px' === $kept['height'], 'an image keeping its size should stay fixed: ' . json_encode($kept));

// 4. An image narrower than its parent at some viewport does not fill it.
$inset = $tracking;
$inset['f'] = $boxes(array(0, 40, 1440, 933), array(0, 40, 390, 520));
$inset['t'] = $inset['f'];
$unrelated = $image($inset);
ipfps_assert('700px' === $unrelated['width'] && '933px' === $unrelated['height'], 'an image not filling its parent should stay fixed: ' . json_encode($unrelated));

// 5. Without box-tree evidence the authored size stays.
$authored = $image(array());
ipfps_assert('700px' === $authored['width'] && '933px' === $authored['height'], 'without evidence the pixel size should stay: ' . json_encode($authored));
