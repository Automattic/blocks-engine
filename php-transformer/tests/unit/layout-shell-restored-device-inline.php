<?php
declare(strict_types=1);

/**
 * A device-selected capture records a field row's per-device inline style on
 * the row. Whether the row lowers to a native group or stays a layout shell,
 * the block's runtime attributes carry that evidence and the render filter
 * restores it on the block root, so no saved element repeats it. A nested
 * wrapper is not the row's root and keeps its own evidence.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assert = static function (bool $condition, string $message): void {
    if (! $condition) throw new RuntimeException($message);
};
$evidence = '{"mobile":"grid-column:1 / span 12"}';
$di = 'data-blocks-engine-capture-device-inline=\'' . $evidence . '\'';
$form = '<form><div class="field" data-hook="field-name" ' . $di . ' style="grid-column:1 / span 6"><label for="n">Name</label><input id="n" name="n"></div>'
    . '<div class="field" data-hook="field-email" ' . $di . ' style="grid-column:7 / span 6"><div class="frame" data-hook="frame" data-blocks-engine-capture-device-inline=\'{"mobile":"width:100%"}\' style="width:50%"><label for="e">Email</label><input id="e" name="e" type="email"></div><p class="help">We reply within a day.</p></div>'
    . '<button type="submit">Send</button></form>';
$markup = (string) ((new HtmlTransformer())->transform('<!DOCTYPE html><html><head><style>form{display:grid;grid-template-columns:repeat(12,1fr)}</style></head><body>' . $form . '</body></html>')->toArray()['serialized_blocks'] ?? '');

preg_match_all('/<!-- wp:([a-z0-9-]+\/layout-shell|group) (\{.*?\}) -->/', $markup, $blocks, PREG_SET_ORDER);
$rows = array_values(array_filter(array_map(static fn (array $match): array => array('name' => $match[1], 'attrs' => (array) json_decode($match[2], true)), $blocks), static fn (array $row): bool => str_starts_with((string) ($row['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-hook'] ?? $row['attrs']['wrappers'][0]['attributes']['data-hook'] ?? ''), 'field-')));
$assert(2 === count($rows), 'Fixture: both field rows are blocks of their own. Got: ' . $markup);
foreach ($rows as $row) {
    $assert($evidence === ($row['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-blocks-engine-capture-device-inline'] ?? null), 'The row block carries its device evidence for the render filter.');
    $assert(! isset($row['attrs']['wrappers'][0]['attributes']['data-blocks-engine-capture-device-inline']), 'The outer wrapper saves no second copy. Got: ' . json_encode($row['attrs']['wrappers'][0] ?? null));
}
$assert(1 === substr_count($markup, 'data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;width:100%&quot;}"')
    || str_contains($markup, '"data-blocks-engine-capture-device-inline":"{\u0022mobile\u0022:\u0022width:100%\u0022}"'), 'The inner frame keeps its own device evidence.');
$assert(! str_contains($markup, 'data-blocks-engine-capture-device-inline="{&quot;mobile&quot;:&quot;grid-column'), 'No saved row element repeats the restored evidence.');

echo "Layout shell restored device inline: passed\n";
