<?php
// A review-card slider that shows three of its six cards per view: the capture
// records it as a slideshow paging three frames at a time. Each captured frame
// carries the slider runtime's paging geometry inline (offset, width, hidden)
// beside the card's own author custom property (--rating). Two cards' avatars
// were still lazy placeholders when captured: their frames record no media and
// name the avatar only in data-src.
$names = array('Ada', 'Ben', 'Cleo', 'Dirk', 'Eva', 'Finn');
$cards = '';
$frames = array();
$assets = array();
foreach ($names as $index => $name) {
    $avatar = 'https://example.org/avatar-' . strtolower($name) . '.png';
    $lazy = $index >= 4;
    $card = '<div class="review" style="--rating:' . (5 - $index % 2) . ';width:' . (400 + $index) . 'px;transform:translateX(-' . (300 * $index) . 'px);visibility:hidden"><div class="review-box"><img class="review-avatar" ' . ($lazy ? 'src="data:image/svg+xml,%3Csvg%20xmlns=\'http://www.w3.org/2000/svg\'%3E%3C/svg%3E" data-src' : 'src') . '="' . $avatar . '" alt="" width="44" height="44"><a class="review-name" href="/reviews/' . strtolower($name) . '/">' . $name . '</a>'
        . '<div class="review-time">' . ($index + 1) . ' months ago</div><span class="review-stars" role="img" aria-label="Rating: 5 of 5"></span>'
        . '<div class="review-text"><span>Review text written by ' . $name . ' about the installation. ' . str_repeat('The team arrived on time, explained every step and left the house clean. ', 4) . '</span></div></div></div>';
    $cards .= $card;
    $frames[] = array('id' => 'slide-' . $index, 'html' => $card, 'media' => $lazy ? array() : array(array('asset' => $avatar)));
    $assets[] = array('id' => $avatar, 'retrieval' => 'retrieved', 'portable' => 'included', 'path' => 'website/assets/avatar-' . strtolower($name) . '.png');
}
$page = '<html><head><style>body{margin:0}.reviews{position:relative;padding:0 40px}.reviews-track{display:flex;overflow:hidden;gap:24px}'
    . '.review{flex:0 0 calc((100% - 48px)/3)}.review-box{padding:24px;border-radius:8px;background:#f4f4f4;border-left:calc(var(--rating) * 1px) solid #fc0}.review-name{font-weight:700}'
    . '.review-text{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:3;overflow:hidden;font-size:16px;line-height:24px}'
    . '.reviews-prev,.reviews-next{position:absolute;top:50%;width:32px;height:32px}.reviews-prev{left:0}.reviews-next{right:0}</style></head>'
    . '<body><main><h2>What customers say</h2><div id="reviews" class="reviews"><button type="button" class="reviews-prev" aria-label="Previous"></button>'
    . '<div class="reviews-track">' . $cards . '</div><button type="button" class="reviews-next" aria-label="Next"></button></div>'
    . '<p>After the reviews</p></main></body></html>';
$component = array('selector' => '#reviews', 'kind' => 'carousel', 'function' => 'slideshow', 'status' => 'partial',
    'slideshow' => array('initial' => 0, 'frames' => $frames, 'navigation' => array(array('mode' => 'arrows')),
        'views' => array(array('width' => 1440, 'framesPerView' => 3))));
$files = array(
    array('path' => 'website/index.html', 'content' => $page),
    array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.org/', 'path' => 'website/index.html'))))),
    array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.org/', 'components' => array($component)))))),
);
$files[] = array('path' => 'asset-evidence.json', 'content' => json_encode(array('assets' => $assets)));
foreach ($assets as $asset) $files[] = array('path' => $asset['path'], 'content' => 'fixture');
return $files;
