<?php
// A wrapped three-card grid whose capture labels it a slideshow but whose
// every captured view shows all three frames (framesPerView 3): it never pages.
$cards = array('one' => 'First project', 'two' => 'Second project', 'three' => 'Third project');
$items = '';
$frames = array();
$assets = array();
$index = 0;
foreach ($cards as $name => $title) {
    $card = '<div class="card" role="listitem"><a href="/work/' . $name . '/"><img src="assets/' . $name . '.jpg" alt="' . $title . '"></a>'
        . '<a class="details" href="/work/' . $name . '/"><div class="counter">0' . ($index + 1) . '</div><div class="title">' . $title . '</div>'
        . '<div class="description">Description of the ' . strtolower($title) . '.</div></a></div>';
    $items .= $card;
    $frames[] = array('id' => 'slide-' . $index++, 'html' => $card, 'media' => array(array('asset' => 'https://example.org/' . $name . '.jpg')));
    $assets[] = array('id' => 'https://example.org/' . $name . '.jpg', 'retrieval' => 'retrieved', 'portable' => 'included', 'path' => 'website/assets/' . $name . '.jpg');
}
$page = '<html><head><style>.grid{display:flex;flex-wrap:wrap;gap:20px}.card{width:calc(33.333% - 14px)}.card img{width:100%}'
    . '.prev-button,.next-button{display:none!important}</style></head><body><main><div id="gallery">'
    . '<div class="previous"><button type="button" class="prev-button" disabled>Previous</button></div>'
    . '<div class="gallery"><div class="scroller"><div class="grid" role="list">' . $items . '</div></div></div>'
    . '<div class="next"><button type="button" class="next-button">Next</button></div></div></main></body></html>';
$component = array('selector' => '#gallery', 'kind' => 'carousel', 'function' => 'slideshow', 'status' => 'partial',
    'slideshow' => array('initial' => 0, 'frames' => $frames, 'navigation' => array(),
        'views' => array(array('width' => 1440, 'framesPerView' => 3), array('width' => 390, 'framesPerView' => 3))));
$files = array(
    array('path' => 'website/index.html', 'content' => $page),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.org/', 'path' => 'website/index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.org/', 'components' => array($component)))))),
    array('path' => 'asset-evidence.json', 'content' => json_encode(array('assets' => $assets))),
);
foreach (array_keys($cards) as $name) $files[] = array('path' => 'website/assets/' . $name . '.jpg', 'content' => 'fixture');
return $files;
