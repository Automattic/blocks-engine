<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$artifactInlineScript = $compiler->compile(
    array(
        'schema'         => ArtifactCompiler::INPUT_SCHEMA,
        'generated_html' => '<!doctype html><html><head><script type="application/ld+json">{"name":"metadata"}</script></head><body><main><h1>Cafe</h1></main><script defer>document.documentElement.classList.add("hydrated");</script></body></html>',
    )
)->toArray();
$artifactInlineScriptAssets = $artifactInlineScript['source_reports']['wordpress_site_plan']['assets'] ?? array();
$artifactInlineScriptAsset = array_values(array_filter($artifactInlineScriptAssets, static fn (array $asset): bool => 'inline-script' === ($asset['source'] ?? '')))[0] ?? array();
$assert('js' === ($artifactInlineScriptAsset['kind'] ?? ''), 'artifact inline executable script becomes a JS materialization asset');
$assert('script' === ($artifactInlineScriptAsset['role'] ?? ''), 'artifact inline executable script asset has script role');
$assert('behavior' === ($artifactInlineScriptAsset['intent'] ?? ''), 'artifact inline executable script asset has behavior intent');
$assert('body' === ($artifactInlineScriptAsset['inline_references'][0]['placement'] ?? ''), 'artifact inline executable script placement is preserved');
$assert(true === ($artifactInlineScriptAsset['inline_references'][0]['defer'] ?? false), 'artifact inline executable script defer metadata is preserved');
$assert(1 === preg_match('#^inline/[a-f0-9]{64}\.js$#', $artifactInlineScriptAsset['source_path'] ?? ''), 'artifact inline executable script path is stable and indexed by source script position');
$assert('script:nth-of-type(2)' === ($artifactInlineScriptAsset['inline_references'][0]['selector'] ?? ''), 'artifact inline executable script selector is preserved');
$assert(str_contains((string) ($artifactInlineScriptAsset['content'] ?? ''), 'classList.add'), 'artifact inline executable script content is preserved');
$assert(in_array($artifactInlineScriptAsset['source_path'], array_column($artifactInlineScript['source_reports']['wordpress_site_plan']['assets'] ?? array(), 'source_path'), true), 'artifact inline executable script is exposed as a canonical plan asset');
$assert(! str_contains((string) ($artifactInlineScript['serialized_blocks'] ?? ''), '<!-- wp:html'), 'artifact materialized inline script does not become a core/html fallback block');
$assert(! str_contains((string) ($artifactInlineScript['serialized_blocks'] ?? ''), 'classList.add'), 'artifact materialized inline script body is removed from serialized block content');

$splitUtilityChrome = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="position.css"><link rel="stylesheet" href="inset.css"></head><body><header class="fixed top-0">Brand</header><main><h1>Title</h1><div class="sticky">Sticky</div><div class="top-4">Separate top</div></main></body></html>',
            'position.css' => '.fixed{position:fixed}.sticky{position:sticky}',
            'inset.css' => '.top-0{top:0}.top-4{top:4px}',
        ),
    )
)->toArray();
$splitUtilitySupport = '';
foreach ($splitUtilityChrome['source_reports']['wordpress_site_plan']['assets'] ?? array() as $asset) {
    if ('after-author' === ($asset['stylesheet_placement'] ?? '')) {
        $splitUtilitySupport .= $asset['content'] ?? '';
    }
}
$assert(str_contains($splitUtilitySupport, 'body.admin-bar .fixed.top-0{top:calc((0px) + var(--wp-admin--admin-bar--height,32px))!important}'), 'artifact pairs fixed and top utilities across stylesheets on the same header');
$assert(str_contains($splitUtilitySupport, '@media screen and (max-width:600px){body.admin-bar .fixed.top-0{top:0!important}}'), 'artifact restores the authored top at the mobile admin-bar breakpoint');
$assert(!str_contains($splitUtilitySupport, 'body.admin-bar .sticky.top-4') && !str_contains($splitUtilitySupport, 'body.admin-bar .fixed.top-4') && !str_contains($splitUtilitySupport, 'body.admin-bar .sticky.top-0'), 'artifact does not pair utility classes on separate elements');

