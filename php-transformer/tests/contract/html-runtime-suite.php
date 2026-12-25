<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$runtimeCanvasResult = ( new HtmlTransformer() )->transform('<main><canvas id="fixture-canvas">Fallback</canvas></main>', array('runtime_canvas_selectors' => array('#fixture-canvas')))->toArray();
$assert('canvas' === ($runtimeCanvasResult['source_reports']['runtime_islands'][0]['kind'] ?? ''), 'HTML transform reports runtime-targeted canvas fallback as a runtime island');
$assert('canvas_requires_runtime' === ($runtimeCanvasResult['source_reports']['runtime_islands'][0]['preservation_reason'] ?? ''), 'runtime island exposes canvas preservation reason');
$assert(str_contains((string) ($runtimeCanvasResult['source_reports']['runtime_islands'][0]['source_snippet'] ?? ''), '<canvas id="fixture-canvas">Fallback</canvas>'), 'runtime island exposes bounded source snippet');
$assert('runtime_canvas' === ($runtimeCanvasResult['source_reports']['runtime_islands'][0]['pattern_family'] ?? ''), 'runtime island exposes generic pattern family metadata');
$assert('1,0,0' === ($runtimeCanvasResult['source_reports']['runtime_islands'][0]['source_selector_specificity']['score'] ?? ''), 'runtime island exposes source selector specificity');
$assert('preserve_runtime_island' === ($runtimeCanvasResult['source_reports']['runtime_islands'][0]['suggested_generic_repair_class'] ?? ''), 'runtime island exposes generic repair class metadata');
$assert($runtimeCanvasResult['source_reports']['runtime_islands'] === ($runtimeCanvasResult['source_reports']['conversion_report']['runtime_islands'] ?? array()), 'conversion report projects runtime islands');

$assert(array() === ($runtimeCanvasResult['fallbacks'] ?? array()), 'runtime-targeted canvas preservation does not emit a fallback warning');
$assert('custom/canvas' === ($runtimeCanvasResult['blocks'][0]['blockName'] ?? null), 'runtime-targeted canvas is materialized as a typed editable companion block');
$assert(str_contains((string) ($runtimeCanvasResult['serialized_blocks'] ?? ''), 'id="fixture-canvas"'), 'runtime-targeted canvas remains addressable in serialized blocks');

$runtimeAppShell = ( new HtmlTransformer() )->transform(
    '<main class="app-shell"><section id="stage"><canvas id="scene"></canvas><button id="run">Run</button><div id="log"></div></section></main>',
    array(
        'runtime_canvas_selectors' => array('#scene'),
        'runtime_dom_selectors'    => array('#scene', '#run', '#log'),
        'runtime_script_metadata'  => array(array('path' => 'app.js')),
    )
)->toArray();
$runtimeAppShellIsland = $runtimeAppShell['source_reports']['runtime_islands'][0] ?? array();
$assert('core/html' === ($runtimeAppShell['blocks'][0]['blockName'] ?? null), 'runtime app shell is preserved as one bounded raw HTML island');
$assert('app_shell' === ($runtimeAppShellIsland['kind'] ?? ''), 'runtime app shell reports a dedicated island kind');
$assert('runtime_app_shell' === ($runtimeAppShellIsland['preservation_reason'] ?? ''), 'runtime app shell reports the app-shell preservation reason');
$assert(3 === ($runtimeAppShellIsland['target_count'] ?? null), 'runtime app shell reports bounded descendant runtime target count');
$assert(in_array('app_root_token', $runtimeAppShellIsland['app_shell_signals'] ?? array(), true), 'runtime app shell reports app-root token evidence');
$assert(str_contains((string) ($runtimeAppShell['serialized_blocks'] ?? ''), '<main class="app-shell">'), 'runtime app shell preserves the source root markup');

