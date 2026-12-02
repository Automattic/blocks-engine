<?php

declare(strict_types=1);

$routes = array('index.html' => 'Home', 'الصور/index.html' => 'الصور', '%E5%85%B3%E4%BA%8E/index.html' => '关于', 'our_team/index.html' => 'Our Team');
$nav = '<a href="/">Home</a><a href="/الصور/">الصور</a><a href="/%E5%85%B3%E4%BA%8E/">关于</a><a href="/our_team/">Our Team</a>';
$files = array();
foreach ($routes as $source => $title) {
    $files[$source] = '<!doctype html><html><head><title>' . $title . '</title><style>.site{max-width:960px}.site-footer{padding:24px}</style></head><body>'
        . '<div class="site"><div class="site-inner">'
        . '<header class="site-header"><nav aria-label="Main menu">' . $nav . '</nav></header>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' route content.</p></main>'
        . '<footer class="site-footer"><p>' . $title . ' footer note, unique to this route.</p></footer>'
        . '</div></div></body></html>';
}

return array('entrypoint' => 'index.html', 'files' => $files);
