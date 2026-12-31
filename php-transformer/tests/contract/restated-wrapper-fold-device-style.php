<?php
declare(strict_types=1);

/**
 * A text box folds into its heading although the phone styles the heading.
 *
 * The capture records the inline style each device gives an element, and the
 * page swaps it in. What the wrapper's rules bring to the heading must then
 * be nothing a device's style states, unless every device states it. A
 * custom property holding a relative length is no obstacle: it is resolved
 * where it is read.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwd_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-device-style: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $rule, string $style, string $phone): string {
    $device = htmlspecialchars((string) json_encode(array('mobile' => $phone)), ENT_QUOTES);
    $html = '<!doctype html><html><head><style>h2,p{margin:0}.text{' . $rule . '}</style></head><body><main data-blocks-engine-node-id="m">'
        . '<div class="text" data-blocks-engine-node-id="w"><h2 class="title" style="' . $style . '" data-blocks-engine-capture-device-inline="' . $device . '" data-blocks-engine-node-id="h">Title</h2></div>'
        . '<p data-blocks-engine-node-id="p">Text</p></main></body></html>';
    $nodes = array(
        'm' => array('box' => array(0, 0, 1000, 100)),
        'w' => array('box' => array(0, 0, 1000, 40)),
        'h' => array('box' => array(0, 0, 1000, 40)),
        'p' => array('box' => array(0, 40, 1000, 24)),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), box_tree_fixture_sidecar('index.html', $html, $nodes))))->toArray()['serialized_blocks'];
};
$folded = static fn (string $blocks): bool => 1 === preg_match('~<h2[^>]* class="(?=[^"]*\btext\b)(?=[^"]*\btitle\b)~', $blocks);

$plain = $compile('--face:normal 1.4em serif;letter-spacing:1px', 'font-size:30px', 'font-size:20px');
rwd_assert($folded($plain), 'a phone font size should not keep the box around the heading: ' . $plain);
$stated = $compile('text-align:right', 'text-align:center', 'text-align:left;font-size:20px');
rwd_assert($folded($stated), 'what every device states itself should not keep it: ' . $stated);

$cases = array(
    'the phone style no longer states what the wrapper declares' => $compile('letter-spacing:1px', 'letter-spacing:2px', 'font-size:20px'),
    'the phone font size would resolve a length the wrapper declares' => $compile('letter-spacing:.1em', 'font-size:30px', 'font-size:20px'),
);
foreach ($cases as $case => $blocks) rwd_assert(! $folded($blocks), $case . ': the box should be kept: ' . $blocks);

echo "restated-wrapper-fold-device-style: ok\n";
