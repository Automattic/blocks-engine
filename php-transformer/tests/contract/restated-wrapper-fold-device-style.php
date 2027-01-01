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

$compile = static function (string $rule, string $style, string $phone, string $box = '', array $used = array()): string {
    $device = htmlspecialchars((string) json_encode(array('mobile' => $phone)), ENT_QUOTES);
    $html = '<!doctype html><html><head><style>h2,p{margin:0}.text{' . $rule . '}</style></head><body><main data-blocks-engine-node-id="m">'
        . '<div class="text"' . ('' === $box ? '' : ' style="' . $box . '"') . ' data-blocks-engine-node-id="w"><h2 class="title" style="' . $style . '" data-blocks-engine-capture-device-inline="' . $device . '" data-blocks-engine-node-id="h">Title</h2></div>'
        . '<p data-blocks-engine-node-id="p">Text</p></main></body></html>';
    $nodes = array(
        'm' => array('box' => array(0, 0, 1000, 100)),
        'w' => array('box' => array(0, 0, 1000, 40), 'styles' => $used),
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

// The heading's phone style replaces the one the box's is now part of, so it states the box's too.
$grey = array('background-color' => 'rgb(238, 238, 238)');
$painted = $compile('', 'font-weight:700', 'font-size:20px', 'background-color:rgb(238,238,238)', $grey);
rwd_assert($folded($painted), 'an inline background should not keep the box: ' . $painted);
rwd_assert(1 === preg_match('~device-inline":"[^}]*font-size:20px;background-color:rgb\(238, ?238, ?238\)~', $painted), 'the phone keeps the background of the box: ' . $painted);

$cases = array(
    'the phone has a background of its own' => $compile('', 'font-weight:700', 'background:none', 'background-color:rgb(238,238,238)', $grey),
    'the phone font size would resolve a length of the inline style' => $compile('', 'font-weight:700', 'font-size:20px', 'text-indent:1em', array('text-indent' => '16px')),
    'the phone style no longer states what the wrapper declares' => $compile('letter-spacing:1px', 'letter-spacing:2px', 'font-size:20px'),
    'the phone font size would resolve a length the wrapper declares' => $compile('letter-spacing:.1em', 'font-size:30px', 'font-size:20px'),
);
foreach ($cases as $case => $blocks) rwd_assert(! $folded($blocks), $case . ': the box should be kept: ' . $blocks);

echo "restated-wrapper-fold-device-style: ok\n";