// Engine capture classes are metadata, not author naming: an app-like token
// inside the data-blocks-engine-capture- namespace never marks a subtree as an
// application shell, while the same token as an author class still does.
$appShellRuntimeSelectors = array(
    'runtime_dom_selectors'   => array('#run', '#log', '#status'),
    'runtime_script_metadata' => array(array('path' => 'app.js')),
);
$captureTokenShell = ( new HtmlTransformer() )->transform(
    '<main class="data-blocks-engine-capture-desktop-only"><section><button id="run">Run</button><div id="log"></div><span id="status"></span></section></main>',
    $appShellRuntimeSelectors
)->toArray();
$captureTokenAppShells = array_values(array_filter($captureTokenShell['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'runtime_app_shell' === ($island['preservation_reason'] ?? '')));
$assert(array() === $captureTokenAppShells, 'an engine capture class alone does not mark an application shell root');
$authorTokenShell = ( new HtmlTransformer() )->transform(
    '<main class="desktop"><section><button id="run">Run</button><div id="log"></div><span id="status"></span></section></main>',
    $appShellRuntimeSelectors
)->toArray();
$authorTokenAppShells = array_values(array_filter($authorTokenShell['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'runtime_app_shell' === ($island['preservation_reason'] ?? '')));
$assert(1 === count($authorTokenAppShells) && in_array('app_root_token', $authorTokenAppShells[0]['app_shell_signals'] ?? array(), true), 'an author desktop class still marks an application shell root');

$inlineSemanticRuntime = ( new HtmlTransformer() )->transform(
    '<span class="qty-display" aria-live="polite">1</span>',
    array('runtime_dom_selectors' => array('.qty-display'), 'runtime_script_metadata' => array(array('path' => 'app.js')))
)->toArray();
$inlineSemanticIsland = $inlineSemanticRuntime['source_reports']['runtime_islands'][0] ?? array();
$assert('core/html' === ($inlineSemanticRuntime['blocks'][0]['blockName'] ?? null), 'runtime-targeted inline semantic HTML remains a bounded core/html island to preserve attributes');
$assert(str_contains((string) ($inlineSemanticRuntime['serialized_blocks'] ?? ''), 'aria-live="polite"'), 'runtime-targeted inline semantic HTML preserves aria-live in serialized markup');
$assert('inline_semantic_html' === ($inlineSemanticIsland['pattern_family'] ?? ''), 'runtime-targeted inline semantic HTML reports a specific fallback pattern family');
$assert('preserve_runtime_island' === ($inlineSemanticIsland['suggested_generic_repair_class'] ?? ''), 'runtime-targeted inline semantic HTML is classified as an attribute-preserving runtime island, not a generic unsupported span');
$assert('preserved_runtime_island' === ($inlineSemanticIsland['reason_code'] ?? ''), 'runtime-targeted inline semantic HTML keeps the runtime-island reason code');

$runtimeSvgRoot = ( new HtmlTransformer() )->transform(
    '<main><svg id="graph" viewBox="0 0 640 360"></svg></main>',
    array('runtime_dom_selectors' => array('#graph'), 'runtime_script_metadata' => array(array('path' => 'app.js')))
)->toArray();
$runtimeSvgMarkup = (string) ($runtimeSvgRoot['serialized_blocks'] ?? '');
$runtimeSvgIsland = $runtimeSvgRoot['source_reports']['runtime_islands'][0] ?? array();
$assert(str_contains($runtimeSvgMarkup, '<!-- wp:html'), 'runtime-targeted empty SVG root is preserved as a native DOM target');
$assert(str_contains($runtimeSvgMarkup, '<svg id="graph" viewBox="0 0 640 360"></svg>'), 'runtime-targeted empty SVG root preserves id and viewBox casing');
$assert('dom' === ($runtimeSvgIsland['kind'] ?? ''), 'runtime-targeted empty SVG root reports as a DOM runtime island');
$assert(array() === ($runtimeSvgRoot['fallbacks'] ?? array()), 'runtime-targeted empty SVG root does not emit decorative SVG fallback metadata');

$declarativeCounter = ( new HtmlTransformer() )->transform(
    '<div id="element-counter-one"><div class="counter-number"><div class="content-number-bold"></div></div><div>YEARS</div></div><script>var PlatformElementSettings = true; _Element.prototype.settings = new PlatformElementSettings({"end":1350,"duration":2}); _Element.prototype.element_id = "counter-one";</script>'
)->toArray();
$assert(str_contains((string) ($declarativeCounter['serialized_blocks'] ?? ''), '>1350<'), 'bounded declarative counter settings materialize their final numeric state as editable content');
$externalDeclarativeCounter = ( new HtmlTransformer() )->transform(
    '<div id="element-counter-two"><div class="content-number-bold"></div><div>CLIENTS</div></div>',
    array( 'declarative_state_html' => '<script>var PlatformElementSettings = true; _Element.prototype.settings = new PlatformElementSettings({"end":27000}); _Element.prototype.element_id = "counter-two";</script>' )
)->toArray();
$assert(str_contains((string) ($externalDeclarativeCounter['serialized_blocks'] ?? ''), '>27000<'), 'declarative counter state materializes when artifact safety removes executable scripts before conversion');

$runtimeClockCss = '*{margin:0;padding:0}.site-footer{display:flex}.footer-left{display:flex;flex-direction:column}.clock-time{font-size:.75rem;font-weight:700}.clock-date{font-size:.7rem;min-height:1.2em}.blink-colon{animation:blink 1s infinite}#timezone{margin-left:.2rem;opacity:.6}';
$runtimeClock = ( new HtmlTransformer() )->transform(
    '<footer class="site-footer"><div id="clock-container" class="footer-left"><div id="clock-time" class="clock-time"><!-- Initial State: 00:00 --><span id="hours">12</span><span id="colon" class="blink-colon">:</span><span id="minutes">28</span><span id="ampm">PM</span><span id="timezone">(GMT -4)</span></div><div id="clock-date" class="clock-date">Saturday</div></div></footer>',
    array(
        'runtime_dom_selectors' => array('#clock-container', '#hours', '#colon', '#minutes', '#ampm', '#timezone', '#clock-date'),
        'static_css' => $runtimeClockCss,
        'author_stylesheet_assets' => array(array('path' => 'style.css', 'source_path' => 'style.css', 'content' => $runtimeClockCss, 'source_hash' => hash('sha256', $runtimeClockCss), 'media' => '', 'type' => '')),
        'skip_author_stylesheet_materialization' => true,
    )
)->toArray();
$runtimeClockMarkup = (string) ($runtimeClock['serialized_blocks'] ?? '');
$assert(str_contains($runtimeClockMarkup, 'className":"clock-time blocks-engine-editor-anchor-clock-time blocks-engine-synthetic-paragraph') && 0 === substr_count($runtimeClockMarkup, '<!-- wp:html'), 'selector-addressed inline clock values remain one native RichText run inside a CSS-owned flex ancestor', $runtimeClockMarkup);
$assert(str_contains($runtimeClockMarkup, 'id="hours"') && str_contains($runtimeClockMarkup, 'id="colon"') && str_contains($runtimeClockMarkup, 'id="minutes"') && str_contains($runtimeClockMarkup, 'id="ampm"') && str_contains($runtimeClockMarkup, 'id="timezone"'), 'native runtime text run retains every script-addressed id', $runtimeClockMarkup);
$assert(! str_contains($runtimeClockMarkup, 'Initial State'), 'source comments do not become visible RichText editor content', $runtimeClockMarkup);
$runtimeClockRoundTrip = new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime();
$runtimeClockEdited = $runtimeClockRoundTrip->parseBlocks($runtimeClockMarkup);
$editRuntimeClock = static function (array &$blocks) use (&$editRuntimeClock): void {
    foreach ($blocks as &$block) {
        if (is_array($block['innerContent'] ?? null)) {
            foreach ($block['innerContent'] as &$content) {
                if (is_string($content)) {
                    $content = str_replace('id="hours" style="margin:0;padding:0;background-color:transparent;color:inherit" role="none">12</mark>', 'id="hours" style="margin:0;padding:0;background-color:transparent;color:inherit" role="none">13</mark>', $content);
                }
            }
            unset($content);
        }
        if (is_array($block['innerBlocks'] ?? null)) {
            $editRuntimeClock($block['innerBlocks']);
        }
    }
    unset($block);
};
$editRuntimeClock($runtimeClockEdited);
$runtimeClockEditedMarkup = $runtimeClockRoundTrip->serializeBlocks($runtimeClockEdited);
$runtimeClockRendered = $runtimeClockRoundTrip->renderBlocks($runtimeClockEdited);
$assert(str_contains($runtimeClockEditedMarkup, 'id="hours" style="margin:0;padding:0;background-color:transparent;color:inherit" role="none">13</mark>') && str_contains($runtimeClockRendered, 'id="minutes"') && ! str_contains($runtimeClockEditedMarkup, '<!-- wp:html'), 'native runtime RichText survives parse, edit, serialize, and render without becoming Custom HTML', $runtimeClockEditedMarkup);

$runtimeGroup = ( new HtmlTransformer() )->transform(
    '<section id="scoreboard"><p>Score: <span id="score">0</span></p></section>',
    array('runtime_dom_selectors' => array('#scoreboard', '#score'))
)->toArray();
$runtimeGroupMarkup = (string) ($runtimeGroup['serialized_blocks'] ?? '');
$runtimeGroupDiagnostics = array_values(array_filter($runtimeGroup['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_dom_contract_preserved' === ($diagnostic['code'] ?? '')));
$assert('core/group' === ($runtimeGroup['blocks'][0]['blockName'] ?? '') && str_contains($runtimeGroupMarkup, 'id="scoreboard"') && str_contains($runtimeGroupMarkup, 'id="score"') && ! str_contains($runtimeGroupMarkup, '<!-- wp:html') && 1 <= count($runtimeGroupDiagnostics), 'script-addressed container remains a native Group with a stable native-preservation diagnostic', $runtimeGroupMarkup);

$mixedCanvasRuntime = ( new HtmlTransformer() )->transform(
    '<section class="demo"><p>Editable <span id="count">0</span></p><canvas id="chart">Chart</canvas><p>Still editable</p></section>',
    array('runtime_dom_selectors' => array('#count'), 'runtime_canvas_selectors' => array('#chart'))
)->toArray();
$mixedCanvasMarkup = (string) ($mixedCanvasRuntime['serialized_blocks'] ?? '');
$assert(1 === substr_count($mixedCanvasMarkup, '<!-- wp:custom/canvas') && !str_contains($mixedCanvasMarkup, '<!-- wp:html') && str_contains($mixedCanvasMarkup, '<canvas id="chart">Chart</canvas>') && str_contains($mixedCanvasMarkup, 'Editable <span id="count">0</span>') && str_contains($mixedCanvasMarkup, 'Still editable'), 'a canvas stays editable in a typed block without forcing neighboring text into Custom HTML', $mixedCanvasMarkup);

$emptyRuntimeText = ( new HtmlTransformer() )->transform(
    '<footer class="footer"><div id="runtime-status" class="runtime-status"></div></footer>',
    array(
        'runtime_dom_selectors' => array('#runtime-status'),
        'static_css' => 'body{overflow:hidden;height:100dvh;width:100vw}.footer{display:flex}.runtime-status{min-height:1.2em}',
    )
)->toArray();
$emptyRuntimeTextMarkup = (string) ($emptyRuntimeText['serialized_blocks'] ?? '');
$emptyRuntimeTextEditorCss = implode("\n", array_map(static fn (array $asset): string => 'editor' === ($asset['stylesheet_target'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyRuntimeText['assets'] ?? array()));
$assert(str_contains($emptyRuntimeTextMarkup, 'blocks-engine-empty-runtime-target'), 'empty script-owned text targets carry a dedicated editor placeholder class', $emptyRuntimeTextMarkup);
$assert(str_contains($emptyRuntimeTextEditorCss, 'content:"Dynamic content"') && str_contains($emptyRuntimeTextEditorCss, '>*{display:none!important}'), 'empty script-owned text targets replace the Group inserter with an editor-only dynamic-content placeholder', $emptyRuntimeTextEditorCss);
$assert(str_contains($emptyRuntimeTextEditorCss, ':root body{overflow:auto!important;height:auto!important;min-height:100%!important;width:auto!important}'), 'viewport-locked source documents remain scrollable inside the block editor', $emptyRuntimeTextEditorCss);

$labelWrappedRuntimeControls = ( new HtmlTransformer() )->transform(
    '<main><label class="tool"><span>Theme</span><select id="scheme-select"><option>Harbor</option></select></label><label class="tool"><input type="checkbox" id="crt-toggle"><span>CRT</span></label></main>',
    array('runtime_dom_selectors' => array('#scheme-select', '#crt-toggle'))
)->toArray();
$labelWrappedRuntimeMarkup = (string) ($labelWrappedRuntimeControls['serialized_blocks'] ?? '');
$assert(str_contains(\Automattic\BlocksEngine\PhpTransformer\Tests\Support\NativeSelectRendererFixture::render($labelWrappedRuntimeMarkup), '<select id="scheme-select"'), 'label-wrapped runtime select preserves exact native DOM target');
$assert(str_contains($labelWrappedRuntimeMarkup, '<input type="checkbox" id="crt-toggle"'), 'label-wrapped runtime checkbox preserves exact native DOM target');

$artifactControlSelectors = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><input id="newsletter-email" class="email-field" type="email" placeholder="you@example.com"><select id="sort-select" class="sort-select"><option selected>Featured</option><option>Newest</option></select><input id="live-filter" class="live-filter" type="text" placeholder="Filter"><script src="js/app.js"></script></main>',
            'js/app.js' => 'document.getElementById("newsletter-email"); document.querySelector(".sort-select"); const liveFilter = document.getElementById("live-filter"); liveFilter.addEventListener("input", function () { window.__changed = true; });',
        ),
    )
)->toArray();
$artifactControlMarkup = (string) ($artifactControlSelectors['serialized_blocks'] ?? '');
$assert(! str_contains($artifactControlMarkup, '<input id="newsletter-email"'), 'artifact compiler converts generically queried static input to readable block output');
$assert(! str_contains($artifactControlMarkup, '<select id="sort-select"'), 'artifact compiler retains readable static select output without authored presentation evidence');
$assert(str_contains($artifactControlMarkup, 'you@example.com'), 'artifact static input readable output preserves placeholder text');
$assert(str_contains($artifactControlMarkup, 'Featured (selected)'), 'artifact static select readable output preserves selected option state');
$assert(str_contains($artifactControlMarkup, '<input id="live-filter"'), 'artifact compiler preserves behavior-bearing control native DOM in serialized blocks');
$assert(str_contains($artifactControlMarkup, 'placeholder="Filter"'), 'artifact behavior-bearing control preserves placeholder attribute on native DOM');
$assert(str_contains($artifactControlMarkup, 'id="newsletter-email"'), 'artifact readable static input preserves source id as a block anchor');
$assert(str_contains($artifactControlMarkup, 'sort-select'), 'artifact readable static select preserves source class on generated markup');
$assert(str_contains($artifactControlMarkup, 'id="live-filter"'), 'artifact readable runtime control preserves source id on generated markup');
$artifactControlIslands = $artifactControlSelectors['source_reports']['runtime_islands'] ?? array();
$assert(1 === count($artifactControlIslands), 'artifact compiler reports only behavior-bearing controls as runtime islands');
$assert('#live-filter' === ($artifactControlIslands[0]['selector'] ?? ''), 'artifact runtime control island points at behavior-bearing control selector');
$assert(str_contains((string) ($artifactControlIslands[0]['source_snippet'] ?? ''), '<input id="live-filter"'), 'artifact runtime control island preserves source snippet metadata');
$artifactControlRuntimeReport = $artifactControlSelectors['source_reports']['runtime_dependency_parity'] ?? array();
$assert('pass' === ($artifactControlRuntimeReport['status'] ?? ''), 'runtime parity does not flag readable static controls as missing runtime targets');
$artifactNeutralRuntimeSelector = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><div class="hero-banner"><p>Welcome</p></div><script src="js/app.js"></script></main>',
            'js/app.js'  => 'document.querySelector(".hero-banner");',
        ),
    )
)->toArray();
$artifactNeutralRuntimeIslands = $artifactNeutralRuntimeSelector['source_reports']['runtime_islands'] ?? array();
$assert(1 === count($artifactNeutralRuntimeIslands) && '.hero-banner' === ($artifactNeutralRuntimeIslands[0]['selector'] ?? ''), 'artifact compilation preserves a neutral queried selector identified by shared fail-closed runtime evidence');
$assert('pass' === ($artifactNeutralRuntimeSelector['source_reports']['runtime_dependency_parity']['status'] ?? ''), 'runtime parity consumes the same neutral selector evidence as artifact compilation');
$artifactRuntimeAnchor = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><div class="event"><a class="event-add" href="#">Add to calendar</a></div><script src="js/app.js"></script></main>',
            'js/app.js'  => 'document.querySelectorAll(".event-add").forEach(function (link) { link.addEventListener("click", function (event) { event.preventDefault(); }); });',
        ),
    )
)->toArray();
$artifactRuntimeAnchorMarkup = (string) ($artifactRuntimeAnchor['serialized_blocks'] ?? '');
$artifactRuntimeAnchorIslands = $artifactRuntimeAnchor['source_reports']['runtime_islands'] ?? array();
$assert(str_contains($artifactRuntimeAnchorMarkup, '<!-- wp:html ') && str_contains($artifactRuntimeAnchorMarkup, '<a class="event-add" href="#">Add to calendar</a>'), 'artifact compiler preserves behavior-bearing anchors as exact runtime DOM targets');
$assert(1 === count($artifactRuntimeAnchorIslands) && '.event-add' === ($artifactRuntimeAnchorIslands[0]['selector'] ?? ''), 'artifact compiler reports a behavior-bearing anchor as one bounded runtime DOM island');
$assert('pass' === ($artifactRuntimeAnchor['source_reports']['runtime_dependency_parity']['status'] ?? ''), 'runtime dependency parity resolves behavior-bearing anchor selectors against preserved markup');
$runtimeMutationStateIslands = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><div class="lang-toggle"><button class="on">EN</button><button>DE</button></div><div data-chip-group><button class="chip is-on">All</button><button class="chip">New</button></div><script src="js/app.js"></script></main>',
            'js/app.js' => 'document.querySelectorAll(".lang-toggle button").forEach(btn => { btn.addEventListener("click", () => { const group = btn.closest(".lang-toggle"); group.querySelectorAll("button").forEach(b => b.classList.remove("on")); btn.classList.add("on"); }); }); document.querySelectorAll("[data-chip-group]").forEach(group => { const chips = group.querySelectorAll(".chip"); chips.forEach(chip => chip.addEventListener("click", () => { chips.forEach(c => c.classList.remove("is-on")); chip.classList.add("is-on"); })); });',
        ),
    )
)->toArray();
$runtimeMutationStateSelectors = array_map(static fn (array $island): string => (string) ($island['selector'] ?? ''), $runtimeMutationStateIslands['source_reports']['runtime_islands'] ?? array());
$assert(in_array('.lang-toggle', $runtimeMutationStateSelectors, true), 'runtime islands retain stable language-toggle query target');
$assert(2 === count($runtimeMutationStateSelectors), 'nested runtime targets collapse into their preserved stable query roots');
$assert(! in_array('.on', $runtimeMutationStateSelectors, true) && ! in_array('.is-on', $runtimeMutationStateSelectors, true), 'runtime islands do not report mutation-state classes as target selectors');
$separateRuntimeIslands = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><div class="runtime-parent"><button class="runtime-child">Nested</button></div><button class="runtime-child">Separate</button><script src="js/app.js"></script></main>',
            'js/app.js' => 'document.querySelector(".runtime-parent").addEventListener("click", () => {}); document.querySelectorAll(".runtime-child").forEach(button => button.addEventListener("click", () => {}));',
        ),
    )
)->toArray();
$separateRuntimeIslandSelectors = array_map(static fn (array $island): string => (string) ($island['selector'] ?? ''), $separateRuntimeIslands['source_reports']['runtime_islands'] ?? array());
$assert(2 === count($separateRuntimeIslandSelectors), 'runtime island collapse retains matching controls outside the preserved parent subtree');
$runtimeContext = ( new ArtifactCompiler() )->runtimeContextForSource(
    '<header><button class="theme-toggle">Theme</button><script src="js/app.js"></script></header>',
    'index.html',
    array(
        'index.html' => '<header><button class="theme-toggle">Theme</button><script src="js/app.js"></script></header>',
        'js/app.js'  => "document.querySelectorAll('.theme-toggle').forEach(button => {\n  const sync = () => button.setAttribute('aria-label', 'Toggle theme');\n  button.addEventListener('click', toggleTheme);\n});",
    )
);
$assert(in_array('.theme-toggle', $runtimeContext['runtime_dom_selectors'] ?? array(), true), 'standalone source runtime context exposes behavior-bearing DOM selectors');
$assert('js/app.js' === ($runtimeContext['runtime_script_metadata'][0]['path'] ?? ''), 'standalone source runtime context exposes materialized script metadata');

