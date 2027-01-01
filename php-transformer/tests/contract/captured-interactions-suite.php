<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator;

$capturedDialog = $compiler->compile(array(
    'site' => array('name' => 'Captured Dialog Site', 'slug' => 'captured-dialog-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<header class="data-blocks-engine-capture-semantic-header"><nav aria-label="Primary"><a class="brand" href="/">Home</a><a class="contact" role="button" aria-haspopup="dialog" data-popupid="contact">Contact</a><a class="about" href="/about/">About</a></nav></header><main><form action="/directory"><label>Location<input name="location"></label><button type="submit">Filter</button></form></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(array(
                    'status' => 'captured',
                    'trigger' => array('selector' => 'body > header > nav > a:nth-of-type(2)', 'tag' => 'a', 'ariaHaspopup' => 'dialog', 'dataBindings' => array('data-popupid' => 'contact')),
                    'dialog' => array(
                        'html' => '<div role="dialog" aria-label="Contact" style="opacity: 1; --panel-Background: #fff;"><form action="https://provider.example/forms"><label>Name<input name="name"></label><script>window.provider=true</script></form></div>',
                        'htmlBytes' => strlen('<div role="dialog" aria-label="Contact" style="opacity: 1; --panel-Background: #fff;"><form action="https://provider.example/forms"><label>Name<input name="name"></label><script>window.provider=true</script></form></div>'),
                        'htmlTruncated' => false,
                    ),
                ))),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$assert(1 === ($capturedDialog['source_reports']['captured_interactions']['projected_dialog_count'] ?? null), 'captured interaction reports project one matched dialog');
$assert(str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), '"blocksEngineDialog"'), 'captured dialogs serialize as editable core Groups');
$assert(str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), '"tagName":"dialog"') && str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), '"data-blocks-engine-triggers":'), 'captured dialog block preserves native dialog and trigger linkage');
$assert(1 === preg_match('/<!-- wp:navigation-link [^>]*"anchor":"blocks-engine-dialog-trigger-[a-f0-9]{16}-1"/', (string) ($capturedDialog['serialized_blocks'] ?? '')), 'captured dialog trigger identity survives navigation-link conversion', (string) ($capturedDialog['serialized_blocks'] ?? ''));
$assert(! str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), 'provider.example') && ! str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), 'window.provider'), 'captured dialogs remove provider endpoints and executable source code');
$assert(str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), '<!-- wp:ssi-captured-dialog-site/authored-native-form') && str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), 'action="/directory"'), 'ordinary static GET siblings retain the native form owner');
$capturedDialogBlocks = $capturedDialog['source_reports']['companion_plugin_payload']['blocks'] ?? array();
$capturedDialogBlock = current(array_filter($capturedDialogBlocks, static fn(array $block): bool => 'captured-dialog' === ($block['name'] ?? ''))) ?: array();
$assert(array() === $capturedDialogBlock, 'Core dialog Groups require no companion block');
$assert(str_contains(Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CapturedDialogRuntime::bootstrap(), 'showModal'), 'Core dialog runtime carries scoped native dialog behavior');
$capturedDialogForms = array_values(array_filter($capturedDialog['source_reports']['artifact']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? '') && 'forms' === ($declaration['type'] ?? '')));
$assert(1 === count($capturedDialogForms), 'captured dialog forms continue through the generic form materialization declaration');
$assert(str_contains((string) ($capturedDialog['serialized_blocks'] ?? ''), '"style":"--panel-Background:#fff;"'), 'the dialog keeps the custom properties its source panel sets on itself', (string) ($capturedDialog['serialized_blocks'] ?? ''));

