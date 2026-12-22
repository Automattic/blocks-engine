<?php
// A slider whose library hides every slide until its script marks the slider
// root as ready. The captured frames keep the slide class the hiding rule
// matches; the reveal rule is keyed on a class of the root itself, which the
// library appends after the root's authored (utility) classes.
$frames = array();
$assets = array();
$slides = '';
$slots = array();
foreach (array('one', 'two', 'three', 'four') as $index => $name) {
    $image = 'https://example.org/' . $name . '.png';
    $slide = '<div class="slide" style="width:380px"><img class="slide-photo" src="' . $image . '" alt="" width="380" height="200"><p>Caption ' . $name . '</p></div>';
    $slides .= $slide;
    $frames[] = array('id' => 'slide-' . $index, 'html' => $slide, 'media' => array(array('asset' => $image)));
    $slots[] = 'body > main > div > div > div:nth-of-type(' . ($index + 1) . ')';
    $assets[] = array('id' => $image, 'retrieval' => 'retrieved', 'portable' => 'included', 'path' => 'website/assets/' . $name . '.png');
}
$page = '<html><head><style>body{margin:0}.slide{display:none;float:left;height:100%;min-height:1px}.slider-ready .slide{display:block}'
    . '.slider{position:relative;display:block;box-sizing:border-box}.slider-track{display:block;width:5000px;transform:translate3d(-380px,0,0)}.slide-photo{display:block;height:200px}</style></head>'
    . '<body><main><h2>Photos</h2><div class="slider u-a u-b u-c u-d u-e u-f u-g slider-ready" style="height:317px;transform:translateX(-319px)">'
    . '<button type="button" class="slider-prev" aria-label="Previous"></button><div class="slider-track">' . $slides . '</div><button type="button" class="slider-next" aria-label="Next"></button></div>'
    . '<p>After the photos</p></main></body></html>';
$component = array('selector' => 'body > main > div', 'kind' => 'carousel', 'function' => 'slideshow', 'status' => 'captured',
    'slideshow' => array('initial' => 0, 'frames' => $frames, 'slots' => $slots, 'navigation' => array(array('mode' => 'arrows')),
        'views' => array(array('width' => 390, 'framesPerView' => 1), array('width' => 1440, 'framesPerView' => 2))));
$files = array(
    array('path' => 'website/index.html', 'content' => $page),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.org/', 'path' => 'website/index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.org/', 'components' => array($component)))))),
    array('path' => 'asset-evidence.json', 'content' => json_encode(array('assets' => $assets))),
);
foreach ($assets as $asset) $files[] = array('path' => $asset['path'], 'content' => 'fixture');
return $files;
