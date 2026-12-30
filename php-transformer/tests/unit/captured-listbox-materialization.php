<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$source = '<html><body><main><button role="combobox" aria-expanded="false">Select country</button></main></body></html>';
$dialog = '<div role="listbox"><div role="option" aria-selected="false">Afghanistan</div><div role="option" aria-selected="false">Canada</div></div>';
$compile = static function (string $page, array $trigger, string $dialog): array {
    return (new ArtifactCompiler())->compile(array(
        'entrypoint' => 'website/registration/index.html',
        'files' => array(
            array('path' => 'website/registration/index.html', 'content' => $page),
            array('path' => 'capture-receipt.json', 'content' => json_encode(array(
                'schema' => 'blocks-engine-capture/capture-receipt/v1',
                'routes' => array(array('url' => 'https://example.test/registration', 'path' => 'website/registration/index.html')),
            ), JSON_UNESCAPED_SLASHES)),
            array('path' => 'interaction-states.json', 'content' => json_encode(array(
                'schema' => 'blocks-engine-capture/captured-interactions/v2',
                'pages' => array(array(
                    'sourceUrl' => 'https://example.test/registration',
                    'components' => captured_components(array(array(
                        'status' => 'captured',
                        'trigger' => $trigger,
                        'dialog' => array('role' => 'listbox', 'html' => $dialog, 'htmlBytes' => strlen($dialog), 'htmlTruncated' => false),
                    ))),
                )),
            ), JSON_UNESCAPED_SLASHES)),
        ),
    ))->toArray();
};
$result = $compile($source, array('selector' => 'body > main > button', 'tag' => 'button', 'role' => 'combobox', 'label' => 'Select country'), $dialog);

$markup = (string) ($result['serialized_blocks'] ?? '');
$assert(in_array($result['status'] ?? null, array('success', 'success_with_warnings'), true), 'captured listbox artifact compiles successfully');
$assert(str_contains($markup, 'blocksEngineSelect'), 'projected listbox uses an editable core option list');
$assert(!str_contains($markup, 'wp:details'), 'projected listbox is not materialized as a disclosure');
$assert(3 === substr_count($markup, 'blocksEngineSelectOption'), 'placeholder and captured options are retained');
$assert(str_contains($markup, '"placeholder":true') && str_contains($markup, '>Select country</li>'), 'unselected trigger retains its placeholder state');

// A capture that already keeps the popup beside its trigger pairs them itself.
// The recorded opening of that trigger must not break the pair, or the popup's
// options become page text and the trigger loses its label and native select.
$popup = '<div role="listbox"><div role="option" aria-selected="false">Consultation</div><div role="option" aria-selected="false">Training</div></div>';
$paired = '<html><body><main><form><div><label>Service of interest</label>'
    . '<button type="button" role="combobox" data-blocks-engine-capture-listbox-trigger="0">Select a service</button>'
    . '<div hidden data-blocks-engine-capture-listbox-panel="0">' . $popup . '</div>'
    . '<select aria-hidden="true" tabindex="-1"><option value="c">Consultation</option><option value="t">Training</option></select></div>'
    . '<label>Name<input name="name"></label><button type="submit">Send</button></form></main></body></html>';
$plan = $compile($paired, array('selector' => 'body > main > form > div > button', 'tag' => 'button', 'role' => 'combobox', 'label' => 'Select a service'), $popup)['source_reports']['wordpress_site_plan'];
$forms = array_values(array_filter($plan['runtime_declarations'], static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? '')));
$trigger = array_values(array_filter($forms[0]['payload']['entities'][0]['controls'] ?? array(), static fn (array $control): bool => 'combobox' === ($control['role'] ?? '')))[0] ?? array();
$assert('Service of interest' === ($trigger['label'] ?? null), 'a dropdown the capture paired keeps its field label');
$assert('' !== ($trigger['choice_source_selector'] ?? '') && array('c', 't') === array_column($trigger['options'], 'value'), 'a dropdown the capture paired keeps its native select');

// A dropdown named by a separate caption and aria-label has no label box of its
// own: the caption stays on the page, so a provider must not print it again.
$named = str_replace(
    array('<label>Service of interest</label>', '>Select a service<'),
    array('<div id="caption">Service of interest<span aria-hidden="true">*</span></div>', ' aria-label="Service of interest" aria-labelledby="caption"><span>Select a service</span><'),
    $paired
);
$controls = static function (string $page) use ($compile, $popup): array {
    $plan = $compile($page, array('selector' => 'body > main > form > div > button', 'tag' => 'button', 'role' => 'combobox', 'label' => 'Service of interest'), $popup)['source_reports']['wordpress_site_plan'];
    $forms = array_values(array_filter($plan['runtime_declarations'], static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? '')));
    return array_values(array_filter($forms[0]['payload']['entities'][0]['controls'] ?? array(), static fn (array $control): bool => 'combobox' === ($control['role'] ?? '')))[0] ?? array();
};
$trigger = $controls($named);
$assert('Service of interest' === ($trigger['label'] ?? null) && 'Select a service' === ($trigger['visible_text'] ?? null), 'a dropdown named by aria-label reports its name and what it shows');
$assert(false === ($trigger['label_visible'] ?? null), 'a dropdown named by aria-label has no label box of its own');
$assert(! isset($controls($paired)['label_visible']), 'a dropdown with a label element keeps its label box');

// A provider draws the dropdown as a native select, so its graph states the
// empty value box's padding and the source arrow. Without captured choices the
// control stays a button that holds its own icon.
$drawn = str_replace('>Select a service<', ' style="padding:0 12px"><span style="display:block;padding:8px 0"></span><svg width="24" height="24" viewBox="0 0 24 24"><path d="M5 9h14l-7 7z"/></svg><', $paired);
$styles = static function (string $page) use ($compile, $popup): array {
    $plan = $compile($page, array('selector' => 'body > main > form > div > button', 'tag' => 'button', 'role' => 'combobox', 'label' => ''), $popup)['source_reports']['wordpress_site_plan'];
    $forms = array_values(array_filter($plan['runtime_declarations'], static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? '')));
    return $forms[0]['payload']['entities'][0]['presentation_graph']['controls'][0]['control']['styles'] ?? array();
};
$row = $styles($drawn);
$assert('8px 12px' === ($row['padding'] ?? null) && 'none' === ($row['appearance'] ?? null) && 'right 12px center' === ($row['background_position'] ?? null), 'a captured dropdown reports its value box and arrow');

fwrite(STDOUT, "Captured listbox materialization passed\n");