$artifactSvgSelectors = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><svg id="graph"></svg><svg id="mapsvg"></svg><svg id="mapSvg"></svg><svg id="miniSvg"></svg><section id="panel"><svg></svg></section><script src="js/app.js"></script></main>',
            'js/app.js'  => 'document.getElementById("graph"); document.querySelector("#mapsvg"); const mapSvg = document.getElementById("mapSvg"); mapSvg.appendChild(document.createElementNS("http://www.w3.org/2000/svg", "g")); const miniSvg = document.querySelector("#miniSvg"); miniSvg.setAttribute("data-ready", "1"); const panel = document.getElementById("panel"); const nested = panel.querySelector("svg"); nested.setAttribute("data-root", "1");',
        ),
    )
)->toArray();
$artifactSvgMarkup = (string) ($artifactSvgSelectors['serialized_blocks'] ?? '');
foreach ( array( 'graph', 'mapsvg', 'mapSvg', 'miniSvg' ) as $svgId ) {
    $assert(str_contains($artifactSvgMarkup, '<svg id="' . $svgId . '"'), 'artifact compiler preserves runtime-targeted SVG root #' . $svgId);
}
$assert(str_contains($artifactSvgMarkup, '<section id="panel"'), 'artifact compiler preserves script-appended SVG container root');
$assert('pass' === ($artifactSvgSelectors['source_reports']['runtime_dependency_parity']['status'] ?? ''), 'runtime parity passes for queried and script-populated SVG roots');

