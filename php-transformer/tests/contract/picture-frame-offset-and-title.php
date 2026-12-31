<?php
declare(strict_types=1);

/**
 * The frame around a picture leaves its title and its offset to what is in it.
 *
 * A builder places a picture as `<div class="frame" title="Boat"><div
 * class="clip"><img></div></div>`, where the frame is shifted by a relative
 * offset. The title goes to the picture, which saves one, and the offset to
 * the clip, which is the same box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function pfo_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "picture-frame-offset-and-title: {$message}\n");
        exit(1);
    }
}

/**
 * @param array<string, mixed> $options
 */
$compile = static function (string $css = '', array $options = array()): string {
    $options += array('frame' => 'title="Boat"', 'image' => 'alt="A boat" style="width:300px;height:200px;object-position:50% 50%"', 'box' => array(60, 0, 300, 200), 'clip' => array(), 'extra' => '');
    $html = '<!doctype html><html><head><style>.frame{position:relative;left:60px}.clip{overflow:hidden}' . $css . '</style></head><body><main data-blocks-engine-node-id="m">'
        . '<div class="frame" ' . $options['frame'] . ' data-blocks-engine-node-id="f"><div class="clip" data-blocks-engine-node-id="c"><img src="boat.jpg" ' . $options['image'] . ' data-blocks-engine-node-id="i">'
        . $options['extra'] . '</div></div>'
        . '<p data-blocks-engine-node-id="p">Text</p></main></body></html>';
    $offset = array('position' => 'relative', 'left' => '60px', 'right' => '-60px');
    $nodes = array(
        'm' => array('box' => array(0, 0, 1000, 300)),
        'f' => array('box' => array(60, 0, 300, 200), 'styles' => $offset),
        'c' => array('box' => array(60, 0, 300, 200), 'styles' => array('overflow-x' => 'hidden', 'overflow-y' => 'hidden') + $options['clip']),
        'i' => array('box' => $options['box']),
        's' => array('box' => array(10, 900, 150, 100)),
        'b' => array('box' => array(70, 10, 20, 20), 'styles' => array('position' => 'absolute')),
        'p' => array('box' => array(0, 200, 1000, 24)),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => array(array('path' => 'index.html', 'kind' => 'html', 'content' => $html), box_tree_fixture_sidecar('index.html', $html, $nodes))))->toArray()['serialized_blocks'];
};
$folded = static fn (string $blocks): bool => 1 === preg_match('~class="(?=[^"]*\bframe\b)(?=[^"]*\bclip\b)~', $blocks);
$titles = static fn (string $blocks): int => (int) preg_match_all('~<img[^>]* title="Boat"~', $blocks);

$copy = $compile('', array('extra' => '<img src="boat-small.jpg" alt="A boat" data-blocks-engine-capture-device-only="mobile" data-blocks-engine-node-id="s">'));
pfo_assert(2 === $titles($copy), 'the picture and its copy for phones should take the title of their frame: ' . $copy);
$blocks = $compile();
pfo_assert($folded($blocks), 'a shifted frame should fold into its clip: ' . $blocks);
pfo_assert($folded($compile('.clip{position:relative}', array('clip' => array('position' => 'relative')))), 'a clip that is itself relative takes the offset too');
$bordered = $compile('.clip{border:2px solid #000}', array('box' => array(62, 2, 296, 196), 'clip' => array('border-top' => '2px solid rgb(0, 0, 0)', 'border-right' => '2px solid rgb(0, 0, 0)', 'border-bottom' => '2px solid rgb(0, 0, 0)', 'border-left' => '2px solid rgb(0, 0, 0)')));
pfo_assert(1 === $titles($bordered) && $folded($bordered), 'a thin border around the picture changes neither: ' . $bordered);

foreach (array(
    'a picture smaller than its frame' => $compile('', array('box' => array(60, 0, 150, 100))),
    'a picture without an alt' => $compile('', array('image' => 'alt=""')),
    'a picture with a title of its own' => $compile('', array('image' => 'alt="A boat" title="Ship"')),
    'text in the frame' => $compile('', array('extra' => '<span>Sold</span>')),
    'a named frame' => $compile('', array('frame' => 'title="Boat" role="group"')),
    'a rule that reads titles' => $compile('[title]{cursor:help}'),
) as $case => $kept) pfo_assert(0 === $titles($kept), $case . ': the title should stay: ' . $kept);

// The badge is placed against the frame: its corner is not the bordered clip's.
$placed = $compile('.clip{border:2px solid #000}.badge{position:absolute;left:10px;top:10px}', array('frame' => '', 'extra' => '<b class="badge" data-blocks-engine-node-id="b">New</b>', 'clip' => array('border-left' => '2px solid rgb(0, 0, 0)')));
pfo_assert(! $folded($placed), 'a frame something is placed against should stay: ' . $placed);
$wide = $compile('.clip{border:2px solid #000}@media(min-width:2000px){.badge{position:absolute}}', array('frame' => '', 'extra' => '<b class="badge">New</b>', 'clip' => array('border-left' => '2px solid rgb(0, 0, 0)')));
pfo_assert(! $folded($wide), 'a rule that places something against the frame at another width should keep it: ' . $wide);

echo "picture-frame-offset-and-title: ok\n";
