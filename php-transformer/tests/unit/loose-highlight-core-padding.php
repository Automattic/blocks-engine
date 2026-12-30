<?php
declare(strict_types=1);

/** Highlighted text beside a block becomes a paragraph. An inline highlight stays on the text; one that moves to the paragraph must not get core's background padding. */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$cases = array(
    'background-color:black' => null,
    'background-color:transparent' => array('top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0'),
    'background-color:transparent;padding:2px 4px' => array('top' => '2px', 'right' => '4px', 'bottom' => '2px', 'left' => '4px'),
    'color:red' => null,
);
foreach ($cases as $style => $expected) {
    $result = (new HtmlTransformer())->transform('<div><span style="' . $style . '">Bake 30 min<br></span><div>Serve</div></div>')->toArray();
    $padding = $result['blocks'][0]['innerBlocks'][0]['attrs']['style']['spacing']['padding'] ?? null;
    $onBlock = isset($result['blocks'][0]['innerBlocks'][0]['attrs']['style']['color']['background']);
    if ($expected != $padding || $onBlock !== (null !== $expected)) {
        fwrite(STDERR, 'FAIL: ' . $style . ': ' . $result['serialized_blocks'] . PHP_EOL);
        exit(1);
    }
}
echo "loose highlight core padding passed\n";