$runtimeDependencySite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><canvas id="canvas" class="stage"></canvas><canvas id="unused-canvas"></canvas><div id="status-container"><h2>Status</h2><p>Ready</p></div><script src="js/script.js"></script><script src="js/rum.js"></script><script id="netlify-rum-container" src="js/self-rum.js" data-netlify-cwv-token="token"></script></main>',
            'js/script.js' => 'const canvas = document.getElementById("canvas"); canvas.getContext("2d"); const stage = document.querySelector(".stage"); stage.getContext("2d"); const status = document.querySelector("#status-container"); status.addEventListener("click", function () {});',
            'js/rum.js' => 'document.querySelector("#netlify-rum-target");',
            'js/self-rum.js' => 'document.querySelector("#netlify-rum-container")?.getAttribute("data-netlify-cwv-token");',
        ),
    )
)->toArray();
$runtimeDependencyReport = $runtimeDependencySite['source_reports']['runtime_dependency_parity'] ?? array();
$runtimeDependencyConversionReport = $runtimeDependencySite['source_reports']['conversion_report']['runtime_dependency_parity'] ?? array();
$runtimeFindings = $runtimeDependencyReport['findings'] ?? array();
$canvasFinding = null;
$rumFinding = null;
$selfRumFinding = null;
foreach ( $runtimeFindings as $finding ) {
    if ( '#canvas' === ($finding['selector'] ?? '') ) {
        $canvasFinding = $finding;
    }
    if ( '#netlify-rum-target' === ($finding['selector'] ?? '') ) {
        $rumFinding = $finding;
    }
    if ( '#netlify-rum-container' === ($finding['selector'] ?? '') ) {
        $selfRumFinding = $finding;
    }
}
$canvasDependency = null;
$stageDependency = null;
$statusDependency = null;
$selfRumDependency = null;
foreach ( $runtimeDependencyReport['dependencies'] ?? array() as $dependency ) {
    if ( '#canvas' === ($dependency['selector'] ?? '') ) {
        $canvasDependency = $dependency;
    }
    if ( '.stage' === ($dependency['selector'] ?? '') ) {
        $stageDependency = $dependency;
    }
    if ( '#status-container' === ($dependency['selector'] ?? '') ) {
        $statusDependency = $dependency;
    }
    if ( '#netlify-rum-container' === ($dependency['selector'] ?? '') ) {
        $selfRumDependency = $dependency;
    }
}
$runtimeDependencyMarkup = (string) ($runtimeDependencySite['serialized_blocks'] ?? '');
$assert('blocks-engine/php-transformer/runtime-dependency-parity/v1' === ($runtimeDependencyReport['schema'] ?? ''), 'runtime dependency parity report exposes schema');
$assert($runtimeDependencyReport === $runtimeDependencyConversionReport, 'conversion report projects runtime dependency parity');
$assert(null === $canvasFinding, 'runtime dependency parity does not report preserved canvas DOM target as missing');
$assert(null !== $canvasDependency, 'runtime dependency parity records canvas id dependency');
$assert('index.html' === ($canvasDependency['source_path'] ?? ''), 'runtime dependency parity records source path for canvas DOM target');
$assert('canvas' === ($canvasDependency['target_id'] ?? ''), 'runtime dependency parity records canvas target id');
$assert('canvas' === ($canvasDependency['target_kind'] ?? ''), 'runtime dependency parity identifies canvas source target kind');
$assert(true === ($canvasDependency['canvas_api'] ?? null), 'runtime dependency parity flags canvas 2d API usage');
$assert(true === ($canvasDependency['generated_present'] ?? null), 'runtime dependency parity passes preserved canvas id target');
$assert(null !== $stageDependency, 'runtime dependency parity records canvas class querySelector dependency');
$assert(true === ($stageDependency['generated_present'] ?? null), 'runtime dependency parity passes preserved canvas class target');
$assert(str_contains($runtimeDependencyMarkup, '<canvas id="canvas" class="stage"></canvas>'), 'artifact compiler emits referenced canvas runtime target markup');
$assert(str_contains($runtimeDependencyMarkup, 'unused-canvas'), 'artifact compiler retains unreferenced canvas markup without treating it as proved runtime animation');
$runtimeDependencyIslands = $runtimeDependencySite['source_reports']['runtime_islands'] ?? array();
$runtimeDependencyIslandsByKind = array();
foreach ( $runtimeDependencyIslands as $island ) {
    $runtimeDependencyIslandsByKind[$island['kind'] ?? ''][] = $island;
}
$assert(1 === count($runtimeDependencyIslandsByKind['canvas'] ?? array()), 'artifact compiler reports the preserved canvas as a runtime island');
$assert(1 === count($runtimeDependencyIslandsByKind['dom'] ?? array()), 'artifact compiler reports the runtime DOM target as a runtime island');
$runtimeDependencyCanvasIsland = $runtimeDependencyIslandsByKind['canvas'][0] ?? array();
$runtimeDependencyDomIsland = $runtimeDependencyIslandsByKind['dom'][0] ?? array();
$assert('canvas' === ($runtimeDependencyCanvasIsland['kind'] ?? ''), 'artifact runtime island identifies canvas kind');
$assert('#canvas' === ($runtimeDependencyCanvasIsland['selector'] ?? ''), 'artifact runtime island exposes canvas selector');
$assert('stage' === ($runtimeDependencyCanvasIsland['attributes']['class'] ?? ''), 'artifact runtime island exposes canvas class for runtime dependency parity');
$assert(str_contains((string) ($runtimeDependencyCanvasIsland['source_snippet'] ?? ''), '<canvas id="canvas" class="stage"></canvas>'), 'artifact runtime island exposes canvas source snippet');
$assert(! empty($runtimeDependencyCanvasIsland['required_scripts'] ?? array()), 'artifact runtime island exposes required script metadata');
$assert('#status-container' === ($runtimeDependencyDomIsland['selector'] ?? ''), 'artifact DOM runtime island exposes selector');
$assert('runtime_dom_target' === ($runtimeDependencyDomIsland['preservation_reason'] ?? ''), 'artifact DOM runtime island exposes preservation reason');
$assert($runtimeDependencyIslands === ($runtimeDependencySite['source_reports']['conversion_report']['runtime_islands'] ?? array()), 'artifact conversion report projects runtime islands');
$assert(null !== $statusDependency, 'runtime dependency parity records preserved status container dependency');
$assert('index.html' === ($statusDependency['source_path'] ?? ''), 'runtime dependency parity records source path for preserved DOM dependency');
$assert(true === ($statusDependency['generated_present'] ?? null), 'runtime dependency parity passes preserved div id target');
$assert(false === ($statusDependency['canvas_api'] ?? null), 'runtime dependency parity does not mark non-canvas DOM targets as canvas API dependencies');
$assert(! empty($statusDependency['events'] ?? array()), 'runtime dependency parity records simple addEventListener usage');
$assert('info' === ($rumFinding['severity'] ?? ''), 'telemetry-like runtime dependency misses are info severity');
$assert(null === $selfRumFinding, 'telemetry script self-target is not reported as a missing block DOM target');
$assert(null !== $selfRumDependency, 'runtime dependency parity records telemetry script self-target dependency');
$assert('script' === ($selfRumDependency['target_kind'] ?? ''), 'runtime dependency parity identifies telemetry script self-target kind');

