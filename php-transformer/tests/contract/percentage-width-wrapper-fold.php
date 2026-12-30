<?php
declare(strict_types=1);

/**
 * A percentage width reads only the width of its containing block. A wrapper
 * as wide as its parent, the page body included, folds into a child sized that way however much taller
 * the parent is; one narrower than its parent, or a percentage height, stays.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function pwf_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "percentage-width-wrapper-fold: {$message}\n");
        exit(1);
    }
}

$compile = static function (string $css, array $overrides = array(), string $parent = 'main'): string {
    $box = array(0, 0, 1440, 200);
    $html = '<html><head><link rel="stylesheet" href="s.css"></head>' . ('body' === $parent ? '<body data-blocks-engine-node-id="m">' : '<body><main data-blocks-engine-node-id="m">')
        . '<div class="outer" data-blocks-engine-node-id="w"><div class="inner" data-blocks-engine-node-id="c"><p data-blocks-engine-node-id="p1">One</p><p data-blocks-engine-node-id="p2">Two</p></div></div>'
        . '<p data-blocks-engine-node-id="p3">Outro</p>' . ('body' === $parent ? '' : '</main>') . '</body></html>';
    $nodes = array(
        'm' => array('box' => array(0, 0, 1440, 900)),
        'w' => array('box' => $box, 'styles' => array('position' => 'relative')),
        'c' => array('box' => $box),
        'p1' => array(),
        'p2' => array(),
        'p3' => array(),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => '.outer{position:relative}' . $css),
        box_tree_fixture_sidecar('index.html', $html, array_replace($nodes, $overrides)),
    )))->toArray()['serialized_blocks'];
};
$folded = static fn (string $markup): bool => 1 === substr_count($markup, '<div class="wp-block-group');

$markup = $compile('.inner{max-width:100%;width:100%}');
pwf_assert($folded($markup), 'a wrapper as wide as its taller parent should fold: ' . $markup);

$markup = $compile('.inner{max-width:100%;width:100%}', array(), 'body');
pwf_assert($folded($markup), 'so should one directly in the page body: ' . $markup);

$markup = $compile('.inner{max-width:100%;width:100%}', array('m' => array('box' => array(0, 0, 1600, 900))));
pwf_assert(! $folded($markup), 'a wrapper narrower than its parent must stay: ' . $markup);

$markup = $compile('.inner{min-height:100%}');
pwf_assert(! $folded($markup), 'a percentage height reads the height that differs, so the wrapper must stay: ' . $markup);

echo "percentage-width-wrapper-fold: ok\n";
