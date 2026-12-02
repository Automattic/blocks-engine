<?php
declare(strict_types=1);

// A canvas site builder: each page is one fixed-size canvas whose elements
// are absolutely positioned siblings. The navigation, wordmark and tagline
// open every canvas, a footer band follows it, and nothing is a landmark.
$page = static function (string $title, string $body, int $height = 700): string {
    $chrome = '<div id="el-nav" class="el nav" style="top:20px;left:520px;width:420px;height:30px"><ul><li><a href="index.html">Home</a></li><li><a href="awards.html">Awards</a></li><li><a href="contact.html">Contact</a></li></ul></div>'
        . '<div id="el-brand" class="el text" style="top:20px;left:20px;width:300px;height:40px"><p>Example Org</p></div>'
        . '<div id="el-tagline" class="el text" style="top:64px;left:20px;width:300px;height:20px"><p>Community programs since 1990</p></div>';
    return '<!doctype html><html><head><title>' . $title . '</title><style>body{margin:0}.canvas{background:#f6f3ea}.page,.page-inner{position:relative;width:960px;margin:0 auto}.el{position:absolute}.nav ul{display:flex;gap:16px;list-style:none;margin:0;padding:0}.foot{position:relative;width:960px;height:80px;margin:0 auto;background:#222;color:#eee}</style></head>'
        . '<body><div class="canvas"><div class="page-wrap"><div id="canvas-page" class="page" style="height:' . $height . 'px"><div id="canvas-inner" class="page-inner" style="height:' . $height . 'px">' . $chrome . $body . '</div></div>'
        . '<div id="canvas-footer" class="foot"><div class="el text" style="top:30px;left:20px;width:400px;height:20px"><p>© 2026 Example Org. All rights reserved.</p></div></div></div></div></body></html>';
};
$text = static fn(string $id, int $top, string $html): string => '<div id="' . $id . '" class="el text" style="top:' . $top . 'px;left:20px;width:600px;height:60px">' . $html . '</div>';
return array(
    'index.html' => $page('Home', $text('el-home-title', 140, '<h1>Welcome to our programs</h1>') . $text('el-home-copy', 220, '<p>We run reading groups and weekend workshops.</p>') . '<div id="el-button" class="el button" style="top:320px;left:20px;width:160px;height:40px"><a href="contact.html">Get in touch</a></div>'),
    'awards.html' => $page('Awards', $text('el-awards-copy', 140, '<p>Regional volunteer award, 2019.</p>'), 520),
    'contact.html' => $page('Contact', $text('el-contact-copy', 140, '<p>Write to us at the office.</p>'), 610),
);