$firstPartyRuntimeContracts = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><section class="panel"><p id="clock" class="clock">0 <span id="score">score</span></p><p data-counter="clock">Counter</p><p>Editable sibling</p></section><script src="js/clock.js"></script></main>',
            'js/clock.js' => 'document.getElementById("clock").textContent = "1"; document.querySelector(".clock").classList.add("ready"); document.querySelector("[data-counter]").textContent = "2"; document.querySelector("#score").closest(".panel").classList.add("ready");',
        ),
    )
)->toArray();
$firstPartyRuntimeMarkup = (string) ($firstPartyRuntimeContracts['serialized_blocks'] ?? '');
$firstPartyRuntimeDependencies = array_column($firstPartyRuntimeContracts['source_reports']['runtime_dependency_parity']['dependencies'] ?? array(), null, 'selector');
$firstPartyRuntimeDiagnostics = array_values(array_filter($firstPartyRuntimeContracts['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_dom_contract_preserved' === ($diagnostic['code'] ?? '')));
$firstPartyRuntimeDiagnosticSelectors = array_column($firstPartyRuntimeDiagnostics, 'selector');
$firstPartyRuntimeFallbacks = array_values(array_filter($firstPartyRuntimeContracts['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_dom_contract_fallback' === ($diagnostic['code'] ?? '')));
$assert('pass' === ($firstPartyRuntimeContracts['source_reports']['runtime_dependency_parity']['status'] ?? '') && array() === ($firstPartyRuntimeContracts['source_reports']['runtime_dependency_parity']['findings'] ?? array()), 'first-party ID, class, closest-parent, and data-attribute runtime selectors pass only when their generated contracts are present');
foreach (array('#clock', '.clock', '.panel', '[data-counter]', '#score') as $selector) {
    $assert(true === ($firstPartyRuntimeDependencies[$selector]['generated_present'] ?? null), 'first-party runtime dependency parity preserves ' . $selector);
}
$assert(in_array('#clock', $firstPartyRuntimeDiagnosticSelectors, true) && in_array('.clock', $firstPartyRuntimeDiagnosticSelectors, true) && in_array('#score', $firstPartyRuntimeDiagnosticSelectors, true) && '[data-counter]' === ($firstPartyRuntimeFallbacks[0]['selector'] ?? ''), 'per-target diagnostics distinguish native ID/class/inline preservation from data-attribute fallback');
$assert(str_contains($firstPartyRuntimeMarkup, '<section class="wp-block-group panel">') && str_contains($firstPartyRuntimeMarkup, '<p id="clock" class="clock">0 <span id="score">score</span></p>') && str_contains($firstPartyRuntimeMarkup, '<!-- wp:html --><p data-counter="clock">Counter</p><!-- /wp:html -->') && str_contains($firstPartyRuntimeMarkup, '<p>Editable sibling</p>') && ! str_contains($firstPartyRuntimeMarkup, '<mark data-counter='), 'runtime data attributes retain their source p tag in one bounded island while native parent and siblings remain editable', $firstPartyRuntimeMarkup);
$missingRuntimeContract = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDependencyParityReport())->fromArtifact(
    array(array('path' => 'js/clock.js', 'kind' => 'js', 'content' => 'document.querySelector("[data-counter]").textContent = "2";')),
    '<main><p data-counter="clock">0</p></main>',
    '<!-- wp:paragraph --><p>0</p><!-- /wp:paragraph -->',
    'index.html'
);
$assert('warning' === ($missingRuntimeContract['status'] ?? '') && 'runtime_dependency_target_missing' === ($missingRuntimeContract['findings'][0]['code'] ?? ''), 'runtime dependency parity fails closed when a required source selector is absent from generated markup');
$missingRuntimeCompile = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<main><style data-counter="clock">.clock{color:red}</style><p>Editable</p><script src="js/clock.js"></script></main>',
            'js/clock.js' => 'document.querySelector("[data-counter]").textContent = "2";',
        ),
    )
)->toArray();
$missingRuntimeCompileDiagnostics = array_values(array_filter($missingRuntimeCompile['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_dependency_target_missing' === ($diagnostic['code'] ?? '')));
$assert('success_with_warnings' === ($missingRuntimeCompile['status'] ?? '') && 'warning' === ($missingRuntimeCompileDiagnostics[0]['severity'] ?? '') && 'block' === ($missingRuntimeCompileDiagnostics[0]['unit'] ?? '') && '[data-counter]' === ($missingRuntimeCompileDiagnostics[0]['selector'] ?? '') && is_array($missingRuntimeCompile['source_reports']['wordpress_site_plan'] ?? null), 'ArtifactCompiler reports a required runtime selector parity miss as a deterministic block-level warning and keeps the site plan');

$expandedRuntimeTargetsSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><section id="app-root"><canvas class="preview" aria-label="Preview"></canvas><svg class="dial" viewBox="0 0 10 10" data-tool><circle cx="5" cy="5" r="4"></circle></svg><div data-tool></div><div id="mounted-app"></div></section><script src="js/runtime.js"></script></main>',
            'js/runtime.js' => 'const app = document.getElementById("app-root"); const scopedCanvas = app.querySelector("canvas"); scopedCanvas.getContext("2d"); document.querySelector("canvas.preview").getContext("2d"); const svgRoot = app.querySelector("svg"); svgRoot.addEventListener("pointerdown", function () {}); svgRoot.addEventListener("wheel", function () {}); document.querySelector("[data-tool]").addEventListener("click", function () {}); const mounted = document.getElementById("mounted-app"); mounted.appendChild(document.createElementNS("http://www.w3.org/2000/svg", "svg"));',
        ),
    )
)->toArray();
$expandedRuntimeReport = $expandedRuntimeTargetsSite['source_reports']['runtime_dependency_parity'] ?? array();
$expandedRuntimeDependencies = array();
foreach ( $expandedRuntimeReport['dependencies'] ?? array() as $dependency ) {
    $expandedRuntimeDependencies[$dependency['selector'] ?? ''] = $dependency;
}
$expandedRuntimeMarkup = (string) ($expandedRuntimeTargetsSite['serialized_blocks'] ?? '');
$assert('pass' === ($expandedRuntimeReport['status'] ?? ''), 'expanded runtime target selectors pass dependency parity');
foreach ( array('canvas.preview', 'canvas', 'svg', '[data-tool]', '#mounted-app') as $selector ) {
    $assert(true === ($expandedRuntimeDependencies[$selector]['generated_present'] ?? null), 'expanded runtime dependency preserves ' . $selector);
}
$assert(true === ($expandedRuntimeDependencies['canvas.preview']['canvas_api'] ?? null), 'compound canvas selector records canvas API usage');
$assert(str_contains($expandedRuntimeMarkup, '<canvas class="preview" aria-label="Preview"></canvas>'), 'compound canvas selector preserves canvas markup');
$assert(str_contains($expandedRuntimeMarkup, 'data-tool'), 'data attribute runtime selector remains addressable in generated markup');
$assert(true === ($expandedRuntimeDependencies['[data-tool]']['source_present'] ?? null), 'data attribute runtime selector is recorded as present in source markup');
$assert(str_contains($expandedRuntimeMarkup, 'mounted-app'), 'app root receiving appended children remains addressable in generated markup');
$assert(array() === ($expandedRuntimeReport['findings'] ?? array()), 'expanded runtime target selectors do not emit missing-target findings');

$runtimeTagSelectorSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><button type="button">Play</button><ul><li>Kick</li><li>Snare</li></ul><script src="js/runtime.js"></script></main>',
            'js/runtime.js' => 'document.querySelector("button").addEventListener("click", function () {}); document.querySelector("ul").classList.add("ready"); document.querySelector("li").addEventListener("pointerdown", function () {});',
        ),
    )
)->toArray();
$runtimeTagSelectorReport = $runtimeTagSelectorSite['source_reports']['runtime_dependency_parity'] ?? array();
$runtimeTagSelectorDependencies = array();
foreach ( $runtimeTagSelectorReport['dependencies'] ?? array() as $dependency ) {
    $runtimeTagSelectorDependencies[$dependency['selector'] ?? ''] = $dependency;
}
$runtimeTagSelectorMarkup = (string) ($runtimeTagSelectorSite['serialized_blocks'] ?? '');
$assert('pass' === ($runtimeTagSelectorReport['status'] ?? ''), 'tag-only runtime selectors pass dependency parity');
foreach ( array( 'button', 'ul', 'li' ) as $selector ) {
    $assert(true === ($runtimeTagSelectorDependencies[$selector]['generated_present'] ?? null), 'runtime dependency parity preserves tag selector ' . $selector);
}
$assert(str_contains($runtimeTagSelectorMarkup, '<button type="button">Play</button>'), 'runtime-targeted button keeps native button markup');

