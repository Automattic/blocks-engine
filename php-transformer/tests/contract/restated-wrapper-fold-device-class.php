<?php
declare(strict_types=1);

/**
 * A capture that merges device documents records on an element the classes
 * each device gave it, and its overlay swaps them on that element. The
 * record stays on the block that survives a fold, so it is no reason to keep
 * a wrapper whose fold is proven for every device's classes.
 *
 * - A neutral wrapper around a paragraph with that record folds, and the
 *   paragraph keeps the record.
 * - A rule only another device's class satisfies is proven too: one that
 *   finds the child by its place in the wrapper keeps the wrapper.
 * - So does a class the wrapper shares with the record: the overlay would
 *   remove it from the child that took it.
 * - A rule for what is inside the child (`.note.note--sm .part`) reaches it
 *   with and without the wrapper, unless it counts a step or names the wrapper.
 * - A length in a custom property is resolved where it is read, not where the
 *   wrapper states it.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/box-tree-evidence-fixture.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\Contract\CaptureEvidence;

function rwfd_assert(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "restated-wrapper-fold-device-class: {$message}\n");
        exit(1);
    }
}

$record = '{"desktop":"note","mobile":"note note--sm"}';
$compile = static function (string $css, string $record = '{"desktop":"note","mobile":"note note--sm"}', string $text = 'Order by noon'): string {
    $html = '<html><head><link rel="stylesheet" href="s.css"></head><body><header><p>Head</p></header><main data-blocks-engine-node-id="m"><p>Fresh bread daily</p>'
        . '<div class="col" data-blocks-engine-node-id="w"><p class="note" ' . CaptureEvidence::DEVICE_CLASS . '="' . htmlspecialchars($record, ENT_QUOTES) . '" data-blocks-engine-node-id="c">' . $text . '</p></div>'
        . '<p>Closed on Mondays</p></main></body></html>';
    $box = array('box' => array(8, 120, 1424, 40));
    return (string) (new ArtifactCompiler())->compile(array('files' => array(
        array('path' => 'index.html', 'kind' => 'html', 'content' => $html),
        array('path' => 's.css', 'kind' => 'css', 'content' => $css),
        box_tree_fixture_sidecar('index.html', $html, array('m' => $box, 'w' => $box, 'c' => $box)),
    )))->toArray()['serialized_blocks'];
};
$css = 'p{margin:0}.note{color:blue}.note.note--sm{font-size:14px}.col{margin:0}.col .note{line-height:2}';
// The paragraph's parent is the wrapper's group only while the wrapper is kept.
$kept = static fn (string $markup): bool => 1 === preg_match('~<!-- wp:group (?:(?!-->).)*-->\s*<div[^>]*>\s*<!-- wp:paragraph (?:(?!-->).)*-->\s*<p[^>]*>Order by noon</p>\s*<!-- /wp:paragraph -->\s*</div>~', $markup);

$markup = $compile($css);
rwfd_assert(! $kept($markup), 'a neutral wrapper should fold into a child with per-device classes: ' . $markup);
rwfd_assert(1 === preg_match('~<!-- wp:paragraph (\{(?:(?!-->).)*\}) -->\s*<p[^>]*>Order by noon~', $markup, $match)
    && $record === (json_decode($match[1], true)['metadata']['blocksEngineRuntimeAttributes'][CaptureEvidence::DEVICE_CLASS] ?? null), 'the paragraph should keep its record: ' . $markup);

rwfd_assert($kept($compile($css . '.note--sm:first-child{letter-spacing:2px}')), 'a rule only the mobile class satisfies must keep the wrapper it reads');
rwfd_assert($kept($compile($css . '.note--sm{margin-left:9px}')), 'a rule of a swapped class that sets more than text must keep the wrapper');
rwfd_assert($kept($compile($css, '{"desktop":"note col","mobile":"note"}')), 'a class the overlay removes must not move onto the child');


$part = static fn (string $rule, string $wrapper = ''): string => $compile($css . '.part{letter-spacing:0}' . $rule . ('' === $wrapper ? '' : '.col{' . $wrapper . '}'), $record, 'Order <b class="part" data-blocks-engine-node-id="b">by</b> noon');
// Text with a format in it is the paragraph's own too, whatever the block writes it as.
$alone = static fn (string $markup): bool => 1 === preg_match('~<p class="(?=[^"]*\bnote\b)(?=[^"]*\bcol\b)~', $markup);
rwfd_assert($alone($part('.note.note--sm .part{letter-spacing:2px}')), 'a rule for what is inside the child should keep no wrapper');
rwfd_assert($alone($part('.note.note--sm > .part{letter-spacing:2px}')), 'a step below the child should keep no wrapper');
rwfd_assert(! $alone($part('main > .note--sm .part{letter-spacing:2px}')), 'a rule that would find the child a step higher must keep the wrapper');
rwfd_assert(! $alone($part('.col .note--sm .part{letter-spacing:2px}')), 'a rule that names the wrapper must keep it');
rwfd_assert(! $alone($part('div .note--sm .part{letter-spacing:2px}')), 'a rule the wrapper completes must keep it');
rwfd_assert($alone($part('', '--lead:20px/1.4em serif')), 'a length in a custom property should keep no wrapper');
rwfd_assert(! $alone($part('', 'text-indent:2em')), 'a length of the wrapper must not resolve against the font size of one device');

echo "restated-wrapper-fold-device-class: ok\n";
