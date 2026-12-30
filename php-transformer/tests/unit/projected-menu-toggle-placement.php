<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// The phone menu lives in a side drawer; its toggle is placed at the header's
// right edge. The menu takes the toggle's slot, so Core's open button keeps
// that placement instead of starting a row of its own.
$html = '<style>header{position:absolute;top:0;left:0;right:0}#side nav{background:#1f1f1f;color:#fff}#side{position:fixed;top:0;right:0;display:none;width:260px}#links{display:block}.toggle{display:none;width:22px;height:22px}.toggle div{position:absolute;top:0;width:22px;height:2px;background-color:#000}.toggle div+div{top:7px}.toggle div+div+div{top:14px}'
    . '@media (max-width:640px){#links{display:none}.toggle{display:block;position:absolute;top:12px;right:20px}}</style>'
    . '<header><strong>Site</strong><div class="toggle" role="button" aria-label="Menu" aria-expanded="false"><div></div><div></div><div></div></div>'
    . '<div id="side"><nav><div><a href="/">Home</a></div><div><a href="/news/">News</a></div></nav></div>'
    . '<div id="links"><nav><div><a href="#">Sign in</a></div><div><a href="/">Home</a></div><div><a href="/news/">News</a></div></nav></div></header>';
$css = implode("\n", array_column((new HtmlTransformer())->transform($html, array())->toArray()['assets'], 'content'));
if (1 !== preg_match('/__responsive-container-open\{[^}]*position:absolute!important[^}]*right:20px!important/', $css)) {
    fwrite(STDERR, "FAIL: the menu button keeps its toggle's place in the header\n");
    exit(1);
}
if (preg_match('/native-navigation-toggle-[0-9a-f]+\{position:relative!important\}/', $css)) {
    fwrite(STDERR, "FAIL: the menu does not become the box its button is placed in\n");
    exit(1);
}
echo "The menu button keeps its toggle's place in the header.\n";