$selectableAlpha = '<div><h2>Alpha</h2><p>Alpha specification details</p></div>';
$selectableBeta = '<div><h2>Beta</h2><p>Beta specification details</p></div>';
$selectableFailed = array(
    'status' => 'click-failed',
    'kind' => 'selectable-set',
    'trigger' => array('selector' => 'body > main > div > button:nth-of-type(3)', 'tag' => 'button', 'label' => 'Gamma', 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => '', 'htmlBytes' => 0, 'htmlTruncated' => false),
    'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 3, 'index' => 2),
);
$capturedSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Selectable Set Site', 'slug' => 'captured-selectable-set-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div><button type="button">Alpha</button><button type="button">Beta</button></div><div><p>Select an item to view details</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 3, 'index' => 0),
                    ),
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 3, 'index' => 1),
                    ),
                    $selectableFailed,
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$selectableMarkup = (string) ($capturedSelectableSet['serialized_blocks'] ?? '');
$assert(1 === ($capturedSelectableSet['source_reports']['captured_interactions']['projected_selectable_set_count'] ?? null), 'captured interaction reports project one selectable set');
$assert(str_contains($selectableMarkup, '<!-- wp:tabs'), 'captured selectable sets serialize as native core/tabs');
$assert(str_contains($selectableMarkup, '<!-- wp:tab-list') && str_contains($selectableMarkup, '<!-- wp:tab-panel'), 'the tabs family keeps an editable tab list and per-member panels');
$assert(str_contains($selectableMarkup, 'Alpha specification details') && str_contains($selectableMarkup, 'Beta specification details'), 'every captured member region remains in the block tree');
$assert(str_contains($selectableMarkup, '"label":"Alpha"') && str_contains($selectableMarkup, '"label":"Beta"'), 'member labels remain editable tab attributes');
$assert(! str_contains($selectableMarkup, 'Select an item to view details'), 'the frozen placeholder does not survive projection');
$assert(! str_contains($selectableMarkup, 'Gamma'), 'click-failed members do not become tabs');
$assert(array() === (new CanonicalSaveShapeValidator())->findings($capturedSelectableSet['blocks'] ?? array()), 'captured selectable-set tabs retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($capturedSelectableSet['blocks'] ?? array())['status'] ?? ''), 'captured selectable-set tabs remain Gutenberg-valid');
$assert(! str_contains($selectableMarkup, 'blocks-engine-tablist-visually-hidden'), 'a distinct source trigger row keeps a visible tab list');

$triggerRowSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Trigger Row Selectable Set Site', 'slug' => 'captured-trigger-row-selectable-set-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div class="step-row"><button type="button">Alpha</button><button type="button">Beta</button></div><div class="detail"><p>Select an item to view details</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 0),
                    ),
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 1),
                    ),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$triggerRowMarkup = (string) ($triggerRowSelectableSet['serialized_blocks'] ?? '');
$assert(str_contains($triggerRowMarkup, '<!-- wp:tab-list') && str_contains($triggerRowMarkup, 'role="tablist"'), 'a classed trigger row still serializes as core/tab-list');
$assert(1 === preg_match('/<div class="wp-block-tab-list step-row[ "]/', $triggerRowMarkup), 'the projected tab-list carries the source trigger row class');
$assert(1 !== preg_match('/<div class="wp-block-tab-list[^"]*blocks-engine-source-div-/', $triggerRowMarkup), 'the tab-list does not inherit a source-div marker from the region it was inserted into');
$assert(! str_contains($triggerRowMarkup, 'data-blocks-engine-tablist-row'), 'the trigger-row identity is a projection seam and does not serialize');
$assert(! str_contains($triggerRowMarkup, '<!-- wp:button'), 'the source trigger row is replaced by the tab-list rather than kept as duplicate buttons');
$assert(array() === (new CanonicalSaveShapeValidator())->findings($triggerRowSelectableSet['blocks'] ?? array()), 'trigger-row selectable-set tabs retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($triggerRowSelectableSet['blocks'] ?? array())['status'] ?? ''), 'trigger-row selectable-set tabs remain Gutenberg-valid');

$ariaTriggerRowSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Aria Trigger Row Site', 'slug' => 'captured-aria-trigger-row-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div class="step-row" role="tablist"><button type="button" role="tab" aria-selected="true">Alpha</button><button type="button" role="tab" aria-selected="false">Beta</button></div><div class="detail"><p>Select an item to view details</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 0),
                    ),
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 1),
                    ),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$ariaTriggerRowMarkup = (string) ($ariaTriggerRowSelectableSet['serialized_blocks'] ?? '');
$assert(1 === substr_count($ariaTriggerRowMarkup, '<!-- wp:tab-list'), 'a source trigger row that is already role=tablist becomes the one tab-list');
$assert(! str_contains($ariaTriggerRowMarkup, '<!-- wp:button'), 'a role=tablist source trigger row is not kept as a second, dead row of buttons');

$pillSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Pill Tabs Site', 'slug' => 'captured-pill-tabs-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div class="step-row" role="tablist"><button type="button" role="tab" aria-selected="true" data-state="active" style="padding:12px;border-radius:8px;background-color:#497969;color:#ffffff">Alpha</button><button type="button" role="tab" aria-selected="false" data-state="inactive" style="padding:12px;border-radius:8px;color:#737373">Beta</button></div><div class="detail"><p>Select an item to view details</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 0)),
                    array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 1)),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$pillCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $pillSelectableSet['assets'] ?? array()));
