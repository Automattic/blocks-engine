<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void { if (! $condition) throw new RuntimeException($message); };

$throws = static function (callable $callback, string $message) use ($assert): void { try { $callback(); } catch (InvalidArgumentException) { return; } $assert(false, $message); };

$galleryRoot = dirname(__DIR__, 3) . '/fixtures/websites/37-art-gallery-exhibition';
$galleryFiles = array();
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($galleryRoot, FilesystemIterator::SKIP_DOTS)) as $galleryFile) if ($galleryFile->isFile()) $galleryFiles[substr($galleryFile->getPathname(), strlen($galleryRoot) + 1)] = file_get_contents($galleryFile->getPathname());
// Keep the two routes needed for shared shell identity and the exhibition
// description lists, along with their original asset and stylesheet bytes.
$galleryFiles = array_filter($galleryFiles, static fn(string $path): bool => !str_ends_with($path, '.html') || in_array($path, array('contact.html', 'current-exhibition.html'), true), ARRAY_FILTER_USE_KEY);
$galleryResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'contact.html', 'files' => $galleryFiles))->toArray();
$galleryEntry = current(array_filter($galleryResult['source_reports']['compiled_site']['pages'] ?? array(), static fn(array $page): bool => 'contact.html' === ($page['source_path'] ?? null)));
$galleryPlanEntry = current(array_filter($galleryResult['source_reports']['wordpress_site_plan']['pages'] ?? array(), static fn(array $page): bool => 'contact.html' === ($page['source_path'] ?? null)));
$assert(1 === preg_match_all('/<header class="wp-block-group site-header[" ]/', (string) ($galleryEntry['block_markup'] ?? '')) && !str_contains((string) ($galleryPlanEntry['canonical_block_markup'] ?? ''), 'site-header') && in_array('wordpress_site_plan_shell_extracted', array_column($galleryResult['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(), 'code'), true), 'Fixture 37 keeps its entry header exactly once in compiled-site markup and extracts it as shared chrome once route-current navigation state is normalized out of shell identity.');
$galleryPages = array_column($galleryResult['source_reports']['wordpress_site_plan']['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$galleryCurrentExhibition = (string) ($galleryPages['current-exhibition.html'] ?? '');
$assert(2 === substr_count($galleryCurrentExhibition, '<!-- wp:custom/description-list') && str_contains($galleryCurrentExhibition, '<div><dt>Opening date</dt><dd><time datetime="2026-04-19">19 April 2026</time></dd></div>') && 1 === preg_match('#<dl class="pub__meta[ "][^>]*><div><dt>Publisher</dt><dd>Spector Books, Leipzig</dd></div>#', $galleryCurrentExhibition), 'Fixture 37 sidebar and publication grouped description lists retain companion blocks, div row topology, and source ordering in canonical site-plan markup.');
$galleryForms = current(array_filter($galleryResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$galleryGraph = array(); foreach ($galleryForms['payload']['entities'] ?? array() as $galleryForm) foreach ($galleryForm['layout_graph']['nodes'] ?? array() as $node) if (in_array('row-2', $node['source']['classes'] ?? array(), true)) { $galleryGraph = $galleryForm['layout_graph']; break 2; }
$galleryNodes = array_column($galleryGraph['nodes'] ?? array(), null, 'id'); $galleryByClass = array(); foreach ($galleryNodes as $node) foreach ($node['source']['classes'] ?? array() as $class) $galleryByClass[$class] ??= $node;
$assert('generic/computed-layout-graph/v3' === ($galleryGraph['schema'] ?? null) && 16 === ($galleryGraph['limits']['depth'] ?? null), 'WordPress site plans project newly produced layout graphs with the v3 depth contract.');
$assert('grid' === ($galleryByClass['form']['layout']['display'] ?? null) && '1fr 1fr' === ($galleryByClass['row-2']['layout']['columns'] ?? null) && 'flex' === ($galleryByClass['field']['layout']['display'] ?? null) && ($galleryByClass['row-2']['parent'] ?? null) === ($galleryByClass['form']['id'] ?? null) && ($galleryByClass['field']['parent'] ?? null) === ($galleryByClass['row-2']['id'] ?? null), 'Fixture 37 form artifact preserves .form, .row-2, and .field exact layouts and parentage without fixture changes.');
$galleryFormFacts = array_values(array_filter($galleryByClass['form']['provenance'] ?? array(), static fn(array $fact): bool => '.form' === ($fact['selector'] ?? null)));
$assert('css/style.css' === ($galleryFormFacts[0]['source_path'] ?? null) && hash('sha256', $galleryFiles['css/style.css']) === ($galleryFormFacts[0]['source_sha256'] ?? null) && array('display', 'gap', 'grid-template-columns') === ($galleryFormFacts[0]['properties'] ?? null), 'Fixture 37 graph retains exact authored stylesheet provenance for form layout independently of reset padding provenance.');
$gallerySubmit = current(array_filter($galleryNodes, static fn(array $node): bool => 'button' === ($node['source']['tag'] ?? null))) ?: array();
$assert(!in_array('unsupported_selector:.form button[type="submit"]', $galleryGraph['diagnostics'] ?? array(), true) && 'flex-start' === ($gallerySubmit['layout']['align_self'] ?? null), 'Fixture 37 graph applies the HTML case-insensitive submit attribute selector instead of declining it.');
$invalidCallerGraph = array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('layout_graph' => array('schema' => 'generic/computed-layout-graph/v1')))))), 'files' => array('index.html' => '<main>Caller</main>'));
$throws(static fn() => (new ArtifactCompiler())->compile($invalidCallerGraph), 'Runtime declaration intake validates form layout graphs before site-plan projection.');
$callerGraph = static function (array $graph): array { return array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('layout_graph' => $graph))))), 'files' => array('index.html' => '<main>Caller</main>')); };
$persistedV1Graph = array(
    'schema' => 'generic/computed-layout-graph/v1',
    'basis' => 'source_css_cascade',
    'truncated' => false,
    'limits' => array('nodes' => 256, 'depth' => 8, 'rules_per_node' => 16),
    'nodes' => array(array('id' => 'form', 'kind' => 'container', 'order' => 0, 'source' => array('tag' => 'form', 'classes' => array('contact')), 'layout' => array('display' => 'grid'), 'provenance' => array(array('source_path' => 'css/form.css', 'source_sha256' => str_repeat('a', 64), 'selector' => '.contact', 'condition' => null, 'properties' => array('display'))))),
    'variants' => array(),
    'diagnostics' => array(),
);
$persistedV1Plan = (new ArtifactCompiler())->compile($callerGraph($persistedV1Graph))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$persistedV1Declaration = current(array_filter($persistedV1Plan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert('generic/computed-layout-graph/v1' === ($persistedV1Declaration['payload']['entities'][0]['layout_graph']['schema'] ?? null) && 8 === ($persistedV1Declaration['payload']['entities'][0]['layout_graph']['limits']['depth'] ?? null), 'Runtime declaration intake preserves valid persisted v1 depth-8 layout graphs unchanged.');
$crossVersionCallerGraph = $persistedV1Graph; $crossVersionCallerGraph['limits']['depth'] = 16;
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($crossVersionCallerGraph)), 'Runtime declaration intake rejects malformed cross-version layout graph limits.');
$oversizedCallerGraph = $persistedV1Graph; $oversizedCallerGraph['limits']['nodes'] = 100000;
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($oversizedCallerGraph)), 'Runtime declaration intake rejects a layout graph limit above the contract.');
$cyclicCallerGraph = $galleryGraph; $cyclicCallerGraph['nodes'][0]['parent'] = $cyclicCallerGraph['nodes'][0]['id'];
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($cyclicCallerGraph)), 'Runtime declaration intake rejects caller-supplied layout graph parent cycles.');
$mismatchedCallerGraph = $galleryGraph; $mismatchedCallerGraph['nodes'][0]['provenance'][0]['properties'] = array('flex-direction');
$throws(static fn() => (new ArtifactCompiler())->compile($callerGraph($mismatchedCallerGraph)), 'Runtime declaration intake rejects provenance properties that do not correspond to emitted layout facts.');

$duplicateFormsResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post"><input type="email" name="email"><button type="submit">Join</button></form><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></main>')))->toArray();
$duplicateForms = $duplicateFormsResult['source_reports']['wordpress_site_plan'];
$duplicateFormDeclaration = current(array_filter($duplicateForms['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(array(1, 2) === array_map(static fn(array $entity): int => (int) ($entity['bindings'][0]['occurrence'] ?? 0), $duplicateFormDeclaration['payload']['entities'] ?? array()), 'Identical page bindings use deterministic occurrence indexes instead of ambiguous cardinality claims.');
$duplicateFormMarkup = (string) ($duplicateForms['pages'][0]['canonical_block_markup'] ?? '');
$duplicateFormBindings = array_map(static fn(array $entity): array => $entity['bindings'][0] ?? array(), $duplicateFormDeclaration['payload']['entities'] ?? array());
$assert(2 === count($duplicateFormBindings) && array_reduce($duplicateFormBindings, static fn(bool $valid, array $binding): bool => $valid && ($binding['search_block_markup'] ?? '') === substr($duplicateFormMarkup, (int) ($binding['position']['offset'] ?? -1), (int) ($binding['position']['length'] ?? 0)) && ($binding['position']['length'] ?? 0) === strlen((string) ($binding['search_block_markup'] ?? '')), true), 'Repeated fallback bindings retain offsets and lengths into the exact canonical markup returned to the caller.');
$assetFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" class="provider-form" action="index.html"><input type="email" name="email"><button type="submit">Join</button><img src="assets/form.svg" alt=""></form></main>', 'assets/form.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1z"/></svg>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$assetFormDeclaration = current(array_filter($assetFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assetFormBinding = $assetFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$assert(str_contains((string) ($assetFormBinding['search_block_markup'] ?? ''), WordPressSitePlan::TOKEN_PREFIX) && 1 === substr_count((string) ($assetFormPlan['pages'][0]['canonical_block_markup'] ?? ''), (string) ($assetFormBinding['search_block_markup'] ?? '')), 'Entity binding anchors use the same canonical asset references and routes as page markup.');
$assert(in_array('.provider-form', $assetFormBinding['superseded_runtime_selectors'] ?? array(), true), 'A provider binding that replaces a preserved form claims its matching runtime-island selector.');
$composedFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" class="newsletter" action="index.html"><div class="layout"><div class="copy"><h2>Updates</h2><p>Join the list.</p></div><div class="controls"><label>Email <input type="email" name="email"></label><button type="submit">Join</button></div><img src="assets/form.svg" alt=""></div></form></main>', 'assets/form.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1z"/></svg>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$composedFormDeclaration = current(array_filter($composedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$composedFormBinding = $composedFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$composedFormMarkup = (string) ($composedFormPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(str_contains($composedFormMarkup, 'Updates') && str_contains($composedFormMarkup, 'Join the list.') && str_contains($composedFormMarkup, WordPressSitePlan::TOKEN_PREFIX), 'A form with one controls-only subtree preserves its surrounding visual content as native blocks.');
$assert(str_contains((string) ($composedFormBinding['search_block_markup'] ?? ''), '"className":"controls"') && !str_contains((string) ($composedFormBinding['search_block_markup'] ?? ''), '<!-- wp:html') && !str_contains((string) ($composedFormBinding['search_block_markup'] ?? ''), 'Updates') && 1 === substr_count($composedFormMarkup, (string) ($composedFormBinding['search_block_markup'] ?? '')), 'A compositional form binding replaces only its exact native controls slot.');
$composedFormFinding = current(array_filter((new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" class="newsletter" action="index.html"><div class="copy"><h2>Updates</h2></div><div class="controls"><label>Email <input type="email" name="email"></label><button type="submit">Join</button></div><p class="note">We respect your privacy.</p></form></main>')))->toArray()['fallbacks'], static fn(array $fallback): bool => 'form_requires_runtime' === ($fallback['reason'] ?? null)));
$composedReadable = (new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime())->serializeBlocks($composedFormFinding['readable_blocks'] ?? array());
$assert(str_contains($composedReadable, 'Join') && !str_contains($composedReadable, 'Updates') && !str_contains($composedReadable, 'We respect your privacy.'), 'A compositional form provider renders only its controls slot; the page keeps the surrounding content once.');
$positionedFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div id="positioned" style="position:absolute;left:2rem;width:20rem"><form method="post"><input type="hidden" name="runtime-token" value="source-owned"><fieldset class="controls"><label>Email <input type="email" name="email"></label><button type="submit">Join</button></fieldset></form></div></main>')))->toArray()['source_reports']['wordpress_site_plan'] ?? array();
$positionedFormDeclaration = current(array_filter($positionedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$positionedFormBinding = $positionedFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$positionedFormMarkup = (string) ($positionedFormPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(str_contains($positionedFormMarkup, 'id="positioned"') && str_contains((string) ($positionedFormBinding['search_block_markup'] ?? ''), '"className":"controls"') && !str_contains((string) ($positionedFormBinding['search_block_markup'] ?? ''), 'id="positioned"'), 'A controls-only form binding retains its authored positioning shell outside the provider replacement anchor.');
$topologyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" id="contact" action="/contact"><div class="row-2"><div class="field"><input name="first"></div><div class="field"><input name="last"></div></div><div class="field standalone"><textarea name="message"></textarea></div><button type="submit">Send</button></form></main>')))->toArray();
$topologyPlan = $topologyResult['source_reports']['wordpress_site_plan'] ?? array();
$topologyDeclaration = current(array_filter($topologyPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$topologyFallback = current(array_filter($topologyResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$projectedTopology = $topologyDeclaration['payload']['entities'][0]['control_topology'] ?? null;
$assert(is_array($projectedTopology) && RuntimeDeclarations::hash($projectedTopology) === RuntimeDeclarations::hash($topologyFallback['control_topology'] ?? null), 'Artifact compiler and WordPress site plan project the generic form control topology unchanged.');
$assert('wrapper-0' === ($projectedTopology['nodes'][1]['parent'] ?? null) && 'wrapper-0' === ($projectedTopology['nodes'][3]['parent'] ?? null) && array(0, 1) === array($projectedTopology['nodes'][1]['order'] ?? null, $projectedTopology['nodes'][3]['order'] ?? null) && array(0, 1, 2) === array($projectedTopology['nodes'][2]['control'] ?? null, $projectedTopology['nodes'][4]['control'] ?? null, $projectedTopology['nodes'][6]['control'] ?? null), 'The generic/forms/v1 declaration retains shared-row identity, source order, and flat control references.');
$auxiliaryVisualResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css"><main><form method="post"><button type="button" aria-label="Select country"><svg class="globe" width="24" height="24" viewBox="0 0 24 24" onclick="unsafe()"><path d="M3 3h18v18H3z"/></svg><svg class="chevron" width="20" height="20" viewBox="0 0 20 20"><path d="M4 7l6 6 6-6"/></svg></button><input type="tel" name="phone"></form></main>', 'style.css' => '.globe{width:24px;height:24px}.chevron{width:16px;height:16px}@media (max-width:50rem){.chevron{width:12px}}')))->toArray();
$auxiliaryVisualDeclaration = current(array_filter($auxiliaryVisualResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$auxiliaryVisualGraph = $auxiliaryVisualDeclaration['payload']['entities'][0]['presentation_graph'] ?? array();
$auxiliaryVisuals = $auxiliaryVisualGraph['visual_parts'] ?? array();
$assert('generic/computed-form-presentation/v2' === ($auxiliaryVisualGraph['schema'] ?? null) && 2 === count($auxiliaryVisuals) && 'control-0-svg-0' === ($auxiliaryVisuals[0]['id'] ?? null) && 'inline_svg' === ($auxiliaryVisuals[0]['kind'] ?? null) && 24 === ($auxiliaryVisuals[0]['intrinsic_size']['width'] ?? null) && '24px' === ($auxiliaryVisuals[0]['source_css']['styles']['width'] ?? null) && !str_contains((string) ($auxiliaryVisuals[0]['markup'] ?? ''), 'onclick') && 20 === ($auxiliaryVisuals[1]['intrinsic_size']['width'] ?? null) && '16px' === ($auxiliaryVisuals[1]['source_css']['styles']['width'] ?? null) && !isset($auxiliaryVisualDeclaration['payload']['entities'][0]['controls'][1]['auxiliary_visuals']), 'WordPress site plans retain identified, sanitized SVG visual parts with intrinsic geometry and actual source CSS facts, rather than flat candidate roles.');
$unsafeVisualPayload = array('entrypoint' => 'index.html', 'runtime_declarations' => array(array('kind' => 'entity_collection', 'type' => 'forms', 'source_path' => 'index.html', 'payload' => array('schema' => 'generic/forms/v1', 'entities' => array(array('presentation_graph' => $auxiliaryVisualGraph))))), 'files' => array('index.html' => '<main>Caller</main>'));
$unsafeVisualPayload['runtime_declarations'][0]['payload']['entities'][0]['presentation_graph']['visual_parts'][0]['markup'] = '<svg><animate attributeName="href" to="javascript:alert(1)"/></svg>';
$throws(static fn() => (new ArtifactCompiler())->compile($unsafeVisualPayload), 'Runtime declaration intake rejects unsafe identified visual-part payloads.');
$layoutArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="css/style.css"><main><form method="post" class="form" action="/contact"><div class="row-2"><div class="field"><input name="first"></div><div class="field"><input name="last"></div></div><button type="submit">Send</button></form></main>', 'css/style.css' => '.form{display:grid;grid-template-columns:1fr;gap:1rem}.form .row-2{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.field{display:flex;flex-direction:column;gap:.3rem}@media (max-width:640px){.form .row-2{grid-template-columns:1fr}}'));
$layoutResult = (new ArtifactCompiler())->compile($layoutArtifact)->toArray();
$layoutFallback = current(array_filter($layoutResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$layoutDeclaration = current(array_filter($layoutResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$projectedLayoutGraph = $layoutDeclaration['payload']['entities'][0]['layout_graph'] ?? null;
$assert(is_array($projectedLayoutGraph) && RuntimeDeclarations::hash($projectedLayoutGraph) === RuntimeDeclarations::hash($layoutFallback['layout_graph'] ?? null), 'Artifact compiler and WordPress site plan project the generic form layout graph unchanged.');
$layoutNodes = array_column($projectedLayoutGraph['nodes'] ?? array(), null, 'id');
$assert('grid' === ($layoutNodes['form']['layout']['display'] ?? null) && '1fr 1fr' === ($layoutNodes['wrapper-0']['layout']['columns'] ?? null) && 'flex' === ($layoutNodes['wrapper-1']['layout']['display'] ?? null) && 'css/style.css' === ($layoutNodes['form']['provenance'][0]['source_path'] ?? null), 'Linked stylesheets retain form, row, and field layout facts with source-path provenance.');
// blocks-engine#2079: a form's own inline grid placement (its unconditional
// `display`/`grid-template-columns` and each field's `grid-column` span) is
// provable directly from source content. An unrelated declaration on the
// same grid wrapper — `column-gap` referencing a custom property with an
// unrepresented media-query override — used to flip the whole graph's
// document-wide `truncated` flag, which silently voided the entity's
// otherwise-provable placement and left a provider to stack a first/last
// name row full width instead of restoring its authored side-by-side
// columns. The ambiguous property alone is now omitted instead of
// invalidating the graph.
$ambiguousGapArtifact = array('entrypoint' => 'index.html', 'files' => array(
    'index.html' => '<link rel="stylesheet" href="css/style.css"><main><form method="post" class="form" action="/contact"><div class="row-2" style="display:grid;grid-template-columns:repeat(12, 1fr);column-gap:var(--gap,24px)"><div class="field" style="grid-column:1 / span 6"><input name="first"></div><div class="field" style="grid-column:7 / span 6"><input name="last"></div></div><button type="submit">Send</button></form></main>',
    'css/style.css' => '@media (max-width:640px){.form{--gap:12px}}',
));
$ambiguousGapResult = (new ArtifactCompiler())->compile($ambiguousGapArtifact)->toArray();
$ambiguousGapFallback = current(array_filter($ambiguousGapResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$ambiguousGapGraph = $ambiguousGapFallback['layout_graph'] ?? array();
$assert(false === ($ambiguousGapGraph['truncated'] ?? null) && in_array('conditional_custom_property_layout', $ambiguousGapGraph['diagnostics'] ?? array(), true), 'An unrepresented conditional custom property is reported as a diagnostic without flagging the whole graph truncated, matching blocks-engine#2079.');
$ambiguousGapNodes = array_column($ambiguousGapGraph['nodes'] ?? array(), null, 'id');
$assert('repeat(12, 1fr)' === ($ambiguousGapNodes['wrapper-0']['layout']['columns'] ?? null) && 'grid' === ($ambiguousGapNodes['wrapper-0']['layout']['display'] ?? null) && ! isset($ambiguousGapNodes['wrapper-0']['layout']['column_gap']), 'The grid wrapper keeps its provable, unconditional display and column-template facts while dropping only the ambiguous column-gap.');
$ambiguousGapDeclaration = current(array_filter($ambiguousGapResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$projectedAmbiguousGapGraph = $ambiguousGapDeclaration['payload']['entities'][0]['layout_graph'] ?? null;
$assert(is_array($projectedAmbiguousGapGraph), 'A layout graph carrying only an unrelated ambiguous custom property still reaches the generic/forms/v1 entity instead of being silently omitted.');
$projectedAmbiguousGapNodes = array_column($projectedAmbiguousGapGraph['nodes'] ?? array(), null, 'id');
$assert('repeat(12, 1fr)' === ($projectedAmbiguousGapNodes['wrapper-0']['layout']['columns'] ?? null) && '1 / span 6' === ($projectedAmbiguousGapNodes['wrapper-1']['layout']['column'] ?? null) && '7 / span 6' === ($projectedAmbiguousGapNodes['wrapper-2']['layout']['column'] ?? null), 'The provable inline grid-template-columns and per-field grid-column spans reach the manifest, restoring the authored side-by-side placement.');
$assert(RuntimeDeclarations::hash($projectedAmbiguousGapGraph) === RuntimeDeclarations::hash($ambiguousGapFallback['layout_graph'] ?? null), 'A provable layout graph projects into the WordPress site plan unchanged.');
$assert(array() === array_values(array_filter($ambiguousGapResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_graph_rejected' === ($diagnostic['code'] ?? null))), 'A merely-diagnosed (not structurally invalid) layout graph is never reported as rejected.');
// A budget/scan limit is a different kind of incompleteness than one
// exhaustively-identified ambiguous property: it can hide facts anywhere in
// the graph, so it still fails closed and excludes the whole layout_graph
// key from the manifest (see tests/contract/forms-suite.php for the matching
// FormLayoutGraphBuilder-level rule/selector-limit assertion).
$budgetLimitCss = str_repeat('.deep-form{display:grid}', 513);
$budgetLimitHtml = '<main><form method="post" action="#" class="deep-form"><div class="field"><input name="first"></div><div class="field"><input name="last"></div><button type="submit">Send</button></form></main>';
$budgetLimitArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css">' . $budgetLimitHtml, 'style.css' => $budgetLimitCss)))->toArray();
$budgetLimitFallback = current(array_filter($budgetLimitArtifact['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$budgetLimitDeclaration = current(array_filter($budgetLimitArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(true === ($budgetLimitFallback['layout_graph']['truncated'] ?? null) && in_array('css_rule_or_selector_limit', $budgetLimitFallback['layout_graph']['diagnostics'] ?? array(), true) && ! isset($budgetLimitDeclaration['payload']['entities'][0]['layout_graph']), 'A genuine rule/selector budget limit still fails closed and omits the layout_graph key, unlike an unrelated ambiguous custom property.');
// A div pseudo-form is never replaced by the readable block synthesized for it,
// so its entity must bind to the converted subtree the page actually emits.
$pseudoFormResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div class="signup"><div class="field"><input type="email" name="email"></div><button>Subscribe</button></div></main>')))->toArray();
$pseudoFormFallback = current(array_filter($pseudoFormResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$assert(is_array($pseudoFormFallback) && 'div' === ($pseudoFormFallback['tag'] ?? null) && isset($pseudoFormFallback['form_boundary']) && 2 === count($pseudoFormFallback['controls'] ?? array()) && 1 === count($pseudoFormFallback['readable_blocks'] ?? array()), 'A div pseudo-form reports a generic form fallback with extracted controls and readable blocks.');
$pseudoFormPlan = $pseudoFormResult['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $pseudoFormPlan && !isset($pseudoFormResult['source_reports']['wordpress_site_plan_diagnostics']), 'A div pseudo-form artifact still compiles to a self-contained WordPress site plan: ' . json_encode($pseudoFormResult['source_reports']['wordpress_site_plan_diagnostics'] ?? array()));
$pseudoFormDeclaration = current(array_filter($pseudoFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)));
$pseudoFormDependency = current(array_filter($pseudoFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'dependency' === ($declaration['kind'] ?? null) && 'form' === ($declaration['capability'] ?? null)));
$assert(is_array($pseudoFormDeclaration) && 'generic/forms/v1' === ($pseudoFormDeclaration['payload']['schema'] ?? null) && 1 === count($pseudoFormDeclaration['payload']['entities'] ?? array()) && is_array($pseudoFormDependency) && array('entity_collection:forms') === ($pseudoFormDependency['required_for'] ?? array()), 'A div pseudo-form reaches runtime_declarations as a generic/forms/v1 entity collection with its form-capability dependency.');
$pseudoFormEntity = $pseudoFormDeclaration['payload']['entities'][0] ?? array();
$assert(RuntimeDeclarations::hash($pseudoFormEntity['controls'] ?? null) === RuntimeDeclarations::hash($pseudoFormFallback['controls'] ?? null) && RuntimeDeclarations::hash($pseudoFormEntity['control_topology'] ?? null) === RuntimeDeclarations::hash($pseudoFormFallback['control_topology'] ?? null) && ($pseudoFormFallback['selector'] ?? null) === ($pseudoFormEntity['selector'] ?? null), 'Div pseudo-form metadata, controls, and bounded control topology survive unchanged into generic/forms/v1.');
$pseudoFormBinding = $pseudoFormEntity['bindings'][0] ?? array();
$pseudoFormMarkup = (string) ($pseudoFormPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert('generic/block-binding/v1' === ($pseudoFormBinding['schema'] ?? null) && 'form' === ($pseudoFormBinding['role'] ?? null) && 1 === ($pseudoFormBinding['occurrence'] ?? null) && 'index.html' === ($pseudoFormBinding['source_path'] ?? null) && 1 === substr_count($pseudoFormMarkup, (string) ($pseudoFormBinding['search_block_markup'] ?? 'missing')), 'A div pseudo-form binding is an exact, page-owned anchor in the canonical block markup.');
$assert(str_contains((string) ($pseudoFormBinding['search_block_markup'] ?? ''), '"className":"signup"') && str_contains((string) ($pseudoFormBinding['search_block_markup'] ?? ''), 'Subscribe'), 'A div pseudo-form binding anchors the whole converted pseudo-form subtree, not a synthesized replacement.');

// A field's own helper/description copy is neither its label nor a control,
// so nothing but a per-control channel carries it. It must survive into the
// declared generic/forms/v1 entity — mappable onto a provider's native
// per-field description affordance (Jetpack's `helpText`, for one) — instead
// of vanishing when the div pseudo-form's subtree is replaced. See #718.
$describedFieldResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div class="signup"><div class="field"><label>Portfolio URL</label><input type="text" name="portfolio" placeholder="https://example.com"><p class="text-xs text-muted-foreground">Link to your design work (Behance, Dribbble, personal site, etc.)</p></div><div class="field"><label>Email</label><input type="email" name="email"></div><button>Subscribe</button></div></main>')))->toArray();
$describedFieldFallback = current(array_filter($describedFieldResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$describedFieldControls = array_column($describedFieldFallback['controls'] ?? array(), null, 'name');
$assert('Link to your design work (Behance, Dribbble, personal site, etc.)' === ($describedFieldControls['portfolio']['description'] ?? null) && ! isset($describedFieldControls['email']['description']), 'A field-level description survives on the control it describes, and is not duplicated onto an unrelated field.');
$describedFieldDeclaration = current(array_filter($describedFieldResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)));
$describedFieldEntityControls = array_column($describedFieldDeclaration['payload']['entities'][0]['controls'] ?? array(), null, 'name');
$assert('Link to your design work (Behance, Dribbble, personal site, etc.)' === ($describedFieldEntityControls['portfolio']['description'] ?? null), 'A field description reaches the declared generic/forms/v1 entity, mappable onto a provider-native per-field description attribute.');
$wrappingLabelFieldResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="/join"><label class="block"><span>Occupation / business</span><input maxlength="120" name="occupation"><span class="mt-1 block text-xs">Helps the trade committee connect members.</span></label><button type="submit">Send</button></form></main>')))->toArray();
$wrappingLabelFieldFallback = current(array_filter($wrappingLabelFieldResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$wrappingLabelFieldControls = array_column($wrappingLabelFieldFallback['controls'] ?? array(), null, 'name');
$assert('Occupation / business' === ($wrappingLabelFieldControls['occupation']['label'] ?? null) && 'Helps the trade committee connect members.' === ($wrappingLabelFieldControls['occupation']['description'] ?? null), 'A wrapping label does not concatenate helper copy into the control label; the helper is the field description.');
$assert(! array_key_exists('_unresolved_description_candidates', $describedFieldEntityControls['portfolio'] ?? array()), 'Internal description-resolution markers never reach the published entity.');
$assert(array() === array_filter($describedFieldResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)), 'An unambiguous field description produces no unrepresented-text diagnostic.');

// Source copy that cannot be safely attributed to one control — two disjoint
// candidates in the same exclusively-owned field wrapper — is named by a
// diagnostic instead of being guessed at or silently dropped.
$ambiguousFieldResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><div class="signup"><div class="field"><label>Portfolio URL</label><input type="text" name="portfolio"><p>Link to your design work</p><span>Optional but recommended</span></div><button>Subscribe</button></div></main>')))->toArray();
$ambiguousFieldFallback = current(array_filter($ambiguousFieldResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$ambiguousFieldControl = current(array_filter($ambiguousFieldFallback['controls'] ?? array(), static fn(array $control): bool => 'portfolio' === ($control['name'] ?? null)));
$assert(! isset($ambiguousFieldControl['description']) && ! array_key_exists('_unresolved_description_candidates', $ambiguousFieldControl), 'Two disjoint description candidates are not guessed at, and their internal marker is absent from the published finding.');
$ambiguousFieldDiagnostics = array_values(array_filter($ambiguousFieldResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)));
$assert(1 === count($ambiguousFieldDiagnostics) && 'warning' === ($ambiguousFieldDiagnostics[0]['severity'] ?? null) && 'generic/forms/v1' === ($ambiguousFieldDiagnostics[0]['entity_schema'] ?? null) && 'materialize_form_provider' === ($ambiguousFieldDiagnostics[0]['repair_bucket'] ?? null) && array('Link to your design work', 'Optional but recommended') === ($ambiguousFieldDiagnostics[0]['unrepresented_text'] ?? null), 'Ambiguous field description candidates are named by a diagnostic in the same taxonomy and repair bucket as a declined form declaration, rather than vanishing.');
$assert(is_array(current(array_filter($ambiguousFieldResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)))), 'A field with an unrepresented description still declares its generic/forms/v1 entity — the diagnostic supplements the declaration, it does not replace it.');

// Regression for #4339: ambiguous copy beside a submit control is useful to
// diagnostics internally, but must not make the published finding differ from
// the provider-facing entity control metadata.
$reducedFormResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!DOCTYPE html><html><head><title>Form</title></head><body><main><h2>Inquiry</h2><form><label for="n">Name</label><input id="n" name="name"><div><button type="submit">Send</button><p>One.</p><p>Two.</p></div></form></main></body></html>')))->toArray();
$reducedFormFallback = current(array_filter($reducedFormResult['source_reports']['wordpress_site_plan']['quality']['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$reducedFormDeclaration = current(array_filter($reducedFormResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'entity_collection' === ($declaration['kind'] ?? null) && 'forms' === ($declaration['type'] ?? null)));
$reducedFormEntity = $reducedFormDeclaration['payload']['entities'][0] ?? array();
$assert(is_array($reducedFormFallback) && is_array($reducedFormEntity), 'The reduced #4339 form produces both a published finding and a declared entity.');
$assert(array() === array_filter($reducedFormFallback['controls'] ?? array(), static fn(array $control): bool => array_key_exists('_unresolved_description_candidates', $control)), 'The published finding controls carry no internal description-resolution markers.');
$assert(RuntimeDeclarations::hash($reducedFormFallback['controls'] ?? null) === RuntimeDeclarations::hash($reducedFormEntity['controls'] ?? null), 'Published finding and entity controls are identical for provider reconciliation.');
foreach (array(
    'result diagnostics' => $reducedFormResult['diagnostics'] ?? array(),
    'site plan diagnostics' => $reducedFormResult['source_reports']['wordpress_site_plan']['diagnostics'] ?? array(),
) as $surface => $publishedDiagnostics) {
    $formDiagnostics = array_values(array_filter($publishedDiagnostics, static fn(array $diagnostic): bool => 'html_form_fallback' === ($diagnostic['code'] ?? null)));
    $assert(1 === count($formDiagnostics), 'The reduced form has a published html_form_fallback in ' . $surface . '.');
    $diagnosticControls = $formDiagnostics[0]['controls'] ?? array();
    $assert(array() === array_filter($diagnosticControls, static fn(array $control): bool => array_key_exists('_unresolved_description_candidates', $control)), 'Internal description-resolution markers never reach ' . $surface . '.');
    $assert(RuntimeDeclarations::hash($diagnosticControls) === RuntimeDeclarations::hash($reducedFormEntity['controls'] ?? null), 'Diagnostic and entity controls hash identically for provider reconciliation in ' . $surface . '.');
}
$reducedFormDiagnostics = array_values(array_filter($reducedFormResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)));
$assert(array('One.', 'Two.') === ($reducedFormDiagnostics[0]['unrepresented_text'] ?? null), 'Ambiguous submit-button copy remains available to the unrepresented-text diagnostic.');

// Copy between controls is positioned context, not an unrepresented loss.
$interleavedCopyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="/apply"><input type="text" name="a"><h3>Second section</h3><input type="text" name="b"><input type="submit" value="Go"></form></main>')))->toArray();
$interleavedCopyDiagnostics = array_values(array_filter($interleavedCopyResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'form_field_context_unrepresented' === ($diagnostic['code'] ?? null)));
$assert(array() === $interleavedCopyDiagnostics, 'Copy interleaved between two controls is positioned without an unrepresented-text diagnostic.');

// Widget-heavy booking forms retain all visible buttons within the graph bounds.
$bookingFields = '<div><label>Name<input name="name"></label></div><div><label>Email<input type="email" name="email"></label></div><div><label>Phone<input type="tel" name="phone"></label></div>';
for ($index = 0; $index < 8; ++$index) $bookingFields .= '<div><button role="radio" name="guests" type="button" value="' . $index . '">' . ($index + 1) . ' guests</button></div>';
for ($index = 0; $index < 55; ++$index) $bookingFields .= '<div><button type="button">Slot ' . $index . '</button></div>';
$bookingResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>form, form div { display: grid; gap: 8px; } form input, form button, form textarea, form label { display: block; }</style><main><form method="post" action="/book">' . $bookingFields . '<textarea name="message"></textarea><button type="submit">Book</button></form></main>')))->toArray();
$bookingDeclaration = current(array_filter($bookingResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$bookingEntity = $bookingDeclaration['payload']['entities'][0] ?? array();
$assert(68 === count($bookingEntity['controls'] ?? array()), 'The booking form declares every named input, guest choice, unnamed slot button, textarea and submit.');
$assert(false === ($bookingEntity['control_topology']['truncated'] ?? null), 'The booking form declares an untruncated control topology.');
$assert(false === ($bookingEntity['layout_graph']['truncated'] ?? null) && count($bookingEntity['layout_graph']['nodes'] ?? array()) > 128 && array() === ($bookingEntity['layout_graph']['source_contract_losses'] ?? array()), 'The booking form declares an untruncated layout graph without source contract losses.');
$assert(array() === array_filter($bookingResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)), 'The booking form has no runtime declaration decline.');

// A long form keeps its layout graph, and one element may
// match as many rules as the presentation graph reads.
$formLayoutEntity = static function (string $css, string $fields): array {
    $result = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<style>' . $css . '</style><main><form method="post" action="/apply">' . $fields . '<button class="send" type="submit">Send</button></form></main>')))->toArray();
    $declaration = current(array_filter($result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null))) ?: array();
    return $declaration['payload']['entities'][0] ?? array();
};
$longFormFields = ''; for ($index = 0; $index < 90; ++$index) $longFormFields .= '<div class="row"><div class="cell"><input type="text" name="field-' . $index . '"></div></div>';
$longFormEntity = $formLayoutEntity('.row { display: grid; } .cell { padding: 0; } .cell input { width: 100%; }', $longFormFields);
$assert(false === ($longFormEntity['control_topology']['truncated'] ?? null) && false === ($longFormEntity['layout_graph']['truncated'] ?? null) && count($longFormEntity['layout_graph']['nodes'] ?? array()) > 256 && ! isset($longFormEntity['source_contract_losses']), 'A long form with a complete topology declares its layout graph.');
$manyRules = ''; for ($index = 1; $index <= 20; ++$index) $manyRules .= str_repeat('main ', $index % 2) . '.send { padding: ' . $index . 'px; } ';
$manyRulesEntity = $formLayoutEntity($manyRules, '<div class="row"><input type="text" name="name"></div><div class="row"><input type="email" name="email"></div>');
$manyRulesButton = current(array_filter($manyRulesEntity['layout_graph']['nodes'] ?? array(), static fn(array $node): bool => 'button' === ($node['source']['tag'] ?? null))) ?: array();
$assert('19px' === ($manyRulesButton['layout']['padding'] ?? $manyRulesButton['layout']['padding_top'] ?? null) && ! isset($manyRulesEntity['source_contract_losses']), 'An element that matches many rules keeps its layout: ' . json_encode($manyRulesButton['layout'] ?? null));

// A prepared form declaration is never dropped silently: a failed contract is
// named so a consumer can see which check declined the metadata.
$truncatedFormFields = ''; for ($index = 0; $index < 256; ++$index) $truncatedFormFields .= '<div class="field"><input type="text" name="field-' . $index . '"></div>';
$truncatedFormResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="/apply">' . $truncatedFormFields . '<button type="submit">Send</button></form></main>')))->toArray();
$truncatedFormFallback = current(array_filter($truncatedFormResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$truncatedFormPlan = $truncatedFormResult['source_reports']['wordpress_site_plan'] ?? array();
$declinedFormDiagnostics = array_values(array_filter($truncatedFormResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)));
$assert(true === ($truncatedFormFallback['control_topology']['truncated'] ?? null) && array() === array_filter($truncatedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)), 'A truncated control topology still declines the generic form entity declaration.');
$assert(1 === count($declinedFormDiagnostics) && 'control_topology_truncated' === ($declinedFormDiagnostics[0]['failed_check'] ?? null) && 'warning' === ($declinedFormDiagnostics[0]['severity'] ?? null) && 'generic/forms/v1' === ($declinedFormDiagnostics[0]['entity_schema'] ?? null) && ($truncatedFormFallback['selector'] ?? null) === ($declinedFormDiagnostics[0]['selector'] ?? null) && 'index.html' === ($declinedFormDiagnostics[0]['source_path'] ?? null) && count($truncatedFormFallback['controls'] ?? array()) === ($declinedFormDiagnostics[0]['control_count'] ?? null) && 'materialize_form_provider' === ($declinedFormDiagnostics[0]['repair_bucket'] ?? null), 'A declined form declaration names the failed check, its source anchor, and the entity schema it was prepared for.');
$assert(array() === array_filter($pseudoFormResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)) && array() === array_filter($layoutResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null)), 'A declared form entity reports no decline diagnostic.');
// Every extracted form is accounted for: it either reaches generic/forms/v1 or
// a diagnostic names the check that declined it. Silence is never an option.
$formAccountabilityArtifacts = array(
    'real form' => '<main><form method="post" action="/join"><input type="email" name="email"><button type="submit">Join</button></form></main>',
    'div pseudo-form' => '<main><div class="signup"><div class="field"><input type="email" name="email"></div><button>Subscribe</button></div></main>',
    'coalescible wrappers' => '<main><div><div><div class="signup"><input type="email" name="email"><button>Subscribe</button></div></div></div></main>',
    'disclosure subtree' => '<main><details><summary>More</summary><div class="signup"><input type="email" name="email"><button>Subscribe</button></div></details></main>',
    'inline behavior script' => '<main><div class="signup"><input type="email" id="signup-email" name="email"><button>Subscribe</button><script>document.getElementById("signup-email");</script></div></main>',
    'sibling pseudo-forms' => '<main><div class="a"><input type="email" name="email"><button>Subscribe</button></div><div class="b"><input type="text" name="name"><button>Subscribe</button></div></main>',
    'truncated topology' => '<main><form method="post" action="/apply">' . $truncatedFormFields . '<button type="submit">Send</button></form></main>',
);
foreach ($formAccountabilityArtifacts as $label => $accountabilityHtml) {
    $accountabilityResult = 'truncated topology' === $label ? $truncatedFormResult : (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $accountabilityHtml)))->toArray();
    $accountabilityDeclaration = current(array_filter($accountabilityResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
    $accountedSelectors = array_merge(
        is_array($accountabilityDeclaration) ? array_column($accountabilityDeclaration['payload']['entities'] ?? array(), 'selector') : array(),
        array_column(array_values(array_filter($accountabilityResult['diagnostics'] ?? array(), static fn(array $diagnostic): bool => 'runtime_form_declaration_declined' === ($diagnostic['code'] ?? null))), 'selector')
    );
    $accountabilityFallbacks = array_values(array_filter($accountabilityResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
    $assert(array() !== $accountabilityFallbacks, 'The ' . $label . ' artifact still extracts a generic form fallback.');
    foreach ($accountabilityFallbacks as $accountabilityFallback) {
        $assert(in_array($accountabilityFallback['selector'] ?? null, $accountedSelectors, true), 'Extracted form metadata for the ' . $label . ' artifact is either declared as a runtime form entity or declined by a named diagnostic.');
    }
}

$sharedFormArtifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => '<!doctype html><html><body><header class="site-header"><p>Shared header</p></header><main><h1>Home</h1></main><footer class="site-footer"><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></footer></body></html>', 'about.html' => '<!doctype html><html><body><header class="site-header"><p>Shared header</p></header><main><h1>About</h1></main><footer class="site-footer"><form method="post"><input type="email" name="email"><button type="submit">Join</button></form></footer></body></html>'));
$sharedFormResult = (new ArtifactCompiler())->compile($sharedFormArtifact)->toArray();
$sharedFormPlan = $sharedFormResult['source_reports']['wordpress_site_plan'] ?? array();
$sharedFormParts = array_column($sharedFormPlan['template_parts'] ?? array(), 'area');
$sharedFormPages = array_column($sharedFormPlan['pages'] ?? array(), 'canonical_block_markup', 'source_path');
$sharedFormDocuments = $sharedFormPages + array_column($sharedFormPlan['template_parts'] ?? array(), 'canonical_block_markup', 'source_path');
$sharedFormDeclaration = current(array_filter($sharedFormPlan['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(array() !== $sharedFormPlan && in_array('header', $sharedFormParts, true) && in_array('footer', $sharedFormParts, true), 'A shared footer whose form is the same on every page extracts alongside the shared header.');
foreach ($sharedFormPages as $markup) $assert(0 === substr_count($markup, '"tagName":"footer"'), 'The hoisted footer no longer renders in page content.');
$assert(1 === count($sharedFormDeclaration['payload']['entities'] ?? array()) && 'wordpress-site-plan/shared/footer#footer' === ($sharedFormDeclaration['payload']['entities'][0]['bindings'][0]['source_path'] ?? null), 'The shared footer owns the single form entity binding.');
foreach ($sharedFormDeclaration['payload']['entities'] ?? array() as $entity) foreach ($entity['bindings'] ?? array() as $binding) $assert('generic/block-binding/v1' === ($binding['schema'] ?? null) && ($binding['occurrence'] ?? 0) <= substr_count((string) ($sharedFormDocuments[$binding['source_path']] ?? ''), (string) ($binding['search_block_markup'] ?? '')) && !isset($binding['surface']), 'A retained shell keeps the existing page-owned binding contract.');
$detachedSharedFormPlan = $sharedFormPlan;
foreach ($detachedSharedFormPlan['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] = '<!-- wp:group -->detached<!-- /wp:group -->'; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$detachedSharedFormPlan['runtime_declarations'] = RuntimeDeclarations::normalizeList($detachedSharedFormPlan['runtime_declarations']);
$throws(static fn() => WordPressSitePlan::assertValid($detachedSharedFormPlan), 'Public validation rejects a genuinely detached binding after shell extraction.');
$forgedPositionPlan = $sharedFormPlan;
foreach ($forgedPositionPlan['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { ++$declaration['payload']['entities'][0]['bindings'][0]['position']['block_index']; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$forgedPositionPlan['runtime_declarations'] = RuntimeDeclarations::normalizeList($forgedPositionPlan['runtime_declarations']);
$throws(static fn() => WordPressSitePlan::assertValid($forgedPositionPlan), 'Public validation rejects a forged runtime binding position.');
$legacyBindingResult = $sharedFormResult;
foreach ($legacyBindingResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { foreach ($declaration['payload']['entities'] as &$entity) foreach ($entity['bindings'] as &$binding) unset($binding['position']); unset($binding, $entity); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$legacyBindingResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($legacyBindingResult['source_reports']['compiled_site']['runtime_declarations']);
$legacyBindingPlan = (new WordPressSitePlan())->fromResult($legacyBindingResult);
$legacyBinding = current(array_filter($legacyBindingPlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'][0] ?? array();
$assert('blocks-engine/runtime-binding-position/v1' === ($legacyBinding['position']['schema'] ?? null), 'A legacy generic block binding without a position resolves to its exact emitted canonical block.');
$detachedLegacyResult = $legacyBindingResult;
foreach ($detachedLegacyResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] = '<!-- wp:group -->detached<!-- /wp:group -->'; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$detachedLegacyResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($detachedLegacyResult['source_reports']['compiled_site']['runtime_declarations']);
$detachedLegacyPlan = (new WordPressSitePlan())->fromResult($detachedLegacyResult);
$detachedLegacyForm = current(array_filter($detachedLegacyPlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0] ?? array();
$detachedLegacyFindings = array_values(array_filter($detachedLegacyPlan['diagnostics'], static fn(array $row): bool => 'runtime_entity_binding_unanchored' === ($row['code'] ?? null)));
$assert(array() === ($detachedLegacyForm['bindings'] ?? null) && 1 === count($detachedLegacyFindings) && 'binding' === $detachedLegacyFindings[0]['unit'], 'A detached legacy generic block binding is dropped and reported instead of failing the plan.');
$ambiguousLegacyResult = $duplicateFormsResult;
foreach ($ambiguousLegacyResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { unset($declaration['payload']['entities'][0]['bindings'][0]['position'], $declaration['payload']['entities'][0]['bindings'][0]['occurrence']); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$ambiguousLegacyResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($ambiguousLegacyResult['source_reports']['compiled_site']['runtime_declarations']);
$throws(static fn() => (new WordPressSitePlan())->fromResult($ambiguousLegacyResult), 'An ambiguous legacy generic block binding without an occurrence fails closed.');
$projectedAnchorResult = $sharedFormResult;
$firstProjectedAnchor = '<!-- wp:navigation-link {"url":"index.html"} /-->';
$secondProjectedAnchor = '<!-- wp:navigation-link {"url":"./index.html"} /-->';
$projectedAnchorResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $firstProjectedAnchor . $secondProjectedAnchor;
foreach ($projectedAnchorResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $entity = $declaration['payload']['entities'][0]; $entity['bindings'] = array(array('schema' => 'generic/block-binding/v1', 'role' => 'form', 'source_path' => 'index.html', 'search_block_markup' => $firstProjectedAnchor, 'occurrence' => 1, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => 0, 'offset' => 0, 'length' => strlen($firstProjectedAnchor))), array('schema' => 'generic/block-binding/v1', 'role' => 'form', 'source_path' => 'index.html', 'search_block_markup' => $secondProjectedAnchor, 'occurrence' => 1, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => 1, 'offset' => strlen($firstProjectedAnchor), 'length' => strlen($secondProjectedAnchor)))); $declaration['payload']['entities'] = array($entity); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$projectedAnchorResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($projectedAnchorResult['source_reports']['compiled_site']['runtime_declarations']);
$projectedAnchorPlan = (new WordPressSitePlan())->fromResult($projectedAnchorResult);
$projectedAnchorBindings = current(array_filter($projectedAnchorPlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(2 === count($projectedAnchorBindings) && $projectedAnchorBindings[0]['search_block_markup'] === $projectedAnchorBindings[1]['search_block_markup'] && array(0, 1) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $projectedAnchorBindings) && array(1, 2) === array_column($projectedAnchorBindings, 'occurrence'), 'Distinct positioned source anchors that route-canonicalize identically retain their block indexes and canonical occurrences.');
$reprojectedSequenceResult = $projectedAnchorResult;
$reprojectedSequenceResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = '<!-- wp:paragraph --><p>Canonical prelude</p><!-- /wp:paragraph -->' . $firstProjectedAnchor . $secondProjectedAnchor;
$reprojectedSequencePlan = (new WordPressSitePlan())->fromResult($reprojectedSequenceResult);
$reprojectedSequenceBindings = current(array_filter($reprojectedSequencePlan['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(1, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $reprojectedSequenceBindings) && array(1, 2) === array_column($reprojectedSequenceBindings, 'occurrence'), 'Canonical reprojection rebinds provider anchors after an emitted block sequence changes without trusting stale traversal indexes.');
$collisionAnchorResult = $projectedAnchorResult;
$collisionAnchorResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $firstProjectedAnchor . $firstProjectedAnchor . $secondProjectedAnchor;
$collisionAnchorBindings = current(array_filter((new WordPressSitePlan())->fromResult($collisionAnchorResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(0, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $collisionAnchorBindings) && array(1, 3) === array_column($collisionAnchorBindings, 'occurrence'), 'Canonical reprojection preserves exact bound targets when an identical unbound canonical block is inserted.');
$retainedAnchorResult = $projectedAnchorResult;
$retainedAnchorResult['source_reports']['compiled_site']['runtime_declarations'] = $projectedAnchorPlan['runtime_declarations'];
$retainedAnchorResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = '<!-- wp:paragraph --><p>Canonical prelude</p><!-- /wp:paragraph -->' . $firstProjectedAnchor . $secondProjectedAnchor;
$retainedAnchorBindings = current(array_filter((new WordPressSitePlan())->fromResult($retainedAnchorResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(1, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $retainedAnchorBindings) && array(1, 2) === array_column($retainedAnchorBindings, 'occurrence'), 'Retained canonical positions preserve both projected anchor identities across reprojection.');
$retainedCollisionResult = $retainedAnchorResult;
$retainedCollisionResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $firstProjectedAnchor . $firstProjectedAnchor . $secondProjectedAnchor;
$retainedCollisionBindings = current(array_filter((new WordPressSitePlan())->fromResult($retainedCollisionResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'] ?? array();
$assert(array(0, 2) === array_map(static fn(array $binding): int => $binding['position']['block_index'], $retainedCollisionBindings) && array(1, 3) === array_column($retainedCollisionBindings, 'occurrence'), 'Retained projected anchors preserve exact targets through identical unbound canonical blocks.');
$ambiguousAnchorResult = $retainedCollisionResult;
foreach ($ambiguousAnchorResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { unset($declaration['payload']['entities'][0]['bindings'][1]['projected_anchor'], $declaration['payload']['entities'][0]['bindings'][1]['position']); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$ambiguousAnchorResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($ambiguousAnchorResult['source_reports']['compiled_site']['runtime_declarations']);
$throws(static fn() => (new WordPressSitePlan())->fromResult($ambiguousAnchorResult), 'Canonical reprojection fails closed when an identical target has no retained source identity or offset.');
$duplicateSourceAnchor = '<!-- wp:navigation-link {"url":"index.html"} /-->';
$boundSecondDuplicateResult = $projectedAnchorResult;
$boundSecondDuplicateResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $duplicateSourceAnchor . $duplicateSourceAnchor;
foreach ($boundSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $entity = $declaration['payload']['entities'][0]; $entity['bindings'] = array(array('schema' => 'generic/block-binding/v1', 'role' => 'form', 'source_path' => 'index.html', 'search_block_markup' => $duplicateSourceAnchor, 'occurrence' => 2, 'position' => array('schema' => 'blocks-engine/runtime-binding-position/v1', 'block_index' => 1, 'offset' => strlen($duplicateSourceAnchor), 'length' => strlen($duplicateSourceAnchor)))); $declaration['payload']['entities'] = array($entity); unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$boundSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($boundSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations']);
$boundSecondDuplicatePlan = (new WordPressSitePlan())->fromResult($boundSecondDuplicateResult);
$ambiguousSecondDuplicateResult = $boundSecondDuplicateResult;
$ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] = $boundSecondDuplicatePlan['runtime_declarations'];
foreach ($ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] as &$declaration) if ('forms' === ($declaration['type'] ?? null)) { $declaration['payload']['entities'][0]['bindings'][0]['projected_anchor']['source_occurrence_count'] = 2; unset($declaration['reconciliation_identity'], $declaration['payload_hash'], $declaration['content_hash']); }
unset($declaration);
$ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations'] = RuntimeDeclarations::normalizeList($ambiguousSecondDuplicateResult['source_reports']['compiled_site']['runtime_declarations']);
$ambiguousSecondDuplicateResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = $duplicateSourceAnchor . $duplicateSourceAnchor . $duplicateSourceAnchor;
$throws(static fn() => (new WordPressSitePlan())->fromResult($ambiguousSecondDuplicateResult), 'A bound second duplicate fails closed when an identical source insertion before it makes its retained identity ambiguous.');
$partialBindingResult = $boundSecondDuplicateResult;
$partialBindingResult['source_reports']['compiled_site']['pages'][0]['block_markup'] = '<!-- wp:paragraph --><p>Canonical prelude</p><!-- /wp:paragraph -->' . $duplicateSourceAnchor . $duplicateSourceAnchor;
$partialBinding = current(array_filter((new WordPressSitePlan())->fromResult($partialBindingResult)['runtime_declarations'], static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)))['payload']['entities'][0]['bindings'][0] ?? array();
$assert(2 === ($partialBinding['position']['block_index'] ?? null) && 2 === ($partialBinding['occurrence'] ?? null), 'A partial binding remains provable when its source occurrence and stable anchor identity survive reprojection.');

fwrite(STDOUT, "wordpress-site-plan-form-layout contract passed\n");
