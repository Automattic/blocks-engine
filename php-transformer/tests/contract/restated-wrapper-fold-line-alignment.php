<?php
declare(strict_types=1);

/**
 * A rich-text wrapper (`<div class="rt"><p><span><a>…</a></span></p></div>`)
 * whose sheet aligns `.rt > * > :first-child` to the line top folds into its
 * paragraph when the box tree proves that alignment changes nothing:
 *
 * - Under the fold the link gains `vertical-align: top`. Every inline box in
 *   the paragraph's lines shares its font and line height and sits on the
 *   baseline, so each spans the whole line box and top alignment leaves the
 *   link where it was. The wrapper's `writing-mode`, an inherited property,
 *   restates on the paragraph.
 * - A link with its own font size has a shorter inline box than the line:
 *   top alignment would move it, so the rule stays out of the paragraph.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfla_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-line-alignment: {$message}\n");
        exit(1);
    }
}

$box = array(108, 400, 800, 24);
$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main id="m"><p>Intro</p>'
    . '<div class="rt c1" data-blocks-engine-node-id="w"><p data-blocks-engine-node-id="p"><span data-blocks-engine-node-id="s">'
    . '<a href="/contact" data-blocks-engine-node-id="a">Contact</a></span></p></div>'
    . '<p>Outro</p></main></body></html>';
$css = '.rt{writing-mode:horizontal-tb}.rt>*>:first-child{vertical-align:top}';
$text = array('font-family' => 'serif', 'font-size' => '16px', 'font-weight' => '400', 'font-style' => 'normal', 'line-height' => '24px', 'vertical-align' => 'baseline');
$inline = array('display' => 'inline') + $text;
$nodes = array(
    'w' => array('box' => $box, 'styles' => $text),
    'p' => array('box' => $box, 'styles' => $text),
    's' => array('box' => array(108, 402, 60, 20), 'styles' => $inline),
    'a' => array('box' => array(108, 402, 60, 20), 'styles' => $inline),
);
$sheet = '';
$compile = static function (array $nodes) use ($html, $css, &$sheet): string {
    $files = array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    );
    $result = (new ArtifactCompiler())->compile(array('files' => $files))->toArray();
    $sheet = '';
    foreach ($result['source_reports']['wordpress_site_plan']['writes'] ?? array() as $write) {
        if (str_ends_with((string) $write['target_path'], '.css') && ! str_contains((string) $write['target_path'], 'editor')) $sheet .= (string) ($write['payload']['data'] ?? '');
    }
    return (string) $result['serialized_blocks'];
};
$wrapperKept = static fn (string $markup): bool => 1 === preg_match('/<div[^>]*class="[^"]*\bwp-block-group\b[^"]*\bc1\b/', $markup);
$folded = static fn (string $markup): bool => ! $wrapperKept($markup) && 1 === preg_match('/<p[^>]*class="[^"]*\bc1\b[^"]*"[^>]*>(?:(?!<\/p>).)*<a href="\/contact">Contact<\/a>/s', $markup);

// 1. Uniform line metrics: the gained line alignment is inert, and the wrapper folds.
$uniform = $compile($nodes);
rwfla_assert($folded($uniform), 'a wrapper whose gained line alignment leaves the link in place should fold: ' . $uniform);

// 2. A link with its own font size would move to the line top: the wrapper
// folds, and the rule spares what is inside the paragraph.
$sparing = '/\.rt:where\(:not\(\.(blocks-engine-attribute-[\w-]+)\)\)\s*>[^{},]*:first-child/';
rwfla_assert(0 === preg_match($sparing, $sheet), 'an inert alignment needs no exception: ' . $sheet);
$smaller = $nodes;
$smaller['a']['styles']['font-size'] = '12px';
$moved = $compile($smaller);
rwfla_assert($folded($moved) && 1 === preg_match($sparing, $sheet, $spared) && str_contains($moved, $spared[1]), 'a link whose inline box is shorter than the line should not be aligned: ' . $sheet . $moved);

echo "restated-wrapper-fold-line-alignment: ok\n";
