<?php
declare(strict_types=1);

/**
 * core/image cannot save a calculated height, and saves `height:auto` beside a
 * width of its own. An image whose stylesheet sets `height:clamp(…)` carries
 * neither, so the author rule keeps sizing it (#5263).
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

foreach (array(
    array('height:clamp(240px,38vw,520px)', false),
    array('height:calc(100px + 10vw)', false),
    array('height:auto', true),
    array('height:300px', true),
) as [$height, $carried]) {
    $markup = (string) (new HtmlTransformer())->transform('<style>.shots{display:grid}.shots img{width:100%;' . $height . '}</style><div class="shots"><img src="a.jpg" alt="Site"></div>')->toArray()['serialized_blocks'];
    if ($carried !== (1 === preg_match('/<img[^>]*style="[^"]*width:100%;height:/', $markup))) {
        throw new RuntimeException("{$height}: the image must " . ($carried ? '' : 'not ') . "carry inline dimensions: {$markup}");
    }
}
echo "Image calculated stylesheet height passed\n";
