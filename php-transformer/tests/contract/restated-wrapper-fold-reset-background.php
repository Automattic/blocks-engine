<?php
declare(strict_types=1);

/**
 * A heading takes the padding of the box around it when a reset gives it none
 * and no background, also as a minifier writes that (`background:0 0`). A background
 * it does have, at any width, would grow into the padding and keeps the box.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$folds = static function (string $css): bool {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="band" data-blocks-engine-node-id="w"><h1 class="title" data-blocks-engine-node-id="c">Pick a plan</h1></div>'
        . '<p>Outro</p></main></body></html>';
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.band{padding:40px 16px 45px}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(8, 80, 1424, 400)),
            'w' => array('box' => array(8, 120, 1424, 125), 'styles' => array('padding-top' => '40px', 'padding-right' => '16px', 'padding-bottom' => '45px', 'padding-left' => '16px')),
            'c' => array('box' => array(24, 160, 1392, 40)),
        )),
    )))->toArray()['serialized_blocks'];
    return 1 === preg_match('/<h1[^>]*class="(?=[^"]*\bband\b)(?=[^"]*\btitle\b)/', $markup);
};

$failures = array();
if (! $folds('h1{margin:0;padding:0;border:0;background:0 0}')) $failures[] = 'a heading a reset gives no background stays in the box with the padding';
if (! $folds('h1{margin:0;padding:0;border:0;background:0 0;text-decoration:var(--line)}')) $failures[] = 'a line along the text of the heading keeps the box with the padding';
if ($folds('h1{margin:0;border:0;background:0 0}main h1.title{padding:0}')) $failures[] = 'a zero padding that wins over the padding of the box replaced it';
if ($folds('h1{margin:0;padding:0;border:0;background:0 0 #fc0}')) $failures[] = 'the background of a heading grew into the padding';
if ($folds('h1{margin:0;padding:0;border:0;background:0 0}@media(max-width:300px){h1{background:#fc0}}')) $failures[] = 'a background at a width not captured grew into the padding';

if (array() !== $failures) {
    fwrite(STDERR, "restated-wrapper-fold-reset-background:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}
echo "restated-wrapper-fold-reset-background: ok\n";
