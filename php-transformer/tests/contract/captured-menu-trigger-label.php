<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\ChromeIdentity;

// The label a menu button shows while its panel is open stays with the native
// button, whose accessible name must not become either glyph.
$compile = require dirname(__DIR__) . '/fixtures/captured-menu-trigger-label.php';
$attribute = 'data-blocks-engine-capture-dialog-trigger-label';
$check = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$button = static function (array $blocks) use (&$button): array {
    foreach ($blocks as $block) {
        if ('core/button' === $block['blockName']) return $block;
        if (array() !== ($found = $button($block['innerBlocks'] ?? array()))) return $found;
    }
    return array();
};
$label = '{"closed":"☰","opened":"×"}';
$result = $compile($label);
$native = $button($result['blocks']);
$runtime = $native['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array();
$check($label === ($runtime[$attribute] ?? null), 'The native button records the observed labels: ' . json_encode($runtime));
$check('Menu' === ($runtime['aria-label'] ?? null), 'The control keeps its accessible name whichever label shows.');
$check(str_contains($native['innerHTML'], '>☰</button>'), 'The resting label stays the editable button text.');
$check(1 === substr_count($result['serialized_blocks'], $attribute), 'One block owns the labels.');
$check('pass' === (new BlockValidityValidator())->validateBlocks($result['blocks'])['status'], 'Label evidence must not invalidate editor blocks.');

$unrecorded = $compile(null);
$plain = $button($unrecorded['blocks']);
$check(array('aria-controls' => 'links') === ($plain['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null), 'A button whose label does not change is untouched.');

// A route whose capture could not record the labels shows the same header.
$opening = new ReflectionMethod(ChromeIdentity::class, 'withoutDialogOpeningObservations');
$check($opening->invoke(null, $result['serialized_blocks']) === $opening->invoke(null, $unrecorded['serialized_blocks']), 'The labels are an opening observation, not a header difference.');
echo "Captured menu trigger label contract passed.\n";
