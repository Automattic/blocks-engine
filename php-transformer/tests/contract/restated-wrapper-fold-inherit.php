<?php
declare(strict_types=1);

/**
 * A text-component wrapper whose rule sets the font
 * (`#m .q1 { font: var(--h4) }`) while a component rule sets its child to
 * `font-size: inherit` (`.rt blockquote { font-size: inherit }`): the child
 * renders at the wrapper's font because it inherits it. Folding the wrapper
 * into the child keeps that font only while the wrapper's declaration wins
 * on the folded child:
 *
 * - The folded quote saves no inline `inherit` for a property the wrapper
 *   declares, which would beat the wrapper's rule and reach past it to the
 *   wrapper's parent. A property the wrapper leaves alone keeps it.
 * - Where the child's `inherit` outranks the wrapper's rule, it would win on
 *   the folded child and reach the wrapper's parent, so the wrapper stays.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

function rwfi_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-inherit: {$message}\n");
        exit(1);
    }
}

$html = '<html><head><link rel="stylesheet" href="s.css"></head><body><main id="m"><p>Intro</p>'
    . '<div id="q1" class="rt q1" data-blocks-engine-node-id="w1"><blockquote data-blocks-engine-node-id="b1">A quotation</blockquote></div>'
    . '<div id="q2" class="rt q2" data-blocks-engine-node-id="w2"><p data-blocks-engine-node-id="p2">A name</p></div>'
    . '<p>Outro</p></main></body></html>';
$text = array('font-size' => '22px', 'line-height' => '26.4px', 'font-family' => 'serif');
$nodes = array(
    'w1' => array('box' => array(0, 100, 800, 27), 'styles' => $text),
    'b1' => array('box' => array(0, 100, 800, 27), 'styles' => $text),
    'w2' => array('box' => array(0, 200, 800, 27), 'styles' => $text),
    'p2' => array('box' => array(0, 200, 800, 27), 'styles' => $text),
);
$base = 'html,body{font-size:10px;line-height:12px}:root{--h4:normal normal normal 22px/1.2em serif}'
    . '.rt blockquote,.rt p{font-size:inherit;font-weight:inherit;line-height:inherit;letter-spacing:inherit;margin:0}';
$compile = static function (string $css) use ($html, $nodes): string {
    $result = (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, $nodes),
    )))->toArray();
    return (string) $result['serialized_blocks'];
};

// 1. The wrapper's rule outranks the child's `inherit`: the wrapper folds and
// the quote leaves the font to that rule.
$folded = $compile($base . '#m .q1{font:var(--h4)}#m .q2{font:var(--h4)}');
rwfi_assert(1 === preg_match('/<blockquote id="q1" class="[^"]*\brt q1\b[^"]*"([^>]*)>/', $folded, $quote), 'the quotation wrapper should fold: ' . $folded);
rwfi_assert(! str_contains($folded, 'wp-block-group rt q1'), 'no wrapper group should remain: ' . $folded);
foreach (array('font-size', 'line-height', 'font-weight') as $property) {
    rwfi_assert(! str_contains($quote[1], $property . ':inherit'), "the folded quote should not save {$property}:inherit over the wrapper font: " . $quote[0]);
    rwfi_assert(! str_contains($folded, '"' . lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $property)))) . '":"inherit"'), "the folded quote should not keep {$property}:inherit in its attributes: " . $folded);
}
rwfi_assert(str_contains($quote[1], 'letter-spacing:inherit'), 'a property the wrapper does not declare keeps the child value: ' . $quote[0]);
rwfi_assert(1 === preg_match('/<p id="q2" class="[^"]*\brt q2\b/', $folded), 'the paragraph wrapper should fold: ' . $folded);

// 2. The child's `inherit` outranks the wrapper's rule: folding would hand the
// child the wrapper parent's font, so the wrapper stays.
$kept = $compile($base . '.q1{font:var(--h4)}.q2{font:var(--h4)}');
rwfi_assert(str_contains($kept, 'wp-block-group rt q1'), 'a child inherit that outranks the wrapper font should keep the wrapper: ' . $kept);

echo "restated-wrapper-fold-inherit: ok\n";
