<?php
declare(strict_types=1);

/**
 * The frame of a slider the page no longer runs is one box, not two: its name
 * alone does not keep the outer element, nor does how its content is selected
 * and touched, which the inner one, on the same box, takes over.
 *
 * A slider that is transformed or animated, one a script looks up, one whose
 * inner element says otherwise about selection, and one that is wider than its
 * inner element stay two.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfss_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-stilled-slider: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $css, string $script = '', int $padding = 0, string $file = ''): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Intro</p>'
        . '<div class="photo-slider" data-blocks-engine-node-id="w"><div class="window" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div>'
        . '<p>Outro</p></main>' . $script . '</body></html>';
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        ...('' === $file ? array() : array(array('path' => 'a.js', 'kind' => 'js', 'content' => $file))),
        box_tree_fixture_sidecar('index.html', $html, array(
            'm' => array('box' => array(8, 80, 1424, 400)),
            'w' => array('box' => array(8, 120, 1424, 200), 'styles' => array('padding-left' => $padding . 'px')),
            'c' => array('box' => array(8 + $padding, 120, 1424 - $padding, 200)),
            'p1' => array(), 'p2' => array(),
        )),
    )))->toArray()['serialized_blocks'];
};
$folds = static fn (string $css, string $script = '', int $padding = 0, string $file = ''): bool => 1 === preg_match('/<div[^>]*class="(?=[^"]*\bphoto-slider\b)(?=[^"]*\bwindow\b)/', $compile($css, $script, $padding, $file));

rwfss_assert($folds('.photo-slider{display:block}'), 'a motion word alone should not keep the wrapper');
$frame = '.photo-slider{display:block;-webkit-user-select:none;-moz-user-select:none;-ms-user-select:none;user-select:none;-khtml-user-select:none;-webkit-touch-callout:none;-ms-touch-action:pan-y;touch-action:pan-y;-webkit-tap-highlight-color:transparent}';
rwfss_assert($folds($frame), 'selection and touch handling should land on the child sharing the box');

rwfss_assert(! $folds('.photo-slider{animation:drift 9s linear infinite}@keyframes drift{to{transform:translateX(-50%)}}'), 'an animated slider should keep its wrapper');
rwfss_assert(! $folds('.photo-slider{transform:translate3d(0,0,0)}'), 'a transformed slider should keep its wrapper');
$external = '<script src="a.js"></script>';
rwfss_assert($folds($frame, $external, 0, "document.querySelector('.menu').hidden=true;"), 'a script that does not name the slider should not keep the wrapper');
foreach (array(
    'a DOM lookup' => "document.querySelector('.photo-slider').addEventListener('click',function(){});",
    'a library lookup' => "jQuery('.photo-slider').slick({dots:true});",
) as $case => $script) {
    rwfss_assert(! $folds($frame, $external, 0, $script), "a slider named by {$case} of a script file should keep its wrapper");
    rwfss_assert(! $folds($frame, '<script>' . $script . '</script>'), "a slider named by {$case} of an inline script should keep its wrapper");
}
rwfss_assert(! $folds($frame, '<script src="https://cdn.example/slider.js"></script>'), 'a script that cannot be read should keep the wrapper');
rwfss_assert(! $folds($frame . '.window{-webkit-user-select:text}'), 'a child selected in another way should keep the wrapper');
rwfss_assert(! $folds($frame . '.window{touch-action:none}'), 'a child touched in another way should keep the wrapper');
rwfss_assert(! $folds('.photo-slider{padding-left:10px;touch-action:pan-y}', '', 10), 'touch handling should not leave the padding of the wrapper');

echo "restated-wrapper-fold-stilled-slider: ok\n";
