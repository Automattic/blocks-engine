<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

// The header's own menu is empty, so the footer's one-link menu is the only
// one left in the page wrapper. The header toggle must not turn it into a
// closed drawer. A toggle inside the footer still opens the footer's menu.
$toggle = '<div role="button" aria-label="Menu" aria-expanded="false"></div>';
$footerNav = '<nav><div><a href="#top">Back to Top</a></div></nav>';
$cases = array(
    'header toggle' => array('<div id="top"><header>' . $toggle . '<div><nav></nav></div></header><footer>' . $footerNav . '</footer></div>', 'never'),
    'footer toggle' => array('<div id="top"><footer><div>' . $toggle . $footerNav . '</div></footer></div>', 'mobile'),
);
foreach ($cases as $name => [$html, $overlay]) {
    $markup = (string) (new HtmlTransformer())->transform($html, array())->toArray()['serialized_blocks'];
    if (!str_contains($markup, 'Back to Top') || !str_contains($markup, '"overlayMenu":"' . $overlay . '"')) {
        throw new RuntimeException("{$name}: the footer menu should have overlayMenu {$overlay}: {$markup}");
    }
}

fwrite(STDOUT, "A header toggle does not adopt the footer's menu.\n");
