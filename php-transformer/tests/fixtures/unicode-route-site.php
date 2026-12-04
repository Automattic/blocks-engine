<?php

declare(strict_types=1);

$routes = array('index.html' => 'Home', 'الصور/index.html' => 'الصور', '%E5%85%B3%E4%BA%8E/index.html' => '关于', 'our_team/index.html' => 'Our Team');
$nav = '<a href="/">Home</a><a href="/الصور/">الصور</a><a href="/%E5%85%B3%E4%BA%8E/">关于</a><a href="/our_team/">Our Team</a>';
$archives = array('collections/all/%D9%85%DA%A9%DA%BE%D9%86/index.html' => 'مکھن', 'collections/all/%E8%8C%B6/index.html' => '茶');
$files = array();
foreach ($routes + $archives as $source => $title) {
    $html = '<!doctype html><html><head><title>' . $title . '</title><style>.site{max-width:960px}.site-footer{padding:24px}</style></head><body>'
        . '<div class="site"><div class="site-inner">'
        . '<header class="site-header"><nav aria-label="Main menu">' . $nav . '</nav></header>'
        . '<main><h1>' . $title . '</h1><p>' . $title . ' route content.</p></main>'
        . '<footer class="site-footer"><p>' . $title . ' footer note, unique to this route.</p></footer>'
        . '</div></div></body></html>';
    $file = array('path' => $source, 'content' => $html);
    if (isset($archives[$source])) $file['metadata'] = array('declared_content' => array('term_archive' => array('name' => $title)));
    $files[] = $file;
}

$files[] = array(
    'path' => 'journal/first.html',
    'content' => '<!doctype html><html><head><title>First post</title></head><body><main><h1>First post</h1><p>Notes from the journal.</p></main></body></html>',
    'metadata' => array('post_type' => 'post', 'declared_content' => array('terms' => array('写真', "Editor's_Notes"))),
);

return array('entrypoint' => 'index.html', 'files' => $files);
