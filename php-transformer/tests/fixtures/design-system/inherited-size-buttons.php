<?php
// A shared button system that never states a font size: every button
// inherits the body size. Its corner, padding, weight and fill are the look.
$css = 'body{font-family:Georgia,serif;font-size:16px;color:#222}'
    . '.button{display:inline-flex;align-items:center;padding:.72rem 1.25rem;border:1px solid transparent;border-radius:.45rem;font-weight:800;line-height:1.3;text-decoration:none}'
    . '.button-primary{background:#217b30;color:#fff}.button-primary:hover{background:#165525}'
    . '.button-outline{background:transparent;color:#165525;border-color:#a8b8a5}';
$files = array();
foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $route => $title) {
    $files[$route] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body>'
        . '<nav><a href="index.html">Home</a> <a href="about.html">About</a> <a href="contact.html">Contact</a></nav>'
        . '<main><h1>' . $title . '</h1><p>Short introduction.</p>'
        . '<div class="actions"><a class="button button-primary" href="/book">Book</a> <a class="button button-outline" href="/more">Learn more</a></div>'
        . '<section><h2>Next step</h2><p>Body text.</p><a class="button button-primary" href="/contact">Get in touch</a></section></main>'
        . '</body></html>';
}
return array('entrypoint' => 'index.html', 'files' => $files);