$nestedSelfRumSite = $compiler->compile(
    array(
        'entrypoint' => 'website/index.html',
        'files'      => array(
            'website/index.html' => '<main><h1>Telemetry</h1><script id="netlify-rum-container" src="js/rum.js" data-netlify-cwv-token="token"></script></main>',
            'website/js/rum.js' => 'document.querySelector("#netlify-rum-container")?.getAttribute("data-netlify-cwv-token");',
        ),
    )
)->toArray();
$nestedSelfRumFindings = $nestedSelfRumSite['source_reports']['runtime_dependency_parity']['findings'] ?? array();
$assert(
    array() === array_values(array_filter($nestedSelfRumFindings, static fn (array $finding): bool => '#netlify-rum-container' === ($finding['selector'] ?? ''))),
    'nested telemetry script self-target is not reported as a missing block DOM target'
);

$sharedScriptSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><h1>Home</h1><script src="js/site.js"></script></main>',
            'js/site.js' => 'document.querySelectorAll(".only-on-shop").forEach(function (button) { button.addEventListener("click", function () {}); });',
        ),
    )
)->toArray();
$sharedScriptReport = $sharedScriptSite['source_reports']['runtime_dependency_parity'] ?? array();
$sharedScriptDependencies = $sharedScriptReport['dependencies'] ?? array();
$sharedScriptFindings = $sharedScriptReport['findings'] ?? array();
$sharedScriptDependency = array_values(array_filter($sharedScriptDependencies, static fn (array $dependency): bool => '.only-on-shop' === ($dependency['selector'] ?? '')))[0] ?? null;
$assert(
    null !== $sharedScriptDependency,
    'runtime dependency parity records shared-script selectors absent from the entry source'
);
$assert(
    array() === array_values(array_filter($sharedScriptFindings, static fn (array $finding): bool => '.only-on-shop' === ($finding['selector'] ?? ''))),
    'runtime dependency parity does not fail entry output for selectors absent from that entry source'
);

$sharedDrumScriptSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html'     => '<main><h1>Drum machine</h1><script src="js/site.js"></script></main>',
            'patterns.html'  => '<main><button data-voice-demo="kick">Kick</button><button data-groove="classic">Classic</button><script src="js/site.js"></script></main>',
            'js/site.js'     => 'document.querySelectorAll("[data-groove], [data-voice-demo]"); document.querySelectorAll(".is-playing").forEach(function (button) { button.classList.remove("is-playing"); });',
        ),
    )
)->toArray();
$sharedDrumScriptReport = $sharedDrumScriptSite['source_reports']['runtime_dependency_parity'] ?? array();
$sharedDrumDependencies = $sharedDrumScriptReport['dependencies'] ?? array();
$sharedDrumDependency = array_values(array_filter($sharedDrumDependencies, static fn (array $dependency): bool => '[data-voice-demo]' === ($dependency['selector'] ?? '')))[0] ?? null;
$assert(
    null !== $sharedDrumDependency,
    'runtime dependency parity records shared data-attribute selectors absent from the entry source'
);
$assert(
    'first_party' === ($sharedDrumDependency['script_kind'] ?? ''),
    'runtime dependency parity does not classify drum scripts as RUM telemetry'
);
$assert(
    array() === array_values(array_filter($sharedDrumScriptReport['findings'] ?? array(), static fn (array $finding): bool => in_array($finding['selector'] ?? '', array('.is-playing', '[data-voice-demo]', '[data-groove]'), true))),
    'runtime dependency parity does not fail entry output for shared drum script selectors absent from that entry source'
);

$staticJsonRuntimeSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<main><script id="config" type="application/json">{"message":"Ready"}</script><script src="js/app.js"></script><h1>Home</h1></main>',
            'js/app.js' => 'JSON.parse(document.getElementById("config").textContent).message;',
        ),
    )
)->toArray();
$staticJsonRuntimeMarkup = (string) ($staticJsonRuntimeSite['serialized_blocks'] ?? '');
$staticJsonRuntimeDependency = array_values(array_filter($staticJsonRuntimeSite['source_reports']['runtime_dependency_parity']['dependencies'] ?? array(), static fn (array $dependency): bool => '#config' === ($dependency['selector'] ?? '')))[0] ?? array();
$assert('pass' === ($staticJsonRuntimeSite['source_reports']['runtime_dependency_parity']['status'] ?? '') && true === ($staticJsonRuntimeDependency['generated_present'] ?? null), 'ID-addressed static JSON remains an addressable runtime target for carried first-party scripts');
$assert(str_contains($staticJsonRuntimeMarkup, '<script id="config" type="application/json">{"message":"Ready"}</script>'), 'addressable static JSON is preserved as bounded non-executable block markup');
$assert(1 === count(array_filter($staticJsonRuntimeSite['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'static_script' === ($island['kind'] ?? ''))), 'addressable static JSON target is recorded as a runtime configuration island');

$companionRenderReport = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDependencyParityReport())->fromArtifact(
    array(array('path' => 'js/app.js', 'kind' => 'js', 'content' => 'document.querySelector("a[data-anchor]").addEventListener("click", function () {});')),
    '<main><a data-anchor="docs">Docs</a></main>',
    '<!-- wp:custom/companion /-->',
    'index.html',
    array(),
    array(),
    array(),
    array(),
    array(array('block_json' => array('render' => 'file:./render.php'), 'render' => '<a data-anchor="docs">Docs</a>'))
);
$companionRenderDependency = $companionRenderReport['dependencies'][0] ?? array();
$assert('pass' === ($companionRenderReport['status'] ?? '') && true === ($companionRenderDependency['generated_present'] ?? null) && 'declared_companion_render' === ($companionRenderDependency['generated_target_evidence'] ?? ''), 'declared exact companion render HTML supplies data-attribute target evidence');
$undeclaredCompanionRenderReport = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDependencyParityReport())->fromArtifact(
    array(array('path' => 'js/app.js', 'kind' => 'js', 'content' => 'document.querySelector("a[data-anchor]").addEventListener("click", function () {});')),
    '<main><a data-anchor="docs">Docs</a></main>',
    '<!-- wp:custom/companion /-->',
    'index.html',
    array(),
    array(),
    array(),
    array(),
    array(array('block_json' => array(), 'render' => '<a data-anchor="docs">Docs</a>'))
);
$assert('warning' === ($undeclaredCompanionRenderReport['status'] ?? '') && 'runtime_dependency_target_missing' === ($undeclaredCompanionRenderReport['findings'][0]['code'] ?? ''), 'undeclared companion render strings cannot suppress missing-target failures');

$rendererContentMarkup = '<!-- wp:custom/responsive-layout ' . strtr(json_encode(array( 'content' => '<button type="button" data-blocks-engine-capture-dialog-close="menu" style="color:red}">Close</button><script data-stripped="1"></script>' ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array( '\\\\' => '\\u005c', '--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026', '\\"' => '\\u0022' )) . ' /-->';
$rendererContentScript = 'document.querySelector("[data-blocks-engine-capture-dialog-close]").addEventListener("click", function () {}); document.querySelector("[data-stripped]");';
$rendererContentSource = '<main><button data-blocks-engine-capture-dialog-close="menu">Close</button><script data-stripped="1"></script></main>';
$undeclaredRendererContentReport = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDependencyParityReport())->fromArtifact(
    array(array('path' => 'js/app.js', 'kind' => 'js', 'content' => $rendererContentScript)),
    $rendererContentSource,
    $rendererContentMarkup,
    'index.html'
);
$assert('warning' === ($undeclaredRendererContentReport['status'] ?? '') && in_array('[data-blocks-engine-capture-dialog-close]', array_column($undeclaredRendererContentReport['findings'] ?? array(), 'selector'), true), 'renderer content cannot supply a runtime target without a declared content renderer');
$declaredRendererContentReport = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDependencyParityReport())->fromArtifact(
    array(array('path' => 'js/app.js', 'kind' => 'js', 'content' => $rendererContentScript)),
    $rendererContentSource,
    $rendererContentMarkup,
    'index.html',
    array(),
    array(),
    array(),
    array(),
    array(array('renderer' => 'blocks-engine/responsive-layout/v1', 'block_json' => array('name' => 'custom/responsive-layout')))
);
$declaredRendererClose = array_values(array_filter($declaredRendererContentReport['dependencies'] ?? array(), static fn (array $dependency): bool => '[data-blocks-engine-capture-dialog-close]' === ($dependency['selector'] ?? '')))[0] ?? array();
$declaredRendererStripped = array_values(array_filter($declaredRendererContentReport['findings'] ?? array(), static fn (array $finding): bool => '[data-stripped]' === ($finding['selector'] ?? '')));
$assert(true === ($declaredRendererClose['generated_present'] ?? null) && 'declared_renderer_content' === ($declaredRendererClose['generated_target_evidence'] ?? '') && array() !== $declaredRendererStripped, 'declared responsive-layout content is a live target, and markup the renderer strips is not');

$hamburgerOverlaySite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<nav aria-label="Main"><a href="/">Home</a><button class="menu-toggle" aria-label="Toggle menu"><span></span><span></span><span></span></button></nav><ul class="drawer-menu" aria-label="Mobile navigation"><li><a href="/">Home</a></li><li><a href="/music">Music</a></li></ul><main><h1>Home</h1><script src="js/site.js"></script></main>',
            'js/site.js' => 'const menu = document.querySelector(".drawer-menu"); document.querySelector(".menu-toggle")?.addEventListener("click", function () { menu?.classList.toggle("open"); });',
        ),
    )
)->toArray();
$hamburgerOverlayReport = $hamburgerOverlaySite['source_reports']['runtime_dependency_parity'] ?? array();
$hamburgerOverlaySuperseded = $hamburgerOverlaySite['source_reports']['superseded_selectors'] ?? array();
$assert(in_array('.drawer-menu', $hamburgerOverlaySuperseded, true), 'adjacent mobile navigation overlay is recorded as superseded when its hamburger toggle is removed');
$assert('pass' === ($hamburgerOverlayReport['status'] ?? ''), 'superseded adjacent mobile navigation overlay does not fail runtime dependency parity');

$decorativeCanvasSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><canvas id="hero-canvas" aria-hidden="true"></canvas><canvas id="lab-canvas" class="stage" aria-label="Live pattern"></canvas><script src="js/app.js"></script></main>',
            'js/app.js' => 'const lab = document.getElementById("lab-canvas"); lab.getContext("2d"); document.getElementById("hero-canvas");',
        ),
    )
)->toArray();
$decorativeCanvasMarkup = (string) ($decorativeCanvasSite['serialized_blocks'] ?? '');
$decorativeCanvasFallbacks = $decorativeCanvasSite['fallbacks'] ?? array();
$assert(str_contains($decorativeCanvasMarkup, '<canvas id="lab-canvas" class="stage" aria-label="Live pattern"></canvas>'), 'artifact compiler emits runtime canvas markup in serialized blocks');
$assert(str_contains($decorativeCanvasMarkup, '<canvas id="hero-canvas" aria-hidden="true"></canvas>'), 'artifact compiler preserves decorative canvas while distinguishing its unproven animation');
$assert(array() === $decorativeCanvasFallbacks, 'artifact compiler preserves runtime canvas without fallback diagnostics');
$assert(1 === count($decorativeCanvasSite['source_reports']['runtime_islands'] ?? array()), 'decorative canvas is not over-reported as a runtime island');
$assert('#lab-canvas' === ($decorativeCanvasSite['source_reports']['runtime_islands'][0]['selector'] ?? ''), 'runtime island provenance points to the interactive canvas');
$assert(str_contains((string) ($decorativeCanvasSite['source_reports']['runtime_islands'][0]['source_snippet'] ?? ''), '<canvas id="lab-canvas" class="stage" aria-label="Live pattern"></canvas>'), 'artifact compiler preserves direct canvas API target as runtime island metadata');
$drawingBlock = array_values(array_filter($decorativeCanvasSite['source_reports']['companion_plugin_payload']['blocks'] ?? array(), static fn (array $block): bool => 'canvas' === ($block['name'] ?? '')))[0] ?? array();
$assert('Drawing Surface' === ($drawingBlock['block_json']['title'] ?? '') && 'file:./view.js' === ($drawingBlock['block_json']['viewScript'] ?? '') && str_contains((string) ($drawingBlock['view_js'] ?? ''), 'pointermove'), 'native drawing surface ships its own frontend effect via the existing companion view-script contract');
$assert(!str_contains($decorativeCanvasMarkup, 'data-blocks-engine-canvas-effect'), 'unconfigured source canvases remain inert when converted');

