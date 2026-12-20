<?php
declare(strict_types=1);

/**
 * A run of text-less native buttons in a flex row (a wall of CSS-painted
 * tiles) lowers each button to core/button inside its own synthesized
 * core/buttons. That wrapper is layout-neutral (display:contents), so it is
 * no box and every projected control rule reaches the control through the
 * core/button carrier. The wrapper keeps the marker and role class (authored
 * universal and type arms stay off it, and every role carrier still names
 * exactly one marker), but must not repeat the carrier's subject classes:
 * doing so doubled them per control and made identical tiles dominate the
 * page's document weight.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assertions = 0;
$failures = array();
$assert = static function (bool $condition, string $label, string $detail = '') use (&$assertions, &$failures): void {
    ++$assertions;
    if ( ! $condition ) {
        $failures[] = 'FAIL [' . $label . ']' . ('' !== $detail ? ': ' . $detail : '');
    }
};

$count = 12;
$html = '<!DOCTYPE html><html><head><title>Tiles</title></head><body><main><section class="wall"><div class="row">'
    . str_repeat('<button type="button" class="tile" aria-label="Open tile"></button>', $count)
    . '</div></section></main></body></html>';
$css = '*{font-family:Georgia}.wall{font-family:"Courier New"}.row{display:flex;gap:4px}'
    . '.tile{flex:1;height:40px;border:0;border-radius:2px;background:linear-gradient(155deg,#343bd0,#02076f);cursor:pointer}'
    . '.tile:hover{filter:brightness(1.1)}';
$result = ( new HtmlTransformer() )->transform($html, array( 'static_css' => $css ))->toArray();
$serialized = (string) ($result['serialized_blocks'] ?? '');
$rendered = (string) preg_replace('/<!-- \/?wp:[^>]*-->/', '', $serialized);
$stylesheet = '';
foreach ( $result['assets'] ?? array() as $asset ) {
    if ( 'css' === ($asset['kind'] ?? '') ) {
        $stylesheet .= (string) ($asset['content'] ?? '');
    }
}

$wrappers = array();
$buttons = array();
$walk = static function (array $blocks) use (&$walk, &$wrappers, &$buttons): void {
    foreach ( $blocks as $block ) {
        if ( 'core/buttons' === ($block['blockName'] ?? '') ) {
            $wrappers[] = (string) ($block['attrs']['className'] ?? '');
        }
        if ( 'core/button' === ($block['blockName'] ?? '') ) {
            $buttons[] = (string) ($block['attrs']['className'] ?? '');
        }
        $walk(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array());
    }
};
$walk(is_array($result['blocks'] ?? null) ? $result['blocks'] : array());

preg_match('/blocks-engine-control-[a-f0-9]+-\d+/', $serialized, $markerMatch);
$marker = $markerMatch[0] ?? '';

$assert($count === count($buttons) && $count === count($wrappers), 'each tile lowers to core/button in its own core/buttons', count($wrappers) . '/' . count($buttons));
$assert('' !== $marker, 'tiles carry a control marker');
foreach ( $buttons as $index => $className ) {
    $assert(str_contains($className, $marker) && str_contains($className, 'blocks-engine-subject-class-'), 'core/button ' . $index . ' carries the marker and subject classes', $className);
}
foreach ( $wrappers as $index => $className ) {
    $assert(
        'blocks-engine-layout-neutral-buttons ' . $marker . ' blocks-engine-role-control' === $className,
        'layout-neutral core/buttons ' . $index . ' keeps only the neutral, marker and role classes',
        $className
    );
}
foreach ( array( 'blocks-engine-subject ', 'blocks-engine-subject-tag-button', 'blocks-engine-subject-class-' ) as $subjectClass ) {
    $assert($count === substr_count($rendered, $subjectClass), $subjectClass . ' is rendered once per tile, not twice', (string) substr_count($rendered, $subjectClass));
}
// Projected control rules still address the carrier's link, and the authored
// universal arm still skips the role-classed wrapper.
$assert(str_contains($stylesheet, '*:not(:where(.blocks-engine-role-control))'), 'authored universal arm excludes role-classed wrappers');
$assert(str_contains($stylesheet, '> :where(.wp-block-button__link)') && str_contains($stylesheet, ':hover'), 'tile rules and states project onto the carrier link');
$assert('pass' === ($result['source_reports']['wp_block_validity']['status'] ?? ''), 'blocks stay valid');

if ( $failures ) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo 'Neutral buttons wrapper carrier classes: ' . $assertions . " passed\n";
