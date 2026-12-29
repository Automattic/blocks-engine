<?php
declare(strict_types=1);

/** A button whose press adds a class to a panel that stays visible; the class reveals the panel's later items. */
$topics = '';
foreach (array('Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot') as $topic) $topics .= '<details><summary>' . $topic . '</summary><p>About ' . $topic . '.</p></details>';
$trigger = static fn (string $expanded, string $label): string => '<button id="toggle" aria-expanded="' . $expanded . '" aria-controls="topics">' . $label . '</button>';
$panel = static fn (string $attributes): string => '<div id="topics"' . $attributes . '>' . $topics . '</div>';
$html = '<!doctype html><html><head><title>Topics</title><style>#topics{display:grid;gap:12px}#topics:not(.expanded) details:nth-child(n+3){display:none}#toggle{padding:8px}</style></head><body><main><h1>Topics</h1><div class="bar"><h2>Guides</h2>'
    . str_replace('<button', '<button data-blocks-engine-capture-component-disclosure="0"', $trigger('false', 'Show every topic')) . '</div>' . $panel('')
    . '</main></body></html>';
$component = array(
    'selector' => '#toggle', 'kind' => 'disclosure', 'initial' => 'closed', 'status' => 'captured',
    'states' => array(
        array('id' => 'closed', 'html' => $trigger('false', 'Show every topic') . str_replace('<p>', '<p onclick="note()">', $panel(''))),
        array('id' => 'open', 'html' => $trigger('true', 'Show fewer topics') . $panel(' class="expanded" style="display: grid !important; visibility: visible !important;"')),
    ),
    'transitions' => array(
        array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '#toggle', 'action' => 'click')),
        array('from' => 'open', 'to' => 'closed', 'trigger' => array('selector' => '#toggle', 'action' => 'click')),
    ),
);

return array('html' => $html, 'component' => $component, 'compile' => static function (string $html, array $component): array {
    return (new Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array(
        'website/index.html' => $html,
        'capture-receipt.json' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html'))), JSON_THROW_ON_ERROR),
        'interaction-states.json' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v3', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => array($component)))), JSON_THROW_ON_ERROR),
    )))->toArray();
});