$assert(1 === preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+ button\{[^}]*border-radius:8px[^}]*\}/', $pillCss), 'plain-text source triggers still carry their box styling onto the tab buttons');
$assert(1 === preg_match('/button\[aria-selected="true"\]\{[^}]*background-color:#497969[^}]*\}/', $pillCss), 'the selected source trigger look is carried onto the selected tab');
$assert(1 !== preg_match('/button\{[^}]*background-color:#497969/', $pillCss), 'the selected look is not applied to every tab');

// #3055: the source marks the selected trigger only by a class toggled by JS,
// and its row scrolls sideways instead of wrapping.
$classMarkedMember = static function (int $index, string $label, string $text): array {
    $html = '<p>' . $text . '</p>';
    return array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(' . ($index + 1) . ')', 'tag' => 'button', 'label' => $label, 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $html, 'htmlBytes' => strlen($html), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 3, 'index' => $index));
};
$classMarkedSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Class Marked Tabs Site', 'slug' => 'captured-class-marked-tabs-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<html><head><style>.row{display:flex;gap:8px;overflow-x:auto}.btn{padding:8px 16px;border:1px solid #ddd;background:#fff;color:#111;white-space:nowrap;flex-shrink:0}.btn.on{background:#123;color:#fff;border-color:#123}</style></head><body><main><div class="row" role="tablist"><button class="btn on" data-tab="a">01. First option</button><button class="btn" data-tab="b">02. Second option</button><button class="btn" data-tab="c">03. Third option</button></div><div id="a">Panel A</div><div id="b" hidden>Panel B</div><div id="c" hidden>Panel C</div></main></body></html>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    $classMarkedMember(0, '01. First option', 'Panel A'),
                    $classMarkedMember(1, '02. Second option', 'Panel B'),
                    $classMarkedMember(2, '03. Third option', 'Panel C'),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$classMarkedMarkup = (string) ($classMarkedSelectableSet['serialized_blocks'] ?? '');
$classMarkedCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $classMarkedSelectableSet['assets'] ?? array()));
$assert(1 === substr_count($classMarkedMarkup, '<!-- wp:tab-list') && 3 === substr_count($classMarkedMarkup, '<!-- wp:tab-panel '), 'a class-marked tab row still becomes native core/tabs');
$classMarkedButtons = preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+ button\{([^}]*)\}/', $classMarkedCss, $classMarkedButtonMatch) ? $classMarkedButtonMatch[1] : '';
$assert(1 === preg_match('/(?:^|;)background(?:-color)?:#fff(?:;|$)/', $classMarkedButtons) && 3 === substr_count($classMarkedMarkup, '<button class="has-text-color" style="color:#111" type="button" role="tab">') && str_contains($classMarkedButtons, '#ddd') && ! str_contains($classMarkedButtons, '#123'), 'class-marked inactive tabs paint the unselected source look (#fff, #111, #ddd)', $classMarkedCss);
// #3066: the source triggers keep their labels on one line and refuse to
// shrink inside the scrolling row; the tab buttons must too.
$assert(1 === preg_match('/(?:^|;)white-space:nowrap(?:;|$)/', $classMarkedButtons) && 1 === preg_match('/(?:^|;)flex-shrink:0(?:;|$)/', $classMarkedButtons), 'tab buttons carry the source trigger white-space:nowrap and flex-shrink:0', $classMarkedCss);
$classMarkedActive = preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+ button\[aria-selected="true"\]\{([^}]*)\}/', $classMarkedCss, $classMarkedActiveMatch) ? $classMarkedActiveMatch[1] : '';
$assert(1 === preg_match('/(?:^|;)background(?:-color)?:#123(?:;|$)/', $classMarkedActive) && 1 === preg_match('/(?:^|;)color:#fff !important(?:;|$)/', $classMarkedActive) && 1 === preg_match('/(?:^|;)border-color:#123(?:;|$)/', $classMarkedActive), 'the trigger visible at rest paints the selected source look (#123)', $classMarkedCss);
$assert(1 === preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+ button\[aria-selected="true"\]::before\{display:none\}/', $classMarkedCss), 'core\'s selected-tab underline is hidden when the source selected trigger draws none', $classMarkedCss);
$assert(1 === preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+\{[^}]*flex-wrap:nowrap[^}]*\}/', $classMarkedCss), 'a horizontal source row that scrolled instead of wrapping keeps flex-wrap:nowrap', $classMarkedCss);

$keyedSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Keyed Tabs Site', 'slug' => 'captured-keyed-tabs-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div><button type="button">Alpha</button><button type="button">Beta</button></div><div><p>Select an item</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'tabKey' => 'alpha-key', 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 0)),
                    array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'tabKey' => 'beta-key', 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 1)),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$keyedMarkup = (string) ($keyedSelectableSet['serialized_blocks'] ?? '');
$assert(1 === substr_count($keyedMarkup, '<!-- wp:tab-list') && 2 === substr_count($keyedMarkup, '<!-- wp:tab-panel '), 'keyed tabs stay native core/tabs blocks');
$assert(str_contains($keyedMarkup, 'id="alpha-key"') && str_contains($keyedMarkup, 'id="beta-key"'), 'each tab panel carries its source key as its id so #key selects the tab in core Tabs');
$assert(! str_contains($keyedMarkup, 'blocks-engine-set-') || 1 !== preg_match('/id="blocks-engine-set-[^"]*-panel-/', $keyedMarkup), 'keyed panels do not keep generated ids');

$stretchSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Stretch Tabs Site', 'slug' => 'captured-stretch-tabs-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div class="step-row" style="display:flex;gap:8px"><button type="button" style="display:flex;flex:1 1 0%;min-width:200px;padding:12px"><span>Alpha</span></button><button type="button" style="display:flex;flex:1 1 0%;min-width:200px;padding:12px"><span>Beta</span></button></div><div class="detail"><p>Select an item to view details</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 0)),
                    array('status' => 'captured', 'kind' => 'selectable-set', 'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'ariaHaspopup' => '', 'dataBindings' => array()), 'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false), 'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 1)),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$stretchCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $stretchSelectableSet['assets'] ?? array()));
$assert(1 === preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+\{[^}]*flex-grow:1;[^}]*flex-basis:0%[^}]*\}/', $stretchCss), 'a stretching source trigger puts flex-grow and flex-basis on the tab list, which core tab buttons inherit');
$assert(1 !== preg_match('/ button\{[^}]*flex-grow:/', $stretchCss) && 1 !== preg_match('/ button\{[^}]*flex-basis:/', $stretchCss) && 1 !== preg_match('/ button\{[^}]*[; ]flex:/', $stretchCss), 'the stretch is not set on the buttons, where core overrides it with inherit !important');

