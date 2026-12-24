<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A field's own frame (a class-only `<div class="frame">` between its caption
// and its input) is a control box: a provider that renders caption and
// control together takes the whole frame's place, so a form a provider can
// substitute keeps it as a marked layout shell. A form no provider takes (a
// sign-in form with two identity fields, which core/loginout cannot stand in
// for) publishes its readable tree as is. There the frame is an ordinary
// container, so it lowers to a native core/group like any other class-only
// field wrapper instead of a generated block the editor cannot edit.
$compile = static function (string $fields): array {
    $html = '<html><head><style>.frame{position:relative}.col{display:flex;flex-direction:column;gap:8px}.field{width:100%;padding:10px;border:1px solid rgb(136,136,136)}</style></head><body><main>'
        . '<form class="col">'
        . '<div class="col"><label>Account name</label><div class="frame"><input class="field" type="text" value=""></div></div>'
        . $fields
        . '<button type="submit">Continue</button></form></main></body></html>';
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
    $readable = array();
    $find = static function (array $value) use (&$find, &$readable): void {
        if ('html_form_fallback' === ($value['diagnostic_code'] ?? null)) $readable = $value['readable_blocks'] ?? array();
        foreach ($value as $child) if (is_array($child)) $find($child);
    };
    $find($result);
    return $readable;
};
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
// The block that holds the account-name control, with its kind and marker.
$frameOf = static function (array $blocks) use (&$frameOf): ?array {
    foreach ($blocks as $block) {
        foreach ($block['innerBlocks'] ?? array() as $child) {
            if (0 === ($child['form_control_index'] ?? null)) return $block;
        }
        $found = $frameOf($block['innerBlocks'] ?? array());
        if (null !== $found) return $found;
    }
    return null;
};

$signIn = $compile(
    '<div class="col"><label>Workspace</label><input class="field" type="text" value=""></div>'
    . '<div class="col"><label>Passphrase</label><input class="field" type="password" value=""></div>'
);
$assert(array() !== $signIn, 'The sign-in form reports its readable blocks.');
$frame = $frameOf($signIn);
$assert(null !== $frame, 'The sign-in form keeps the account-name control.');
$assert('core/group' === ($frame['blockName'] ?? null), 'A sign-in field frame is a native group: ' . ($frame['blockName'] ?? 'none'));
$assert(in_array('frame', preg_split('/\s+/', (string) ($frame['attrs']['className'] ?? '')) ?: array(), true), 'The frame group keeps its source class: ' . json_encode($frame['attrs'] ?? array()));
$assert(! isset($frame['form_control_box']), 'No provider presents a sign-in frame, so it is not marked as a control box.');
$assert(! str_contains((string) json_encode($signIn), '/layout-shell'), 'The sign-in form has no layout shell.');

$contact = $compile(
    '<div class="col"><label>Email</label><input class="field" type="email" value=""></div>'
    . '<div class="col"><label>Message</label><textarea class="field"></textarea></div>'
);
$frame = $frameOf($contact);
$assert(null !== $frame && str_ends_with((string) ($frame['blockName'] ?? ''), '/layout-shell'), 'A contact field frame stays the provider\'s control-box shell.');
$assert(0 === ($frame['form_control_box'] ?? null), 'The contact field frame is marked as the control\'s box.');

echo "Runtime form control box group contract passed.\n";
