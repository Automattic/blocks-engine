<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\CompanionPluginPayload;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Generators\CopyToClipboardBlockGenerator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\RenderMetadataVocabulary;
use Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
        exit(1);
    }
};

$findCopy = static function (array $blocks) use (&$findCopy): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( is_string($block['blockName'] ?? null) && str_ends_with((string) $block['blockName'], '/copy-to-clipboard') ) {
            return $block;
        }
        // A text-label control is a core/button whose metadata holds the
        // payload (copy-button-core.php); read it through the same fields.
        $core = $block['attrs']['metadata'][RenderMetadataVocabulary::COPY_TO_CLIPBOARD] ?? null;
        if ( 'core/button' === ($block['blockName'] ?? null) && is_array($core) ) {
            return array( 'blockName' => 'core/button', 'attrs' => array_filter(array(
                'copyText' => $core['text'],
                'label' => trim(strip_tags((string) ($block['attrs']['text'] ?? $block['innerHTML'] ?? ''))),
                'ariaLabel' => (string) ($block['attrs']['ariaLabel'] ?? ''),
                'copiedAnnouncement' => $core['announcement'],
            ), static fn (string $value): bool => '' !== $value) );
        }
        $nested = $findCopy(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array());
        if ( null !== $nested ) {
            return $nested;
        }
    }

    return null;
};