$sideBySideActive = '<div class="panel"><h2>Gamma</h2><p>Gamma specification details</p></div>';
$sideBySideTrigger = static fn(int $index, string $label, string $html, int $size): array => array(
    'status' => 'captured',
    'kind' => 'selectable-set',
    'trigger' => array('selector' => 'body > main > div > ul > li:nth-of-type(' . ($index + 1) . ') > button', 'tag' => 'button', 'label' => $label, 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('selector' => 'body > main > div > div:nth-of-type(1)', 'tag' => 'div', 'html' => $html, 'htmlBytes' => strlen($html), 'htmlTruncated' => false),
    'set' => array('selector' => 'body > main > div > ul', 'size' => $size, 'index' => $index),
);
// The source lays a detail region and a trigger list side by side in one grid; the
// last member is the one active at load, so capture never clicked it.
$sideBySideSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Side By Side Selectable Set Site', 'slug' => 'captured-side-by-side-selectable-set-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div class="split" style="display:grid;grid-template-columns:1fr 1fr"><div>' . $sideBySideActive . '</div><ul class="items"><li><button type="button" style="display:flex;gap:1rem;width:100%;padding:1rem;border:1px solid #333"><span class="num">0<!---->1</span><span class="name">Alpha</span></button></li><li style="margin-top:.5rem"><button type="button" style="display:flex;gap:1rem;width:100%;padding:1rem;border:1px solid #333"><span class="num">0<!---->2</span><span class="name">Beta</span></button></li><li style="margin-top:.5rem"><button type="button" style="display:flex;gap:1rem;width:100%;padding:1rem;border:1px solid #333"><span class="num">0<!---->3</span><span class="name">Gamma</span></button></li></ul></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    $sideBySideTrigger(0, '01Alpha', $selectableAlpha, 3),
                    $sideBySideTrigger(1, '02Beta', $selectableBeta, 3),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$sideBySideMarkup = (string) ($sideBySideSelectableSet['serialized_blocks'] ?? '');
$assert(1 === preg_match('/"label":"03 Gamma"/', $sideBySideMarkup) && str_contains($sideBySideMarkup, 'Gamma specification details'), 'the member active at load keeps its content as an editable tab even though capture never clicked it');
$assert(str_contains($sideBySideMarkup, '"label":"01 Alpha"') && ! str_contains($sideBySideMarkup, '0 1'), 'a label split by hydration comment nodes reads as one word');
$assert(1 === preg_match('/<!-- wp:tabs \{[^}]*"activeTabIndex":2/', $sideBySideMarkup), 'the tabs block opens on the member that was active in the source');
$assert(1 === preg_match('/<!-- wp:tabs \{[^}]*"className":"blocks-engine-tabs-flow blocks-engine-tabs-flow-list-last"/', $sideBySideMarkup), 'tabs that replaced a sibling region and trigger row add no layout box of their own');
$sideBySideCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $sideBySideSelectableSet['assets'] ?? array()));
$assert(1 === preg_match('/<button type="button" role="tab"><span class="num">01<\/span><span class="name">Alpha<\/span><\/button>/', $sideBySideMarkup), 'each tab keeps the trigger\'s number/title boxes as classed spans');
$assert(1 === preg_match('/\.wp-block-tab-list\.(blocks-engine-tab-list-[a-f0-9]+)\{flex-direction:column;flex-wrap:nowrap;align-items:stretch;row-gap:\.5rem\}/', $sideBySideCss), 'a vertical source trigger list stays a vertical stack with its row gap');
$assert(1 === preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+ button\{[^}]*display:flex[^}]*border:[^}]*\}/', $sideBySideCss), 'the source trigger box styling is carried onto the tab buttons');
$assert(str_contains($sideBySideCss, '.blocks-engine-tabs-flow{display:contents}'), 'the flow class dissolves the tabs wrapper box');
$assert(str_contains($sideBySideCss, '.blocks-engine-tabs-flow.blocks-engine-tabs-flow-list-last>.wp-block-tab-list{order:1}'), 'a list that followed its region in the source keeps that order');
$assert(array() === (new CanonicalSaveShapeValidator())->findings($sideBySideSelectableSet['blocks'] ?? array()), 'side-by-side selectable-set tabs retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($sideBySideSelectableSet['blocks'] ?? array())['status'] ?? ''), 'side-by-side selectable-set tabs remain Gutenberg-valid');

$regionLayoutSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Region Layout Selectable Set Site', 'slug' => 'captured-region-layout-selectable-set-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div class="step-row"><button type="button">Alpha</button><button type="button">Beta</button></div><div class="card-host" style="display:grid"><p>Select an item to view details</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(1)', 'tag' => 'button', 'label' => 'Alpha', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableAlpha, 'htmlBytes' => strlen($selectableAlpha), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 0),
                    ),
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div > button:nth-of-type(2)', 'tag' => 'button', 'label' => 'Beta', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $selectableBeta, 'htmlBytes' => strlen($selectableBeta), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => 1),
                    ),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$regionLayoutMarkup = (string) ($regionLayoutSelectableSet['serialized_blocks'] ?? '');
