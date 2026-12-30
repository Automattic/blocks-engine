<?php
declare(strict_types=1);

// One site whose routes share a header. Plain routes keep one copy of it; the
// news, events and offers routes keep one copy per captured device document
// and each loads its own page stylesheet. A rule on the menu entries' state
// attribute reaches every menu label, so each label carries a semantic marker
// seeded by the route that compiled it, though no published rule names it.
// The offers stylesheet also colours the menu labels: a genuinely different
// header.
$item = static fn(string $href, string $label): string => '<li class="menu-entry" data-current="false"><div class="entry-box"><a href="' . $href . '" class="menu-link"><div class="nav-item"><span class="nav-label">' . $label . '</span></div></a></div></li>';
$header = static fn(string $suffix): string => '<header id="SITE_HEADER' . $suffix . '" class="site-header"><p>Example Studio</p><nav><ul class="menu">' . $item('/', 'Home') . $item('/cafe/', 'Cafe') . $item('/about/', 'About') . '</ul></nav></header>';
$footer = static fn(string $suffix): string => '<footer id="SITE_FOOTER' . $suffix . '" class="site-footer"><p>© 2026 Example Studio</p></footer>';
$head = static fn(string $pageCss): string => '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Example Studio</title><link rel="stylesheet" href="/assets/site.css">' . ('' === $pageCss ? '' : '<link rel="stylesheet" href="' . $pageCss . '">') . '</head>';
$plain = $head('') . '<body>' . $header('') . '<main id="PAGES"><h1>Page</h1><p>Body text.</p></main>' . $footer('') . '</body></html>';
$devices = static function (string $pageCss, string $title) use ($head, $header, $footer): string {
    $main = static fn(string $suffix): string => '<main id="PAGES' . $suffix . '"><h1 class="page-title">' . $title . '</h1><p>Details about ' . $title . '.</p></main>';
    return $head($pageCss) . '<body>'
        . '<div class="data-blocks-engine-capture-desktop-document" data-blocks-engine-capture-device-document="desktop" data-blocks-engine-capture-document-scope="">' . $header('') . $main('') . $footer('') . '</div>'
        . '<div class="data-blocks-engine-capture-mobile-document" data-blocks-engine-capture-device-document="mobile" data-blocks-engine-capture-document-scope="">' . $header('--data-blocks-engine-capture-mobile') . $main('--data-blocks-engine-capture-mobile') . $footer('--data-blocks-engine-capture-mobile') . '</div>'
        . '</body></html>';
};

return array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => $plain,
        'about/index.html' => $plain,
        'cafe/index.html' => $plain,
        'news/index.html' => $devices('/assets/news.css', 'News'),
        'events/index.html' => $devices('/assets/events.css', 'Events'),
        'offers/index.html' => $devices('/assets/offers.css', 'Offers'),
        'assets/site.css' => 'body{margin:0}.site-header,.site-footer{padding:20px;background:#333;color:#fff}.menu-entry[data-current="true"] .nav-label{font-weight:700}.nav-item{display:flex}.nav-label{letter-spacing:1px}',
        'assets/news.css' => '.page-title{color:#111}',
        'assets/events.css' => '.page-title{color:#222}',
        'assets/offers.css' => '.page-title{color:#333}.nav-label{color:#c00}',
    ),
);
