<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// A phone copy of a menu can leave out one item's link and keep its empty
// box. The box shows nothing, so the menu still becomes a navigation and its
// toggle has a menu to open. A box the styles draw is
// content and keeps the source structure.
$convert = static fn (string $item, string $css = ''): string => (string) (new HtmlTransformer())->transform(
    '<style>.toggle{display:none;width:22px;height:22px}.toggle div{height:2px;background:#000}@media (max-width:640px){.toggle{display:block}#links{display:none}}' . $css . '</style>'
    . '<header><strong>Site</strong><div class="toggle" role="button" aria-label="Menu" aria-expanded="false"><div></div><div></div></div>'
    . '<div id="links"><nav>' . $item . '<div class="item"><a href="/">Home</a></div><div class="item"><a href="/news/">News</a></div></nav></div></header>',
    array()
)->toArray()['serialized_blocks'];

$cases = array(
    'an empty item' => array(true, $convert('<div class="account"></div>')),
    'a drawn divider' => array(false, $convert('<div class="account"></div>', '.account{width:1px;height:20px;background:#000}')),
);
$failures = array();
foreach ($cases as $label => [$expected, $markup]) {
    if ($expected !== str_contains($markup, '"overlayMenu":"mobile"')) {
        $failures[] = 'A menu with ' . $label . ($expected ? ' becomes a navigation with a phone menu button' : ' keeps that box') . ': ' . $markup;
    }
}
if (array() !== $failures) {
    fwrite(STDERR, 'FAIL: ' . implode(PHP_EOL . 'FAIL: ', $failures) . PHP_EOL);
    exit(1);
}
echo "Empty menu items do not block the navigation.\n";