$assert(str_contains($regionLayoutMarkup, '<!-- wp:tabs'), 'a layout-classed region still serializes as core/tabs');
$assert(1 !== preg_match('/<!-- wp:tabs\s+\{[^}]*card-host/', $regionLayoutMarkup), 'the tabs wrapper JSON does not carry the shared region class');
$assert(1 !== preg_match('/<div class="wp-block-tabs[^"]*card-host/', $regionLayoutMarkup), 'the tabs wrapper does not inherit the shared region class');
$assert(1 !== preg_match('/<!-- wp:tabs\s+\{[^}]*"layout"/', $regionLayoutMarkup), 'the tabs wrapper does not inherit a layout attribute from the shared region');
$assert(1 !== preg_match('/<section[^>]*class="wp-block-tab-panel[^"]*card-host/', $regionLayoutMarkup), 'tab-panels do not inherit the shared region class either');
$assert(1 === preg_match('/<div class="wp-block-tab-list step-row[ "]/', $regionLayoutMarkup), 'the tab-list still carries the source trigger row class');
$assert(str_contains($regionLayoutMarkup, 'role="tab"') && str_contains($regionLayoutMarkup, 'role="tabpanel"'), 'projected tabs keep tab and tabpanel roles');
$assert(array() === (new CanonicalSaveShapeValidator())->findings($regionLayoutSelectableSet['blocks'] ?? array()), 'region-layout selectable-set tabs retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($regionLayoutSelectableSet['blocks'] ?? array())['status'] ?? ''), 'region-layout selectable-set tabs remain Gutenberg-valid');

// #3076: a form inside a captured tab panel keeps its box so rules that target
// the form's children (Tailwind space-y-*) keep spacing the fields.
$formPanel = static fn (string $title): string => '<div class="p-5"><h4 class="mb-4">' . $title . '</h4><form class="space-y-3" action="https://collect.example/subscribe" method="post" enctype="multipart/form-data" target="_blank" novalidate accept-charset="utf-8"><div class="form-field-a"><label>Name</label><input name="name"></div><div class="form-field-b"><label>Email</label><input name="email"></div><button type="submit" formaction="https://collect.example/alt">Send</button></form></div>';
$formSelectableState = static fn (int $index, string $label): array => array(
    'status' => 'captured',
    'kind' => 'selectable-set',
    'trigger' => array('selector' => 'body > main > div > button:nth-of-type(' . ($index + 1) . ')', 'tag' => 'button', 'label' => $label, 'ariaHaspopup' => '', 'dataBindings' => array()),
    'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $formPanel($label), 'htmlBytes' => strlen($formPanel($label)), 'htmlTruncated' => false),
    'set' => array('selector' => 'body > main > div:nth-of-type(1)', 'size' => 2, 'index' => $index),
);
$formSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Form Panel Selectable Set Site', 'slug' => 'captured-form-panel-selectable-set-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<html><head><style>.p-5{padding:1.25rem}.mb-4{margin-bottom:1rem}.space-y-3>:not([hidden])~:not([hidden]){margin-top:.75rem}</style></head><body><main><div><button type="button">Alpha</button><button type="button">Beta</button></div><div><p>Select an item to view details</p></div></main></body></html>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array('sourceUrl' => 'https://example.com/', 'components' => captured_components(array($formSelectableState(0, 'Alpha'), $formSelectableState(1, 'Beta'))))),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$formSelectableMarkup = (string) ($formSelectableSet['serialized_blocks'] ?? '');
$formSelectableCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $formSelectableSet['assets'] ?? array()));
$assert(str_contains($formSelectableMarkup, '<!-- wp:tabs') && 2 === substr_count($formSelectableMarkup, 'role="tabpanel"'), 'tab panels holding a form still serialize as native core/tabs');
$assert(2 === preg_match_all('/<form\b[^>]*class="[^"]*\bspace-y-3\b/', $formSelectableMarkup), 'each panel keeps the form box with its source class', $formSelectableMarkup);
$assert(1 !== preg_match('/<form\b[^>]*\b(?:action|method|enctype|target|novalidate|accept-charset)=?/i', $formSelectableMarkup) && ! str_contains($formSelectableMarkup, 'collect.example'), 'the kept form box drops its submission semantics');
$formPanelDocument = new DOMDocument();
$formPanelPrevious = libxml_use_internal_errors(true);
$formPanelDocument->loadHTML('<?xml encoding="UTF-8"><body>' . $formSelectableMarkup . '</body>');
libxml_clear_errors();
libxml_use_internal_errors($formPanelPrevious);
$formSecondFields = iterator_to_array((new DOMXPath($formPanelDocument))->query('//*[contains(concat(" ", normalize-space(@class), " "), " form-field-b ")]') ?: array());
$formSpacingSelectors = array();
if (preg_match_all('/(?:^|})([^{}]*\.space-y-3>[^{}]*)\{margin-top:\.75rem\}/', $formSelectableCss, $formSpacingRules)) {
    foreach ($formSpacingRules[1] as $formSpacingList) {
        foreach (explode(',', $formSpacingList) as $formSpacingSelector) {
            $formSpacingSelectors[] = trim($formSpacingSelector);
        }
    }
}
$formSecondFieldSpaced = 2 === count($formSecondFields) && array() !== $formSpacingSelectors;
foreach ($formSecondFields as $formSecondField) {
    $formSecondFieldSpaced = $formSecondFieldSpaced && array() !== array_filter(
        $formSpacingSelectors,
        static fn (string $selector): bool => $formSecondField instanceof DOMElement && (\Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::matches($formSecondField, \Automattic\BlocksEngine\PhpTransformer\Css\CssSelectorMatcher::parse($selector))['matches'] ?? false),
    );
}
$assert($formSecondFieldSpaced, 'the source space-y-3 field-spacing rule still resolves for the second field in every panel', implode("\n", $formSpacingSelectors));
$assert(array() === (new CanonicalSaveShapeValidator())->findings($formSelectableSet['blocks'] ?? array()), 'form-panel selectable-set tabs retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($formSelectableSet['blocks'] ?? array())['status'] ?? ''), 'form-panel selectable-set tabs remain Gutenberg-valid');

$graphicAlpha = '<div><h2>FR1</h2><p>Flower Room 1 specification</p></div>';
$graphicBeta = '<div><h2>FR2</h2><p>Flower Room 2 specification</p></div>';
$graphicSelectableSet = $compiler->compile(array(
    'site' => array('name' => 'Captured Graphic Selectable Set Site', 'slug' => 'captured-graphic-selectable-set-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><div><svg><g><text>FR1</text><text>1,530 ft²</text></g><g><text>FR2</text><text>1,530 ft²</text></g></svg></div><div><p>Select a zone</p></div></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html')),
        ), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array(
            'schema' => 'blocks-engine-capture/captured-interactions/v2',
            'pages' => array(array(
                'sourceUrl' => 'https://example.com/',
                'components' => captured_components(array(
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div:nth-of-type(1) > svg > g:nth-of-type(1)', 'tag' => 'g', 'label' => 'FR11,530 ft²', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $graphicAlpha, 'htmlBytes' => strlen($graphicAlpha), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1) > svg', 'size' => 2, 'index' => 0),
                    ),
                    array(
                        'status' => 'captured',
                        'kind' => 'selectable-set',
                        'trigger' => array('selector' => 'body > main > div:nth-of-type(1) > svg > g:nth-of-type(2)', 'tag' => 'g', 'label' => 'FR21,530 ft²', 'ariaHaspopup' => '', 'dataBindings' => array()),
                        'dialog' => array('selector' => 'body > main > div:nth-of-type(2)', 'tag' => 'div', 'html' => $graphicBeta, 'htmlBytes' => strlen($graphicBeta), 'htmlTruncated' => false),
                        'set' => array('selector' => 'body > main > div:nth-of-type(1) > svg', 'size' => 2, 'index' => 1),
                    ),
                )),
            )),
        ), JSON_UNESCAPED_SLASHES)),
    ),
))->toArray();
$graphicSelectableMarkup = (string) ($graphicSelectableSet['serialized_blocks'] ?? '');
$graphicSelectableCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $graphicSelectableSet['assets'] ?? array()));
$assert(str_contains($graphicSelectableMarkup, '<!-- wp:tabs') && str_contains($graphicSelectableMarkup, '<!-- wp:tab-list'), 'graphic-host selectable sets still serialize as native core/tabs');
$assert(str_contains($graphicSelectableMarkup, 'blocks-engine-tablist-visually-hidden'), 'graphic-host triggers hide the projected tab list without removing it');
$assert(str_contains($graphicSelectableCss, '.blocks-engine-tablist-visually-hidden{') && str_contains($graphicSelectableCss, 'clip:rect(0,0,0,0)') && ! str_contains($graphicSelectableCss, 'display:none'), 'the hidden tab list uses the visually-hidden clip pattern');
$assert(str_contains($graphicSelectableMarkup, 'FR1 1,530 ft') && str_contains($graphicSelectableMarkup, 'FR2 1,530 ft') && ! str_contains($graphicSelectableMarkup, 'FR11,530'), 'graphic-host tab labels keep element-separated source text');
$assert(str_contains($graphicSelectableMarkup, 'Flower Room 1 specification') && str_contains($graphicSelectableMarkup, 'Flower Room 2 specification'), 'graphic-host member panels remain editable block content');
$assert(array() === (new CanonicalSaveShapeValidator())->findings($graphicSelectableSet['blocks'] ?? array()), 'graphic-host selectable-set tabs retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($graphicSelectableSet['blocks'] ?? array())['status'] ?? ''), 'graphic-host selectable-set tabs remain Gutenberg-valid');

$choiceState = static function (int $index, string $html): array {
    return array(
        'status' => 'captured',
        'kind' => 'choice-group',
        'trigger' => array('selector' => 'body > main > form > div > button:nth-of-type(' . ($index + 1) . ')', 'tag' => 'button', 'ariaHaspopup' => '', 'dataBindings' => array()),
        'choiceGroup' => array(
            'group' => array('selector' => 'body > main > form > div', 'tag' => 'div', 'label' => 'Choose one', 'labelSelector' => 'body > main > form > label', 'formSelector' => 'body > main > form'),
            'choices' => array(
                array('index' => 0, 'selector' => 'body > main > form > div > button:nth-of-type(1)', 'tag' => 'button', 'value' => null),
                array('index' => 1, 'selector' => 'body > main > form > div > button:nth-of-type(2)', 'tag' => 'button', 'value' => null),
            ),
            'transition' => array('selectedIndex' => $index, 'selected' => array(null, null), 'html' => $html, 'htmlBytes' => strlen($html), 'htmlTruncated' => false),
            'replay' => 'activation-determined',
            'restoration' => 'verified',
            'coverage' => 'complete',
        ),
    );
};
$choiceGroupInput = array(
    'site' => array('name' => 'Captured Choice Group Site', 'slug' => 'captured-choice-group-site'),
    'entrypoint' => 'website/index.html',
    'files' => array(
        array('path' => 'website/index.html', 'content' => '<main><form action="/collect" method="post"><label>Choose one</label><div><button type="button">One</button><button type="button">Two</button></div><textarea name="comment"></textarea><button type="submit">Send</button></form></main>'),
        array('path' => 'capture-receipt.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/capture-receipt/v1', 'routes' => array(array('url' => 'https://example.com/', 'path' => 'website/index.html'))), JSON_UNESCAPED_SLASHES)),
        array('path' => 'interaction-states.json', 'content' => json_encode(array('schema' => 'blocks-engine-capture/captured-interactions/v2', 'pages' => array(array('sourceUrl' => 'https://example.com/', 'components' => captured_components(array(
            $choiceState(0, '<div class="choices"><button type="button"><span>One</span></button><button type="button"><span>Two</span></button></div>'),
            $choiceState(1, '<div class="choices"><button type="button"><span>One</span></button><button type="button"><span>Two</span></button></div>'),
        ))))), JSON_UNESCAPED_SLASHES)),
    ),
);
$choiceGroupArtifact = $compiler->compile($choiceGroupInput)->toArray();
$choiceMarkup = (string) ($choiceGroupArtifact['serialized_blocks'] ?? '');
$choiceConfig = \Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\CapturedChoiceGroupRuntime::bootstrap();
$choiceForms = array_values(array_filter($choiceGroupArtifact['source_reports']['artifact']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? '') && 'forms' === ($declaration['type'] ?? '')));
$assert(1 === ($choiceGroupArtifact['source_reports']['captured_interactions']['projected_choice_group_count'] ?? null), 'captured choice groups report one projected group');
$assert(! str_contains($choiceMarkup, 'captured-choice-group-site/captured-choice-group') && str_contains($choiceMarkup, 'blocksEngineChoiceGroup'), 'captured choice groups serialize as core Groups with captured behavior');
$assert(str_contains($choiceMarkup, 'One') && str_contains($choiceMarkup, 'Two'), 'choice group inner content remains in the editable block tree');
$assert(str_contains($choiceConfig, 'observed_choice_key') && str_contains($choiceConfig, 'source_value'), 'choice behavior carries observed identity without treating it as a source scalar');
$assert(str_contains($choiceConfig, 'bindings') && str_contains($choiceConfig, 'selectedIndex'), 'choice behavior carries bounded state bindings without replaying captured HTML');
$assert(1 === count($choiceForms) && 1 === count($choiceForms[0]['payload']['entities'] ?? array()), 'choice-group form association reaches the generic forms collection');
$choiceEntity = $choiceForms[0]['payload']['entities'][0] ?? array();
$assert(array_key_exists('selected_index', $choiceEntity['choice_groups'][0]['observed_transition'] ?? array()) && null === $choiceEntity['choice_groups'][0]['observed_transition']['selected_index'], 'choice-group form metadata does not infer an initial selection from the first transition');
$assert(array_key_exists('source_value', $choiceEntity['choice_groups'][0]['choices'][0] ?? array()) && null === $choiceEntity['choice_groups'][0]['choices'][0]['source_value'], 'generic form metadata preserves an unknown original choice value as null');
$assert(array() === (new CanonicalSaveShapeValidator())->findings($choiceGroupArtifact['blocks'] ?? array()), 'captured choice groups retain a canonical save shape');
$assert('pass' === ((new BlockValidityValidator())->validateBlocks($choiceGroupArtifact['blocks'] ?? array())['status'] ?? ''), 'captured choice groups remain Gutenberg-valid');

fwrite(STDOUT, "captured-interactions contract passed.\n");
