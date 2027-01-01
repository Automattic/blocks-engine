<?php
declare(strict_types=1);

/**
 * A picture that fills a frame shown on some devices only takes the frame's
 * place: its size, where it is moved to, and the devices it is shown on. The
 * frame's rules name it by the start of its id. A frame that leaves the
 * picture's size to the picture on one device keeps its box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$compile = static function (string $css, bool $larger = false): string {
    $image = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22134%22 height=%22134%22/%3E';
    $html = '<html data-blocks-engine-capture-device-document="desktop"><head><link rel="stylesheet" href="s.css"><script data-blocks-engine-capture-device-selection=""></script></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="cells" data-blocks-engine-node-id="h"><div class="frame" id="photo-1" data-blocks-engine-capture-device-hide="mobile" data-blocks-engine-node-id="w"><img class="photo" id="img-1" alt="Photo" src="' . $image . '" width="134" height="134" data-blocks-engine-node-id="i"></div><p data-blocks-engine-node-id="p">Text</p></div></main><footer><p>Foot</p></footer></body></html>';
    $box = array('box' => array(20, 100, 134, 134));
    $size = array('width' => '134px', 'height' => '134px', 'display' => 'block');
    if ($larger) $box['viewports'] = array('mobile' => array('box' => array(20, 100, 280, 256), 'styles' => array('width' => '280px', 'height' => '256px')));
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.photo{display:block;width:100%;height:100%;object-fit:cover;-webkit-mask-size:100% 100%}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array('m' => array(), 'h' => array(), 'p' => array(), 'w' => $box + array('styles' => array('position' => 'relative', 'left' => '6px', 'right' => '-6px') + $size), 'i' => $box + array('styles' => $size))),
    )))->toArray();
    return (string) $result['serialized_blocks'];
};
$folds = static fn (string $markup): bool => 1 === preg_match('/<figure [^>]*class="(?=[^"]*\bframe\b)(?=[^"]*\bphoto\b)[^"]*"/', $markup) && ! str_contains($markup, 'wp-block-group frame');

$failures = array();
$frame = '[id^="photo-"]{position:relative;left:6px;width:134px;height:134px}';
$markup = $compile($frame);
if (! $folds($markup)) $failures[] = 'a frame its picture fills stays around it';
if (1 !== preg_match('/<!-- wp:image \{[^\n]*?(?:blocks-engine-device-hide-mobile|"blockVisibility":\{"viewport":\{"mobile":false\}\})/', $markup)) $failures[] = 'the picture is shown on the device its frame was hidden on';
if (1 !== preg_match('/<figure [^>]*id="photo-1"/', $markup)) $failures[] = 'the picture lost the id the rules of its frame read';
if ($folds($compile('[id^="photo-"]{position:relative;left:6px}@media(min-width:600px){[id^="photo-"]{width:134px;height:134px}}'))) $failures[] = 'a picture lost the frame that does not size it on phones';
if (str_contains($markup, 'blocks-engine-synthetic-image-figure-fill')) $failures[] = 'a picture with a size of its own still counts as filling its parent';
$own = $compile($frame . '@media(max-width:600px){[id^="photo-"]{width:280px;height:256px}}', true);
if (! str_contains($own, '"height":"100%"') || $folds($own)) $failures[] = 'a picture block that states its full size itself lost the frame that has the size';

if (array() !== $failures) {
    fwrite(STDERR, "restated-picture-frame-device:\n- " . implode("\n- ", $failures) . "\n" . $markup . "\n");
    exit(1);
}
echo "restated-picture-frame-device: ok\n";