$authoredCanvasSite = $compiler->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<main><canvas id="stage" data-blocks-engine-canvas-effect="particle-ripple" data-blocks-engine-canvas-spacing="90" data-blocks-engine-canvas-size="1.2" data-blocks-engine-canvas-color="#000000"></canvas><script src="motion.js"></script></main>',
        'motion.js' => 'document.querySelectorAll(\'canvas[data-blocks-engine-canvas-effect="particle-ripple"]\').forEach(function(canvas){canvas.getContext(\'2d\');});',
    ),
))->toArray();
$authoredCanvasMarkup = (string) ($authoredCanvasSite['serialized_blocks'] ?? '');
$assert(str_contains($authoredCanvasMarkup, 'data-blocks-engine-canvas-effect="particle-ripple"') && str_contains($authoredCanvasMarkup, 'data-blocks-engine-canvas-spacing="90"'), 'authored portable ripple settings survive as native editable canvas block attributes');
$assert(array() === array_values(array_filter($authoredCanvasSite['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'runtime_dependency_target_missing' === ($diagnostic['code'] ?? ''))), 'authored runtime canvas selector remains present in generated block markup');

$portableMarkerSite = $compiler->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<main><p id="message">Editable</p></main><span hidden data-blocks-engine-motion-steps="[{&quot;selector&quot;:&quot;#message&quot;}] "></span><span hidden data-blocks-engine-live-clock="{&quot;hourSelector&quot;:&quot;#hour&quot;}"></span><script src="motion.js"></script>',
        'motion.js' => 'document.querySelectorAll("[data-blocks-engine-motion-steps]"); document.querySelectorAll("[data-blocks-engine-live-clock]");',
    ),
))->toArray();
$portableMarkup = (string) ($portableMarkerSite['serialized_blocks'] ?? '');
$assert(str_contains($portableMarkup, '/motion-sequence') && str_contains($portableMarkup, '/live-clock'), 'author-provided inert motion markers lower to native editable companion blocks');
$assert(array() === ($portableMarkerSite['source_reports']['runtime_islands'] ?? array()), 'native marker save markup fulfills authored script targets without runtime islands');
$markerRuntimeSite = $compiler->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<main><p id="message">Editable</p></main><span hidden data-blocks-engine-motion-steps="[{&quot;selector&quot;:&quot;#message&quot;}]"></span><script defer src="motion/runtime.js" data-blocks-engine-marker-runtime="motion"></script><script src="other.js"></script>',
        'motion/runtime.js' => 'document.querySelectorAll("[data-blocks-engine-motion-steps]");',
        'other.js' => 'window.other = true;',
    ),
))->toArray();
$markerRuntimeScripts = $markerRuntimeSite['source_reports']['wordpress_site_plan']['pages'][0]['document_metadata']['scripts'] ?? array();
$assert(1 === count($markerRuntimeScripts) && 'blocking' === ($markerRuntimeScripts[0]['effective_loading'] ?? null) && str_contains((string) ($markerRuntimeSite['serialized_blocks'] ?? ''), '/motion-sequence'), 'a declared static interpreter of motion markers is replaced by the lowered blocks view scripts, not loaded beside them');

$motionFixture = array(
    'site' => array('name' => 'Motion Fixture', 'slug' => 'motion-fixture'),
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<main><p id="status">Current editable text</p></main>',
        'capture-receipt.json' => json_encode(array(
            'schema' => 'blocks-engine-capture/capture-receipt/v1',
            'sourceInteractivity' => array('schema' => 'blocks-engine-capture/source-interactivity/v1', 'unreproduced_route_count' => 1),
        ), JSON_THROW_ON_ERROR),
    ),
);
$motionSite = $compiler->compile($motionFixture)->toArray();
$motionBlocks = $motionSite['source_reports']['companion_plugin_payload']['blocks'] ?? array();
$sequence = array_values(array_filter($motionBlocks, static fn (array $block): bool => 'motion-sequence' === ($block['name'] ?? '')))[0] ?? array();
$assert('ssi-motion-fixture/motion-sequence' === ($sequence['block_json']['name'] ?? '') && 'file:./view.js' === ($sequence['block_json']['viewScript'] ?? '') && str_contains((string) ($sequence['view_js'] ?? ''), 'step.target.textContent'), 'unreproduced capture motion offers editable sequence authoring through the existing companion asset contract');
$liveClock = array_values(array_filter($motionBlocks, static fn (array $block): bool => 'live-clock' === ($block['name'] ?? '')))[0] ?? array();
$assert(str_contains((string) ($sequence['view_js'] ?? ''), 'revealSelectors') && str_contains((string) ($sequence['view_js'] ?? ''), 'showReveals( step.reveal )'), 'motion steps hide learned reveal elements until their typing starts');
$assert('ssi-motion-fixture/live-clock' === ($liveClock['block_json']['name'] ?? '') && 'file:./view.js' === ($liveClock['block_json']['viewScript'] ?? '') && str_contains((string) ($liveClock['view_js'] ?? ''), 'currentTime') && str_contains((string) ($liveClock['view_js'] ?? ''), 'blocksEngineClockReady'), 'unreproduced motion offers a generic editable live-clock companion beside text sequence');
$assert(str_contains((string) ($motionSite['serialized_blocks'] ?? ''), 'Current editable text') && array() === ($motionSite['fallbacks'] ?? array()), 'offered motion sequence does not replace native editable source text or introduce fallbacks');
unset($motionFixture['files']['capture-receipt.json']);
$noMotionSite = $compiler->compile($motionFixture)->toArray();
$assert(array() === array_values(array_filter($noMotionSite['source_reports']['companion_plugin_payload']['blocks'] ?? array(), static fn (array $block): bool => 'motion-sequence' === ($block['name'] ?? ''))), 'motion sequence is not registered when source behavior was not diagnosed');
$assert(array() === array_values(array_filter($noMotionSite['source_reports']['companion_plugin_payload']['blocks'] ?? array(), static fn (array $block): bool => 'live-clock' === ($block['name'] ?? ''))), 'live clock is not registered when source behavior was not diagnosed');

$decorativeSvgSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><svg id="brand-mark" aria-hidden="true" viewBox="0 0 10 10"><path d="M0 0h10v10z"></path></svg><script src="js/app.js"></script></main>',
            'js/app.js' => 'document.getElementById("brand-mark"); document.createElementNS("http://www.w3.org/2000/svg", "circle");',
        ),
    )
)->toArray();
$decorativeSvgReport = $decorativeSvgSite['source_reports']['runtime_dependency_parity'] ?? array();
$decorativeSvgMarkup = (string) ($decorativeSvgSite['serialized_blocks'] ?? '');
$assert(str_contains($decorativeSvgMarkup, 'brand-mark'), 'decorative SVG markup remains preserved as normal inline SVG');
$assert(array() === ($decorativeSvgReport['findings'] ?? array()), 'decorative SVG referenced without mutation/listeners is not reported as a runtime target');
$assert(array() === array_values(array_filter($decorativeSvgSite['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'svg' === ($island['kind'] ?? ''))), 'decorative SVG is not over-reported as a runtime island');

$runtimeTargetContainerSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><section class="reveal"><h2>Reveal</h2></section><header><button class="nav-toggle" aria-label="Open navigation" aria-expanded="false">Menu</button><div class="menu-shell"><nav class="primary-nav"><a href="/">Home</a></nav></div><div class="mobile-nav-overlay"><div class="mobile-nav"><nav class="drawer-nav"><a href="/">Home</a></nav></div></div></header><div class="faq-item"><h3>Question</h3><p>Answer</p></div><div class="filter-bar"><div class="button-shell"><button class="filter-btn">All</button></div><div class="filter-chips"><span>Popular</span></div></div><div class="search-shell"><input id="note-search" class="search-input" type="search" placeholder="Search notes"></div><form class="filters"><select class="js-sort-select"><option>Newest</option></select><input class="js-filter-check" type="checkbox" name="available"></form><section id="contact-form"><h2>Contact</h2></section><div id="form-success"></div><script src="js/app.js"></script></main>',
            'js/app.js' => 'document.querySelectorAll(".reveal"); document.querySelector(".nav-toggle").addEventListener("click", function () {}); const menuShell = document.querySelector(".menu-shell"); menuShell.querySelector(".primary-nav"); document.querySelector(".mobile-nav-overlay"); document.querySelector(".mobile-nav"); document.querySelector(".faq-item"); document.querySelector(".filter-btn").addEventListener("click", function () {}); document.querySelector(".filter-btn").closest(".button-shell"); document.querySelector(".filter-bar"); document.querySelector(".filter-chips"); document.getElementById("note-search"); document.querySelector(".search-input"); document.querySelector(".js-sort-select"); document.querySelector(".js-filter-check"); document.getElementById("contact-form"); document.getElementById("form-success");',
        ),
    )
)->toArray();
$runtimeTargetContainerReport = $runtimeTargetContainerSite['source_reports']['runtime_dependency_parity'] ?? array();
$runtimeTargetDependencies = array();
foreach ( $runtimeTargetContainerReport['dependencies'] ?? array() as $dependency ) {
    $runtimeTargetDependencies[$dependency['selector'] ?? ''] = $dependency;
}
$assert('pass' === ($runtimeTargetContainerReport['status'] ?? ''), 'runtime dependency parity passes generic preserved JS target containers');
foreach ( array( '.nav-toggle', '.menu-shell', '.primary-nav', '.mobile-nav-overlay', '.mobile-nav', '.faq-item', '.filter-btn', '.button-shell', '.filter-bar', '.filter-chips', '#contact-form', '#form-success' ) as $selector ) {
    $assert(true === ($runtimeTargetDependencies[$selector]['generated_present'] ?? null), 'runtime dependency parity records preserved target ' . $selector);
}
$assert(! isset($runtimeTargetDependencies['.reveal']), 'presentational reveal animation targets are not reported as runtime dependencies');
$assert(str_contains((string) ($runtimeTargetContainerSite['serialized_blocks'] ?? ''), 'nav-toggle'), 'artifact block markup preserves runtime-targeted menu toggle class');
$assert(str_contains((string) ($runtimeTargetContainerSite['serialized_blocks'] ?? ''), 'mobile-nav-overlay'), 'artifact block markup preserves mobile nav overlay target class after navigation dedupe');
$assert(! str_contains((string) ($runtimeTargetContainerSite['serialized_blocks'] ?? ''), 'drawer-nav'), 'artifact block markup still removes duplicate drawer navigation links after preserving target wrapper');

$externalFormStatusTargetSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><form class="contact-form"><label>Email<input type="email" name="email"></label><button type="submit">Send</button></form><div class="form-success js-form-success" role="status" aria-live="polite"></div><p class="form-error"></p></main>',
            'website/nav.js' => 'document.querySelector(".form-success"); document.querySelector(".form-error");',
        ),
    )
)->toArray();
$externalFormStatusMarkup = (string) ($externalFormStatusTargetSite['serialized_blocks'] ?? '');
$externalFormStatusReport = $externalFormStatusTargetSite['source_reports']['runtime_dependency_parity'] ?? array();
$externalFormStatusDependencies = array();
foreach ( $externalFormStatusReport['dependencies'] ?? array() as $dependency ) {
    $externalFormStatusDependencies[$dependency['selector'] ?? ''] = $dependency;
}
$assert('pass' === ($externalFormStatusReport['status'] ?? ''), 'runtime dependency parity passes external-script form feedback targets');
$assert(true === ($externalFormStatusDependencies['.form-success']['generated_present'] ?? null), 'external script .form-success target remains present in generated block markup');
$assert(true === ($externalFormStatusDependencies['.form-error']['generated_present'] ?? null), 'external script .form-error target remains present in generated block markup');
$assert(str_contains($externalFormStatusMarkup, 'form-success'), 'generated block markup preserves form success feedback class');
$assert(str_contains($externalFormStatusMarkup, 'form-error'), 'generated block markup preserves form error feedback class');
$assert(! str_contains($externalFormStatusMarkup, 'js-form-success'), 'generated block markup still omits behavior-hook feedback classes');
$assert(! str_contains($externalFormStatusMarkup, '<div class="form-success js-form-success"'), 'form feedback target is not preserved as raw HTML fallback markup');

// Runtime-island package producer (issue #491 slice 2): preserved runtime
// islands are packaged into a generic, product-neutral envelope a downstream
// materializer maps to its own runtime. The package names no host product.
$runtimeIslandPackageBuilder = new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeIslandPackageBuilder();
$assert('blocks-engine/php-transformer/runtime-island-package/v1' === \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeIslandPackageBuilder::SCHEMA, 'runtime-island package uses a generic, product-neutral schema');
$assert(! str_contains(strtolower(\Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeIslandPackageBuilder::SCHEMA), 'static-site') && ! str_contains(strtolower(\Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeIslandPackageBuilder::SCHEMA), 'companion'), 'runtime-island package schema carries no consumer/product name');
$assert(array() === $runtimeIslandPackageBuilder->fromRuntimeIslands(array()), 'runtime-island package is empty when there are no islands');

$runtimeIslandFixture = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/contract/runtime-island-package.json'), true);
$assert('blocks-engine/php-transformer/runtime-island-package-fixture/v1' === ($runtimeIslandFixture['schema'] ?? ''), 'runtime-island package fixture exposes its schema');

$findIslandByKind = static function (array $package, string $kind): array {
    foreach ( $package['islands'] ?? array() as $island ) {
        if ( ($island['kind'] ?? '') === $kind ) {
            return $island;
        }
    }
    return array();
};
$findIslandByScriptRole = static function (array $package, string $role, string $kind = ''): array {
    foreach ( $package['islands'] ?? array() as $island ) {
        if ( '' !== $kind && ($island['kind'] ?? '') !== $kind ) {
            continue;
        }
        foreach ( $island['scripts'] ?? array() as $script ) {
            if ( ($script['role'] ?? '') === $role ) {
                return $island;
            }
        }
    }
    return array();
};