$normalizedFallbacks = ( new HtmlTransformer() )->transform(
    '<main><svg><circle cx="5" cy="5" r="5"></circle></svg><svg><script>alert(1)</script></svg><script src="/app.js">init()</script><canvas>Fallback</canvas><iframe src="javascript:alert(1)"></iframe></main>'
)->toArray();
$normalizedDiagnostics = $normalizedFallbacks['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$diagnosticsByCode = array();
foreach ( $normalizedDiagnostics as $diagnostic ) {
    $diagnosticsByCode[$diagnostic['diagnostic_code'] ?? ''] = $diagnostic;
}
$assertNormalizedFallbackDiagnostic($diagnosticsByCode['html_unsafe_inline_svg'] ?? array(), 'html_unsafe_inline_svg', 'warning', 'sanitization_review', 'image_asset');
$assertNormalizedFallbackDiagnostic($diagnosticsByCode['html_script_fallback'] ?? array(), 'html_script_fallback', 'warning', 'client_script_execution', 'script_asset');
$assert('runtime_island_preserved' === ($diagnosticsByCode['html_script_fallback']['conversion_classification'] ?? ''), 'script fallback is classified as runtime island preservation');
$assert('preserved_runtime_island' === ($diagnosticsByCode['html_script_fallback']['loss_class'] ?? ''), 'script fallback exposes preserved runtime island loss class');
$assert('preserved_runtime_island' === ($diagnosticsByCode['html_script_fallback']['diagnostic_class'] ?? ''), 'script fallback exposes preserved runtime island diagnostic class');
$assert('preserve_runtime_island' === ($diagnosticsByCode['html_script_fallback']['suggested_repair_class'] ?? ''), 'script fallback routes to runtime island preservation rather than unsupported HTML replacement');
$assert('runtime_script' === ($diagnosticsByCode['html_script_fallback']['pattern_family'] ?? ''), 'script fallback exposes generic pattern family');
$assert('preserve_runtime_island' === ($diagnosticsByCode['html_script_fallback']['suggested_generic_repair_class'] ?? ''), 'script fallback exposes generic repair class');
$scriptRuntimeIslands = array_values(array_filter($normalizedFallbacks['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'script' === ($island['kind'] ?? '')));
$assert(1 === count($scriptRuntimeIslands), 'runtime script fallback projects as a runtime island');
$assert('script_requires_runtime' === ($scriptRuntimeIslands[0]['preservation_reason'] ?? ''), 'runtime script island exposes preservation reason');
$assert('preserve' === ($scriptRuntimeIslands[0]['disposition'] ?? ''), 'runtime script island exposes accepted preserve disposition');
$assert('accepted_runtime_preservation' === ($scriptRuntimeIslands[0]['preservation_status'] ?? ''), 'runtime script island exposes accepted runtime preservation status');
$assert('preserve_verbatim' === ($scriptRuntimeIslands[0]['js_handling'] ?? ''), 'runtime script island exposes verbatim JS preservation intent');
$preservedRuntimeDiagnostics = array_values(array_filter($normalizedFallbacks['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'preserved_runtime_island' === ($diagnostic['code'] ?? '')));
$assert(1 <= count($preservedRuntimeDiagnostics), 'runtime script fallback emits preserved_runtime_island diagnostics');
$assert('preserved_runtime_island' === ($preservedRuntimeDiagnostics[0]['diagnostic_class'] ?? ''), 'preserved_runtime_island diagnostic exposes runtime-island diagnostic class');
$assert('accepted_runtime_preservation' === ($preservedRuntimeDiagnostics[0]['preservation_status'] ?? ''), 'preserved_runtime_island diagnostic exposes accepted preservation status');
$assertNormalizedFallbackDiagnostic($diagnosticsByCode['html_iframe_embed_fallback'] ?? array(), 'html_iframe_embed_fallback', 'warning', 'third_party_embed_runtime', 'embed');
$assert(! isset($diagnosticsByCode['html_inline_svg_fallback']), 'safe inline SVGs convert to inline core/html blocks instead of fallback diagnostics');
$assert(! isset($diagnosticsByCode['html_canvas_runtime_fallback']), 'non-runtime canvas does not emit runtime canvas fallback diagnostics');

$coffeeFixturePath = dirname(__DIR__, 3) . '/fixtures/websites/2-onepager-coffee/index.html';
$coffeeFixtureHtml = (string) file_get_contents($coffeeFixturePath);
$coffeeResult = ( new HtmlTransformer() )->transform($coffeeFixtureHtml)->toArray();
$coffeeScriptIslands = array_values(array_filter($coffeeResult['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'script' === ($island['kind'] ?? '')));
$assert(1 === count($coffeeScriptIslands), '2-onepager-coffee inline runtime script is classified as a single script runtime island');
$assert('script:nth-of-type(1)' === ($coffeeScriptIslands[0]['selector'] ?? ''), '2-onepager-coffee script island keeps the source selector');
$assert('script_requires_runtime' === ($coffeeScriptIslands[0]['preservation_reason'] ?? ''), '2-onepager-coffee script island keeps the runtime preservation reason');
$assert('accepted_runtime_preservation' === ($coffeeScriptIslands[0]['preservation_status'] ?? ''), '2-onepager-coffee script island is marked as accepted runtime preservation');
$assert('preserve_verbatim' === ($coffeeScriptIslands[0]['js_handling'] ?? ''), '2-onepager-coffee script island carries explicit verbatim JS preservation intent');
$coffeeScriptDiagnostics = array_values(array_filter($coffeeResult['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'preserved_runtime_island' === ($diagnostic['code'] ?? '') && 'script' === ($diagnostic['kind'] ?? '')));
$assert(1 === count($coffeeScriptDiagnostics), '2-onepager-coffee emits one script preserved_runtime_island diagnostic');
$assert('accepted_runtime_preservation' === ($coffeeScriptDiagnostics[0]['preservation_status'] ?? ''), '2-onepager-coffee diagnostic exposes accepted runtime preservation metadata');

$staticTemplate = ( new HtmlTransformer() )->transform(
    '<main><section><h2>Visible</h2><template><article><h3>Deferred article</h3><p>Readable metadata.</p></article></template><p>After.</p></section></main>'
)->toArray();
$staticTemplateDiagnostics = $staticTemplate['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$staticTemplateMetadata = array_values(array_filter($staticTemplateDiagnostics, static fn (array $diagnostic): bool => 'html_template_metadata' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(1 === count($staticTemplateMetadata), 'static HTML template emits bounded metadata instead of unsupported fallback');
$assert('native_conversion' === ($staticTemplateMetadata[0]['conversion_classification'] ?? ''), 'static HTML template metadata is not classified as unsupported loss');
$assert('inert_template_metadata' === ($staticTemplateMetadata[0]['pattern_family'] ?? ''), 'static HTML template exposes generic inert template pattern family');
$assert('none' === ($staticTemplateMetadata[0]['runtime_requirement'] ?? ''), 'static HTML template metadata does not require runtime');
$staticTemplateUnsupported = array_values(array_filter($staticTemplateDiagnostics, static fn (array $diagnostic): bool => 'html_unsupported_element' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(array() === $staticTemplateUnsupported, 'static HTML template does not emit unsupported element fallback diagnostics');
$assert(! str_contains((string) ($staticTemplate['serialized_blocks'] ?? ''), 'Deferred article'), 'static HTML template content is omitted from visual block output');

$runtimeTemplate = ( new HtmlTransformer() )->transform(
    '<main><div id="content-store" hidden><template data-content="readme"><article><h1>Runtime readme</h1><p>Loaded by app.js.</p></article></template></div><script src="/app.js"></script></main>'
)->toArray();
$runtimeTemplateDiagnostics = $runtimeTemplate['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$runtimeTemplateFallbacks = array_values(array_filter($runtimeTemplateDiagnostics, static fn (array $diagnostic): bool => 'html_template_runtime_fallback' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(1 === count($runtimeTemplateFallbacks), 'runtime HTML template emits template runtime fallback metadata');
$assert('runtime_island_preserved' === ($runtimeTemplateFallbacks[0]['conversion_classification'] ?? ''), 'runtime HTML template fallback is classified as preserved runtime island');
$assert('runtime_template' === ($runtimeTemplateFallbacks[0]['pattern_family'] ?? ''), 'runtime HTML template exposes generic runtime template pattern family');
$templateRuntimeIslands = array_values(array_filter($runtimeTemplate['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'template' === ($island['kind'] ?? '')));
$assert(1 === count($templateRuntimeIslands), 'runtime HTML template projects as a runtime island');
$assert('template_requires_runtime' === ($templateRuntimeIslands[0]['preservation_reason'] ?? ''), 'runtime HTML template island exposes preservation reason');
$assert('data_template' === ($templateRuntimeIslands[0]['template_role'] ?? ''), 'runtime HTML template island preserves source role metadata');
$assert(! str_contains((string) ($runtimeTemplate['serialized_blocks'] ?? ''), '<!-- wp:html'), 'runtime HTML template does not emit raw HTML fallback blocks');
$assert(! str_contains((string) ($runtimeTemplate['serialized_blocks'] ?? ''), '<template'), 'runtime HTML template does not serialize inert template markup into visual output');

// An addressable template needs a page script to clone it; without one it is inert.
foreach ( array( '' => 'html_template_metadata', '<script src="/search.js"></script>' => 'html_template_runtime_fallback' ) as $script => $expectedCode ) {
    $addressable = ( new HtmlTransformer() )->transform('<main><template id="searchConfigInputsTemplate"><div class="search-param"><h4>Status</h4><label><input type="radio" name="activeOrSold"> Active</label></div></template>' . $script . '</main>')->toArray();
    $codes = array_column($addressable['source_reports']['conversion_report']['fallback_diagnostics'] ?? array(), 'diagnostic_code');
    $assert(in_array($expectedCode, $codes, true) && 1 === count(array_intersect($codes, array( 'html_template_metadata', 'html_template_runtime_fallback' ))), "addressable template with" . ('' === $script ? 'out' : '') . " a page script emits {$expectedCode}");
}

$controlOnlyDataTemplate = ( new HtmlTransformer() )->transform(
    '<main><form><p>Give today</p><template class="cadence-template" data-monthly-label="Monthly Donation" data-weekly-label="Weekly Donation"><fieldset class="form-item field select"><div class="dropdownWrapper"><select aria-label="Donation Frequency" class="dropdownSelect"><option value="ONE_TIME">One-Time Donation</option></select><span class="form-input-effects" aria-hidden="true"><span class="form-input-effects-border"></span></span><div class="accessoryIcon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="12"><path d="M0.4 1.5L9 11.1Z"></path></svg></div></div></fieldset></template></form></main>'
)->toArray();
$controlOnlyDataTemplateDiagnostics = $controlOnlyDataTemplate['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$controlOnlyDataTemplateMetadata = array_values(array_filter($controlOnlyDataTemplateDiagnostics, static fn (array $diagnostic): bool => 'html_template_metadata' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(1 === count($controlOnlyDataTemplateMetadata) && 'template_static_metadata' === ($controlOnlyDataTemplateMetadata[0]['reason'] ?? '') && 'none' === ($controlOnlyDataTemplateMetadata[0]['runtime_requirement'] ?? ''), 'data-* template with only form-control body emits static template metadata');
$controlOnlyDataTemplateFallbacks = array_values(array_filter($controlOnlyDataTemplate['fallbacks'] ?? array(), static fn (array $fallback): bool => 'template' === ($fallback['tag'] ?? '')));
$assert(1 === count($controlOnlyDataTemplateFallbacks) && 'static_template_metadata' === ($controlOnlyDataTemplateFallbacks[0]['template_role'] ?? ''), 'data-* template with only form-control body reports static template role');
$assert(array() === array_values(array_filter($controlOnlyDataTemplateDiagnostics, static fn (array $diagnostic): bool => 'html_template_runtime_fallback' === ($diagnostic['diagnostic_code'] ?? ''))), 'data-* template with only form-control body does not emit runtime template fallback');
$assert(array() === array_values(array_filter($controlOnlyDataTemplate['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'template' === ($island['kind'] ?? ''))), 'data-* template with only form-control body is not a runtime island');

$inertLightboxTemplate = ( new HtmlTransformer() )->transform(
    '<main><button type="button" class="js-lightbox-trigger"><img src="https://example.test/hero.jpg" alt="Hero"><template class="js-cdk-image-lightbox-template"><div role="dialog" aria-label="Image"><button type="button" class="sqs-lightbox-close">Close</button></div></template></button></main>'
)->toArray();
$inertLightboxDiagnostics = $inertLightboxTemplate['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$inertLightboxMetadata = array_values(array_filter($inertLightboxDiagnostics, static fn (array $diagnostic): bool => 'html_template_metadata' === ($diagnostic['diagnostic_code'] ?? '')));
$inertLightboxRuntime = array_values(array_filter($inertLightboxDiagnostics, static fn (array $diagnostic): bool => 'html_template_runtime_fallback' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(1 === count($inertLightboxMetadata), 'lightbox clone templates emit inert metadata instead of runtime fallback');
$assert(array() === $inertLightboxRuntime, 'lightbox clone templates are not runtime islands');
$assert(0 === (int) ($inertLightboxTemplate['metrics']['fallback_count'] ?? -1), 'inert template metadata does not increment quality fallback_count');
$assert(! str_contains((string) ($inertLightboxTemplate['serialized_blocks'] ?? ''), '<template'), 'lightbox clone templates stay out of visual block output');

$canvasFallback = ( new HtmlTransformer() )->transform(
    '<main><canvas id="bonsai" class="stage" width="640" height="360">Fallback</canvas><script src="/js/script.js"></script></main>',
    array('runtime_canvas_selectors' => array('#bonsai'))
)->toArray();
$canvasIsland = $canvasFallback['source_reports']['runtime_islands'][0] ?? array();
$canvasFallbackRows = array_values(array_filter($canvasFallback['fallbacks'] ?? array(), static fn (array $fallback): bool => 'canvas_requires_runtime' === ($fallback['reason'] ?? '')));
$assert(array() === $canvasFallbackRows, 'runtime canvas preservation does not emit canvas fallback diagnostics');
$assert('canvas' === ($canvasIsland['kind'] ?? ''), 'runtime canvas projects as a runtime island');
$assert('canvas_requires_runtime' === ($canvasIsland['preservation_reason'] ?? ''), 'runtime canvas island exposes preservation reason');
$assert('runtime_canvas' === ($canvasIsland['pattern_family'] ?? ''), 'runtime canvas island exposes generic pattern family');
$assert(str_contains((string) ($canvasFallback['serialized_blocks'] ?? ''), 'id="bonsai"'), 'runtime canvas serialized output preserves id for runtime mapping');
$canvasRuntimeIslands = array_values(array_filter($canvasFallback['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'canvas' === ($island['kind'] ?? '')));
$assert(1 === count($canvasRuntimeIslands), 'runtime canvas projects as a bounded runtime island');
$assert('#bonsai' === ($canvasRuntimeIslands[0]['selector'] ?? ''), 'runtime canvas island preserves script-addressable selector');
$assert(str_contains((string) ($canvasRuntimeIslands[0]['source_snippet'] ?? ''), '<canvas id="bonsai"'), 'runtime canvas island preserves bounded source snippet for runtime mapping');
$assert(1 === count($canvasRuntimeIslands[0]['required_scripts'] ?? array()), 'runtime canvas island preserves required script context');
$assert(str_contains((string) ($canvasFallback['serialized_blocks'] ?? ''), '<!-- wp:custom/canvas'), 'runtime canvas emits a typed companion block instead of core/html');
$assert(str_contains((string) ($canvasFallback['serialized_blocks'] ?? ''), '<canvas id="bonsai"') && str_contains((string) ($canvasFallback['serialized_blocks'] ?? ''), '>Fallback</canvas>'), 'runtime canvas preserves source canvas attributes and fallback text');

$runtimePreserved = ( new HtmlTransformer() )->transform(
    '<main><canvas id="stage" aria-hidden="true"></canvas><input id="amount" value="10"><div id="app-shell">Runtime shell</div></main>',
    array(
        'runtime_canvas_selectors' => array('#stage'),
        'runtime_dom_selectors'    => array('#amount', '#app-shell'),
    )
)->toArray();
$runtimeSelectors = $runtimePreserved['source_reports']['conversion_report']['selector_summary']['selectors'] ?? array();
$runtimeClassifications = array();
foreach ( $runtimeSelectors as $selector ) {
    if ( 'block' === ($selector['kind'] ?? '') && 'core/html' === ($selector['block_name'] ?? '') ) {
        $runtimeClassifications[$selector['tag'] ?? ''] = $selector['conversion_classification'] ?? '';
    }
    if ( 'runtime_island' === ($selector['kind'] ?? '') ) {
        $runtimeClassifications[$selector['tag'] ?? ''] = $selector['conversion_classification'] ?? '';
    }
}
$assert('runtime_island_preserved' === ($runtimeClassifications['canvas'] ?? ''), 'runtime-preserved canvas metadata is classified as runtime island preservation');
$assert('runtime_island_preserved' === ($runtimeClassifications['input'] ?? ''), 'runtime-preserved control metadata is classified as runtime island preservation');
$runtimePreservedIslandKinds = array_map(static fn (array $island): string => (string) ($island['kind'] ?? ''), $runtimePreserved['source_reports']['runtime_islands'] ?? array());
$assert(in_array('dom', $runtimePreservedIslandKinds, true), 'runtime-preserved DOM target projects as a runtime island');
$runtimeSummary = $runtimePreserved['source_reports']['conversion_report']['conversion_classification_summary']['by_classification'] ?? array();
$assert(3 <= ($runtimeSummary['runtime_island_preserved'] ?? 0), 'conversion report summarizes runtime island preservation counts');

$decorativeSvgLayout = ( new HtmlTransformer() )->transform(
    '<div class="layout"><aside><svg class="brand-mark" aria-hidden="true"><path d="M0 0h10v10z"></path></svg><button id="navToggle" aria-label="Toggle navigation">Menu</button></aside><div id="overlay"></div><main><h1>Docs</h1><p>Readable content.</p></main></div>',
    array('runtime_dom_selectors' => array('#navToggle', '#overlay'))
)->toArray();
$decorativeSvgLayoutShellHtml = array_values(array_filter(
    $decorativeSvgLayout['blocks'] ?? array(),
    static fn (array $block): bool => 'core/html' === ($block['blockName'] ?? '') && str_contains((string) ($block['attrs']['content'] ?? ''), 'class="layout"')
));
$assert(array() === $decorativeSvgLayoutShellHtml, 'decorative SVG descendants do not force an ordinary layout wrapper into a raw app-shell island');
$assert(str_contains((string) ($decorativeSvgLayout['serialized_blocks'] ?? ''), '<!-- wp:heading'), 'decomposed decorative-SVG layout keeps native content blocks');

$runtimeSvgLayout = ( new HtmlTransformer() )->transform(
    '<div class="layout"><svg id="graph" role="img" aria-label="Runtime graph"></svg><button id="run">Run</button></div>',
    array('runtime_dom_selectors' => array('#graph', '#run'))
)->toArray();
$runtimeSvgLayoutShellHtml = array_values(array_filter(
	$runtimeSvgLayout['blocks'] ?? array(),
	static fn (array $block): bool => 'core/html' === ($block['blockName'] ?? '') && str_contains((string) ($block['attrs']['content'] ?? ''), 'class="layout"')
));
$runtimeSvgLayoutIslandSelectors = array_map(static fn (array $island): string => (string) ($island['selector'] ?? ''), $runtimeSvgLayout['source_reports']['runtime_islands'] ?? array());
$assert(array() === $runtimeSvgLayoutShellHtml, 'runtime-addressed SVG surfaces do not force their enclosing layout into a raw app-shell island');
$assert(in_array('#graph', $runtimeSvgLayoutIslandSelectors, true), 'runtime-addressed SVG surfaces preserve the SVG as a bounded runtime island');
$assert(in_array('#run', $runtimeSvgLayoutIslandSelectors, true), 'runtime-addressed SVG layouts preserve sibling runtime controls as bounded runtime islands');

$staggeredCards = ( new HtmlTransformer() )->transform(
    '<div class="cards" data-stagger="120"><article class="card"><h2>One</h2><p>Alpha.</p></article><article class="card"><h2>Two</h2><p>Beta.</p></article></div>',
    array('runtime_dom_selectors' => array('[data-stagger]'))
)->toArray();
$staggeredCardsHtml = array_values(array_filter(
    $staggeredCards['blocks'] ?? array(),
    static fn (array $block): bool => 'core/html' === ($block['blockName'] ?? '') && str_contains((string) ($block['attrs']['content'] ?? ''), 'data-stagger')
));
$assert(array() === $staggeredCardsHtml, 'presentational data-stagger animation hooks do not preserve card grids as raw runtime HTML');
$assert(str_contains((string) ($staggeredCards['serialized_blocks'] ?? ''), '<!-- wp:heading'), 'staggered card grids decompose to native editable blocks');

$unsupportedLoss = ( new HtmlTransformer() )->transform('<main><applet code="clock.class"></applet></main>')->toArray();
$unsupportedDiagnostic = $unsupportedLoss['source_reports']['conversion_report']['fallback_diagnostics'][0] ?? array();
$assert('html_unsupported_element' === ($unsupportedDiagnostic['diagnostic_code'] ?? ''), 'unsupported element emits fallback diagnostic');
$assert('unsupported_loss' === ($unsupportedDiagnostic['conversion_classification'] ?? ''), 'true unsupported fallback is classified as unsupported loss');
$assert('unsupported_applet' === ($unsupportedDiagnostic['pattern_family'] ?? ''), 'unsupported fallback exposes tag-specific pattern family');
$assert('add_generic_pattern_recognizer' === ($unsupportedDiagnostic['suggested_generic_repair_class'] ?? ''), 'unsupported fallback exposes generic recognizer repair class');
$assert('inside_main' === ($unsupportedDiagnostic['parent_reason'] ?? ''), 'unsupported fallback exposes parent context reason');

$decorativeCanvas = ( new HtmlTransformer() )->transform(
    '<main><section class="hero"><canvas id="stars" aria-hidden="true"></canvas><h1>Stars</h1></section></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$assert('success' === ($decorativeCanvas['status'] ?? ''), 'decorative canvas without runtime selectors does not trip strict fallback gates', (string) ($decorativeCanvas['status'] ?? ''));
$assert(array() === ($decorativeCanvas['fallbacks'] ?? array()), 'decorative canvas without runtime selectors is preserved without a runtime fallback');
$assert(str_contains((string) ($decorativeCanvas['serialized_blocks'] ?? ''), '<!-- wp:custom/canvas') && str_contains((string) ($decorativeCanvas['serialized_blocks'] ?? ''), 'aria-hidden="true"'), 'decorative canvas keeps its native accessible surface in a typed block');

$staticCanvas = ( new HtmlTransformer() )->transform(
    '<main><canvas id="static-canvas" class="preview" width="640" height="360"></canvas><h2>Static preview</h2></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$assert('success' === ($staticCanvas['status'] ?? ''), 'static canvas without runtime selectors does not trip strict fallback gates', (string) ($staticCanvas['status'] ?? ''));
$assert(array() === ($staticCanvas['fallbacks'] ?? array()), 'static canvas without runtime selectors does not emit a runtime fallback');
$assert(str_contains((string) ($staticCanvas['serialized_blocks'] ?? ''), '<!-- wp:custom/canvas') && str_contains((string) ($staticCanvas['serialized_blocks'] ?? ''), 'id="static-canvas"'), 'static canvas preserves its native element in a typed block');

$starfieldCanvas = ( new HtmlTransformer() )->transform(
    '<main><canvas class="starfield" aria-hidden="true"></canvas><h1>Night sky</h1></main>'
)->toArray();
$assert(array() === ($starfieldCanvas['source_reports']['runtime_islands'] ?? array()), 'decorative starfield canvas without runtime selectors is not reported as a runtime island');
$assert(array() === ($starfieldCanvas['fallbacks'] ?? array()), 'decorative starfield canvas without runtime selectors does not emit runtime fallback diagnostics');
$assert(str_contains((string) ($starfieldCanvas['serialized_blocks'] ?? ''), '<canvas class="starfield" aria-hidden="true"></canvas>'), 'decorative starfield canvas remains a native element without claiming animation parity');

$safeDecorativeSvg = ( new HtmlTransformer() )->transform(
    '<main><svg aria-hidden="true" viewBox="0 0 10 10"><circle cx="5" cy="5" r="5"></circle></svg><div class="site-logo"><svg viewBox="0 0 10 10"><path d="M0 0h10v10H0z"></path></svg></div></main>'
)->toArray();
$safeDecorativeDiagnostics = $safeDecorativeSvg['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$assert(array() === $safeDecorativeDiagnostics, 'safe decorative inline SVGs do not emit fallback diagnostics');
$assert(1 <= ($safeDecorativeSvg['metrics']['block_count'] ?? 0), 'safe decorative inline SVG wrappers still materialize when they carry presentation signals');
$assert(str_contains((string) ($safeDecorativeSvg['serialized_blocks'] ?? ''), 'assets/materialized-svg/'), 'safe passive decorative inline SVGs serialize as native image asset URLs');
$assert(str_contains((string) ($safeDecorativeSvg['assets'][0]['content'] ?? ''), '<svg'), 'safe logo-like inline SVG markup is preserved inside the generated .svg asset');
$assert(1 <= count($safeDecorativeSvg['assets'] ?? array()), 'safe decorative inline SVG generates external .svg image assets');
$assert(str_contains((string) ($safeDecorativeSvg['serialized_blocks'] ?? ''), 'site-logo'), 'safe logo-like inline SVG context preserves its wrapper class');

$unsafeDecorativeSvg = ( new HtmlTransformer() )->transform(
    '<main><svg aria-hidden="true" viewBox="0 0 10 10"><script>alert(1)</script><circle onclick="alert(1)" cx="5" cy="5" r="5"></circle></svg></main>'
)->toArray();
$unsafeDecorativeContent = (string) ($unsafeDecorativeSvg['blocks'][0]['attrs']['content'] ?? '');
$assert('core/html' === ($unsafeDecorativeSvg['blocks'][0]['blockName'] ?? ''), 'unsafe decorative inline SVG is sanitized and preserved as a core/html block rather than dropped');
$assert(array() === ($unsafeDecorativeSvg['source_reports']['conversion_report']['fallback_diagnostics'] ?? array()), 'sanitized decorative inline SVG keeps its artwork and emits no fallback diagnostic');
$assert(str_contains($unsafeDecorativeContent, '<circle'), 'unsafe decorative inline SVG keeps its shape markup after sanitization');
$assert(! str_contains($unsafeDecorativeContent, '<script'), 'unsafe decorative inline SVG strips scripts while keeping the shapes');
$assert(! str_contains($unsafeDecorativeContent, 'onclick'), 'unsafe decorative inline SVG strips event-handler attributes while keeping the shapes');
$unsafeSvgEvidence = $unsafeDecorativeSvg['source_reports']['conversion_report']['core_html_fallback_evidence'] ?? array();
$unsafeSvgEmission = $unsafeSvgEvidence['emissions'][0] ?? array();
$assert('blocks-engine/core-html-fallback-evidence/v1' === ($unsafeSvgEvidence['schema'] ?? ''), 'core/html emissions expose versioned fallback evidence');
$assert('sanitization' === ($unsafeSvgEmission['reason'] ?? '') && '' !== ($unsafeSvgEmission['source_selector'] ?? '') && '' !== ($unsafeSvgEmission['block_path'] ?? ''), 'core/html evidence has a deterministic generic reason and source selector/path');
$assert(64 === strlen((string) ($unsafeSvgEmission['source_subtree']['digest'] ?? '')) && 64 === strlen((string) ($unsafeSvgEmission['emitted']['content_digest'] ?? '')), 'core/html evidence hashes source and emitted content');
$assert(! str_contains((string) ($unsafeSvgEmission['source_subtree']['snippet'] ?? ''), 'alert(1)') && ! str_contains((string) ($unsafeSvgEmission['source_subtree']['snippet'] ?? ''), 'onclick'), 'core/html evidence source snippets exclude source values and script payloads');

$interactions = ( new HtmlTransformer() )->transform(
    '<main><button aria-controls="panel" aria-expanded="false" data-action="toggle">Toggle</button><section id="panel">Panel</section><div role="tablist"><button role="tab" aria-controls="tab-one">One</button></div><div id="tab-one">Tab one</div><dialog id="signup">Join</dialog><div class="hero-carousel"><button class="carousel-next">Next</button></div></main>'
)->toArray();
$interactionKinds = array_map(static fn (array $candidate): string => (string) ($candidate['kind'] ?? ''), $interactions['source_reports']['interaction_candidates'] ?? array());
$assert(in_array('control', $interactionKinds, true), 'HTML source report detects declarative control interactions');
$assert(in_array('tabs', $interactionKinds, true), 'HTML source report detects tab interactions');
$assert(in_array('modal', $interactionKinds, true), 'HTML source report detects modal-ish interactions');
$assert(in_array('carousel', $interactionKinds, true), 'HTML source report detects carousel-ish interactions');
$assert('#panel' === ($interactions['source_reports']['interaction_candidates'][0]['target'] ?? ''), 'control interaction candidate exposes aria-controls target');

require_once dirname(__DIR__) . '/fixtures/published-control-boxes.php';
$emptyRuntimeControl = ( new HtmlTransformer() )->transform(
    '<main><button class="nav-toggle" aria-label="Open navigation" aria-expanded="false"><span></span><span></span><span></span></button></main>'
)->toArray();
$assert(str_contains((string) ($emptyRuntimeControl['serialized_blocks'] ?? ''), 'nav-toggle'), 'empty runtime control button class is preserved for scripts');
$assert(1 === preg_match('/<button [^>]*aria-expanded="false"/', published_control_boxes((string) ($emptyRuntimeControl['serialized_blocks'] ?? ''))), 'empty icon control retains ARIA state on its native button');

// Behavior-loss diagnostic: an interactive control converted to a static block
// without its behavior must surface a generic, severity-warning finding so the
// loss is no longer silent. Detection is structural (handler attributes, ARIA
// control state, declarative JS hooks, button role on a non-button), never a
// fixture-specific class string.
$behaviorLossCollect = static function (array $result): array {
    $codes = array();
    foreach ( $result['fallbacks'] ?? array() as $fallback ) {
        if ( 'interactive_control_behavior_lost' === ($fallback['diagnostic_code'] ?? '') ) {
            $codes[] = $fallback;
        }
    }
    return $codes;
};

$handlerControl = ( new HtmlTransformer() )->transform('<main><button onclick="doThing()">Act</button></main>')->toArray();
$handlerFindings = $behaviorLossCollect($handlerControl);
$assert(1 === count($handlerFindings), 'a button with an onclick handler that becomes a static block emits one behavior-loss finding');
$assert(in_array('onclick', $handlerFindings[0]['interaction_signals'] ?? array(), true), 'behavior-loss finding records the structural interaction signal');
$assert('warning' === ($handlerFindings[0]['severity'] ?? ''), 'behavior-loss finding is a warning');
$assert('behavior_loss' === ($handlerFindings[0]['conversion_classification'] ?? ''), 'behavior-loss finding is classified as behavior loss');
$assert('restore_interactive_behavior' === ($handlerFindings[0]['suggested_repair_class'] ?? ''), 'behavior-loss finding routes to the feature-parity repair bucket');
$assert('interactive_control' === ($handlerFindings[0]['pattern_family'] ?? ''), 'behavior-loss finding exposes the generic interactive control pattern family');
$handlerLossDiagnostic = array_values(array_filter($handlerControl['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'interactive_control_behavior_lost' === ($diagnostic['code'] ?? '')));
$assert(1 === count($handlerLossDiagnostic), 'behavior-loss finding is projected into the diagnostics stream');

$ariaToggleNoNav = ( new HtmlTransformer() )->transform('<main><header><button aria-controls="missing" aria-expanded="false"><span></span></button></header></main>')->toArray();
$assert(array() === $behaviorLossCollect($ariaToggleNoNav), 'ARIA state without a handler or available script remains a static native control without a behavior-loss finding');

$roleButtonControl = ( new HtmlTransformer() )->transform('<main><div role="button" data-action="open">Open</div></main>')->toArray();
$assert(1 === count($behaviorLossCollect($roleButtonControl)), 'a non-button element with role=button plus a declarative handler emits a behavior-loss finding');

$inertPopupControl = ( new HtmlTransformer() )->transform('<main><a role="button" aria-haspopup="dialog" data-popupid="x">Contact</a><div role="button" aria-label="Enlarge"><span>Enlarge</span></div></main>')->toArray();
$assert(array() === $behaviorLossCollect($inertPopupControl), 'static controls with inert popup metadata retain native content without inferred runtime fallbacks');

$stylesheetInContent = ( new HtmlTransformer() )->transform('<main><link rel="stylesheet" href="theme.css"><p>Visible copy</p></main>')->toArray();
$assert(array() === ($stylesheetInContent['fallbacks'] ?? array()) && str_contains((string) ($stylesheetInContent['serialized_blocks'] ?? ''), 'Visible copy') && ! str_contains((string) ($stylesheetInContent['serialized_blocks'] ?? ''), '<link'), 'document resource links do not become page-content fallbacks');

$inertSvgStorage = ( new HtmlTransformer() )->transform('<main><svg aria-hidden="true" style="display:none"><defs id="store"></defs></svg><p>Visible copy</p></main>')->toArray();
$assert(! str_contains((string) ($inertSvgStorage['serialized_blocks'] ?? ''), '<!-- wp:html') && str_contains((string) ($inertSvgStorage['serialized_blocks'] ?? ''), 'Visible copy'), 'hidden SVG storage without drawable or accessible content does not become a page-content island');

// Negatives: ordinary content must stay silent.
$plainButton = ( new HtmlTransformer() )->transform('<main><button type="submit">Sign Up</button></main>')->toArray();
$assert(array() === $behaviorLossCollect($plainButton), 'a plain button with no interaction signals does not emit a behavior-loss finding');

$plainLink = ( new HtmlTransformer() )->transform('<main><a href="/about">About</a></main>')->toArray();
$assert(array() === $behaviorLossCollect($plainLink), 'a plain link does not emit a behavior-loss finding');

$roleButtonLink = ( new HtmlTransformer() )->transform('<main><a role="button" href="/buy">Buy</a></main>')->toArray();
$assert(array() === $behaviorLossCollect($roleButtonLink), 'a real link styled with role=button preserves navigation and does not emit a behavior-loss finding');

$valueDataAttribute = ( new HtmlTransformer() )->transform('<main><span data-target="47200">0</span></main>')->toArray();
$assert(array() === $behaviorLossCollect($valueDataAttribute), 'a data-* attribute that carries a value rather than binding behavior does not emit a behavior-loss finding');

$foldedNavToggle = ( new HtmlTransformer() )->transform('<header><div class="header-inner"><a class="brand" href="/">Logo</a><nav class="nav-links"><a href="/">Home</a><a href="/about">About</a></nav><button class="nav-toggle" aria-label="Open navigation menu" aria-controls="mobile-nav" aria-expanded="false"><span></span><span></span><span></span></button></div></header><nav class="mobile-nav" id="mobile-nav"><a href="/">Home</a><a href="/about">About</a></nav>')->toArray();
$assert(array() === $behaviorLossCollect($foldedNavToggle), 'a hamburger toggle folded into core/navigation does not emit a behavior-loss finding');

assertSame(array(), $runtimeCanvasResult['fallbacks'], 'runtime-targeted canvas elements should be preserved without fallback diagnostics.');
assertSame('custom/canvas', $runtimeCanvasResult['blocks'][0]['blockName'], 'runtime-targeted canvas elements should be materialized as an editable companion block.');
$assert(str_contains((string) ($runtimeCanvasResult['serialized_blocks'] ?? ''), 'id="fixture-canvas"'), 'runtime-targeted canvas serialized output should preserve the native target.');

fwrite(STDOUT, "html-runtime contract passed.\n");
