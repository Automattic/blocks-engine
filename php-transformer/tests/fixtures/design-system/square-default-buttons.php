<?php
// Styled `<button>` controls that never state a corner render square, the
// default their core/button must restate against core's pill. They are most
// of every route's buttons; one rounded chip per route is the minority look.
$css = 'body{font-family:Georgia,serif;font-size:16px;color:#222}'
    . '.action{border:0;background:#c25e00;color:#fff;padding:8px 16px;font:inherit}'
    . '.more{border:0;background:none;padding:0;color:#222;text-decoration:underline;font:inherit}'
    . '.chip{display:inline-block;border-radius:24px;background:#fff;color:#1b4fd8;padding:0 24px;text-decoration:none}';
$files = array();
foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $route => $title) {
    $files[$route] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body>'
        . '<nav><a href="index.html">Home</a> <a href="about.html">About</a> <a href="contact.html">Contact</a></nav>'
        . '<main><h1>' . $title . '</h1><p>Short introduction.</p>'
        . '<div class="cta"><a class="chip" href="/offers">Offers</a></div>'
        . '<section><h2>Order</h2><p>Body text.</p><button class="action" type="button">Add to basket</button> <button class="action" type="button">Buy now</button></section>'
        . '<section><h2>Story</h2><p>Body text.</p><button class="more" type="button">Read more</button></section></main>'
        . '</body></html>';
}
return array('entrypoint' => 'index.html', 'files' => $files);