foreach ( $runtimeIslandFixture['cases'] as $runtimeIslandCase ) {
    $caseName = (string) ($runtimeIslandCase['name'] ?? '');
    $compiled = $compiler->compile($runtimeIslandCase['artifact'])->toArray();
    $package = $compiled['source_reports']['runtime_island_package'] ?? array();
    if ( true === ($runtimeIslandCase['expect_no_package'] ?? false) ) {
        $assert(array() === $package, 'runtime-island package is omitted for unavailable-script case ' . $caseName);
        continue;
    }
    $assert(is_array($package) && array() !== $package, 'runtime-island package is produced for fixture case ' . $caseName);
    $assert('blocks-engine/php-transformer/runtime-island-package/v1' === ($package['schema'] ?? ''), 'runtime-island package stamps the generic schema for case ' . $caseName);

    $expect = $runtimeIslandCase['expect_island'];
    if ( isset($expect['select_by_role']) ) {
        $island = $findIslandByScriptRole($package, (string) $expect['select_by_role'], (string) ($expect['kind'] ?? ''));
    } else {
        $island = $findIslandByKind($package, (string) ($expect['select_by_kind'] ?? $expect['kind']));
    }
    $assert(array() !== $island, 'runtime-island package exposes the expected island for case ' . $caseName);
    $assert(($expect['kind'] ?? null) === ($island['kind'] ?? ''), 'island kind matches for case ' . $caseName);
    $assert(($expect['disposition'] ?? null) === ($island['disposition'] ?? ''), 'island disposition matches for case ' . $caseName);
    $assert(($expect['js_handling'] ?? null) === ($island['js_handling'] ?? ''), 'island js_handling matches for case ' . $caseName);
    $assert(($expect['markup_fidelity'] ?? null) === ($island['markup_fidelity'] ?? ''), 'island markup is tagged verbatim for case ' . $caseName);
    $assert(isset($island['id']) && str_starts_with((string) $island['id'], 'island_'), 'island exposes a stable id for case ' . $caseName);
    $assert(isset($island['handle_hint']) && str_starts_with((string) $island['handle_hint'], 'runtime-island-'), 'island exposes a generic enqueue handle hint for case ' . $caseName);

    if ( isset($expect['markup_contains']) ) {
        $assert(str_contains((string) ($island['markup'] ?? ''), (string) $expect['markup_contains']), 'island carries verbatim markup for case ' . $caseName);
    }

    if ( isset($expect['script_source_kind']) ) {
        $script = $island['scripts'][0] ?? array();
        $assert(($expect['script_source_kind'] ?? null) === ($script['source_kind'] ?? ''), 'island script source kind matches for case ' . $caseName);
        $assert(($expect['script_role'] ?? null) === ($script['role'] ?? ''), 'island script role classification matches for case ' . $caseName);
        if ( isset($expect['content_contains']) ) {
            $assert(str_contains((string) ($script['content'] ?? ''), (string) $expect['content_contains']), 'island preserves verbatim inline JS for case ' . $caseName);
        }
        if ( array_key_exists('materialized', $expect) ) {
            $assert(($expect['materialized']) === ($script['materialized'] ?? null), 'island external script materialization flag matches for case ' . $caseName);
        }
        if ( true === ($expect['droppable'] ?? null) ) {
            $assert(true === ($script['droppable'] ?? null), 'telemetry island script is marked droppable for case ' . $caseName);
        }
        if ( false === ($expect['droppable'] ?? null) ) {
            $assert(! array_key_exists('droppable', $script), 'first-party island script is not marked droppable for case ' . $caseName);
        }
    }

    if ( isset($expect['has_external_script']) ) {
        $externalScripts = array_values(array_filter($island['scripts'] ?? array(), static fn (array $s): bool => 'external' === ($s['source_kind'] ?? '')));
        $inlineScripts = array_values(array_filter($island['scripts'] ?? array(), static fn (array $s): bool => 'inline' === ($s['source_kind'] ?? '')));
        $assert(array() !== $externalScripts, 'island carries an external script for case ' . $caseName);
        $assert(array() !== $inlineScripts, 'island carries an inline script for case ' . $caseName);
        $external = $externalScripts[0];
        if ( true === ($expect['external_materialized'] ?? null) ) {
            $assert(true === ($external['materialized'] ?? null), 'island external script is materialized for case ' . $caseName);
            $assert(str_contains((string) ($external['content'] ?? ''), (string) ($expect['external_content_contains'] ?? '')), 'island external script carries materialized content for case ' . $caseName);
        }
        $firstParty = array_values(array_filter($island['scripts'] ?? array(), static fn (array $s): bool => 'first_party' === ($s['role'] ?? '')));
        $assert(count($firstParty) >= (int) ($expect['first_party_scripts_min'] ?? 0), 'island carries the expected first-party scripts for case ' . $caseName);
    }

}

$canvasScriptOwnership = $compiler->compile($runtimeIslandFixture['cases'][2]['artifact'])->toWordPressSitePlanView();
$canvasThemeScripts = array_merge(...array_map(static fn(array $page): array => $page['document_metadata']['scripts'] ?? array(), $canvasScriptOwnership['wordpress_site_plan']['pages'] ?? array()));
$canvasCompanionScripts = $canvasScriptOwnership['companion_plugin_payload']['preserved_js'] ?? array();
$assert(array() === $canvasCompanionScripts && 2 === count($canvasThemeScripts), 'theme-owned canvas scripts are omitted from the companion payload by source document and script occurrence');
$assert(isset($canvasThemeScripts[0]['asset_reference']) && isset($canvasThemeScripts[1]['asset_reference']), 'theme-owned canvas scripts retain their original declaration order and loading path');

$inlineCanvasOwnership = $compiler->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<main><canvas id="chart"></canvas><script>document.getElementById("chart").getContext("2d");</script></main>',
    ),
))->toWordPressSitePlanView();
$inlineCanvasScripts = $inlineCanvasOwnership['wordpress_site_plan']['pages'][0]['document_metadata']['scripts'] ?? array();
$assert(array() === ($inlineCanvasOwnership['companion_plugin_payload']['preserved_js'] ?? array()) && 1 === count($inlineCanvasScripts) && isset($inlineCanvasScripts[0]['asset_reference']), 'inline-only canvas execution remains once in its theme declaration');

$repeatedInlineDocuments = $compiler->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<main><canvas id="chart"></canvas><script>document.getElementById("chart").getContext("2d");</script></main>',
        'about.html' => '<main><canvas id="chart"></canvas><script>document.getElementById("chart").getContext("2d");</script></main>',
    ),
))->toWordPressSitePlanView();
$repeatedThemeScripts = array_map(static fn (array $page): int => count($page['document_metadata']['scripts'] ?? array()), $repeatedInlineDocuments['wordpress_site_plan']['pages'] ?? array());
$assert(array(1, 1) === $repeatedThemeScripts && array() === ($repeatedInlineDocuments['companion_plugin_payload']['preserved_js'] ?? array()), 'identical inline scripts in separate documents remain distinct theme declarations without multipage companion packaging');

fwrite(STDOUT, "artifact-runtime contract passed.\n");
