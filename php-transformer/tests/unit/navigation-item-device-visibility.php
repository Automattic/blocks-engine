<?php
declare(strict_types=1);

/**
 * A menu item captured on one device only stays off the menu on the others.
 * The item is built from its link, so the marker on its own list item has to
 * reach the block for the menu not to show both devices' copies.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$html = <<<'HTML'
<!doctype html><html><head><meta charset="utf-8"><title>Menu</title><style data-blocks-engine-capture-device-visibility="">
html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-only]:not([data-blocks-engine-capture-device-only="desktop"]){display:none!important}
html[data-blocks-engine-capture-selected-document="tablet"] [data-blocks-engine-capture-device-hide~="tablet"]{display:none!important}
</style></head><body><header><nav><ul>
<li><a href="/"><span>Home</span></a></li>
<li data-blocks-engine-capture-device-only="tablet"><a href="/index.html"><span>Vlog</span></a></li>
<li data-blocks-engine-capture-device-hide="tablet"><a href="/#vlog"><span>Vlog</span></a></li>
<li><a href="/story/"><span>Story</span></a></li>
</ul></nav></header><main><h1 id="vlog">Hello</h1><p>Text</p></main></body></html>
HTML;

$result = ( new HtmlTransformer() )->transform($html, array())->toArray();
preg_match_all('/<!-- wp:navigation-link (\{.*?\})\s*\/-->/s', $result['serialized_blocks'] ?? '', $links);
$devices = array();
foreach ($links[1] as $json) {
    $className = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['className'] ?? '';
    $devices[] = 1 === preg_match('/blocks-engine-device-[a-z]+-[a-z]+/', $className, $device) ? $device[0] : '';
}
$expected = array('', 'blocks-engine-device-only-tablet', 'blocks-engine-device-hide-tablet', '');
if ($devices !== $expected) {
    throw new RuntimeException('Expected ' . json_encode($expected) . ', got ' . json_encode($devices));
}
$css = implode("\n", array_column($result['assets'] ?? array(), 'content'));
if (!str_contains($css, 'html:not([data-blocks-engine-capture-selected-document]) .blocks-engine-device-only-tablet')) {
    throw new RuntimeException('Expected the tablet copy of the item to be hidden at rest: ' . $css);
}
echo "navigation-item-device-visibility: OK\n";
