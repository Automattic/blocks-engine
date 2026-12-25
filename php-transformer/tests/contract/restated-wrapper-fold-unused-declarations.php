<?php
declare(strict_types=1);

/**
 * A declaration that never applies does not keep a wrapper:
 *
 * - spacing that another rule of the wrapper always beats, such as a grid
 *   system's own padding and margins under its zero-spacing utility classes;
 * - a property only Internet Explorer and the old Edge read (`-ms-flex`).
 *
 * A winner that is conditional, that sets another side, or that loses, leaves
 * the spacing in force at some width, and the wrapper is kept.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfud_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-unused-declarations: {$message}\n");
        exit(1);
    }
}

$folds = static function (string $css, string $wrapper = 'frame flush', string $child = 'line flush', int $padding = 0): bool {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="' . $wrapper . '" data-blocks-engine-node-id="w"><div class="' . $child . '" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div>'
        . '<p>Outro</p></main></body></html>';
    $markup = (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(8, 80, 1424, 400)),
            'w' => array('box' => array(8, 120, 1424, 200), 'styles' => array('padding-left' => $padding . 'px')),
            'c' => array('box' => array(8 + $padding, 120, 1424 - $padding, 200)),
            'p1' => array(), 'p2' => array(),
        )),
    )))->toArray()['serialized_blocks'];
    return 1 === preg_match('/<div[^>]*class="(?=[^"]*\bframe\b)(?=[^"]*\bline\b)/', $markup);
};

// The grid's own spacing, zeroed by a utility class on both boxes.
$grid = '.frame{width:100%;padding-right:15px;padding-left:15px;margin-right:auto;margin-left:auto}.line{margin-right:-15px;margin-left:-15px}';
$flush = '.flush{margin:0!important;padding:0!important}';
rwfud_assert($folds($grid . $flush), 'spacing a shorthand always beats should not keep the wrapper');
rwfud_assert(! $folds($grid . '@media (min-width:300px){' . $flush . '}'), 'spacing beaten only at some widths should keep the wrapper');
rwfud_assert(! $folds($grid . '.flush{margin-top:0!important;padding:0!important}'), 'spacing beaten on another side only should keep the wrapper');
rwfud_assert(! $folds('.flush{margin:0;padding:0}' . $grid), 'spacing that beats the shorthand should keep the wrapper');

// A property no current browser reads.
rwfud_assert($folds('.frame{flex:0 0 75%;-ms-flex:0 0 75%}', 'frame', 'line'), 'a wrapper with a property only old browsers read should fold');
rwfud_assert($folds('.frame{padding-left:10px}.line{display:flex;-ms-flex-wrap:wrap;-ms-flex-align:center}', 'frame', 'line', 10), 'a child with properties only old browsers read should take the padding');
rwfud_assert(! $folds('.frame{padding-left:10px}.line{display:flex;-webkit-line-clamp:2}', 'frame', 'line', 10), 'a child with a prefixed property browsers do read should keep the wrapper');

echo "restated-wrapper-fold-unused-declarations: ok\n";
