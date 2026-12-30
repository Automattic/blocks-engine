<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CapturedDialogProjector;

// A fading header slideshow whose captions a page script reveals after load:
// it swaps each caption's `hide-until-ready` class for `revealed`. The capture
// recorded the slide frames before that swap and the resting page after it.
// The projected slides keep the frame root's slider state, but their content
// takes the class list the settled page gave the same element, so the caption
// is not left hidden by a load-time class.
$slide = static fn(int $index, string $state, string $caption): string => '<div class="slide' . $state . '" data-blocks-engine-node-id="n' . (10 + 3 * $index) . '" style="position:relative;left:-' . (1440 * $index) . 'px;opacity:' . ('' === $state ? 0 : 1) . '">'
    . '<div class="caption ' . $caption . '" data-blocks-engine-node-id="n' . (11 + 3 * $index) . '">Welcome ' . ($index + 1) . '</div>'
    . '<img src="https://example.org/slide-' . $index . '.jpg" alt="" data-blocks-engine-node-id="n' . (12 + 3 * $index) . '"></div>';
$frames = array();
$assets = array();
$resting = '';
foreach (array(0, 1, 2) as $index) {
    $state = 1 === $index ? ' slide-active' : '';
    $resting .= $slide($index, $state, 'fade revealed');
    $frames[] = array('id' => 'slide-' . $index, 'html' => $slide($index, $state, 'fade hide-until-ready'), 'media' => array(array('asset' => 'https://example.org/slide-' . $index . '.jpg')));
    $assets[] = array('id' => 'https://example.org/slide-' . $index . '.jpg', 'retrieval' => 'retrieved', 'portable' => 'included', 'path' => 'website/assets/slide-' . $index . '.jpg');
}
$page = '<html><head><style>.caption.hide-until-ready{display:none!important}.revealed{position:absolute;display:block}</style></head>'
    . '<body><header id="banner" class="banner" data-blocks-engine-node-id="n1"><div class="slides" data-blocks-engine-node-id="n2">' . $resting . '</div>'
    . '<button type="button" class="banner-prev" aria-label="Previous"></button><button type="button" class="banner-next" aria-label="Next"></button></header>'
    . '<main><p>After the banner</p></main></body></html>';
$component = array('selector' => '#banner', 'kind' => 'carousel', 'function' => 'slideshow', 'status' => 'captured',
    'slideshow' => array('initial' => 1, 'frames' => $frames, 'slots' => array('body > header#banner > div > div:nth-of-type(1)', 'body > header#banner > div > div:nth-of-type(2)', 'body > header#banner > div > div:nth-of-type(3)'), 'navigation' => array(array('mode' => 'arrows')), 'views' => array(array('width' => 1440, 'framesPerView' => 1))));
$files = array(
    array('path' => 'website/index.html', 'content' => $page),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.org/', 'path' => 'website/index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.org/', 'components' => array($component)))))),
    array('path' => 'asset-evidence.json', 'content' => json_encode(array('assets' => $assets))),
);
foreach ($assets as $asset) $files[] = array('path' => $asset['path'], 'content' => 'fixture');

$projection = (new CapturedDialogProjector())->project($files);
$html = $projection['files'][0]['content'];
if (1 !== $projection['projected_count'] || !str_contains($html, 'data-blocks-engine-slideshow')) throw new RuntimeException('Slideshow was not projected: ' . $html);
$document = new DOMDocument();
@$document->loadHTML($html);
$xpath = new DOMXPath($document);
$captions = array();
foreach ($xpath->query('//*[@data-blocks-engine-slideshow]//div[contains(concat(" ", normalize-space(@class), " "), " caption ")]') ?: array() as $caption) {
    if ($caption instanceof DOMElement) $captions[] = $caption->getAttribute('class');
}
if (array('caption fade revealed', 'caption fade revealed', 'caption fade revealed') !== $captions) {
    throw new RuntimeException('Projected captions should take the settled page classes, not the load-time hidden state: ' . json_encode($captions));
}
$roots = array();
foreach ($xpath->query('//*[@data-blocks-engine-slideshow]/div/div') ?: array() as $root) {
    if ($root instanceof DOMElement) $roots[] = $root->getAttribute('class');
}
if (array('slide', 'slide slide-active', 'slide') !== $roots) throw new RuntimeException('Each frame root keeps its own slider state classes: ' . json_encode($roots));
echo "slideshow frame settled classes: ok\n";
