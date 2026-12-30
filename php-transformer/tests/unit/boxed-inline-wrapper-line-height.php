<?php
declare(strict_types=1);

/** Text or an image in an inline wrapper that becomes a box keeps the line height of the wrapper's container. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    'a lower line height'         => array( '32px', 'background:white;padding:2px;line-height:15px', '32px' ),
    'a wrapper with only a colour' => array( '32px', 'background:white;line-height:15px', null ),
    'a higher line height'        => array( '15px', 'background:white;padding:2px;line-height:32px', null ),
    'a wrapper without a box'     => array( '32px', 'line-height:15px', null ),
    'a wrapper that is a block'   => array( '32px', 'display:block;background:white;line-height:15px', null ),
);
foreach ( $cases as $name => [$container, $wrapper, $expected] ) {
    $html   = '<div style="line-height:' . $container . '"><span style="' . $wrapper . '"><div>Milk</div>Sugar</span></div>';
    $blocks = (new HtmlTransformer())->transform($html)->toArray()['blocks'];
    while ( 'core/group' === $blocks[0]['blockName'] ) {
        $blocks = $blocks[0]['innerBlocks'];
    }
    $lines = array_map(static fn (array $block): ?string => $block['attrs']['style']['typography']['lineHeight'] ?? null, $blocks);
    if ( array( null, $expected ) !== $lines ) {
        fwrite(STDERR, 'FAIL: ' . $name . ': ' . json_encode($lines) . PHP_EOL);
        exit(1);
    }
}
$image = '<div style="line-height:32px"><span style="background:white;padding:2px;line-height:15px"><img src="a.png" width="100" height="50"></span></div>';
$group = (new HtmlTransformer())->transform($image)->toArray()['blocks'][0];
if ( '32px' !== ($group['attrs']['style']['typography']['lineHeight'] ?? null) ) {
    fwrite(STDERR, 'FAIL: an image alone: ' . json_encode($group['attrs']) . PHP_EOL);
    exit(1);
}
echo "boxed inline wrapper line height passed\n";
