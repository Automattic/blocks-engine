<?php
declare(strict_types=1);

// `img{width:43%}` beside `div{width:49%}` are shares of the row. Inside Media
// & Text they become shares of a pane, so such a row keeps its own layout. A
// row that splits evenly by itself is still Media & Text.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$failures = 0;
foreach (array(
    'photo and text share the row' => array('#about div{width:49%}#about img{width:43%}', false),
    'only the photo has a share'   => array('#about img{width:43%}', false),
    'only the text has a share'    => array('#about div{width:49%}', false),
    'both grow evenly'             => array('#about div,#about img{flex:1}', true),
) as $name => [$css, $mediaText]) {
    $blocks = (string) (new HtmlTransformer())->transform('<!doctype html><html><head><style>#about{display:flex}' . $css . '</style></head><body><main><section id="about"><img src="/photo.jpg" alt="Milo"><div><h2>About Milo</h2><p>I grew up above a record store in Chicago, and I still do.</p></div></section></main></body></html>')->toArray()['serialized_blocks'];
    if (str_contains($blocks, 'wp:media-text') !== $mediaText) { ++$failures; fwrite(STDERR, "FAIL: $name: $blocks\n"); }
}
if ($failures) exit(1);
echo "Media & Text percent panes passed\n";
