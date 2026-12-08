<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A site builder's form places each field in a grid row through wrappers
// that carry only presentation: an inline `display:grid` row, inline
// grid-row/grid-column cells, an empty `dir` no author selector tells apart,
// builder data hooks and per-device inline capture evidence. Each is an
// ordinary container, so the readable form lowers it to a native core/group
// rather than a generated layout shell. The inline style is projected by the
// Group, the device-inline hook is restored by the block materializer, and
// static data hooks ride in runtime metadata.
$mobile = static fn (string $style): string => htmlspecialchars((string) json_encode(array('mobile' => $style)), ENT_QUOTES);
$cell = static fn (int $row, string $column, string $inner, string $attrs = ''): string =>
    '<div style="grid-row:' . $row . '/span 1;grid-column:' . $column . '"' . $attrs
    . ' data-blocks-engine-capture-device-inline="' . $mobile('grid-row:' . $row . '/span 1;grid-column:1/span 12') . '">' . $inner . '</div>';
$field = static fn (string $id, string $type, string $name): string =>
    '<div data-hook="field-root" class="field-root"><div class="frame"><div class="box"><input id="' . $id . '" name="' . $name . '" type="' . $type . '"></div></div>'
    . '<div class="field-error" data-hook="field-error-' . $id . '"></div></div>';
$html = '<html><head><style>'
    . '.field-error{min-height:4px}.box{border:1px solid rgb(0,0,0)}.cols{--cols:12}.row{grid-template-columns:repeat(var(--cols),1fr);column-gap:16px}'
    . '.fallback:not([dir]){direction:ltr}'
    . '</style></head><body><form id="contact" method="post"><fieldset class="set">'
    . '<div data-hook="form-root" class="cols" dir="">'
    . '<div class="row" style="display:grid;width:100%" data-blocks-engine-capture-device-inline="' . $mobile('display:grid;width:100%') . '">'
    . $cell(1, '1/span 6', '<label for="first">First name</label>')
    . $cell(2, '1/span 6', $field('first', 'text', 'first-name'), ' data-hook="form-field-first" data-field-type="FIRST_NAME"')
    . $cell(1, '7/span 6', '<label for="mail">Email</label>')
    . $cell(2, '7/span 6', $field('mail', 'email', 'email'), ' data-hook="form-field-mail" data-field-type="EMAIL"')
    . '</div>'
    . '<div class="row" style="display:grid;width:100%">'
    . $cell(1, '1/span 12', '<button type="submit">Send</button>')
    . '</div>'
    . '</div></fieldset></form></body></html>';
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

$shells = array();
$groups = array();
$walk = static function (array $tree) use (&$walk, &$shells, &$groups): void {
    foreach ($tree as $block) {
        $name = (string) ($block['blockName'] ?? '');
        if (str_ends_with($name, '/layout-shell')) {
            $shells[] = array_map(static fn (array $wrapper): array => $wrapper['attributes'] ?? array(), $block['attrs']['wrappers'] ?? array());
        }
        if ('core/group' === $name) $groups[] = $block;
        $walk($block['innerBlocks'] ?? array());
    }
};
$walk($readable);

// No form root, row or field cell is a layout shell; only the control frame
// the provider replaces stays generated transport.
foreach ($shells as $wrappers) {
    foreach ($wrappers as $attributes) {
        $assert(! isset($attributes['style']) && ! isset($attributes['dir']) && ! isset($attributes['data-field-type']) && 'form-root' !== ($attributes['data-hook'] ?? null),
            'A styled form wrapper stayed a layout shell: ' . json_encode($shells));
    }
}

$groupWith = static function (callable $match) use ($groups): array {
    return array_values(array_filter($groups, $match));
};
$runtime = static fn (array $block): array => $block['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array();
$classes = static fn (array $block): array => preg_split('/\s+/', trim((string) ($block['attrs']['className'] ?? ''))) ?: array();

$root = $groupWith(static fn (array $block): bool => in_array('cols', $classes($block), true));
$assert(1 === count($root), 'The form root with an empty dir is one native group.');
$assert(! str_contains($root[0]['innerContent'][0] ?? '', 'dir='), 'The empty dir, inert to every author selector, is not restated.');

$rows = $groupWith(static fn (array $block): bool => in_array('row', $classes($block), true));
$assert(2 === count($rows), 'Both inline-grid rows are native groups.');
$assert(isset($runtime($rows[0])['data-blocks-engine-capture-device-inline']), 'The row keeps its per-device inline capture hook.');

$cells = $groupWith(static fn (array $block): bool => isset($runtime($block)['data-field-type']));
$assert(2 === count($cells), 'Both field cells are native groups: ' . count($cells));
foreach ($cells as $index => $cellBlock) {
    $attrs = $runtime($cellBlock);
    $assert(array('FIRST_NAME', 'EMAIL')[$index] === $attrs['data-field-type'] && str_starts_with((string) ($attrs['data-hook'] ?? ''), 'form-field-'), 'A field cell renders its builder data hooks: ' . json_encode($attrs));
    $assert(isset($attrs['data-blocks-engine-capture-device-inline']), 'A field cell keeps its per-device inline capture hook.');
    $assert(str_contains((string) json_encode($cellBlock['innerBlocks'] ?? array()), 'form_control_index'), 'A field cell keeps its control.');
}

echo "Styled form field wrapper group contract passed.\n";
