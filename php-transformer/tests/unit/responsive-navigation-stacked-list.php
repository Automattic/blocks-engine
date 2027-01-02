<?php
/**
 * A sidebar menu that stacks its list items and collapses into a phone menu
 * keeps its stack where it still renders inline: core/navigation's default
 * flex row would put the items side by side.
 */
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$source = file_get_contents(dirname(__DIR__) . '/fixtures/responsive-navigation-stacked-list.html');
$markup = (new HtmlTransformer())->transform($source)->toArray()['serialized_blocks'];

preg_match_all('/<!-- wp:navigation (\{.*?\}) (?:\/)?-->/', $markup, $matches);
$responsive = array();
foreach ($matches[1] as $json) {
    $attrs = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if ('mobile' === ($attrs['overlayMenu'] ?? '')) {
        $responsive[] = $attrs;
    }
}
if (array() === $responsive) {
    throw new RuntimeException('The collapsing sidebar menu must lower to a responsive core/navigation');
}
foreach ($responsive as $attrs) {
    // Above the collapse breakpoint Core's responsive container is a flex
    // row whatever the root layout, so only the vertical orientation stacks.
    $layout = $attrs['layout'] ?? null;
    if ('vertical' !== ($layout['orientation'] ?? '')) {
        throw new RuntimeException('Responsive navigation lost the source stack: ' . json_encode($layout));
    }
}
echo "Responsive sidebar navigation keeps its stacked list\n";
