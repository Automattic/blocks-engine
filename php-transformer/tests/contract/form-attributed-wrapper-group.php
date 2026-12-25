<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

// Contract scripts are discovered automatically by tests/run.php.
//
// A site builder's form frames its fields in wrappers that carry an id, a
// class, a static aria state, builder data hooks and a capture
// responsive-fragment hook. Each frame is still an ordinary container: the
// readable form lowers it to a native core/group. Its static data and aria
// attributes, and the tabindex of a box that takes the focus itself,
// render from the block's runtime metadata, and author rules
// reading them also address the selector marker the group carries.
$css = '<style>'
    . '[data-mesh-id=f-grid]{display:grid;gap:8px}'
    . '.submit-box[aria-disabled=false] .send{color:rgb(1,2,3)}'
    . '</style>';
$field = static fn (string $id, string $label, string $name, string $type): string =>
    '<div id="' . $id . '" class="field ' . $id . '" data-blocks-engine-capture-responsive-fragment="' . $id . '">'
    . '<label for="in-' . $id . '">' . $label . '</label>'
    . '<div class="frame"><input id="in-' . $id . '" name="' . $name . '" type="' . $type . '" required></div>'
    . '</div>';
$html = '<html><head>' . $css . '</head><body><form id="news" class="news-form" method="post">'
    . '<div data-mesh-id="f-inline" data-testid="inline-content">'
    . '<div data-mesh-id="f-grid" data-testid="mesh-container-content">'
    . $field('first', 'First name', 'first-name', 'text')
    . $field('mail', 'Email', 'email', 'email')
    . '<div class="choices" tabindex="-1"><p>Pick a day</p><label><input type="checkbox" name="day" value="mon"> Monday</label></div>'
    . '<div id="submit-box" class="submit-box" aria-disabled="false" data-blocks-engine-capture-responsive-fragment="submit-box">'
    . '<button class="send" type="submit">Subscribe</button></div>'
    . '</div></div></form></body></html>';
$result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $html)))->toArray();
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

$form = null;
foreach ($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array() as $declaration) {
    if ('forms' === ($declaration['type'] ?? null)) $form = $declaration['payload']['entities'][0] ?? null;
}
$assert(null !== $form, 'Compiler emits the forms runtime declaration.');
$assert(array('first-name', 'email') === array_column(array_slice($form['controls'] ?? array(), 0, 2), 'name'), 'Runtime controls retain source order and names.');

$readable = array();
$find = static function (array $value) use (&$find, &$readable): void {
    if ('html_form_fallback' === ($value['diagnostic_code'] ?? null)) $readable = $value['readable_blocks'] ?? array();
    foreach ($value as $child) if (is_array($child)) $find($child);
};
$find($result);
$assert(array() !== $readable, 'Compiler emits the readable form blocks.');

$byClass = array();
$shells = array();
$walk = static function (array $tree) use (&$walk, &$byClass, &$shells): void {
    foreach ($tree as $block) {
        if (str_ends_with((string) ($block['blockName'] ?? ''), '/layout-shell')) {
            $shells[] = (string) ($block['attrs']['wrappers'][0]['attributes']['class'] ?? '');
        }
        foreach (preg_split('/\s+/', trim((string) ($block['attrs']['className'] ?? ''))) ?: array() as $class) $byClass[$class] ??= $block;
        $walk($block['innerBlocks'] ?? array());
    }
};
$walk($readable);

// Only the provider-replaced control frames remain shells.
$assert(array('frame', 'frame') === $shells, 'No field box, submit box or layout frame is a layout shell: ' . json_encode($shells));

foreach (array('first', 'mail') as $id) {
    $box = $byClass[$id] ?? array();
    $assert('core/group' === ($box['blockName'] ?? null), $id . ' field box is a native group.');
    $assert($id === ($box['attrs']['anchor'] ?? null), $id . ' field box keeps its id as the anchor.');
    $assert(str_contains($box['innerContent'][0] ?? '', 'id="' . $id . '"') && str_contains($box['innerContent'][0] ?? '', 'field ' . $id), $id . ' field box saves its id and class.');
    $assert($id === ($box['attrs']['metadata']['blocksEngineRuntimeAttributes']['data-blocks-engine-capture-responsive-fragment'] ?? null), $id . ' field box renders its capture hook.');
    // The caption beside the control's frame keeps its source position.
    $assert(str_ends_with((string) ($box['innerBlocks'][0]['blockName'] ?? ''), '/authored-label'), $id . ' field box keeps its caption before the control frame.');
    $assert(isset($box['innerBlocks'][1]['innerBlocks'][0]['form_control_index']), $id . ' field box retains the SSI control index.');
}

// A script focuses this box by its tabindex; the box is still a container.
$choices = $byClass['choices'] ?? array();
$assert('core/group' === ($choices['blockName'] ?? null) && array('tabindex' => '-1') === ($choices['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null), 'A focusable box is a native group that renders its tabindex: ' . json_encode($choices['attrs'] ?? null));

$submit = $byClass['submit-box'] ?? array();
$assert('core/group' === ($submit['blockName'] ?? null), 'The submit box is a native group.');
$runtime = $submit['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? array();
$assert('false' === ($runtime['aria-disabled'] ?? null) && 'submit-box' === ($runtime['data-blocks-engine-capture-responsive-fragment'] ?? null), 'The submit box renders its aria state and capture hook: ' . json_encode($runtime));
$assert(str_contains(json_encode($submit['innerBlocks'] ?? array()) ?: '', 'submit'), 'The submit button stays inside its box.');

// The grid frame keeps its author layout through the attribute marker.
$grid = null;
foreach ($byClass as $class => $block) {
    if (str_starts_with($class, 'blocks-engine-attribute-') && 'core/group' === ($block['blockName'] ?? null) && 4 === count($block['innerBlocks'] ?? array())) $grid = array($class, $block);
}
$assert(null !== $grid, 'The grid frame is a native group carrying its attribute marker.');
[$marker, $gridBlock] = $grid;
$assert(array('data-mesh-id' => 'f-grid', 'data-testid' => 'mesh-container-content') === ($gridBlock['attrs']['metadata']['blocksEngineRuntimeAttributes'] ?? null), 'The grid frame renders its builder data hooks from runtime metadata.');
$css = json_encode($result, JSON_UNESCAPED_SLASHES) ?: '';
$assert(1 === preg_match('/\.' . preg_quote($marker, '/') . '\)?(?::not\([^)]*\))?\{display:grid;gap:8px\}/', $css), 'The grid rule addresses the marker the native group carries.');

echo "Attributed form wrapper group contract passed.\n";
