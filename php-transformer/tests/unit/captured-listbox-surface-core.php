<?php
declare(strict_types=1);

/**
 * A captured listbox whose trigger is a `div[role=combobox]` and whose
 * panel is the capture's hidden `[data-blocks-engine-capture-listbox-panel]`
 * wrapper, laid out by an author flex column and wired by the capture's
 * listbox runtime script, lowers to core-only blocks. Each surface is a
 * core/group whose control box publishes the source element, so the runtime
 * still finds the trigger and the panel by their capture keys and toggles
 * the panel's `hidden` state.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$runtime = '<script data-blocks-engine-capture-listbox-runtime="true">(function(){'
    . 'function panel(t){var k=t.getAttribute(\'data-blocks-engine-capture-listbox-trigger\');return k===null?null:document.querySelector(\'[data-blocks-engine-capture-listbox-panel="\'+k+\'"]\');}'
    . 'document.querySelectorAll(\'[data-blocks-engine-capture-listbox-trigger]\').forEach(function(t){var p=panel(t);if(!p)return;'
    . 't.addEventListener(\'click\',function(){p.hidden=!p.hidden;t.setAttribute(\'aria-expanded\',p.hidden?\'false\':\'true\');});'
    . 'p.querySelectorAll(\'[role="option"]\').forEach(function(o){o.tabIndex=-1;});});'
    . '})();</script>';
$html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Catálogo</title>'
    . '<style>.flex{display:flex}.flex-col{flex-direction:column}.gap-2{gap:.5rem}</style>' . $runtime . '</head><body><main><h1>Catálogo</h1>'
    . '<div class="dropdown relative"><div class="flex flex-col gap-2"><!---->'
    . '<div class="field flex h-12 items-center justify-between rounded-full" role="combobox" aria-haspopup="listbox" aria-label="Ordenar el catálogo" aria-expanded="false" data-testid="select-sort-select" tabindex="0" data-blocks-engine-capture-listbox-trigger="1" type="button">'
    . '<div class="flex items-center gap-2"><div class="r-icon flex"><svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24"><path d="m3 9l4-4l4 4M7 5v14"/></svg></div><span>Últimas actualizaciones</span></div></div>'
    . '<div hidden data-blocks-engine-capture-listbox-panel="1"><div role="alertdialog" class="drawer" aria-modal="true"><div class="mb-4 flex"><div class="text-lg">Ordenar el catálogo</div></div>'
    . '<ul role="listbox" aria-label="Ordenar el catálogo" class="options flex flex-col"><li role="option" aria-selected="false" tabindex="-1">Precio: Menor a Mayor</li><li role="option" aria-selected="true" tabindex="0">Últimas actualizaciones</li></ul></div></div>'
    . '</div></div><p>Productos</p></main></body></html>';

$result = ( new ArtifactCompiler() )->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$markup = (string) ( $result['serialized_blocks'] ?? '' );
$fail = static function (string $message) use ($markup): never {
    fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL . $markup . PHP_EOL);
    exit(1);
};

preg_match_all('/<!-- wp:([a-z0-9-]+\/[a-z0-9-]+)/', $markup, $names);
$nonCore = array_values(array_unique(array_filter($names[1], static fn (string $name): bool => !str_starts_with($name, 'core/'))));
preg_match_all('/<!-- wp:([a-z0-9-]+)[\s\/]/', $markup, $bare);
if ( array() !== $nonCore || in_array('html', $bare[1], true) ) {
    $fail('the captured listbox lowers to core blocks only, got ' . implode(', ', $nonCore) . (in_array('html', $bare[1], true) ? ' core/html' : ''));
}

$boxes = array();
foreach ( $result['blocks'] ?? array() as $root ) {
    $stack = array($root);
    while ( $stack ) {
        $block = array_pop($stack);
        $box = $block['attrs']['metadata']['blocksEngineControlBox'] ?? null;
        if ( 'core/group' === ( $block['blockName'] ?? '' ) && is_array($box) ) {
            $boxes[] = $block;
        }
        foreach ( $block['innerBlocks'] ?? array() as $inner ) {
            $stack[] = $inner;
        }
    }
}
$trigger = current(array_filter($boxes, static fn (array $block): bool => '1' === ( $block['attrs']['metadata']['blocksEngineControlBox']['data-blocks-engine-capture-listbox-trigger'] ?? null )));
$panel = current(array_filter($boxes, static fn (array $block): bool => '1' === ( $block['attrs']['metadata']['blocksEngineControlBox']['data-blocks-engine-capture-listbox-panel'] ?? null )));
if ( !is_array($trigger) ) {
    $fail('the combobox trigger is a core/group publishing its capture key');
}
$triggerBox = $trigger['attrs']['metadata']['blocksEngineControlBox'];
foreach ( array('role' => 'combobox', 'aria-haspopup' => 'listbox', 'aria-label' => 'Ordenar el catálogo', 'tabindex' => '0', 'data-testid' => 'select-sort-select') as $name => $value ) {
    if ( $value !== ( $triggerBox[$name] ?? null ) ) {
        $fail('the trigger publishes its source ' . $name);
    }
}
if ( !str_contains(json_encode($trigger['innerBlocks'], JSON_UNESCAPED_UNICODE) ?: '', 'Últimas actualizaciones') ) {
    $fail('the trigger label stays editable inside the group');
}
if ( !is_array($panel) || '' !== ( $panel['attrs']['metadata']['blocksEngineControlBox']['hidden'] ?? null ) ) {
    $fail('the listbox panel is a core/group publishing its capture key and hidden state');
}
if ( '' !== ( $panel['attrs']['metadata']['blocksEngineRuntimeAttributes']['hidden'] ?? null ) ) {
    $fail('the panel rests hidden in the editor as on the front end');
}
if ( !str_contains(json_encode($panel['innerBlocks'], JSON_UNESCAPED_UNICODE) ?: '', 'Precio: Menor a Mayor') ) {
    $fail('the panel options stay editable inside the group');
}

echo "Captured listbox surface core passed\n";
