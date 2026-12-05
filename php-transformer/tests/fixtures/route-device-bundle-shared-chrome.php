<?php
declare(strict_types=1);

// One site whose routes share a header and footer. Plain routes keep one copy
// of each; the home page and three item routes keep one copy per captured
// device document. Each item route loads its own page CSS, so the shared
// footer is compiled under a different author stylesheet on every route. The
// home page header adds a welcome line: a genuinely different header.
$css = 'body{margin:0}.site-header,.site-footer{padding:20px;background:#333;color:#fff}#SITE_FOOTER{border-top:1px solid #555}.accent{color:#c00}.site-header .tagline{font-style:italic}';
$header = static fn(string $suffix, string $extra): string => '<header id="SITE_HEADER' . $suffix . '" class="site-header"><p>Example <span class="tagline">Studio</span></p>' . $extra . '<nav><a href="/">Home</a> <a href="/cafe/">Cafe</a> <a href="/menu/">Menu</a></nav></header>';
$footer = static fn(string $suffix): string => '<footer id="SITE_FOOTER' . $suffix . '" class="site-footer"><p>© 2026 <span class="accent">Example Studio</span></p><p><a href="/cafe/">Cafe</a> <a href="/menu/">Menu</a></p></footer>';
$plain = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Example Studio</title><style>' . $css . '</style></head><body>' . $header('', '') . '<main id="PAGES"><h1>Page</h1><p>Body text.</p></main>' . $footer('') . '</body></html>';
$devices = static function (string $pageCss, string $title, string $extra) use ($css, $header, $footer): string {
    $main = static fn(string $suffix): string => '<main id="PAGES' . $suffix . '"><h1 class="page-title">' . $title . '</h1><p>Details about ' . $title . '.</p></main>';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Example Studio</title><style>' . $css . $pageCss . '</style></head><body class="site">'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $header('', $extra) . $main('') . $footer('') . '</div>'
        . '<div class="device-mobile-optimized data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $header('--data-blocks-engine-capture-mobile', $extra) . $main('--data-blocks-engine-capture-mobile') . $footer('--data-blocks-engine-capture-mobile') . '</div>'
        . '</body></html>';
};

return array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => $devices('.page-title{color:#0a0a0a}', 'Welcome', '<p class="welcome">Welcome in</p>'),
        'about/index.html' => $plain,
        'cafe/index.html' => $plain,
        'menu/index.html' => $plain,
        'contact/index.html' => $plain,
        'team/index.html' => $plain,
        'shop/one/index.html' => $devices('.page-title{color:#111}', 'Item one', ''),
        'shop/two/index.html' => $devices('.page-title{color:#222}', 'Item two', ''),
        'shop/three/index.html' => $devices('.page-title{color:#333}', 'Item three', ''),
    ),
);
