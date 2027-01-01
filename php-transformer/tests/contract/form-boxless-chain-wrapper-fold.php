<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A site builder's form nests its grid under a root wrapper carrying only a
// builder data hook, and wraps its submit button in a class-less div. Under a
// type reset (`div{margin:0;padding:0;border:0;background:0 0}`) neither
// wrapper has a box of its own, so the readable form folds each into its next
// chain wrapper instead of adding an editor level. A rule testing another
// value of the hook does not observe the root's value. A wrapper an author
// rule styles, or whose data hook a rule selects, keeps its group.
$compile = static function (string $css): array {
    $html = '<html><head><style>div{vertical-align:baseline;background:0 0;border:0;outline:0;margin:0;padding:0}'
        . '.set>div{column-gap:0!important}[data-hook^=figure-]{color:rgb(9,9,9)}.cols{--cols:12}.row{grid-template-columns:repeat(12,1fr)}' . $css . '</style></head><body>'
        . '<form id="order" method="post"><fieldset class="set">'
        . '<div data-hook="form-root">'
        . '<div class="cols" style="--form-columns:12" dir="">'
        . '<div class="row" style="display:grid;width:100%">'
        . '<div style="grid-row:1/span 1;grid-column:1/span 12"><label for="mail">Email</label></div>'
        . '<div style="grid-row:2/span 1;grid-column:1/span 12" data-hook="form-field-mail" data-field-type="EMAIL"><div class="frame"><input id="mail" name="email" type="email"></div></div>'
        . '</div>'
        . '<div class="row" style="display:grid;width:100%">'
        . '<div style="grid-row:1/span 1;grid-column:1/span 3" data-hook="form-field-submit" data-field-type="SUBMIT_BUTTON"><div class=""><button type="submit">Send</button></div></div>'
        . '</div>'
        . '</div>'
        . '<div role="status"></div><div role="alert"></div>'
        . '</div>'
        . '</fieldset></form></body></html>';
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
$classes = static fn (array $block): array => preg_split('/\s+/', trim((string) ($block['attrs']['className'] ?? ''))) ?: array();
$find = static function (array $tree, callable $match) use (&$find): ?array {
    foreach ($tree as $block) {
        if ($match($block)) return $block;
        $found = $find($block['innerBlocks'] ?? array(), $match);
        if (null !== $found) return $found;
    }
    return null;
};
$hook = static fn (array $block): string => (string) ($block['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-hook'] ?? '');

$readable = $compile('');
$assert(array() !== $readable, 'Compiler emits the readable form blocks.');
$assert(! str_contains((string) json_encode($readable), '"form-root"'), 'The boxless form root folds into the grid wrapper.');
$set = $find($readable, static fn (array $block): bool => in_array('set', $classes($block), true));
$assert(null !== $set && 1 === count($set['innerBlocks'] ?? array()) && in_array('cols', $classes($set['innerBlocks'][0]), true), 'The grid wrapper is the fieldset content\'s only block.');
$submit = $find($readable, static fn (array $block): bool => 'form-field-submit' === $hook($block));
$assert('core/group' === ($submit['blockName'] ?? null), 'The submit cell is a native group.');
$assert(1 === count($submit['innerBlocks'] ?? array()) && 'core/group' !== ($submit['innerBlocks'][0]['blockName'] ?? null)
    && str_contains((string) json_encode($submit['innerBlocks'][0]), 'Send'), 'The class-less button wrapper folds into the submit cell.');

// A selector this engine cannot read still tests another value of the hook: no
// element but one with that value is told apart by it.
foreach (array('.gallery :is([data-resize],[data-hook="corner-handle"]):has(b){color:red}', '.gallery :host([data-hook^=figure-]){color:red}', "[data-hook='form-roots']::part(tip){color:red}") as $unreadable) {
    $assert(! str_contains((string) json_encode($compile($unreadable)), '"form-root"'), 'A selector for another value does not observe the form root: ' . $unreadable);
}
foreach (array('.gallery :host([data-hook^=form]){color:red}', '.gallery :host([data-hook]){color:red}') as $unreadable) {
    $assert(null !== $find($compile($unreadable), static fn (array $block): bool => 'form-root' === $hook($block)), 'An unreadable selector the hook may satisfy observes it: ' . $unreadable);
}

// The root's own box is styled: it keeps its group.
$styled = $compile('[data-hook=form-root]{padding:4px}');
$root = $find($styled, static fn (array $block): bool => 'form-root' === $hook($block));
$assert('core/group' === ($root['blockName'] ?? null) && in_array('cols', $classes($root['innerBlocks'][0] ?? array()), true), 'A styled form root keeps its group around the grid.');

// The root passes inherited text to its fields: it keeps its group.
$inherited = $compile('[data-hook=form-root]{color:rgb(1,2,3)}');
$assert(null !== $find($inherited, static fn (array $block): bool => 'form-root' === $hook($block)), 'A form root setting inherited text keeps its group.');

// A selector reading the root's hook (without styling the root itself) observes it.
$observed = $compile('[data-hook=form-root] .row{row-gap:4px}');
$assert(null !== $find($observed, static fn (array $block): bool => 'form-root' === $hook($block)), 'A form root whose hook a selector reads keeps its group.');

echo "Form boxless chain wrapper fold contract passed.\n";
