<?php
declare(strict_types=1);

/**
 * A relatively positioned wrapper is a containing block only for absolute
 * descendants no positioned element inside it encloses. Site builders nest
 * a positioned container root in such a wrapper, and the box tree has no
 * node for some elements under it (a custom `<x-pic>` image host). Whatever
 * that element's position, its containing block is the positioned child or
 * nearer, never the wrapper, so the missing node proves nothing about the
 * wrapper and the wrapper folds into its child.
 *
 * - With the positioned child observed, the wrapper folds.
 * - With the child static, the unobserved descendant could be absolute
 *   against the wrapper: the wrapper is kept.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfupd_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-unobserved-positioned-descendant: {$message}\n");
        exit(1);
    }
}

$box = array(108, 400, 800, 240);
$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main id="m"><p>Intro</p>'
    . '<div class="w1" data-blocks-engine-node-id="w"><div class="c1" data-blocks-engine-node-id="c">'
    . '<p data-blocks-engine-node-id="p">Quality care</p><x-pic class="pic"></x-pic></div></div>'
    . '<p>Outro</p></main></body></html>';
$css = '.w1,.c1{position:relative}.pic{position:absolute;inset:0}';
$nodes = array(
    'w' => array('box' => $box, 'styles' => array('position' => 'relative', 'top' => '0px', 'right' => '0px', 'bottom' => '0px', 'left' => '0px')),
    'c' => array('box' => $box, 'styles' => array('position' => 'relative', 'top' => '0px', 'right' => '0px', 'bottom' => '0px', 'left' => '0px')),
    'p' => array('box' => array(108, 400, 800, 24)),
);
$compile = static function (array $nodes) use ($html, $css): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    );
    return (string) (new ArtifactCompiler())->compile(array('files' => $files))->toArray()['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\bw1\b(?![^"]*\bc1\b)/', $markup);
$folded = static fn (string $markup): bool => ! $wrapperKept($markup) && 1 === preg_match('/<div[^>]*class="[^"]*\bw1\b[^"]*\bc1\b|<div[^>]*class="[^"]*\bc1\b[^"]*\bw1\b/', $markup);

// 1. The positioned child encloses the unobserved descendant: the wrapper folds.
$enclosed = $compile($nodes);
rwfupd_assert($folded($enclosed), 'a wrapper whose positioned child encloses every unobserved descendant should fold: ' . $enclosed);

// 2. A static child leaves the unobserved descendant's containing block unproven: the wrapper stays.
$static = $nodes;
$static['c']['styles'] = array();
$kept = $compile($static);
rwfupd_assert($wrapperKept($kept), 'a wrapper an unobserved descendant may be positioned against should be kept: ' . $kept);

echo "restated-wrapper-fold-unobserved-positioned-descendant: ok\n";
