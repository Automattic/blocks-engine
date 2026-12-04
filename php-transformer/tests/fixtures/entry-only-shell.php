<?php
declare(strict_types=1);

return array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Home</title><style>body{margin:0;font-family:sans-serif}header{background:#123;color:#fff;padding:16px}header a{color:#fff;margin-right:12px}main{padding:32px;max-width:720px;margin:0 auto}footer{background:#eee;padding:16px;text-align:center}</style></head><body>
<header class="site-header"><nav><a href="index.html">Brand</a><a href="#work">Work</a><a href="about.html">About</a></nav></header>
<main><h1>Welcome home</h1><p id="work">Home body copy for the reduced case.</p></main>
<footer class="site-footer"><p>Footer copy for the reduced case.</p></footer>
</body></html>
HTML,
    'about.html' => <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>About</title><style>body{margin:0;font-family:sans-serif}main{padding:32px;max-width:720px;margin:0 auto}</style></head><body>
<main><h1>About</h1><p>Bare about page without any site chrome.</p></main>
</body></html>
HTML,
));
