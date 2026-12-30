<?php
declare(strict_types=1);

// Call-to-action links share one base class that never states a corner, so
// they render square. Two of them sit in a band that swaps their paint, and
// two rounded `<button>` controls are the minority. `$link` is the base
// class's own rule, so a control case can change what the links paint.
return static function (string $link): array {
    $css = 'body{margin:0;font-family:Arial,sans-serif;font-size:16px;color:#1c2733;background:#fff}'
        . '.action{display:inline-block;text-decoration:none;' . $link . '}'
        . '.band{background:#16324f}.band .action{background:#f3ede2;color:#16324f}'
        . '.tool{border:1px solid #888;border-radius:4px;background:#16324f;color:#f3ede2;padding:4px 10px;font:inherit}';
    return array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><head><title>Home</title><style>' . $css . '</style></head><body>'
        . '<main><h1>Home</h1><p>Short introduction to the page.</p>'
        . '<section class="band"><h2>Apply</h2><p>Body text.</p><a class="action" href="/apply">Apply now</a></section>'
        . '<section class="band"><h2>Letters</h2><p>Body text.</p><a class="action" href="/letters">Subscribe</a></section>'
        . '<section><h2>Talk</h2><p>Body text.</p><a class="action" href="/talk">Watch the talk</a></section>'
        . '<section><h2>Tools</h2><p>Body text.</p><button class="tool" type="button">Zoom</button> <button class="tool" type="button">Reset</button></section>'
        . '</main></body></html>'));
};
