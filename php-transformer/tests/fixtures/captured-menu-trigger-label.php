<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

/** A named menu button that opens an existing in-place panel; the capture recorded the label it shows while open. */
return static function (?string $label, string $text = '☰'): array {
    $evidence = null === $label ? '' : ' data-blocks-engine-capture-dialog-trigger-label="' . htmlspecialchars($label, ENT_QUOTES) . '"';
    $panel = htmlspecialchars('{"resting":{"style":null,"class":"links data-blocks-engine-capture-dropdown","hidden":false},"opened":{"style":"display: grid;","class":"links shown data-blocks-engine-capture-dropdown"}}', ENT_QUOTES);

    $state = htmlspecialchars('{"html":"<a href=\\"#work\\">Work</a><a href=\\"#about\\">About</a>","style":"display: grid;","class":"links shown data-blocks-engine-capture-dropdown"}', ENT_QUOTES);

    $receipt = array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'websiteRoot' => 'website', 'entrypoint' => 'website/index.html', 'routes' => array(array('url' => 'https://example.test/', 'path' => 'website/index.html')));
    $open = '<nav id="links" class="links shown" style="display: grid !important; visibility: visible !important;"><a href="#work">Work</a><a href="#about">About</a></nav>';
    $states = array('schema' => 'blocks-engine-capture/captured-interactions/v3', 'pages' => array(array('sourceUrl' => 'https://example.test/', 'components' => array(array(
        'selector' => '#toggle', 'kind' => 'menu', 'initial' => 'closed', 'status' => 'captured',
        'states' => array(
            array('id' => 'closed', 'html' => '<button id="toggle" class="toggle" aria-label="Menu" aria-expanded="false" aria-controls="links">' . $text . '</button><nav id="links" class="links"><a href="#work">Work</a><a href="#about">About</a></nav>'),
            array('id' => 'open', 'html' => $open, 'evidence' => array('status' => 'captured',
                'trigger' => array('selector' => '#toggle', 'tag' => 'button', 'id' => 'toggle', 'ariaHaspopup' => '', 'ariaControls' => 'links', 'label' => 'Menu'),
                'dialog' => array('selector' => '#links', 'tag' => 'nav', 'id' => 'links', 'role' => 'menu', 'ariaModal' => false, 'presentation' => 'dropdown', 'html' => $open, 'restingInline' => true))),
        ),
        'transitions' => array(array('from' => 'closed', 'to' => 'open', 'trigger' => array('selector' => '#toggle', 'action' => 'click'))),
    )))));

    return (new ArtifactCompiler())->compile(array('entrypoint' => 'website/index.html', 'files' => array('capture-receipt.json' => json_encode($receipt), 'interaction-states.json' => json_encode($states), 'website/index.html' => '<!doctype html><html><head><meta charset="utf-8"><title>Neutral</title><style>'
        . 'header{display:flex;position:relative}.toggle{display:none;width:48px;height:48px}.links{display:flex;gap:16px}'
        . '@media(max-width:700px){.toggle{display:block}.links{display:none}.links.shown{display:grid;position:absolute;top:48px;left:0}}</style><script data-blocks-engine-capture-disclosure-runtime="true">' . file_get_contents(__DIR__ . '/capture-disclosure-trigger-runtime.js') . '</script></head><body><header><a href="/">Example Studio</a>'
        . '<button id="toggle" class="toggle" aria-label="Menu" aria-expanded="false" aria-controls="links" data-blocks-engine-capture-dialog-trigger="links" aria-haspopup="menu" data-blocks-engine-capture-disclosure-label="Menu" data-blocks-engine-capture-dialog-panel-state="' . $state . '"' . $evidence . '>' . $text . '</button>'
        . '<nav id="links" class="links data-blocks-engine-capture-dropdown" data-blocks-engine-capture-existing-panel="' . $panel . '" data-blocks-engine-capture-resting-panel="" data-blocks-engine-capture-observed-placement="true" data-blocks-engine-capture-dialog-panel="links"><a href="#work">Work</a><a href="#about">About</a></nav>'
        . '</header><main><h1>Neutral page</h1><section id="work"><h2>Work</h2><p>Work text.</p></section><section id="about"><h2>About</h2><p>About text.</p></section></main></body></html>')))->toArray();
};
