<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A form lays its fields out in a row whose whole grid is inline: twelve
// equal `1fr` tracks with a `column-gap`, and fields placed with inline
// `grid-column` spans. As a native Group the row would become core's grid
// layout (`columnCount`), which drops the source gap (core spaces items with
// the block gap in both axes) and hands every cell's placement to layout
// support. The row and its placed cells keep their authored inline grid, so
// the published fields span the source columns at the source gap.
$html = '<html><head><style>'
    . '*,::before,::after{box-sizing:border-box}.stack{display:flex;flex-direction:column;gap:24px}'
    . '.stack label{display:block}.stack input,.stack textarea{display:block;width:100%}'
    . '</style></head><body><form class="stack">'
    . '<div style="display:grid;grid-template-columns:repeat(12,1fr);column-gap:24px">'
    . '<div style="grid-column:1 / span 6"><label for="f">First name</label><input id="f" name="f"></div>'
    . '<p class="note">Information between fields.</p>'
    . '<div style="grid-column:7 / span 6"><label for="l">Last name</label><input id="l" name="l"></div>'
    . '<div style="grid-column:1 / span 12"><label for="m">Message</label><textarea id="m" name="m"></textarea></div>'
    . '<div style="grid-column:1 / span 3;min-height:64px"><button type="submit">Send</button></div>'
    . '</div></form></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$readable = array();
$find = static function (array $value) use (&$find, &$readable): void {
    if ('html_form_fallback' === ($value['diagnostic_code'] ?? null)) $readable = $value['readable_blocks'] ?? array();
    foreach ($value as $child) if (is_array($child)) $find($child);
};
$find($result);
$assert(array() !== $readable, 'Compiler emits the readable form blocks.');

$coreGrids = array();
$placed = array();
$styles = array();
$walk = static function (array $tree) use (&$walk, &$coreGrids, &$placed, &$styles): void {
    foreach ($tree as $block) {
        $name = (string) ($block['blockName'] ?? '');
        if ('core/group' === $name && 'grid' === ($block['attrs']['layout']['type'] ?? null)) {
            $coreGrids[] = $block['attrs'];
        }
        if (isset($block['attrs']['style']['layout'])) {
            $placed[] = $block['attrs'];
        }
        if (str_ends_with($name, '/layout-shell')) {
            foreach ($block['attrs']['wrappers'] ?? array() as $wrapper) {
                $styles[] = preg_replace('/\s+/', '', (string) ($wrapper['attributes']['style'] ?? ''));
            }
        }
        $walk($block['innerBlocks'] ?? array());
    }
};
$walk($readable);

$assert(array() === $coreGrids, 'An inline form grid row became a core grid layout, dropping its column gap: ' . json_encode($coreGrids));
$assert(array() === $placed, 'A form grid cell handed its inline placement to core layout support: ' . json_encode($placed));
$assert(in_array('display:grid;grid-template-columns:repeat(12,1fr);column-gap:24px', $styles, true),
    'The form grid row keeps its authored tracks and column gap: ' . json_encode($styles));
foreach (array('grid-column:1/span6', 'grid-column:7/span6', 'grid-column:1/span12', 'grid-column:1/span3;min-height:64px') as $cell) {
    $assert(in_array($cell, $styles, true), 'A form grid cell keeps its authored placement ' . $cell . ': ' . json_encode($styles));
}

echo "ok\n";
