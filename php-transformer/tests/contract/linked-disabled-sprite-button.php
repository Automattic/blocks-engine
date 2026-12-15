<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$html = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Title</title><style>
.top .inner{display:flex;align-items:center;gap:12px}
.icon-button{display:inline-flex;align-items:center;padding:8px;border:0;background:#fff}
.icon-button .icon{width:24px;height:24px;fill:#234567}
</style></head><body>
<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" style="display:none">
  <symbol id="ic_back" viewBox="0 0 24 24"><path d="M12 4L4 12l8 8 2-2-6-6 6-6z"/></symbol>
</svg>
<header class="top"><div class="inner">
  <a class="return_link" href="/"><button class="icon-button back-button"
     data-blocks-engine-capture-unsupported="collection" aria-disabled="true" disabled="">
    <svg class="icon"><use xlink:href="#ic_back"/></svg>
  </button></a>
  <h1>Title</h1>
</div></header>
</body></html>
HTML;

$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = $result['serialized_blocks'];
if ( str_contains($markup, '<!-- wp:html') ) {
    throw new RuntimeException('The disabled sprite button must emit zero core/html blocks.');
}
if ( 1 !== preg_match('~<!-- wp:button\b[^>]*-->\s*<div\b[^>]*>\s*<a\b[^>]*href="/"[^>]*>\s*<img\b[^>]*src="([^"]+)"[^>]*>\s*</a>~', $markup, $image) ) {
    throw new RuntimeException('The native core/button must keep the destination and render the icon with no nested interactive button: ' . $markup);
}

$payload = '';
foreach ( $result['assets'] as $asset ) {
    if ( 'svg' === ($asset['kind'] ?? '') && $image[1] === $asset['path'] ) {
        $payload = $asset['content'];
        break;
    }
}
if ( 1 !== preg_match('/<symbol\b[^>]*id="([^"]+)"[^>]*viewBox="0 0 24 24"/', $payload, $symbol)
    || ! str_contains($payload, 'href="#' . $symbol[1] . '"')
    || ! str_contains($payload, 'M12 4L4 12l8 8 2-2-6-6 6-6z')
    || ! str_contains($payload, 'fill:#234567')
    || ! str_contains($payload, 'width:24px')
    || ! str_contains($payload, 'height:24px') ) {
    throw new RuntimeException('The linked icon must use a resolved sprite symbol with the back-arrow path and its authored paint: ' . $payload);
}

echo "Linked disabled sprite button contract passed.\n";
