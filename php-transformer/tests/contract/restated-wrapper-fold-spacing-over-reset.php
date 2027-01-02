<?php
declare(strict_types=1);

/**
 * `*{margin:0;padding:0}` puts an engine class with that zero on a box. When a
 * wrapper with spacing of its own folds into such a box, the box takes the
 * spacing, so the class gives up the sides the wrapper spaces, at any width or
 * device, and keeps the others.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$desktop = ':where([data-be-d="desktop"]) ';
foreach (array(
    'padding' => array('.slot{padding:20px 0}', 20, 20, 'padding-rl', 'margin-tb'),
    'padding on one device' => array($desktop . '.slot{padding:20px 0}', 20, 20, 'padding-rl', 'margin-tb'),
    'padding from a width on' => array('@media(min-width:600px){.slot{padding:20px 0}}', 20, 20, 'padding-rl', 'margin-tb'),
    'one side' => array($desktop . '.slot{padding-top:20px}', 20, 0, 'padding-rbl', 'margin-tb'),
    'margin' => array($desktop . '.slot{margin-top:20px}', 0, 0, 'padding', 'margin-b'),
) as $case => [$rule, $top, $bottom, $padding, $margin]) {
    $html = '<html data-be-d="desktop"><head><link rel="stylesheet" href="s.css"></head><body><main data-blocks-engine-node-id="m"><p>Intro</p><div class="slot" data-blocks-engine-node-id="w"><section class="fill" data-blocks-engine-node-id="c">'
        . '<p data-blocks-engine-node-id="a">One</p><p data-blocks-engine-node-id="b">Two</p></section></div><p>Outro</p></main></body></html>';
    $nodes = array(
        'm' => array('box' => array(0, 0, 1440, 900)),
        'w' => array('box' => array(0, 100, 1440, 200 + $top + $bottom), 'styles' => array('padding-top' => $top . 'px', 'padding-bottom' => $bottom . 'px') + ('margin' === $case ? array('margin-top' => '20px') : array())),
        'c' => array('box' => array(0, 100 + $top, 1440, 200)),
        'a' => array(),
        'b' => array(),
    );
    $blocks = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '*{margin:0;padding:0}.fill{color:#333}' . $rule),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray()['serialized_blocks'];
    preg_match('/<section[^>]* class="([^"]*\bslot\b[^"]*)"/', $blocks, $box);
    preg_match_all('/blocks-engine-zero-core-group-(\S+)/', $box[1] ?? '', $zeros);
    sort($zeros[1]);
    if (array($margin, $padding) !== $zeros[1]) {
        fwrite(STDERR, "restated-wrapper-fold-spacing-over-reset: {$case}: expected {$margin} and {$padding} to stay zero, got " . implode(' ', $zeros[1]) . ": {$blocks}\n");
        exit(1);
    }
}
echo "restated-wrapper-fold-spacing-over-reset: ok\n";