$saveMarkup = static function (array $attrs): string {
    $definition = ( new CopyToClipboardBlockGenerator() )->definition('custom');
    $script     = (string) ($definition['assets']['index.js'] ?? '');
    $runner     = <<<'JS'
const vm = require( 'node:vm' );
let save;
const RawHTML = function RawHTML() {};
const context = {
    window: { wp: {
        blocks: { registerBlockType: ( name, settings ) => { save = settings.save; } },
        blockEditor: { RichText: {}, InspectorControls: {} },
        components: { PanelBody: {}, TextControl: {}, TextareaControl: {}, SelectControl: {}, ToggleControl: {} },
        element: {
            createElement: ( type, props, ...children ) => type === RawHTML ? ( children[0] ?? '' ) : { type, props, children },
            RawHTML,
            Fragment: 'Fragment'
        }
    } }
};
vm.runInNewContext( Buffer.from( process.argv[1], 'base64' ).toString(), context );
process.stdout.write( String( save( { attributes: JSON.parse( process.argv[2] ) } ) ) );
JS;
    $saved = shell_exec(
        'node -e ' . escapeshellarg($runner) . ' '
        . escapeshellarg(base64_encode($script)) . ' '
        . escapeshellarg(json_encode($attrs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
    );

    return is_string($saved) ? $saved : '';
};

$contract = ( new HtmlTransformer() )->transform(
    '<main><button type="button" data-clipboard-text="Hello from data">Copy</button></main>'
)->toArray();
$contractBlock = $findCopy($contract['blocks'] ?? array());
$assert(null !== $contractBlock, 'data-clipboard-text is copy evidence');
$assert('core/button' === ($contractBlock['blockName'] ?? null), 'a text-label copy control stays an editable core/button');
$assert('Hello from data' === ($contractBlock['attrs']['copyText'] ?? null) && 'Copy' === ($contractBlock['attrs']['label'] ?? null) && 'Copied' === ($contractBlock['attrs']['copiedAnnouncement'] ?? null), 'the copied payload, visible label and feedback stay with the block');
$assert('pass' === ($contract['source_reports']['wp_block_validity']['status'] ?? null), 'the core copy button is editor-valid');

// Content core/button cannot hold (here, an icon-only control) keeps the companion.
$companion = ( new HtmlTransformer() )->transform(
    '<main><button type="button" data-clipboard-text="Hello from data" aria-label="Copy"><img src="copy.svg" alt="" width="12" height="12"></button></main>'
)->toArray();
$companionBlock = $findCopy($companion['blocks'] ?? array());
$assert('custom/copy-to-clipboard' === ($companionBlock['blockName'] ?? null), 'the default generated namespace is used');
$assert('Hello from data' === ($companionBlock['attrs']['copyText'] ?? null), 'the companion copied payload stays an editable attribute');
$companionMarkup = (string) ($companion['serialized_blocks'] ?? '');
$assert(str_contains($companionMarkup, '<button type="button"') && str_contains($companionMarkup, 'data-blocks-engine-copy="true"') && str_contains($companionMarkup, 'aria-live="polite"'), 'saved markup keeps a real button, the copy contract, and a live region');
$assert('pass' === ($companion['source_reports']['wp_block_validity']['status'] ?? null), 'copy-to-clipboard serialization is editor-valid');

$target = ( new HtmlTransformer() )->transform(
    '<main><p id="payload">Targeted source text</p><button type="button" data-clipboard-target="#payload">Copy</button></main>'
)->toArray();
$targetBlock = $findCopy($target['blocks'] ?? array());
$assert('Targeted source text' === ($targetBlock['attrs']['copyText'] ?? null), 'data-clipboard-target resolves an id selector');

$handler = ( new HtmlTransformer() )->transform(
    '<main><button type="button" onclick="navigator.clipboard.writeText(\'From handler\')">Copy</button></main>'
)->toArray();
$handlerBlock = $findCopy($handler['blocks'] ?? array());
$assert('From handler' === ($handlerBlock['attrs']['copyText'] ?? null), 'a clipboard.writeText handler is copy evidence and supplies the payload');

foreach ( array( 'A' => '', 'B' => '<h1>T</h1>' ) as $case => $heading ) {
    $embedded = ( new HtmlTransformer() )->transform(
        '<main>' . $heading . '<div class="code"><span role="button" tabindex="0" aria-label="Copy"><pre aria-hidden="true"><textarea readonly>' . "echo hello\n  echo world" . '</textarea></pre></span><pre><code>echo hello' . "\n" . '  echo world</code></pre></div></main>'
    )->toArray();
    $embeddedBlock = $findCopy($embedded['blocks'] ?? array());
    $assert(null !== $embeddedBlock && "echo hello\n  echo world" === ($embeddedBlock['attrs']['copyText'] ?? null), "case $case: an embedded textarea supplies exactly the copy payload, line breaks and indentation intact");
    $assert('Copy' === ($embeddedBlock['attrs']['ariaLabel'] ?? null) && '' === ($embeddedBlock['attrs']['label'] ?? ''), "case $case: the hidden payload is not a visible label");
    $embeddedLoss = array_filter(
        $embedded['fallbacks'] ?? array(),
        static fn (array $fallback): bool => 'interactive_control_behavior_lost' === ($fallback['diagnostic_code'] ?? '')
    );
    $assert(array() === $embeddedLoss, "case $case: an embedded payload does not lose copy behavior");
}

foreach ( array(
    'input payload' => array( '', '<input readonly value="Input payload">', 'Input payload' ),
    'textarea payload before handler' => array( ' onclick="navigator.clipboard.writeText(\'Handler payload\')"', '<textarea>Textarea payload</textarea>', 'Textarea payload' ),
    'explicit text before payload' => array( ' data-clipboard-text="Explicit payload"', '<textarea>Textarea payload</textarea>', 'Explicit payload' ),
    'explicit target before payload' => array( ' data-clipboard-target="#explicit"', '<input value="Input payload">', 'Explicit payload' ),
) as $case => list( $attributes, $payloadHtml, $expected ) ) {
    $result = ( new HtmlTransformer() )->transform(
        '<main><p id="explicit">Explicit payload</p><span role="button"' . $attributes . '>Copy<span aria-hidden="true">Hidden caption</span>' . $payloadHtml . '</span></main>'
    )->toArray();
    $block = $findCopy($result['blocks'] ?? array());
    $assert($expected === ($block['attrs']['copyText'] ?? null), "$case: copy payload precedence is respected");
    $assert('Copy' === ($block['attrs']['label'] ?? null), "$case: hidden captions and form payloads are excluded from the visible label");
}

$english = ( new HtmlTransformer() )->transform(
    '<article><p>Card body for English copy.</p><button type="button">Copy</button></article>'
)->toArray();
$englishBlock = $findCopy($english['blocks'] ?? array());
$assert(null !== $englishBlock && 'Card body for English copy.' === ($englishBlock['attrs']['copyText'] ?? null), 'an accessible name Copy resolves the nearest card text');

$german = ( new HtmlTransformer() )->transform(
    '<article><p>Kartentext zum Kopieren.</p><button type="button">Kopieren</button></article>'
)->toArray();
$germanBlock = $findCopy($german['blocks'] ?? array());
$assert(null !== $germanBlock && 'Kartentext zum Kopieren.' === ($germanBlock['attrs']['copyText'] ?? null), 'an accessible name Kopieren is generic copy intent, not a site string');

$iconOnly = ( new HtmlTransformer() )->transform(
    '<article><p>Icon only payload.</p><button type="button" aria-label="Copy" style="padding:.375rem .625rem;font-size:10px;letter-spacing:.1em"><img src="icon.svg" alt="" width="12" height="12"></button></article>'
)->toArray();
$iconBlock = $findCopy($iconOnly['blocks'] ?? array());
$assert(null !== $iconBlock, 'an icon-only control with a copy accessible name is recognized');
$assert('Copy' === ($iconBlock['attrs']['ariaLabel'] ?? null) && '' === ($iconBlock['attrs']['label'] ?? ''), 'icon-only controls keep an accessible name and no invented visible label');
$assert(str_contains((string) ($iconBlock['attrs']['iconHtml'] ?? ''), 'src="icon.svg"'), 'the source icon is preserved');
$assert(str_contains((string) ($iconBlock['attrs']['style'] ?? ''), 'font-size:10px') && str_contains((string) ($iconBlock['attrs']['style'] ?? ''), 'letter-spacing:.1em'), 'authored padding, type size, and tracking stay on the control');
$iconMarkup = (string) ($iconOnly['serialized_blocks'] ?? '');
$assert(str_contains($iconMarkup, 'aria-label="Copy"') && str_contains($iconMarkup, 'src="icon.svg"'), 'icon-only markup exposes an accessible name and the icon');

$cards = ( new HtmlTransformer() )->transform(
    '<section>'
    . '<article><p>First card text.</p><button type="button" style="padding:.375rem .625rem;font-size:10px;letter-spacing:.1em"><img src="copy.svg" alt="" class="icon"> COPIER</button></article>'
    . '<article><p>Second card text.</p><button type="button"><img src="copy.svg" alt=""> COPIER</button></article>'
    . '</section>'
)->toArray();
$first = $findCopy($cards['blocks'] ?? array());
$assert(null !== $first && 'First card text.' === ($first['attrs']['copyText'] ?? null) && 'COPIER' === ($first['attrs']['label'] ?? null), 'a copy verb as the accessible name is recognized generically and copies that card, not the sibling');
$copyCount = substr_count((string) ($cards['serialized_blocks'] ?? ''), 'data-blocks-engine-copy="true"');
$assert(2 === $copyCount, 'each card copy control materializes as the companion rather than an inert authored-button');
$assert(! str_contains((string) ($cards['serialized_blocks'] ?? ''), 'authored-button'), 'copy controls are not lowered onto authored-button');

$lucideOnly = ( new HtmlTransformer() )->transform(
    '<main><button type="button" class="lucide lucide-copy w-3 h-3">Share</button></main>'
)->toArray();
$assert(null === $findCopy($lucideOnly['blocks'] ?? array()), 'an icon class is not copy evidence');

$copyright = ( new HtmlTransformer() )->transform(
    '<main><button type="button">Copyright</button></main>'
)->toArray();
$assert(null === $findCopy($copyright['blocks'] ?? array()), 'copyright is not treated as copy intent');

$ordinary = ( new HtmlTransformer() )->transform(
    '<main><button type="button">Submit</button></main>'
)->toArray();
$assert(null === $findCopy($ordinary['blocks'] ?? array()), 'ordinary buttons stay on native lowering');

$unresolved = ( new HtmlTransformer() )->transform(
    '<main><button type="button">Copy</button></main>'
)->toArray();
$assert(null === $findCopy($unresolved['blocks'] ?? array()), 'copy intent without a resolvable target does not emit a dead copy block');
$loss = array_values(array_filter(
    is_array($unresolved['diagnostics'] ?? null) ? $unresolved['diagnostics'] : array(),
    static fn (mixed $diagnostic): bool => is_array($diagnostic) && 'interactive_control_behavior_lost' === ($diagnostic['code'] ?? '')
));
$assert(array() !== $loss && 'interactive_behavior_loss' === ($loss[0]['loss_class'] ?? null), 'an unresolved copy target records the canonical interactive_behavior_loss class');

// A label-only copy control copies content, never the captions of hidden
// regions or the labels of the controls beside it. A form-control payload in
// the control's scope is the copied text. A label that names a link copies a
// URL, so prose around it is not its payload; an unresolved control keeps its
// native lowering and every piece of its source content.
foreach ( array(
    'hidden manual-copy box' => array(
        '<!doctype html><html><head><style>.share label{display:block}</style></head><body><main><section class="share"><button id="share-copy" type="button">Copy link</button><div hidden id="share-manual"><label for="share-url">Link to copy</label><input id="share-url" readonly></div></section></main></body></html>',
        null,
        array( '<!-- wp:button {"anchor":"share-copy"', '>Copy link</button>' ),
    ),
    'action row beside a prepared textarea' => array(
        '<main><section><h2>Prepare a post</h2><p>Copy the text below.</p><label for="t">Text and link</label><textarea id="t" readonly rows="3">' . "A title\nhttps://example.com/x/" . '</textarea><div class="actions"><button id="c" type="button">Copy the text and link</button><button hidden id="n" type="button">Share with device</button><a class="button" href="https://www.instagram.com/">Open Instagram</a><button id="x" type="button">Close</button></div></section></main>',
        "A title\nhttps://example.com/x/",
        array(),
    ),
    'copy-link beside a shown URL' => array(
        '<main><div class="share"><code>https://example.com/x/</code><button type="button">Copy link</button></div></main>',
        'https://example.com/x/',
        array(),
    ),
    'copy-link in a share drawer with a nested label and icon' => array(
        '<!doctype html><html><head><style>.text-xs{font-size:10px;line-height:15px}</style></head><body><main><div class="drawer"><p class="font-bold">Compartir</p><div class="grid grid-cols-4">'
        . '<a href="https://wa.me/?text=x" class="flex flex-col"><p class="text-xs">WhatsApp</p></a>'
        . '<a href="https://www.facebook.com/sharer/sharer.php" class="flex flex-col"><p class="text-xs">FACEBOOK</p></a>'
        . '<a href="mailto:?body=x" class="flex flex-col"><p class="text-xs">Gmail</p></a>'
        . '<button class="w-full py-2.5 px-4"><div class="flex flex-col items-center gap-1"><div class="rounded-full border-1.5"><div class="r-icon"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24"><path d="M3 3h18v18H3z"/></svg></div></div><p class="text-gray-300 text-xs">Copiar enlace</p></div></button>'
        . '</div><button class="cancel">Cancelar</button></div></main></body></html>',
        null,
        array( '"blocksEngineControlBox":{"class":"w-full py-2.5 px-4","type":"submit"},"blocksEngineControlTagName":"button"', '<p class="text-gray-300 text-xs">Copiar enlace</p>', '<!-- wp:image ', 'rounded-full border-1.5 r-icon' ),
    ),
) as $case => list( $html, $expected, $kept ) ) {
    $result = ( new HtmlTransformer() )->transform($html)->toArray();
    $block = $findCopy($result['blocks'] ?? array());
    $assert($expected === ($block['attrs']['copyText'] ?? null), "$case: copies " . var_export($expected, true) . ', not ' . var_export($block['attrs']['copyText'] ?? null, true));
    $markup = (string) ($result['serialized_blocks'] ?? '');
    foreach ( $kept as $fragment ) {
        $assert(str_contains($markup, $fragment), "$case: the output keeps $fragment");
    }
}

// `data-copy` also names duplicate and clone commands. A quantity stepper
// whose script duplicates the item it names is an ordinary button, even when
// the same script writes something else to the clipboard elsewhere.
$stepperHtml = '<main><ul><li><span>Cutlery bay</span><div class="qty"><button type="button" data-remove="item-0" aria-label="Remove one Cutlery bay">−</button><b>1</b><button type="button" data-copy="item-0" aria-label="Add one Cutlery bay">+</button></div></li></ul></main>';
$stepperRuntime = 'document.addEventListener("click",e=>{const b=e.target.closest("button");if(!b)return;if(b.dataset.copy){duplicate(state.items.find(i=>i.id===b.dataset.copy));return;}if(b.dataset.remove){remove(b.dataset.remove);return;}});'
    . str_repeat('/* configurator state, rendering and pricing */', 12)
    . 'function share(){navigator.clipboard?.writeText(location.href).then(()=>status("Layout link copied."));}';
foreach ( array( 'without source script' => array(), 'with a script that duplicates on data-copy' => array( 'runtime_projection_script_assets' => array( array( 'path' => 'configurator.js', 'content' => $stepperRuntime ) ) ) ) as $case => $options ) {
    $stepper = ( new HtmlTransformer() )->transform($stepperHtml, $options)->toArray();
    $assert(null === $findCopy($stepper['blocks'] ?? array()), "$case: a data-copy quantity stepper is not a copy-to-clipboard control");
    $stepperMarkup = (string) ($stepper['serialized_blocks'] ?? '');
    $assert(! str_contains($stepperMarkup, 'data-blocks-engine-copy') && str_contains($stepperMarkup, '>+</button>') && str_contains($stepperMarkup, 'Add one Cutlery bay'), "$case: the stepper keeps native button lowering and its accessible name");
}
$boundRuntime = 'document.querySelectorAll("[data-copy]").forEach(b=>b.addEventListener("click",()=>navigator.clipboard.writeText(b.dataset.copy)));';
$bound = ( new HtmlTransformer() )->transform(
    '<main><button type="button" data-copy="npm install blocks">Install</button></main>',
    array( 'runtime_projection_script_assets' => array( array( 'path' => 'copy.js', 'content' => $boundRuntime ) ) )
)->toArray();
$boundBlock = $findCopy($bound['blocks'] ?? array());
$assert(null !== $boundBlock && 'npm install blocks' === ($boundBlock['attrs']['copyText'] ?? null), 'a data-copy attribute a source script writes to the clipboard is copy evidence and supplies the payload');

// A bare `data-copy` value can name the element whose text is copied. The
// script that reads it decides; a capture without that script decides by an
// id on the content beside the control.
$beside = '<main><dl><div><dt>Email</dt><dd><span id="mail">hello@example.com</span> <button type="button" data-copy="mail">Copy</button></dd></div></dl></main>';
$elsewhere = '<main><section><h2>Contact</h2><p id="mail">hello@example.com</p></section><section><p>Word</p><button type="button" data-copy="mail">Copy</button></section></main>';
$onClick = static fn (string $body): string => 'document.querySelectorAll("[data-copy]").forEach(b=>b.addEventListener("click",()=>{' . $body . '}));';
foreach ( array(
    'an id beside the control, no script' => array( $beside, '', 'hello@example.com' ),
    'a form control beside the control, no script' => array( '<main><p>Link</p><div><input id="link" readonly value="https://example.test/a"><button type="button" data-copy="link">Copy</button></div></main>', '', 'https://example.test/a' ),
    'a value that matches no id' => array( str_replace('data-copy="mail"', 'data-copy="SAVE20"', $beside), '', 'SAVE20' ),
    'a data-copy-text value that matches an id' => array( str_replace('data-copy=', 'data-copy-text=', $beside), '', 'mail' ),
    'an id elsewhere on the page, no script' => array( $elsewhere, '', 'mail' ),
    'a heading anchor beside the control, no script' => array( '<main><h2 id="mail">Contact</h2><button type="button" data-copy="mail">Copy</button></main>', '', 'mail' ),
    'a script that looks up the id' => array( $elsewhere, $onClick('navigator.clipboard.writeText(document.getElementById(b.dataset.copy).textContent)'), 'hello@example.com' ),
    'a script that looks up the id through a variable' => array( $elsewhere, $onClick('const id = b.getAttribute("data-copy"); navigator.clipboard.writeText(document.getElementById(id).textContent)'), 'hello@example.com' ),
    'a script that builds an id selector' => array( $elsewhere, $onClick('navigator.clipboard.writeText(document.querySelector(`#${b.dataset.copy}`).textContent)'), 'hello@example.com' ),
    'a script that writes the value itself' => array( $beside, $onClick('navigator.clipboard.writeText(b.dataset.copy)'), 'mail' ),
) as $case => list( $source, $script, $expected ) ) {
    $options = '' === $script ? array() : array( 'runtime_projection_script_assets' => array( array( 'path' => 'copy.js', 'content' => $script ) ) );
    $copied = $findCopy(( new HtmlTransformer() )->transform($source, $options)->toArray()['blocks'] ?? array())['attrs']['copyText'] ?? null;
    $assert($expected === $copied, "$case: copies $expected, got " . var_export($copied, true));
}

$generator = new CopyToClipboardBlockGenerator();
$attrs = array(
    'label' => 'Copy',
    'copyText' => "It's for you & friends",
    'style' => 'font-size:10px;letter-spacing:.1em',
    'copiedAnnouncement' => 'Copied',
);
$assert($generator->markup($attrs) === $saveMarkup($attrs), 'save() round-trips the serialized markup Gutenberg validates');
foreach ( array( 'copy-page-address' => true, 'print' => false ) as $action => $copies ) {
    $style = 'width:40px;height:40px;padding:6px;margin:2px;background:#abc;color:#123';
    $result = (new HtmlTransformer())->transform(
        '<main><span id="action-name">Share</span><button class="share-action" aria-labelledby="action-name"'
        . ' style="' . $style . '" data-blocks-engine-capture-action="' . $action . '"'
        . ( $copies ? ' data-clipboard-text="https://example.test/source/"' : '' ) . '>'
        . '<svg width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M0 0h12v12z"/></svg></button></main>'
    )->toArray();
    $block = $findCopy($result['blocks']);
    $attrs = $block['attrs'] ?? array();
    $markup = $block['innerHTML'] ?? '';
    $assert($action === ($attrs['buttonAction'] ?? null) && !isset($attrs['copyText']), "$action: the captured press alone supplies behavior, not text or a copy-like name");
    $assert(str_starts_with($markup, '<button type="button"') && str_contains($markup, 'aria-label="Share"'), "$action: the icon button remains keyboard-activatable and named");
    $assert(str_contains($markup, '<svg') && str_contains($markup, 'data-blocks-engine-action-icon-only="true"'), "$action: the original icon is retained and marked for centering");
    $assert('share-action' === ($attrs['className'] ?? null) && $style === ($attrs['style'] ?? null), "$action: class, size, spacing and colors stay on the button");
    $assert($copies === str_contains($markup, 'aria-live="polite"') && !str_contains($markup, 'data-blocks-engine-copy-text'), "$action: only copy announces; neither action embeds a payload");
    // This Node save harness has no DOMParser for the passive-icon sanitizer.
    unset($attrs['iconHtml']);
    $attrs['label'] = 'Share';
    $assert($generator->markup($attrs) === $saveMarkup($attrs), "$action: the PHP and editor serializers agree on action markup");
}

$deviceCopies = (new HtmlTransformer())->transform(
    '<main><div class="data-blocks-engine-capture-desktop-document"><button data-blocks-engine-capture-action="copy-page-address">Share</button></div>'
    . '<div class="data-blocks-engine-capture-mobile-document"><button data-blocks-engine-capture-action="copy-page-address">Share</button></div></main>'
)->toArray();
$assert(2 === substr_count($deviceCopies['serialized_blocks'], 'data-blocks-engine-button-action="copy-page-address"'), 'Both captured device copies keep the action');

// The linked-button save shape can retain raw source attributes, so this
// also tests that unknown evidence is stripped before any converter saves it.
$unknownSource = '<main><a href="/details"><button class="other" onclick="doSomething()" data-blocks-engine-capture-action="unknown">Other</button></a></main>';
$unknown = (new HtmlTransformer())->transform($unknownSource)->toArray();
$ordinary = (new HtmlTransformer())->transform(str_replace(' data-blocks-engine-capture-action="unknown"', '', $unknownSource))->toArray();
$assert(null === $findCopy($unknown['blocks']) && $ordinary['serialized_blocks'] === $unknown['serialized_blocks'], 'Unknown evidence neither adds behavior nor survives conversion');

$unsafe = $generator->markup(array( 'label' => 'Copy', 'copyText' => 'Safe', 'iconHtml' => '<img src="javascript:alert(1)" onload="alert(1)">' ));
$assert(! str_contains($unsafe, 'javascript:') && ! str_contains($unsafe, 'onload='), 'PHP serialization rejects hostile icon markup');

foreach ( array(
    '<svg xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="/details"><path d="M0 0h1v1z"/></a></svg>',
    '<svg><set attributeName="href" to="#details"/><path d="M0 0h1v1z"/></svg>',
    '<svg><path fill="url(https://example.test/paint.svg#paint)" d="M0 0h1v1z"/></svg>',
) as $icon ) {
    $source = '<button type="button" data-clipboard-text="Details">' . $icon . 'Copy</button>';
    $imported = (new HtmlTransformer())->transform($source)->toArray();
    $block = $findCopy($imported['blocks']);
    $assert(null !== $block && '' === ($block['attrs']['iconHtml'] ?? ''), 'conversion drops non-passive SVG icons');
    $assert(! str_contains($generator->markup(array( 'iconHtml' => $icon )), '<svg'), 'saved markup drops non-passive SVG icons');
}

$definition = $companion['source_reports']['generated_blocks'][0] ?? array();
$view = (string) ($definition['view_js'] ?? '');
$editor = (string) ($definition['assets']['index.js'] ?? '');
$assert('custom/copy-to-clipboard' === ($definition['block_json']['name'] ?? null) && str_contains($editor, "registerBlockType( 'custom/copy-to-clipboard'") && 'file:./view.js' === ($definition['block_json']['viewScript'] ?? null) && isset($definition['assets']['style.css']), 'the companion declares the generated block name and ships editor, view, and style assets');
$assert(str_contains($view, 'navigator.clipboard.writeText') && str_contains($view, 'data-blocks-engine-copy') && str_contains($view, 'aria-live') === false, 'the view script copies with the Clipboard API and does not pull in a front-end framework');
$assert(str_contains($editor, 'Copied text') && str_contains($editor, 'Label'), 'the editor exposes editable label and copied-text controls');
$payload = ( new CompanionPluginPayload() )->fromBlockTypes(array(), array(), array(), array( $definition ));
$assert('copy-to-clipboard' === ($payload['blocks'][0]['name'] ?? null) && str_contains((string) ($payload['blocks'][0]['view_js'] ?? $payload['blocks'][0]['assets']['view.js'] ?? ''), 'clipboard.writeText'), 'the companion plugin payload preserves the view script');

$consumer = ( new HtmlTransformer() )->transform(
    '<article><p>Namespaced payload.</p><button type="button" data-copy-text="Namespaced payload." aria-label="Copy"><img src="copy.svg" alt=""></button></article>',
    array( 'generated_block_namespace' => 'acme-site' )
)->toArray();
$consumerBlock = $findCopy($consumer['blocks'] ?? array());
$consumerDefinition = $consumer['source_reports']['generated_blocks'][0] ?? array();
$assert('acme-site/copy-to-clipboard' === ($consumerBlock['blockName'] ?? null) && 'acme-site/copy-to-clipboard' === ($consumerDefinition['block_json']['name'] ?? null), 'a consumer-supplied namespace resolves the block name');
$assert('acme-site/copy-to-clipboard' === ( ( new Runtime() )->parseBlocks(( new Runtime() )->serializeBlocks(array( $consumerBlock )))[0]['blockName'] ?? null ), 'the companion persists through parse and serialize');

fwrite(STDOUT, "Copy to clipboard companion tests passed\n");
