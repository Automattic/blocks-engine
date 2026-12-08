<?php
// Filled `<button>`s in many colours share one 12px corner. A text-like
// button keeps the user agent's chrome, and a captured native form's submit
// button publishes as its own native control; neither block states a corner.
$css = 'body{font-family:Georgia,serif;font-size:16px;color:#222}'
    . '.btn{border:0;border-radius:12px;padding:10px 18px;font-weight:800}'
    . '.gold{background:#f5b301;color:#1f2937}.green{background:#0f766e;color:#fff}.ghost{background:#e5f3f0;color:#0f766e}'
    . '.quiet{color:#0f766e}'
    . '.send{border:0;border-radius:12px;background:#0f766e;color:#fff;padding:10px 18px}';
$files = array();
foreach (array('index.html' => 'Home', 'about.html' => 'About', 'contact.html' => 'Contact') as $route => $title) {
    $files[$route] = '<!doctype html><html><head><title>' . $title . '</title><style>' . $css . '</style></head><body>'
        . '<nav><a href="index.html">Home</a> <a href="about.html">About</a> <a href="contact.html">Contact</a></nav>'
        . '<main><h1>' . $title . '</h1><p>Short introduction.</p>'
        . '<section><h2>Plans</h2><button class="btn gold" type="button">Start</button> <button class="btn green" type="button">Compare</button> <button class="btn ghost" type="button">Details</button></section>'
        . '<section><h2>More</h2><p>Body text.</p><button class="quiet" type="button">Show all</button></section>'
        . '<form id="join-' . $title . '"><label for="email-' . $title . '">Email</label> <input id="email-' . $title . '" type="email" name="email" data-blocks-engine-capture-native-control-state="{&quot;version&quot;:1,&quot;kind&quot;:&quot;input&quot;,&quot;rendered&quot;:true,&quot;type&quot;:&quot;email&quot;,&quot;value&quot;:&quot;&quot;,&quot;defaultValue&quot;:&quot;&quot;,&quot;checked&quot;:false,&quot;defaultChecked&quot;:false,&quot;indeterminate&quot;:false}"> <button class="send" type="submit">Subscribe</button></form></main>'
        . '</body></html>';
}
return array('entrypoint' => 'index.html', 'files' => $files);
