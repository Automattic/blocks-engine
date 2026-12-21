<?php
declare(strict_types=1);

/**
 * A rule projected onto a button control vetoes the theme's button look for
 * the box families it declares only when it can outrank that look. The look
 * is `:root :where(.wp-element-button)`, one class. A reset that reaches the
 * control only through zero-specificity `:where()` arms is weaker, so it
 * loses whatever its source order and leaves the look free to stand in for
 * the control's inline value. Device-gated captures project their type
 * resets this way.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\PresetCascade;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};

$cascade = new PresetCascade(array());
$cascade->indexRule(
    ':where([data-be-d="desktop"]) :where(.blocks-engine-control-aaaaaaaaaaaa-0):not(be-t-0)>:where(.wp-block-button__link):not(be-t-0)',
    'vertical-align:baseline;border:0;padding:0'
);
$assert(array() === $cascade->controlBoxDeclarations('padding'), 'A zero-specificity reset does not veto the button look.');
$assert(array() === $cascade->controlBoxDeclarations('border-radius'), 'Nothing else was recorded.');

$cascade->indexRule(
    ':where([data-be-d="desktop"]) .blocks-engine-control-bbbbbbbbbbbb-0>:where(.wp-block-button__link):not(be-t-0)',
    'padding:0'
);
$recorded = $cascade->controlBoxDeclarations('padding');
$assert(array('blocks-engine-control-bbbbbbbbbbbb-0') === array_keys($recorded), 'A class-weighted control rule still vetoes. Got: ' . json_encode($recorded));

echo "preset cascade weak control box rule: ok\n";
