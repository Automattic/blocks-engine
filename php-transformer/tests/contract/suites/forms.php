<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;

$controlLayerCases = array(
    'layered background' => array('@layer utilities{.paint{background-color:#df6c32}.alt{background-color:#2a6fdb}}', array('background-color')),
    'layered colors' => array('@layer utilities{.paint{background-color:#df6c32;color:white}.alt{background-color:#2a6fdb}}', array('background-color', 'color')),
    'unlayered colors' => array('.paint{background-color:#df6c32;color:white}.alt{background-color:#2a6fdb}', array()),
    'mixed background' => array('@layer utilities{.paint{background-color:#df6c32;color:white}.alt{background-color:#2a6fdb}}.paint{background-color:orange}', array('color')),
);
$controlLayerChecks = array();
foreach ( $controlLayerCases as $case => [$css, $properties] ) {
    $controlLayerFixture = '<!doctype html><html><head><meta charset="utf-8"><title>S</title><style>' . $css . '</style></head><body><main><p><button class="alt">Other action</button></p><form><input><button class="paint">Send message</button></form></main></body></html>';
    $controlLayerResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $controlLayerFixture)))->toArray();
    $controls = $controlLayerResult['fallbacks'][0]['controls'] ?? array();
    $submit = array_values(array_filter($controls, static fn (array $control): bool => 'submit' === ($control['type'] ?? '')))[0] ?? array();
    preg_match('/\bblocks-engine-control-[\w-]+/', implode(' ', $submit['control_carrier_classes'] ?? array()), $marker);
    $emittedCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $controlLayerResult['assets'] ?? array()));
    $expected = array() === $properties ? '' : ':root .' . ($marker[0] ?? '') . '>.wp-block-button__link{' . implode(';', array_map(static fn (string $property): string => $property . ':revert-layer', $properties)) . '}';
    // Read top-level rules only: a revert inside @layer cannot beat Core.
    $topLevelRules = array();
    (new \Automattic\BlocksEngine\PhpTransformer\Css\CssStylesheetTransformer())->visitStyleRules($emittedCss, static function (string $selector, string $body, array $ancestors = array()) use (&$topLevelRules): void {
        if ( array() === $ancestors ) {
            $topLevelRules[] = trim($selector) . '{' . $body . '}';
        }
    });
    $controlLayerChecks[$case] = isset($marker[0]) && ('' === $expected ? !str_contains($emittedCss, ':revert-layer') : in_array($expected, $topLevelRules, true));
}
$assert(!in_array(false, $controlLayerChecks, true), 'provider submit layered paint escapes Core defaults through unlayered marker-scoped revert-layer, without reverting unlayered author families', json_encode($controlLayerChecks));

$formFallback = ( new HtmlTransformer() )->transform(
    '<main><form action="/contact" method="post" data-action="contact-submit"><label class="field-label" for="email">Email</label><input id="email" class="field-input" name="email" type="email" required><select name="topic"><option value="support" selected>Support</option></select><button type="submit">Send</button></form></main>'
)->toArray();
$formFallbackDiagnostic = $formFallback['fallbacks'][0] ?? array();
$assert(1 === count($formFallback['fallbacks'] ?? array()), 'data-entry runtime form surfaces a materializable form fallback finding');
$assert('html_form_fallback' === ($formFallbackDiagnostic['diagnostic_code'] ?? ''), 'data-entry runtime form fallback carries the form diagnostic code');
$assert('email' === ($formFallbackDiagnostic['controls'][0]['name'] ?? ''), 'data-entry runtime form fallback carries generic control metadata');
$assert('field-input' === ($formFallbackDiagnostic['controls'][0]['class'] ?? '') && 'field-label' === ($formFallbackDiagnostic['controls'][0]['label_class'] ?? ''), 'data-entry runtime form fallback carries bounded control and label presentation classes');
$deduplicatedLabel = ( new HtmlTransformer() )->transform('<main><form method="post" action="#"><label for="phone">Phone. Phone</label><input id="phone" name="phone"><label for="other">Phone. Mobile</label><input id="other" name="other"></form></main>')->toArray()['fallbacks'][0]['controls'] ?? array();
$assert('Phone' === ($deduplicatedLabel[0]['label'] ?? null) && 'Phone. Mobile' === ($deduplicatedLabel[1]['label'] ?? null), 'form metadata conservatively collapses only exact repeated accessible-label phrases');
$assert('/contact' === ($formFallbackDiagnostic['form']['action'] ?? ''), 'data-entry runtime form fallback carries form action metadata');
$assert('form' === ($formFallbackDiagnostic['materialization_target']['capability'] ?? ''), 'data-entry runtime form targets a form materializer capability');
$assert('form_provider' === ($formFallbackDiagnostic['materialization_target']['provider_role'] ?? ''), 'data-entry runtime form targets a form provider role');
$assert(preg_match('/^[a-f0-9]{64}$/', $formFallbackDiagnostic['fallback_identity'] ?? '') === 1 && ($formFallbackDiagnostic['fallback_identity'] ?? null) === ($formFallbackDiagnostic['reconciliation_identity'] ?? null), 'data-entry runtime form fallback carries a stable generic reconciliation identity');
$assertNormalizedFallbackDiagnostic($formFallback['source_reports']['conversion_report']['fallback_diagnostics'][0] ?? array(), 'html_form_fallback', 'warning', 'server_or_client_form_handler', 'form');
$assert('form_provider' === ($formFallback['source_reports']['conversion_report']['fallback_diagnostics'][0]['materialization_target']['provider_role'] ?? ''), 'conversion report preserves form provider materialization target');
$assert(($formFallbackDiagnostic['fallback_identity'] ?? null) === ($formFallback['source_reports']['conversion_report']['fallback_diagnostics'][0]['fallback_identity'] ?? null) && ($formFallbackDiagnostic['reconciliation_identity'] ?? null) === ($formFallback['source_reports']['conversion_report']['fallback_diagnostics'][0]['reconciliation_identity'] ?? null), 'conversion report preserves form fallback reconciliation identities');
$assert('core/html' === ($formFallback['blocks'][0]['blockName'] ?? ''), 'data-entry form materializes as preserved form HTML');
$assert(str_contains((string) ($formFallback['serialized_blocks'] ?? ''), '<form action="/contact" method="post"'), 'data-entry form serialized markup keeps the form element');
$assert(str_contains((string) ($formFallback['serialized_blocks'] ?? ''), '<input id="email"'), 'data-entry form serialized markup keeps input controls');
$assert(str_contains((string) ($formFallback['serialized_blocks'] ?? ''), '<select name="topic"'), 'data-entry form serialized markup keeps select controls');
$assert(str_contains((string) ($formFallback['serialized_blocks'] ?? ''), '<button type="submit"'), 'data-entry form serialized markup keeps submit buttons');
$assert('form' === ($formFallback['source_reports']['interaction_candidates'][0]['kind'] ?? ''), 'HTML source report exposes form interaction candidate');
$assert('form' === ($formFallback['source_reports']['conversion_report']['interaction_candidates'][0]['kind'] ?? ''), 'conversion report projects interaction candidates');
$assert('/contact' === ($formFallback['source_reports']['interaction_candidates'][0]['target'] ?? ''), 'form interaction candidate exposes action target');
$formRuntimeIslands = array_values(array_filter($formFallback['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'form' === ($island['kind'] ?? '')));
$assert(1 === count($formRuntimeIslands), 'data-entry form preservation reports a form runtime island');

$documentFormFallback = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>.contact-form { display: block; }</style></head><body><main><span><div><form data-ux="Form" class="contact-form"><input name="name"><textarea name="message"></textarea><button type="submit">Send</button></form></div></span></main></body></html>'
)->toArray();
$documentFormDiagnostic = current(array_filter($documentFormFallback['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? '')));
$assert('html_form_fallback' === ($documentFormDiagnostic['diagnostic_code'] ?? ''), 'full HTML documents dispatch semantic forms before generic content conversion');
$assert(3 === ($documentFormDiagnostic['control_count'] ?? null), 'full HTML document form fallback retains every source control');
$assert('server_or_client_form_handler' === ($formRuntimeIslands[0]['runtime_requirement'] ?? ''), 'form runtime island carries the server/client form-handler requirement');
$nestedControlSlot = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<form method="post" action="#"><div class="controls"><div><input name="email" type="email"><iframe src="https://example.com/form-help" width="80" height="60"></iframe></div><div><select name="region"><option>Global</option></select></div></div><button type="submit">Send</button></form>')))->toArray();
$capturedFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form data-ux="Form"><input name="email" type="email"><textarea name="message"></textarea><button type="submit">Send</button></form></main>')))->toArray();
$capturedFormDeclaration = current(array_filter($capturedFormPlan['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert('html_form_fallback' === ($capturedFormPlan['fallbacks'][0]['diagnostic_code'] ?? '') && 3 === count($capturedFormDeclaration['payload']['entities'][0]['controls'] ?? array()) && ! str_contains((string) ($capturedFormPlan['serialized_blocks'] ?? ''), 'wp:custom/authored-native-form'), 'capture metadata on an unspecified native form preserves its provider-materializable fallback and declaration rather than inventing GET submission');
$nestedControlSlot = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<form method="post" action="#"><div class="controls"><div><input name="email" type="email"><iframe src="https://example.com/form-help" width="80" height="60"></iframe></div><div><select name="region"><option>Global</option></select></div></div><button type="submit">Send</button></form>')))->toArray();
$nestedFormDeclaration = current(array_filter($nestedControlSlot['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$nestedFormBinding = $nestedFormDeclaration['payload']['entities'][0]['bindings'][0]['search_block_markup'] ?? '';
$assert(is_string($nestedFormBinding) && str_contains($nestedFormBinding, '<!-- wp:') && !str_contains($nestedFormBinding, '<!-- wp:html'), 'nested form binding slot uses the normal native converter instead of preserved HTML');
$assert(0 === substr_count((string) ($nestedControlSlot['serialized_blocks'] ?? ''), '<!-- wp:html'), 'nested form controls and bounded iframe avoid core/html fallbacks');
$generatedMarkupBeforeForm = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><a href="https://example.com/work"><picture><source type="image/webp" media="(min-width: 800px)" srcset="https://example.com/wide.webp"><img src="https://example.com/small.jpg" alt="Work"></picture></a><form method="post" action="#"><div class="controls"><input name="email" type="email"><button type="submit">Send</button></div></form></main>')))->toArray();
$generatedMarkupFormDeclaration = current(array_filter($generatedMarkupBeforeForm['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$generatedMarkupFormBinding = $generatedMarkupFormDeclaration['payload']['entities'][0]['bindings'][0] ?? array();
$generatedMarkupSerializedBlocks = (string) ($generatedMarkupBeforeForm['serialized_blocks'] ?? '');
// Bindings anchor on the final page markup, which locks its section as contentOnly.
$generatedMarkupPageBlocks = (string) ($generatedMarkupBeforeForm['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$generatedMarkupResolved = (new WordPressSitePlanResolver())->resolve($generatedMarkupBeforeForm['source_reports']['wordpress_site_plan'], array('theme_uri' => 'https://example.test/theme'));
$generatedMarkupResolvedForm = current(array_filter($generatedMarkupResolved['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(
    str_contains($generatedMarkupSerializedBlocks, '<!-- wp:custom/responsive-media')
        && 'blocks-engine/runtime-binding-position/v1' === ($generatedMarkupFormBinding['position']['schema'] ?? null)
        && $generatedMarkupSerializedBlocks === str_replace(',"templateLock":"contentOnly"', '', $generatedMarkupPageBlocks)
        && ($generatedMarkupFormBinding['search_block_markup'] ?? '') === substr($generatedMarkupPageBlocks, (int) ($generatedMarkupFormBinding['position']['offset'] ?? -1), (int) ($generatedMarkupFormBinding['position']['length'] ?? 0))
        && !empty($generatedMarkupResolvedForm['payload']['entities'][0]['bindings'][0]['search_block_markup']),
    'generated block attributes containing HTML do not shift a later provider binding out of serialized block range alignment'
);
$requiredFormPlan = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="#"><input name="email" required><textarea name="message" aria-required="true"></textarea><button type="submit">Send</button></form></main>')))->toArray();
$requiredFormDeclarations = array_values(array_filter($requiredFormPlan['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn (array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$requiredFormControls = $requiredFormDeclarations[0]['payload']['entities'][0]['controls'] ?? array();
$assert(true === ($requiredFormControls[0]['required'] ?? null) && true === ($requiredFormControls[1]['required'] ?? null), 'generic form declarations normalize native and ARIA required semantics through artifact compilation');
$boundedTopologyHtml = static function (int $extraControls): string {
    $controls = '';
    for ( $index = 0; $index < 255; ++$index ) $controls .= '<div><input name="field-' . $index . '"></div>';
    $controls .= '<input name="standalone"><button type="submit">Send</button>';
    for ( $index = 0; $index < $extraControls; ++$index ) $controls .= '<input name="extra-' . $index . '">';
    return '<main><form method="post" action="#">' . $controls . '</form></main>';
};
$exactTopology = ( new HtmlTransformer() )->transform($boundedTopologyHtml(0))->toArray()['fallbacks'][0]['control_topology'] ?? array();
$overflowTopology = ( new HtmlTransformer() )->transform($boundedTopologyHtml(1))->toArray()['fallbacks'][0]['control_topology'] ?? array();
$assert(512 === count($exactTopology['nodes'] ?? array()) && false === ($exactTopology['truncated'] ?? null), 'form control topology retains exactly the configured node limit without reporting truncation');
$assert(512 === count($overflowTopology['nodes'] ?? array()) && true === ($overflowTopology['truncated'] ?? null), 'form control topology truncates deterministically when one source-ordered control exceeds the node limit');
$assert(256 === ($overflowTopology['nodes'][511]['control'] ?? null), 'node-limit truncation preserves the last in-bounds flat control reference');
$exactTopologyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $boundedTopologyHtml(0))))->toArray();
$overflowTopologyResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $boundedTopologyHtml(1))))->toArray();
$runtimeDeclarationKeys = static fn(array $result): array => array_map(static fn(array $declaration): string => ($declaration['kind'] ?? '') . ':' . ($declaration['type'] ?? $declaration['capability'] ?? ''), $result['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array());
$assert(in_array('entity_collection:forms', $runtimeDeclarationKeys($exactTopologyResult), true), 'complete bounded form topology remains provider-materializable');
$exactFormDeclaration = current(array_filter($exactTopologyResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(($exactTopologyResult['fallbacks'][0]['fallback_identity'] ?? null) === ($exactFormDeclaration['payload']['entities'][0]['fallback_identity'] ?? null) && ($exactTopologyResult['fallbacks'][0]['reconciliation_identity'] ?? null) === ($exactFormDeclaration['payload']['entities'][0]['reconciliation_identity'] ?? null), 'complete form projection carries its source fallback reconciliation identities unchanged');
$assert(!in_array('entity_collection:forms', $runtimeDeclarationKeys($overflowTopologyResult), true) && !in_array('dependency:form', $runtimeDeclarationKeys($overflowTopologyResult), true), 'truncated form topology remains fallback-only without claiming provider materialization');
$assert('html_form_fallback' === ($overflowTopologyResult['fallbacks'][0]['diagnostic_code'] ?? '') && true === ($overflowTopologyResult['fallbacks'][0]['control_topology']['truncated'] ?? null), 'fallback-only overflow forms retain explicit source-loss evidence');
$assert(isset($overflowTopologyResult['fallbacks'][0]['fallback_identity']) && array() === array_values(array_filter($overflowTopologyResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null))), 'truncated form identity remains unresolved because no provider entity is emitted');
$assert(isset($overflowTopologyResult['source_reports']['wordpress_site_plan']), 'fallback-only overflow forms still produce a WordPress site plan');
$presentationTopology = ( new HtmlTransformer() )->transform('<main><form method="post" action="#"><custom-element id="bad id" class="safe bad/token one two three four five six seven eight nine ' . str_repeat('x', 81) . '"><input name="safe"></custom-element><button type="submit">Send</button></form></main>')->toArray()['fallbacks'][0]['control_topology']['nodes'][0] ?? array();
$assert(! isset($presentationTopology['tag']) && ! isset($presentationTopology['source_id']), 'form topology omits unsupported wrapper tags and malformed source IDs');
$assert('safe one two three four five six seven' === ($presentationTopology['class'] ?? ''), 'form topology retains only the first eight bounded safe class tokens');
$directPairResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<main><form method="post" action="#" class="contact" data-netlify="true"><label for="name">Name</label><input id="name" name="name"><label for="email">Email</label><input id="email" name="email"><button type="submit">Send</button></form></main>')))->toArray();
$directPairFallback = $directPairResult['fallbacks'][0] ?? array();
$directPairDeclarations = array_values(array_filter($directPairResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$directPairDeclaration = $directPairDeclarations[0] ?? array();
$assert(array(array('control' => 0), array('control' => 1)) === ($directPairFallback['sibling_relations']['pairs'] ?? null) && array(array('control' => 0), array('control' => 1)) === ($directPairDeclaration['payload']['entities'][0]['sibling_relations']['pairs'] ?? null), 'direct label/control sibling evidence is bounded and carried into the generic provider declaration');
$layoutGraphHtml = '<main><form method="post" action="#" class="form"><div class="row-2"><div class="field"><input name="first"></div><div class="field"><input name="last"></div></div><button type="submit">Send</button></form></main>';
$layoutGraphCss = '.form{display:grid;grid-template-columns:1fr;gap:1rem}.form .row-2{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.field{display:flex;flex-direction:column;gap:.3rem}@media (max-width:640px){.form .row-2{grid-template-columns:1fr}}@container form-shell (max-width:30rem){.field{gap:.5rem}}@supports (display:grid){.form{align-content:start}}';
$layoutGraphFallback = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => $layoutGraphCss))->toArray()['fallbacks'][0] ?? array();
$layoutGraph = $layoutGraphFallback['layout_graph'] ?? array();
$layoutNodes = array_column($layoutGraph['nodes'] ?? array(), null, 'id');
$assert('generic/computed-layout-graph/v3' === ($layoutGraph['schema'] ?? null) && 'source_css_cascade' === ($layoutGraph['basis'] ?? null), 'form fallback emits the v3 declared-CSS layout graph contract');
$assert('grid' === ($layoutNodes['form']['layout']['display'] ?? null) && '1fr 1fr' === ($layoutNodes['wrapper-0']['layout']['columns'] ?? null) && 'flex' === ($layoutNodes['wrapper-1']['layout']['display'] ?? null), 'layout graph preserves form, row, and field layout facts in source order');
$assert('form' === ($layoutNodes['wrapper-0']['parent'] ?? null) && 'wrapper-0' === ($layoutNodes['wrapper-1']['parent'] ?? null), 'layout graph preserves deterministic source parentage without inferring Columns');
$prefixMarginGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="prefix"><button type="button">Country</button><input type="tel" name="phone"></div></form>', array('static_css' => '.prefix{display:flex;align-items:center;margin-inline-start:12px}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$prefixMarginNode = array_column($prefixMarginGraph['nodes'] ?? array(), null, 'id')['wrapper-0'] ?? array();
$assert('12px' === ($prefixMarginNode['layout']['margin_inline_start'] ?? null) && 'flex' === ($prefixMarginNode['layout']['display'] ?? null) && in_array('margin-inline-start', $prefixMarginNode['provenance'][0]['properties'] ?? array(), true), 'layout graph captures logical margin longhands that space a reconstructed wrapper');
$prefixHeightGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="prefix" style="display:block;height:100%"><button type="button">Country</button><input type="tel" name="phone"></div></form>')->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$prefixHeightNode = array_column($prefixHeightGraph['nodes'] ?? array(), null, 'id')['wrapper-0'] ?? array();
$assert('100%' === ($prefixHeightNode['layout']['height'] ?? null) && 'block' === ($prefixHeightNode['layout']['display'] ?? null) && in_array('height', $prefixHeightNode['provenance'][0]['properties'] ?? array(), true), 'layout graph captures an explicit height that sizes a reconstructed wrapper');
$sizingGraph = (new HtmlTransformer())->transform('<form method="post" action="#" class="grid"><input name="email"><button class="submit" type="submit">Send</button><button class="content" type="button">Cancel</button></form>', array('static_css' => '.grid{display:grid;grid-template-columns:1fr 1fr}@media (max-width:40rem){.grid{grid-template-columns:1fr}}.submit{grid-column:2}@media (max-width:40rem){.submit{grid-column:1}}.content{justify-self:start}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$sizingNodes = array_column($sizingGraph['nodes'] ?? array(), null, 'id');
$sizingVariants = array_column($sizingGraph['variants'] ?? array(), null, 'node');
$assert(array( 'kind' => 'grid_track', 'axis' => 'inline', 'container' => 'form', 'grid_column' => '2' ) === ($sizingNodes['control-1']['sizing'] ?? null) && !isset($sizingNodes['control-2']['sizing']) && '1fr' === ($sizingVariants['form']['layout_patch']['columns'] ?? null) && '1' === ($sizingVariants['control-1']['layout_patch']['column'] ?? null), 'layout graph emits optional grid-track sizing evidence only for stretched controls without declared widths, while responsive track facts and content-sized controls remain distinct.');
$layoutVariantKinds = array_values(array_unique(array_column(array_column($layoutGraph['variants'] ?? array(), 'condition'), 'kind'))); sort($layoutVariantKinds, SORT_STRING);
$assert(array('container', 'media', 'supports') === $layoutVariantKinds, 'layout graph preserves media, container, and supports declarations as conditional variants');
$malformedLayoutGraph = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => '.form{display:grid'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(in_array('malformed_stylesheet:inline-style', $malformedLayoutGraph['diagnostics'] ?? array(), true), 'layout graph reports malformed source stylesheets instead of guessing layout facts');
$cascadeGraph = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => '.form{display:flex;display:grid!important;display:block}.field{display:flex}@media (max-width:50rem){@supports (display:grid){.field{gap:1rem}}}.form button[type="submit"]{order:2}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$cascadeNodes = array_column($cascadeGraph['nodes'] ?? array(), null, 'id');
$cascadeVariant = $cascadeGraph['variants'][0] ?? array();
$assert('grid' === ($cascadeNodes['form']['layout']['display'] ?? null) && '2' === ($cascadeNodes['control-2']['layout']['order'] ?? null) && !in_array('unsupported_selector:.form button[type="submit"]', $cascadeGraph['diagnostics'] ?? array(), true), 'layout graph resolves duplicate same-rule declarations by declaration order and !important, and matches HTML case-insensitive attribute selectors');
$assert('all' === ($cascadeVariant['condition']['kind'] ?? null) && $cascadeVariant['condition'] === ($cascadeVariant['provenance'][0]['condition'] ?? null), 'layout graph retains nested condition chains and conditional provenance exactly.');
$conditionalOnlyGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="field"><input name="x"></div><button type="submit">Send</button></form>', array('static_css' => '@media (max-width:50rem){.field{display:flex;flex-direction:column;align-items:flex-start}}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$conditionalOnlyNode = array_column($conditionalOnlyGraph['nodes'] ?? array(), null, 'id')['wrapper-0'] ?? array(); $conditionalOnlyVariant = $conditionalOnlyGraph['variants'][0] ?? array();
$conditionalOnlyProperties = $conditionalOnlyVariant['provenance'][0]['properties'] ?? array();
$assert(array() === ($conditionalOnlyNode['layout'] ?? null) && array() === ($conditionalOnlyNode['provenance'] ?? null) && 'column' === ($conditionalOnlyVariant['layout_patch']['direction'] ?? null) && 'flex-start' === ($conditionalOnlyVariant['layout_patch']['align_items'] ?? null) && isset($conditionalOnlyVariant['precedence']['flex-direction'], $conditionalOnlyVariant['precedence']['align-items']) && in_array('flex-direction', $conditionalOnlyProperties, true) && in_array('align-items', $conditionalOnlyProperties, true), 'conditional-only layout nodes retain explicit empty base facts and canonical normalized-key to CSS-property correspondence.');
$highSpecificitySelector = str_repeat('#active', 101);
$inlineGraph = (new HtmlTransformer())->transform('<form method="post" action="#" id="active" style="display:flex"><input name="x"><button type="submit">Send</button></form>', array('static_css' => $highSpecificitySelector . '{display:grid}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$inlineNode = array_column($inlineGraph['nodes'] ?? array(), null, 'id')['form'] ?? array();
$assert('flex' === ($inlineNode['layout']['display'] ?? null) && 'inline-style' === ($inlineNode['provenance'][0]['source_path'] ?? null) && '[style]' === ($inlineNode['provenance'][0]['selector'] ?? null), 'inline normal declarations outrank matching normal stylesheet selectors with more than 100 IDs.');
$importantStylesheetGraph = (new HtmlTransformer())->transform('<form method="post" action="#" id="active" style="display:flex"><input name="x"><button type="submit">Send</button></form>', array('static_css' => $highSpecificitySelector . '{display:grid!important}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$importantStylesheetNode = array_column($importantStylesheetGraph['nodes'] ?? array(), null, 'id')['form'] ?? array();
$assert('grid' === ($importantStylesheetNode['layout']['display'] ?? null) && $highSpecificitySelector === ($importantStylesheetNode['provenance'][0]['selector'] ?? null), 'important stylesheet declarations outrank normal inline declarations.');
$importantInlineGraph = (new HtmlTransformer())->transform('<form method="post" action="#" id="active" style="display:flex!important"><input name="x"><button type="submit">Send</button></form>', array('static_css' => $highSpecificitySelector . '{display:grid!important}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$importantInlineNode = array_column($importantInlineGraph['nodes'] ?? array(), null, 'id')['form'] ?? array();
$assert('flex' === ($importantInlineNode['layout']['display'] ?? null) && 'inline-style' === ($importantInlineNode['provenance'][0]['source_path'] ?? null), 'important inline declarations outrank important stylesheet declarations regardless of selector specificity.');
$deepColumns = '';
foreach ( array('first', 'second', 'third') as $name ) $deepColumns .= '<td style="width:33.333333333333%"><div class="field"><input name="' . $name . '"></div></td>';
$deepThreeColumnHtml = '<main><form method="post" action="#" class="deep-form">' . str_repeat('<div>', 9) . '<table><tbody><tr>' . $deepColumns . '</tr></tbody></table>' . str_repeat('</div>', 9) . '<button type="submit">Send</button></form></main>';
$largeUnrelatedCss = ''; for ( $index = 0; $index < 1200; ++$index ) $largeUnrelatedCss .= '.unrelated-' . $index . '{display:grid}'; $largeUnrelatedCss .= '.deep-form{display:flex;flex-direction:column}';
$deepGraph = (new HtmlTransformer())->transform($deepThreeColumnHtml, array('static_css' => $largeUnrelatedCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$deepGraphNodes = array_column($deepGraph['nodes'] ?? array(), null, 'id');
$deepWidthNodes = array_values(array_filter($deepGraph['nodes'] ?? array(), static fn(array $node): bool => 'td' === ($node['source']['tag'] ?? null) && '33.333333333333%' === ($node['layout']['width'] ?? null)));
$assert(false === ($deepGraph['truncated'] ?? null) && 'generic/computed-layout-graph/v3' === ($deepGraph['schema'] ?? null) && 16 === ($deepGraph['limits']['depth'] ?? null) && 'flex' === ($deepGraphNodes['form']['layout']['display'] ?? null) && '.deep-form' === ($deepGraphNodes['form']['provenance'][0]['selector'] ?? null) && !in_array('css_rule_or_selector_limit', $deepGraph['diagnostics'] ?? array(), true) && !in_array('css_selector_scan_limit', $deepGraph['diagnostics'] ?? array(), true), 'deep form layout analysis retains matching stylesheet facts after 1,200 unrelated selectors within the documented v3 scan and topology bounds.');
$assert(3 === count($deepWidthNodes) && array('width') === ($deepWidthNodes[0]['provenance'][0]['properties'] ?? null) && 'inline-style' === ($deepWidthNodes[0]['provenance'][0]['source_path'] ?? null) && '[style]' === ($deepWidthNodes[0]['provenance'][0]['selector'] ?? null), 'deep three-column form cells retain explicit percentage width facts with inline source provenance.');
$deepGraphAgain = (new HtmlTransformer())->transform($deepThreeColumnHtml, array('static_css' => $largeUnrelatedCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(hash('sha256', json_encode($deepGraph)) === hash('sha256', json_encode($deepGraphAgain)), 'deep form layout facts and provenance are deterministic across repeated transforms.');
$deepArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css">' . $deepThreeColumnHtml, 'style.css' => $largeUnrelatedCss)))->toArray();
$deepDeclaration = current(array_filter($deepArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$projectedDeepGraph = $deepDeclaration['payload']['entities'][0]['layout_graph'] ?? array();
$projectedWidthNodes = array_values(array_filter($projectedDeepGraph['nodes'] ?? array(), static fn(array $node): bool => 'td' === ($node['source']['tag'] ?? null) && '33.333333333333%' === ($node['layout']['width'] ?? null)));
$assert(3 === count($projectedWidthNodes) && false === ($projectedDeepGraph['truncated'] ?? null), 'artifact compilation projects the complete deep percentage-width graph into generic/forms/v1.');
$conditionalLayoutTokenArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css"><form method="post" action="#" class="form"><div class="scope"><div class="field"><input name="email"></div></div></form>', 'style.css' => '.form{--base-spacing:24;--spacing:var(--base-spacing);--field-gap:calc(var(--spacing)*1px)}.scope{--spacing:28}.field{display:flex;flex-direction:column;gap:var(--field-gap,24px)}@media (max-width:50rem){.scope{--field-gap:32px}}')))->toArray();
$conditionalLayoutTokenDeclaration = current(array_filter($conditionalLayoutTokenArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$conditionalLayoutTokenFallback = current(array_filter($conditionalLayoutTokenArtifact['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$conditionalLayoutTokenGraph = $conditionalLayoutTokenFallback['layout_graph'] ?? array();
$conditionalLayoutTokenNodes = array_column($conditionalLayoutTokenGraph['nodes'] ?? array(), null, 'id');
// blocks-engine#2079: computing the inherited chained custom property at its
// declaring ancestor (`.scope`) is what proves `--field-gap` would resolve
// differently under `(max-width:50rem)`; that ambiguous `gap` fact is
// dropped from its one node instead of failing the whole graph closed, so
// `.field`'s other, unconditional facts (`display`/`flex-direction`) still
// reach the generic/forms/v1 entity.
$assert(!isset($conditionalLayoutTokenNodes['wrapper-1']['layout']['gap']) && 'flex' === ($conditionalLayoutTokenNodes['wrapper-1']['layout']['display'] ?? null) && 'column' === ($conditionalLayoutTokenNodes['wrapper-1']['layout']['direction'] ?? null) && false === ($conditionalLayoutTokenGraph['truncated'] ?? null) && in_array('conditional_custom_property_layout', $conditionalLayoutTokenGraph['diagnostics'] ?? array(), true), 'form layout computes inherited chained custom properties at their declaring ancestor and drops only the one fact a responsive token alone would change, instead of failing the whole graph closed.');
$projectedConditionalLayoutTokenGraph = $conditionalLayoutTokenDeclaration['payload']['entities'][0]['layout_graph'] ?? null;
$projectedConditionalLayoutTokenNodes = array_column($projectedConditionalLayoutTokenGraph['nodes'] ?? array(), null, 'id');
$assert(is_array($projectedConditionalLayoutTokenGraph) && !isset($projectedConditionalLayoutTokenNodes['wrapper-1']['layout']['gap']) && 'flex' === ($projectedConditionalLayoutTokenNodes['wrapper-1']['layout']['display'] ?? null), 'A graph whose only ambiguity was one dropped conditional custom property still reaches the generic/forms/v1 entity.');
$cyclicLayoutGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="field"><input name="email"></div></form>', array('static_css' => '.field{--first:var(--second);--second:var(--first);display:flex;gap:var(--first,19px)}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$cyclicLayoutNodes = array_column($cyclicLayoutGraph['nodes'] ?? array(), null, 'id');
$assert('19px' === ($cyclicLayoutNodes['wrapper-0']['layout']['gap'] ?? null), 'form layout resolves cyclic custom properties as unavailable and retains the consuming declaration fallback.');
$shadowedLayoutGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="field"><input name="email"></div></form>', array('static_css' => 'form{--field-gap:24px}.field{--field-gap:var(--missing);display:flex;gap:var(--field-gap,19px)}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$shadowedLayoutNodes = array_column($shadowedLayoutGraph['nodes'] ?? array(), null, 'id');
$assert('19px' === ($shadowedLayoutNodes['wrapper-0']['layout']['gap'] ?? null), 'an invalid local custom property shadows an inherited token and falls through to the consuming declaration fallback.');
$capturedPseudoFormDocument = new DOMDocument();
@$capturedPseudoFormDocument->loadHTML('<div class="data-blocks-engine-capture-desktop-document"><div class="comp"><div class="sN4uTVR"><div class="ckHV4G"><input name="email"></div></div></div></div><div class="data-blocks-engine-capture-mobile-document"><div class="comp"><div class="sN4uTVR"><div class="ckHV4G"><input name="email"></div></div></div></div>');
$capturedPseudoFormStylesheets = array(
    array('content' => '.comp{--rowSpacing:32}.sN4uTVR{--wix-forms-formRowSpacing:calc(var(--rowSpacing) * 1px)}.ckHV4G{display:flex;flex-direction:column;gap:var(--wix-forms-formRowSpacing,24px)}', 'source_path' => 'desktop.css', 'source_hash' => hash('sha256', 'desktop'), 'media' => '(min-width:769px)'),
    array('content' => ':where(.data-blocks-engine-capture-mobile-document) .comp{--rowSpacing:32}:where(.data-blocks-engine-capture-mobile-document) .sN4uTVR{--wix-forms-formRowSpacing:calc(var(--rowSpacing) * 1px)}:where(.data-blocks-engine-capture-mobile-document) .ckHV4G{display:flex;flex-direction:column;gap:var(--wix-forms-formRowSpacing,24px)}', 'source_path' => 'mobile.css', 'source_hash' => hash('sha256', 'mobile'), 'media' => '(max-width:768px)'),
);
$capturedDesktopPseudoFormGraph = (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder())->build($capturedPseudoFormDocument->getElementsByTagName('div')->item(3), $capturedPseudoFormStylesheets);
$capturedMobilePseudoFormGraph = (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder())->build($capturedPseudoFormDocument->getElementsByTagName('div')->item(7), $capturedPseudoFormStylesheets);
$capturedPseudoFormVariant = static fn (array $graph, string $query): array => current(array_filter($graph['variants'] ?? array(), static fn (array $variant): bool => $query === ($variant['condition']['query'] ?? null))) ?: array();
$capturedDesktopPseudoFormVariant = $capturedPseudoFormVariant($capturedDesktopPseudoFormGraph, '(min-width:769px)');
$capturedMobilePseudoFormVariant = $capturedPseudoFormVariant($capturedMobilePseudoFormGraph, '(max-width:768px)');
$assert(false === ($capturedDesktopPseudoFormGraph['truncated'] ?? null) && false === ($capturedMobilePseudoFormGraph['truncated'] ?? null) && 'div' === ($capturedDesktopPseudoFormGraph['nodes'][0]['source']['tag'] ?? null) && 'flex' === ($capturedDesktopPseudoFormVariant['layout_patch']['display'] ?? null) && 'calc(32 * 1px)' === ($capturedDesktopPseudoFormVariant['layout_patch']['gap'] ?? null) && 'calc(32 * 1px)' === ($capturedMobilePseudoFormVariant['layout_patch']['gap'] ?? null) && '(min-width:769px)' === ($capturedDesktopPseudoFormVariant['condition']['query'] ?? null) && '(max-width:768px)' === ($capturedMobilePseudoFormVariant['condition']['query'] ?? null), 'layout graph retains pseudo-form roots and resolves paired desktop/mobile scoped row-spacing tokens.');
$hiddenFormDocument = new DOMDocument();
@$hiddenFormDocument->loadHTML('<form class="wide-only"><div class="fields"><input name="first"><input name="email"></div></form>');
$hiddenFormGraph = (new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder())->build($hiddenFormDocument->getElementsByTagName('form')->item(0), array(array('content' => '.fields{display:grid;grid-template-columns:1fr 1fr}@media (max-width:767px){.fields{column-gap:5px}}@media (min-width:1200px){.fields{column-gap:9px}}@media(max-width:767px){.wide-only{display:none!important}}', 'source_path' => 'hidden.css', 'source_hash' => hash('sha256', 'hidden.css'))));
$hiddenFormVariants = array_map(static fn (array $variant): string => $variant['node'] . ' ' . $variant['condition']['query'], $hiddenFormGraph['variants'] ?? array());
sort($hiddenFormVariants);
$assert(array('form (max-width:767px)', 'wrapper-0 (min-width:1200px)') === $hiddenFormVariants, 'a descendant layout variant under the condition that hides its form is unobservable and is not emitted, while variants under other conditions remain.');
$safeProvenanceArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="assets/form style.css">' . $layoutGraphHtml, 'assets/form style.css' => '.form{display:grid}')))->toArray();
$safeProvenanceDeclaration = current(array_filter($safeProvenanceArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$safeProvenanceGraph = $safeProvenanceDeclaration['payload']['entities'][0]['layout_graph'] ?? array();
$safeProvenanceNode = array_column($safeProvenanceGraph['nodes'] ?? array(), null, 'id')['form'] ?? array();
$assert('assets/form style.css' === ($safeProvenanceNode['provenance'][0]['source_path'] ?? null), 'artifact compilation accepts canonical stylesheet paths in emitted form layout provenance.');
$boundedInlineStylesArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'limits' => array('max_files' => 2), 'files' => array('index.html' => '<style>.form{display:grid;gap:var(--row-gap,24px)}</style><form method="post" action="#" class="form" style="--row-gap:32px"><input name="email"></form>', 'unrelated.txt' => 'accepted source file')))->toArray();
$boundedInlineStylesDeclaration = current(array_filter($boundedInlineStylesArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$boundedInlineStylesNode = array_column($boundedInlineStylesDeclaration['payload']['entities'][0]['layout_graph']['nodes'] ?? array(), null, 'id')['form'] ?? array();
$assert('grid' === ($boundedInlineStylesNode['layout']['display'] ?? null) && '32px' === ($boundedInlineStylesNode['layout']['gap'] ?? null), 'artifact compilation retains inline form stylesheet facts when generated stylesheet files are omitted at the bounded artifact file limit.');
$depthBoundaryHtml = '<form method="post" action="#">' . str_repeat('<div>', 16) . '<input name="edge">' . str_repeat('</div>', 16) . '<button type="submit">Send</button></form>';
$depthOverflowHtml = '<form method="post" action="#">' . str_repeat('<div>', 17) . '<input name="overflow">' . str_repeat('</div>', 17) . '<button type="submit">Send</button></form>';
$depthBoundaryGraph = (new HtmlTransformer())->transform($depthBoundaryHtml, array('static_css' => 'input{width:100%}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$depthOverflowGraph = (new HtmlTransformer())->transform($depthOverflowHtml, array('static_css' => 'input{width:100%}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(false === ($depthBoundaryGraph['truncated'] ?? null) && true === ($depthOverflowGraph['truncated'] ?? null) && in_array('node_or_depth_limit', $depthOverflowGraph['diagnostics'] ?? array(), true), 'layout traversal accepts topology depth 16 exactly and fails closed at depth 17.');
$selectorOverflowCss = str_repeat('.deep-form{display:grid}', 513);
$selectorOverflowGraph = (new HtmlTransformer())->transform($deepThreeColumnHtml, array('static_css' => $selectorOverflowCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$selectorOverflowArtifact = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css">' . $deepThreeColumnHtml, 'style.css' => $selectorOverflowCss)))->toArray();
$selectorOverflowDeclaration = current(array_filter($selectorOverflowArtifact['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(true === ($selectorOverflowGraph['truncated'] ?? null) && in_array('css_rule_or_selector_limit', $selectorOverflowGraph['diagnostics'] ?? array(), true) && !isset($selectorOverflowDeclaration['payload']['entities'][0]['layout_graph']), 'retained rule overflow remains explicit and incomplete graphs remain omitted from generic/forms/v1.');
$scanOverflowCss = ''; for ( $index = 0; $index < 16385; ++$index ) $scanOverflowCss .= '.unrelated-' . $index . '{display:grid}';
$scanOverflowGraph = (new HtmlTransformer())->transform($deepThreeColumnHtml, array('static_css' => $scanOverflowCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(false === ($scanOverflowGraph['truncated'] ?? null) && !in_array('css_selector_scan_limit', $scanOverflowGraph['diagnostics'] ?? array(), true) && !in_array('css_rule_or_selector_limit', $scanOverflowGraph['diagnostics'] ?? array(), true), 'unrelated selectors do not consume the relevant cascade work budget.');
$assert(is_int($cascadeVariant['precedence']['gap']['source_order'] ?? null) && is_int($cascadeVariant['precedence']['gap']['specificity'] ?? null) && is_bool($cascadeVariant['precedence']['gap']['important'] ?? null), 'conditional variants carry deterministic cascade precedence rather than implying independent winners.');
$crossConditionGraph = (new HtmlTransformer())->transform('<form method="post" action="#" id="active" class="form"><input name="x"><button type="submit">Send</button></form>', array('static_css' => '.form{display:grid!important}@media (max-width:50rem){.form{display:flex}}@media (min-width:40rem){.form#active{display:flex!important}}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$crossConditionVariants = $crossConditionGraph['variants'] ?? array();
$assert(1 === count($crossConditionVariants) && 'flex' === ($crossConditionVariants[0]['layout_patch']['display'] ?? null) && true === ($crossConditionVariants[0]['precedence']['display']['important'] ?? null), 'conditional graph patches exclude weaker declarations that cannot override unconditional winners while retaining effective important variants.');
$nestedConditions = str_repeat('@media (min-width:1px){', 9) . '.form{display:grid}' . str_repeat('}', 9); $nestedGraph = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => $nestedConditions))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(true === ($nestedGraph['truncated'] ?? null) && in_array('condition_depth_limit', $nestedGraph['diagnostics'] ?? array(), true), 'layout graph bounds nested conditional at-rule recursion before parsing deeper rules.');
$nestedLayoutResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="style.css">' . $layoutGraphHtml, 'style.css' => $nestedConditions)))->toArray();
$nestedLayoutDeclaration = current(array_filter($nestedLayoutResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$nestedLayoutFallback = current(array_filter($nestedLayoutResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$assert(in_array('entity_collection:forms', $runtimeDeclarationKeys($nestedLayoutResult), true) && in_array('dependency:form', $runtimeDeclarationKeys($nestedLayoutResult), true) && !isset($nestedLayoutDeclaration['payload']['entities'][0]['layout_graph']), 'forms with complete controls remain provider-materializable without an incomplete optional layout graph');
$assert(true === ($nestedLayoutFallback['layout_graph']['truncated'] ?? null) && in_array('condition_depth_limit', $nestedLayoutFallback['layout_graph']['diagnostics'] ?? array(), true), 'provider forms retain truncated layout graph evidence in their static fallback');
$ancestryGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div><div class="field"><input name="x"></div></div><button type="submit">Send</button></form>', array('static_css' => '.field{display:flex}'))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$ancestryIds = array_flip(array_column($ancestryGraph['nodes'] ?? array(), 'id')); foreach ($ancestryGraph['nodes'] ?? array() as $node) $assert(null === ($node['parent'] ?? null) || isset($ancestryIds[$node['parent']]), 'layout graph emits deterministic ancestry instead of dangling parents.');
$boundedCss = str_repeat('.form{display:grid}', 600); $boundedGraph = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => $boundedCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(true === ($boundedGraph['truncated'] ?? null) && in_array('css_rule_or_selector_limit', $boundedGraph['diagnostics'] ?? array(), true), 'layout graph bounds CSS parsing and rule matching work with explicit diagnostics.');
$largeValidCss = '/*' . str_repeat('x', 262145) . '*/.form{display:flex}.form{display:grid;grid-template-columns:1fr 1fr}';
$largeValidGraph = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => $largeValidCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$largeValidForm = array_column($largeValidGraph['nodes'] ?? array(), null, 'id')['form'] ?? array();
$assert(false === ($largeValidGraph['truncated'] ?? null) && 'grid' === ($largeValidForm['layout']['display'] ?? null) && '1fr 1fr' === ($largeValidForm['layout']['columns'] ?? null) && '.form' === ($largeValidForm['provenance'][0]['selector'] ?? null) && !in_array('css_bytes_truncated:inline-style', $largeValidGraph['diagnostics'] ?? array(), true), 'layout graph retains a late authored grid winner and its provenance after valid CSS exceeds the former 256 KiB budget.');
$oversizedCss = '/*' . str_repeat('x', 4194305) . '*/.form{display:grid}';
$oversizedGraph = (new HtmlTransformer())->transform($layoutGraphHtml, array('static_css' => $oversizedCss))->toArray()['fallbacks'][0]['layout_graph'] ?? array();
$assert(true === ($oversizedGraph['truncated'] ?? null) && in_array('css_bytes_truncated:inline-style', $oversizedGraph['diagnostics'] ?? array(), true) && !isset(array_column($oversizedGraph['nodes'] ?? array(), null, 'id')['form']['layout']['display']), 'layout graph remains bounded and fails closed when a stylesheet exceeds the shared 4 MiB source-analysis limit.');
$invalidLayoutGraph = $layoutGraph; $invalidLayoutGraph['nodes'][0]['id'] = 'wrapper-0'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($invalidLayoutGraph); $assert(false, 'layout graph validation rejects duplicate node identities'); } catch (\InvalidArgumentException) { $assert(true, 'layout graph validation rejects duplicate node identities'); }
$unsafeGraph = $layoutGraph; $unsafeGraph['nodes'][0]['provenance'][0]['source_path'] = '../../untrusted.css'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($unsafeGraph); $assert(false, 'layout graph validation rejects unsafe provenance traversal paths'); } catch (\InvalidArgumentException) { $assert(true, 'layout graph validation rejects unsafe provenance traversal paths'); }
$semanticGraph = $layoutGraph; $semanticGraph['nodes'][0]['layout']['unknown_layout'] = 'value'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($semanticGraph); $assert(false, 'layout graph validation rejects unknown semantic layout keys'); } catch (\InvalidArgumentException) { $assert(true, 'layout graph validation rejects unknown semantic layout keys'); }
$invalidSizingGraph = $sizingGraph; $invalidSizingGraph['nodes'][1]['sizing']['container'] = 'control-2'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($invalidSizingGraph); $assert(false, 'layout graph validation rejects sizing evidence that does not name a direct container parent'); } catch (\InvalidArgumentException) { $assert(true, 'layout graph validation rejects sizing evidence that does not name a direct container parent'); }
foreach (array(
    'unsafe source tag' => static function (array $g): array { $g['nodes'][0]['source']['tag'] = 'div onload'; return $g; },
    'unsafe source class' => static function (array $g): array { $g['nodes'][0]['source']['classes'] = array('a"x'); return $g; },
    'unsafe source id' => static function (array $g): array { $g['nodes'][0]['source']['id'] = 'a b'; return $g; },
    'unsafe source selector' => static function (array $g): array { $g['nodes'][0]['source']['selector'] = 'form{}'; return $g; },
    'unknown node key' => static function (array $g): array { $g['nodes'][0]['extra'] = 1; return $g; },
    'unknown envelope key' => static function (array $g): array { $g['extra'] = 1; return $g; },
    'child before parent' => static function (array $g): array { $g['nodes'] = array_reverse($g['nodes']); return $g; },
) as $label => $mutate) {
    try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($mutate($layoutGraph)); $assert(false, 'layout graph validation rejects ' . $label); } catch (\InvalidArgumentException $e) { $assert(true, 'layout graph validation rejects ' . $label); }
}
$elementPresentation = array('schema' => 'generic/form-element-presentation/v1', 'styles' => array('padding' => '12px'), 'provenance' => array(array('source_path' => 'site.css', 'source_sha256' => str_repeat('a', 64), 'selector' => '.wrap', 'condition' => null, 'properties' => array('padding'))), 'variants' => array(), 'truncated' => false, 'diagnostics' => array());
\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertElement($elementPresentation);
foreach (array(
    'unknown envelope key' => static function (array $p): array { $p['extra'] = 1; return $p; },
    'unknown provenance key' => static function (array $p): array { $p['provenance'][0]['extra'] = 1; return $p; },
    'keyed variants' => static function (array $p): array { $p['variants'] = array('a' => array()); return $p; },
) as $label => $mutate) {
    try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertElement($mutate($elementPresentation)); $assert(false, 'element presentation validation rejects ' . $label); } catch (\InvalidArgumentException $e) { $assert(true, 'element presentation validation rejects ' . $label); }
}
$topologyDocument = new \DOMDocument(); @$topologyDocument->loadHTML('<form><div class="row"><label for="a">A</label><input id="a"></div><fieldset><legend>Who</legend><p><label>B<input name="b"></label></p></fieldset><label for="c">C</label><input id="c"></form>');
$topologyForm = $topologyDocument->getElementsByTagName('form')->item(0);
$topologyBuilder = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder();
$controlTopology = $topologyBuilder->build($topologyForm);
$controlCount = count(array_filter($controlTopology['nodes'], static fn (array $node): bool => 'control' === $node['kind']));
\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder::assertValid($controlTopology, $controlCount);
\Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder::assertSiblingRelations($topologyBuilder->directLabelControlPairs($topologyForm), $controlCount);
foreach (array(
    'unknown key' => static function (array $t): array { $t['extra'] = 1; return $t; },
    'child before parent' => static function (array $t): array { $t['nodes'] = array_reverse($t['nodes']); return $t; },
    'unsafe wrapper class' => static function (array $t): array { foreach ($t['nodes'] as &$n) if ('wrapper' === $n['kind']) { $n['class'] = 'a"b'; break; } return $t; },
    'non-group wrapper tag' => static function (array $t): array { foreach ($t['nodes'] as &$n) if ('wrapper' === $n['kind']) { $n['tag'] = 'script'; break; } return $t; },
    'duplicate control' => static function (array $t): array { $c = array_keys(array_filter($t['nodes'], static fn (array $n): bool => 'control' === $n['kind'])); $t['nodes'][$c[1]]['control'] = $t['nodes'][$c[0]]['control']; return $t; },
) as $label => $mutate) {
    try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder::assertValid($mutate($controlTopology), $controlCount); $assert(false, 'control topology validation rejects ' . $label); } catch (\InvalidArgumentException $e) { $assert(true, 'control topology validation rejects ' . $label); }
}
try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormControlTopologyBuilder::assertSiblingRelations(array('schema' => 'generic/form-sibling-relations/v1', 'max_pairs' => 128, 'truncated' => false, 'pairs' => array(array('control' => 99))), $controlCount); $assert(false, 'sibling relations reject an unknown control'); } catch (\InvalidArgumentException $e) { $assert(true, 'sibling relations reject an unknown control'); }
$v1LayoutGraph = $layoutGraph; $v1LayoutGraph['schema'] = 'generic/computed-layout-graph/v1'; $v1LayoutGraph['limits']['depth'] = 8;
$v1LayoutKeys = array('display' => true, 'columns' => true, 'rows' => true, 'gap' => true, 'row_gap' => true, 'column_gap' => true, 'column' => true, 'row' => true, 'area' => true, 'direction' => true, 'wrap' => true, 'align_items' => true, 'align_content' => true, 'justify_content' => true, 'align_self' => true, 'justify_self' => true, 'order' => true, 'flex' => true, 'flex_grow' => true, 'flex_shrink' => true, 'flex_basis' => true);
$v1LayoutProperties = array('display', 'grid-template-columns', 'grid-template-rows', 'gap', 'row-gap', 'column-gap', 'grid-column', 'grid-row', 'grid-area', 'flex-direction', 'flex-wrap', 'align-items', 'align-content', 'justify-content', 'align-self', 'justify-self', 'order', 'flex', 'flex-grow', 'flex-shrink', 'flex-basis');
foreach ($v1LayoutGraph['nodes'] as &$v1Node) { unset($v1Node['sizing'], $v1Node['presentation'], $v1Node['in_flow_children'], $v1Node['source']['selector']); $v1Node['source']['classes'] = array_slice($v1Node['source']['classes'], 0, 8); $v1Node['layout'] = array_intersect_key($v1Node['layout'] ?? array(), $v1LayoutKeys); foreach ($v1Node['provenance'] as &$v1Fact) $v1Fact['properties'] = array_values(array_intersect($v1Fact['properties'] ?? array(), $v1LayoutProperties)); unset($v1Fact); $v1Node['provenance'] = array_values(array_filter($v1Node['provenance'], static fn(array $fact): bool => array() !== ($fact['properties'] ?? array()))); } unset($v1Node);
try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($v1LayoutGraph); $assert(true, 'layout graph validation accepts persisted v1 depth-8 graphs using the old property vocabulary'); } catch (\InvalidArgumentException) { $assert(false, 'layout graph validation accepts persisted v1 depth-8 graphs using the old property vocabulary'); }
$v1WidthGraph = $v1LayoutGraph; $v1WidthGraph['nodes'][0]['layout']['width'] = '100%'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($v1WidthGraph); $assert(false, 'v1 layout graph validation rejects v2 width facts'); } catch (\InvalidArgumentException) { $assert(true, 'v1 layout graph validation rejects v2 width facts'); }
$v1Depth16Graph = $v1LayoutGraph; $v1Depth16Graph['limits']['depth'] = 16; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($v1Depth16Graph); $assert(false, 'v1 layout graph validation rejects v2 depth limits'); } catch (\InvalidArgumentException) { $assert(true, 'v1 layout graph validation rejects v2 depth limits'); }
$v2Depth8Graph = $layoutGraph; $v2Depth8Graph['limits']['depth'] = 8; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormLayoutGraphBuilder::assertValid($v2Depth8Graph); $assert(false, 'v2 layout graph validation rejects v1 depth limits'); } catch (\InvalidArgumentException) { $assert(true, 'v2 layout graph validation rejects v1 depth limits'); }
$presentationHtml = '<main><form method="post" action="#"><label for="phone">Phone</label><input id="phone" name="phone"><label>Message <textarea name="message"></textarea></label><button type="submit">Send</button></form></main>';
$presentationCss = 'form{--control-radius:10px;--control-padding:3px 3px 3px 10px}input{height:40px;background:transparent;border:0;border-radius:var(--control-radius,0);padding:var(--control-padding);color:#123;appearance:none}label{font-size:14px;line-height:1.4;font-weight:400;margin-bottom:8px}@media (max-width:50rem){input{height:36px;padding:6px}}input:hover{color:red}';
$presentationFallback = (new HtmlTransformer())->transform($presentationHtml, array('static_css' => $presentationCss))->toArray()['fallbacks'][0] ?? array();
$presentationGraph = $presentationFallback['presentation_graph'] ?? array();
$presentationRows = array_column($presentationGraph['controls'] ?? array(), null, 'index');
$presentationVariant = $presentationGraph['variants'][0] ?? array();
$assert('generic/computed-form-presentation/v1' === ($presentationGraph['schema'] ?? null) && !isset($presentationGraph['visual_parts']) && '40px' === ($presentationRows[0]['control']['styles']['height'] ?? null) && 'transparent' === ($presentationRows[0]['control']['styles']['background'] ?? null) && '14px' === ($presentationRows[0]['label']['styles']['font_size'] ?? null) && '8px' === ($presentationRows[0]['label']['styles']['margin_bottom'] ?? null) && 'input' === ($presentationRows[0]['control']['provenance'][0]['selector'] ?? null), 'form presentation graphs without visual parts retain the persisted v1 envelope and source control facts');
$assert('10px' === ($presentationRows[0]['control']['styles']['border_radius'] ?? null) && '3px 3px 3px 10px' === ($presentationRows[0]['control']['styles']['padding'] ?? null) && !str_contains(json_encode($presentationGraph), 'var('), 'form presentation graph resolves source-scoped custom properties before provider projection');
$scopedPresentationCss = '#field{--control-radius:12px;--control-padding:4px 5px 6px 7px}input{border-radius:var(--control-radius,0);padding:var(--control-padding)}';
$scopedPresentationGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div id="field"><input name="phone"></div></form>', array('static_css' => $scopedPresentationCss))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$scopedPresentationStyles = $scopedPresentationGraph['controls'][0]['control']['styles'] ?? array();
$assert('12px' === ($scopedPresentationStyles['border_radius'] ?? null) && '4px 5px 6px 7px' === ($scopedPresentationStyles['padding'] ?? null), 'form presentation resolves custom properties from the unfiltered ancestor cascade');
$assert(0 === ($presentationVariant['index'] ?? -1) && 'control' === ($presentationVariant['role'] ?? null) && '36px' === ($presentationVariant['style_patch']['height'] ?? null) && 'media' === ($presentationVariant['condition']['kind'] ?? null) && in_array('unsupported_selector:input:hover', $presentationGraph['diagnostics'] ?? array(), true), 'form presentation graph emits bounded conditional role variants and excludes dynamic pseudo-state declarations');
$responsiveTokenCss = '#field{--textarea-height:86px;--textarea-padding:10px}@media (max-width:50rem){#field{--textarea-height:85px;--textarea-padding:8px}.field textarea{height:var(--textarea-height);padding-inline-start:var(--textarea-padding)}}@media (min-width:51rem){#field{--textarea-height:86px;--textarea-padding:10px}.field textarea{height:var(--textarea-height);padding-inline-start:var(--textarea-padding)}}';
$responsiveTokenGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div id="field" class="field"><textarea name="message"></textarea></div></form>', array('static_css' => $responsiveTokenCss))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$responsiveTokenVariants = array(); foreach ( $responsiveTokenGraph['variants'] ?? array() as $variant ) $responsiveTokenVariants[$variant['condition']['query'] ?? ''] = $variant;
$assert('85px' === ($responsiveTokenVariants['(max-width:50rem)']['style_patch']['height'] ?? null) && '8px' === ($responsiveTokenVariants['(max-width:50rem)']['style_patch']['padding_inline_start'] ?? null) && '86px' === ($responsiveTokenVariants['(min-width:51rem)']['style_patch']['height'] ?? null) && '10px' === ($responsiveTokenVariants['(min-width:51rem)']['style_patch']['padding_inline_start'] ?? null) && !str_contains(json_encode($responsiveTokenGraph), 'var('), 'form presentation resolves ancestor custom properties within each responsive condition before provider projection');
$caseSensitiveTokenGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div id="field"><textarea name="message"></textarea></div></form>', array('static_css' => '#field{--inputHeight:86px}textarea{height:var(--inputHeight)}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert('86px' === ($caseSensitiveTokenGraph['controls'][0]['control']['styles']['height'] ?? null), 'form presentation preserves case-sensitive custom property names while resolving source controls');
$mediaScopedTokenGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div id="field"><input name="first"></div></form>', array('static_css' => '@media (min-width:981px){#field{--inputHeight:37px;--textPadding:3px}}input{min-height:var(--inputHeight);padding:var(--textPadding)}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$mediaScopedTokenStyles = $mediaScopedTokenGraph['controls'][0]['control']['styles'] ?? array();
$assert('37px' === ($mediaScopedTokenStyles['min_height'] ?? null) && '3px' === ($mediaScopedTokenStyles['padding'] ?? null), 'form presentation resolves desktop min-width custom properties onto unconditioned control facts');
$requiredMarkerCss = '.contact-label{--marker-size:14px;font-size:14px;line-height:19.6px}.contact-label .marker{font-size:var(--marker-size);line-height:19.6px}@media (max-width:50rem){.contact-label .marker{font-size:12px;margin-left:2px}}';
$requiredMarkerGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><label class="contact-label" for="email">Email <span class="marker" aria-hidden="true">*</span></label><input id="email" name="email" required></form>', array('static_css' => $requiredMarkerCss))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$requiredMarkerRow = $requiredMarkerGraph['controls'][0]['required_marker'] ?? array();
$requiredMarkerVariant = current(array_filter($requiredMarkerGraph['variants'] ?? array(), static fn(array $variant): bool => 'required_marker' === ($variant['role'] ?? null)));
$assert('generic/computed-form-presentation/v2' === ($requiredMarkerGraph['schema'] ?? null) && '14px' === ($requiredMarkerRow['styles']['font_size'] ?? null) && '19.6px' === ($requiredMarkerRow['styles']['line_height'] ?? null) && '.contact-label .marker' === ($requiredMarkerRow['provenance'][0]['selector'] ?? null) && '12px' === ($requiredMarkerVariant['style_patch']['font_size'] ?? null) && '2px' === ($requiredMarkerVariant['style_patch']['margin_left'] ?? null), 'form presentation reuses the explicit required-marker identity, its ancestor custom property scope, and conditional source CSS facts');
$inheritedRequiredMarkerGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><label class="contact-label" for="name">Name <span aria-hidden="true">*</span></label><input id="name" name="name" required></form>', array('static_css' => '.contact-label{font-size:14px;line-height:19.6px}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert('generic/computed-form-presentation/v2' === ($inheritedRequiredMarkerGraph['schema'] ?? null) && array() === ($inheritedRequiredMarkerGraph['controls'][0]['required_marker']['styles'] ?? null) && array() === ($inheritedRequiredMarkerGraph['controls'][0]['required_marker']['provenance'] ?? null), 'form presentation safely retains an explicit inherited required marker without inventing CSS provenance');
$containerPresentationGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><label for="email">Email</label><div class="field"><input id="email" name="email"></div><div class="shared"><input name="first"><input name="last"></div><div class="plain"><input name="plain"></div></form>', array('static_css' => 'input{border:0}.field{border:1px solid rgba(30,75,110,.6);background:rgb(247,249,251);border-radius:0}.shared{border:2px solid #111}.plain{display:block}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$containerRows = array_column($containerPresentationGraph['control_containers'] ?? array(), null, 'index');
$assert('generic/computed-form-presentation/v3' === ($containerPresentationGraph['schema'] ?? null) && array(array('inline', array(1, 2))) === array_map(static fn (array $row): array => array($row['flow'] ?? null, array_column($row['members'], 'index')), $containerPresentationGraph['control_rows'] ?? array()) && '1px solid rgba(30,75,110,.6)' === ($containerRows[0]['styles']['border'] ?? null) && 'rgb(247,249,251)' === ($containerRows[0]['styles']['background'] ?? null) && '0' === ($containerRows[0]['styles']['border_radius'] ?? null) && '.field' === ($containerRows[0]['provenance'][0]['selector'] ?? null) && !isset($containerRows[1]) && !isset($containerRows[2]) && !isset($containerRows[3]), 'form presentation retains only an exclusively owned painted control container, preserving its source CSS provenance without assigning shared or borderless wrappers');
$nestedContainerGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div class="outer"><div class="inner"><input name="email"></div></div></form>', array('static_css' => '.outer{border:1px solid #111}.inner{background:#fff}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert(array() === ($nestedContainerGraph['control_containers'] ?? array()) && in_array('control_container_multiple_painted_wrappers', $nestedContainerGraph['diagnostics'] ?? array(), true), 'form presentation reports nested painted control containers rather than collapsing multiple source chrome layers onto one provider target');
$conditionalContainerGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><div><div class="field"><input name="email"></div></div></form>', array('static_css' => 'div{border:0;background:0 0}@media (max-width:48rem){.field{border:1px solid #123;background:#fff}}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$conditionalContainer = $conditionalContainerGraph['control_containers'][0] ?? array(); $conditionalContainerVariant = current(array_filter($conditionalContainerGraph['variants'] ?? array(), static fn(array $variant): bool => 'control_container' === ($variant['role'] ?? null)));
$assert(array() === ($conditionalContainer['styles'] ?? null) && str_ends_with((string) ($conditionalContainer['source_selector'] ?? ''), 'div:nth-of-type(1)') && '1px solid #123' === ($conditionalContainerVariant['style_patch']['border'] ?? null) && '#fff' === ($conditionalContainerVariant['style_patch']['background'] ?? null) && 'media' === ($conditionalContainerVariant['condition']['kind'] ?? null), 'form presentation preserves an exclusively owned condition-only painted container without treating neutral base resets as paint');
$invalidConditionalContainerGraph = $conditionalContainerGraph; $invalidConditionalContainerGraph['variants'] = array(); try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertValid($invalidConditionalContainerGraph); $assert(false, 'form presentation validation rejects an empty-base control container without same-index variants'); } catch (\InvalidArgumentException) { $assert(true, 'form presentation validation rejects an empty-base control container without same-index variants'); }
$visualPresentationHtml = '<form method="post" action="#"><button type="button" aria-label="Country"><span class="visual-group"><svg class="globe" width="24" height="24" viewBox="0 0 24 24" onclick="unsafe()"><path d="M3 3h18v18H3z"/></svg><svg class="chevron" width="20" height="20" viewBox="0 0 20 20"><path d="M4 7l6 6 6-6"/></svg></span></button><input type="tel" name="phone"></form>';
$visualPresentationCss = '.visual-group{display:flex;flex-direction:row;align-items:center;justify-content:space-between;gap:8px;position:relative}.globe{width:24px;height:24px;flex:none}.chevron{width:16px;height:16px;position:absolute;right:8px}@media (max-width:50rem){.visual-group{gap:4px}.chevron{width:12px;right:4px}}';
$visualPresentationGraph = (new HtmlTransformer())->transform($visualPresentationHtml, array('static_css' => $visualPresentationCss))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$visualParts = $visualPresentationGraph['visual_parts'] ?? array();
$visualGroups = $visualPresentationGraph['visual_groups'] ?? array();
$visualVariants = array(); foreach ($visualPresentationGraph['variants'] ?? array() as $variant) if ('visual_part' === ($variant['role'] ?? null)) $visualVariants[$variant['part_id'] ?? ''] = $variant;
$visualGroupVariant = current(array_filter($visualPresentationGraph['variants'] ?? array(), static fn(array $variant): bool => 'visual_group' === ($variant['role'] ?? null)));
$assert(2 === count($visualParts) && 'control-0-svg-0' === ($visualParts[0]['id'] ?? null) && 'inline_svg' === ($visualParts[0]['kind'] ?? null) && 24 === ($visualParts[0]['intrinsic_size']['width'] ?? null) && '24px' === ($visualParts[0]['source_css']['styles']['width'] ?? null) && '24px' === ($visualParts[0]['source_css']['styles']['height'] ?? null) && '.globe' === ($visualParts[0]['source_css']['provenance'][0]['selector'] ?? null) && !str_contains((string) ($visualParts[0]['markup'] ?? ''), 'onclick') && 'control-0-svg-1' === ($visualParts[1]['id'] ?? null) && 20 === ($visualParts[1]['intrinsic_size']['width'] ?? null) && '16px' === ($visualParts[1]['source_css']['styles']['width'] ?? null) && 'absolute' === ($visualParts[1]['source_css']['styles']['position'] ?? null) && '8px' === ($visualParts[1]['source_css']['styles']['right'] ?? null) && '12px' === ($visualVariants['control-0-svg-1']['style_patch']['width'] ?? null) && 'media' === ($visualVariants['control-0-svg-1']['condition']['kind'] ?? null), 'form presentation identifies visual SVG descendants by control order and source selector, retaining intrinsic geometry, actual CSS layout facts, conditional variants, provenance, and sanitized markup without semantic role guesses');
$assert(1 === count($visualGroups) && str_ends_with((string) ($visualGroups[0]['source_selector'] ?? ''), 'span:nth-of-type(1)') && array('control-0-svg-0', 'control-0-svg-1') === ($visualGroups[0]['part_ids'] ?? null) && 'flex' === ($visualGroups[0]['source_css']['styles']['display'] ?? null) && 'row' === ($visualGroups[0]['source_css']['styles']['flex_direction'] ?? null) && 'center' === ($visualGroups[0]['source_css']['styles']['align_items'] ?? null) && 'space-between' === ($visualGroups[0]['source_css']['styles']['justify_content'] ?? null) && '8px' === ($visualGroups[0]['source_css']['styles']['gap'] ?? null) && '4px' === ($visualGroupVariant['style_patch']['gap'] ?? null), 'form presentation retains the SVG LCA source identity and only authored visual-group flex facts plus its conditional gap without control-index ownership');
$conditionalVisualGraph = (new HtmlTransformer())->transform('<style>@media (max-width:768px){.indicator svg{width:max(var(--size,16px),16px)}}</style><form method="post" action="#"><button type="button"><span class="indicator"><svg viewBox="0 0 20 20"><path d="M0 0h1v1z"/></svg></span></button><input name="phone"></form>')->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert('unknown' === ($conditionalVisualGraph['visual_parts'][0]['source_css']['state'] ?? null) && 'visual_part' === ($conditionalVisualGraph['variants'][0]['role'] ?? null) && 'max(16px,16px)' === ($conditionalVisualGraph['variants'][0]['style_patch']['width'] ?? null), 'conditional-only visual sizing remains in its responsive variant even when base CSS is unknown');
$unknownVisualGraph = (new HtmlTransformer())->transform('<form method="post" action="#"><button type="button"><svg viewBox="0 0 1 1"><path d="M0 0h1v1z"/></svg></button><input type="tel" name="phone"></form>')->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert('unknown' === ($unknownVisualGraph['visual_parts'][0]['source_css']['state'] ?? null), 'form presentation explicitly represents unknown source CSS instead of inventing visual semantics');
$hiddenSpinnerHtml = '<form method="post" action="#"><input type="email" name="email"><button type="submit"><svg class="icon" viewBox="0 0 1 1"><path d="M0 0h1v1z"/></svg>Join<span class="spinner"><svg viewBox="0 0 24 24"><path d="M12 1a11 11 0 1 0 0 22z"/></svg></span></button></form>';
$hiddenSpinnerGraph = (new HtmlTransformer())->transform($hiddenSpinnerHtml, array('static_css' => '.spinner{display:none}.is-loading .spinner{display:inline-block}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$responsiveSpinnerGraph = (new HtmlTransformer())->transform($hiddenSpinnerHtml, array('static_css' => '.spinner{display:none}@media (max-width:600px){.spinner{display:inline-block}}'))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert(array('control-1-svg-0') === array_column($hiddenSpinnerGraph['visual_parts'] ?? array(), 'id') && str_ends_with((string) ($hiddenSpinnerGraph['visual_parts'][0]['source_selector'] ?? ''), 'button:nth-of-type(1) > svg:nth-of-type(1)') && 2 === count($responsiveSpinnerGraph['visual_parts'] ?? array()), 'form presentation leaves out an icon the source hides inside its control under every condition (a submit loading spinner) and keeps one a responsive rule shows', json_encode(array($hiddenSpinnerGraph['visual_parts'] ?? null, count($responsiveSpinnerGraph['visual_parts'] ?? array()))));
$invalidPresentation = $presentationGraph; $invalidPresentation['controls'][0]['control']['styles']['untrusted'] = 'value'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertValid($invalidPresentation); $assert(false, 'presentation graph validation rejects unknown style properties'); } catch (\InvalidArgumentException) { $assert(true, 'presentation graph validation rejects unknown style properties'); }
$unsafePresentation = $presentationGraph; $unsafePresentation['controls'][0]['control']['provenance'][0]['source_path'] = '../untrusted.css'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertValid($unsafePresentation); $assert(false, 'presentation graph validation rejects unsafe provenance paths'); } catch (\InvalidArgumentException) { $assert(true, 'presentation graph validation rejects unsafe provenance paths'); }
$unsafeVisualPresentation = $visualPresentationGraph; $unsafeVisualPresentation['visual_parts'][0]['markup'] = '<svg><animate attributeName="href" to="javascript:alert(1)"/></svg>'; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertValid($unsafeVisualPresentation); $assert(false, 'presentation graph validation rejects unsafe visual payloads'); } catch (\InvalidArgumentException) { $assert(true, 'presentation graph validation rejects unsafe visual payloads'); }
$misownedVisualVariant = $visualPresentationGraph; $misownedVisualVariant['variants'][0]['index'] = 1; try { \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Style\FormPresentationGraphBuilder::assertValid($misownedVisualVariant); $assert(false, 'presentation graph validation rejects visual variants owned by another control'); } catch (\InvalidArgumentException) { $assert(true, 'presentation graph validation rejects visual variants owned by another control'); }
$provenanceLimitedProperties = array('appearance', 'background', 'background-color', 'border', 'border-color', 'border-style', 'border-width', 'border-radius', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'box-sizing', 'color', 'display', 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight', 'height', 'letter-spacing', 'line-height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'max-width');
$provenanceLimitedCss = implode('', array_map(static fn (string $property, int $index): string => 'input.rule-' . $index . '{' . $property . ':initial}', $provenanceLimitedProperties, array_keys($provenanceLimitedProperties)));
$provenanceLimitedHtml = '<main><form method="post" action="#"><input class="' . implode(' ', array_map(static fn (int $index): string => 'rule-' . $index, range(0, 32))) . '"></form></main>';
$provenanceLimitedGraph = (new HtmlTransformer())->transform($provenanceLimitedHtml, array('static_css' => $provenanceLimitedCss))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert(true === ($provenanceLimitedGraph['truncated'] ?? null) && in_array('provenance_limit', $provenanceLimitedGraph['diagnostics'] ?? array(), true), 'form presentation graph truncates excessive provenance instead of failing source conversion');
$presentationArtifactHtml = '<link rel="stylesheet" href="style.css">' . $presentationHtml;
$presentationResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $presentationArtifactHtml, 'style.css' => $presentationCss)))->toArray();
$presentationDeclaration = current(array_filter($presentationResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$compiledPresentationFallback = current(array_filter($presentationResult['fallbacks'] ?? array(), static fn(array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? null)));
$assert(\Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations::hash($compiledPresentationFallback['presentation_graph'] ?? null) === \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\RuntimeDeclarations::hash($presentationDeclaration['payload']['entities'][0]['presentation_graph'] ?? null), 'artifact compilation projects complete form presentation graphs unchanged into runtime entities');
$truncatedPresentationCss = str_repeat('input{height:40px}', 600);
$truncatedPresentationResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $presentationArtifactHtml, 'style.css' => $truncatedPresentationCss)))->toArray();
$truncatedPresentationDeclaration = current(array_filter($truncatedPresentationResult['source_reports']['wordpress_site_plan']['runtime_declarations'] ?? array(), static fn(array $declaration): bool => 'forms' === ($declaration['type'] ?? null)));
$assert(in_array('entity_collection:forms', $runtimeDeclarationKeys($truncatedPresentationResult), true) && !isset($truncatedPresentationDeclaration['payload']['entities'][0]['presentation_graph']) && in_array('rules_per_role_limit', $truncatedPresentationDeclaration['payload']['entities'][0]['source_contract_losses'] ?? array(), true), 'truncated optional presentation graphs are omitted without making complete forms unmappable, and the omission is named as a source contract loss', json_encode($truncatedPresentationDeclaration['payload']['entities'][0]['source_contract_losses'] ?? null));
$longFormCss = ''; foreach (range(1, 8) as $breakpoint) $longFormCss .= '@media (min-width:' . (100 * $breakpoint) . 'px){input{height:' . (30 + $breakpoint) . 'px}}';
$longFormGraph = (new HtmlTransformer())->transform('<main><form method="post" action="#">' . implode('', array_map(static fn (int $field): string => '<label for="f' . $field . '">Field ' . $field . '</label><input id="f' . $field . '" name="f' . $field . '">', range(1, 40))) . '</form></main>', array('static_css' => $longFormCss))->toArray()['fallbacks'][0]['presentation_graph'] ?? array();
$assert(false === ($longFormGraph['truncated'] ?? null) && 320 === count($longFormGraph['variants'] ?? array()), 'a long responsive form keeps every per-control presentation variant', json_encode(array($longFormGraph['truncated'] ?? null, count($longFormGraph['variants'] ?? array()), $longFormGraph['diagnostics'] ?? null)));

$newsletterFallback = ( new HtmlTransformer() )->transform(
    '<main><section><h2>Newsletter</h2><form class="newsletter-form" action="#" method="post" novalidate><input type="email" name="email" placeholder="your@email.com" autocomplete="email" required aria-label="Email address"><button type="submit">Subscribe</button></form></section></main>'
)->toArray();
$newsletterFallbackDiagnostic = $newsletterFallback['fallbacks'][0] ?? array();
$assert('html_form_fallback' === ($newsletterFallbackDiagnostic['diagnostic_code'] ?? ''), 'static newsletter form stays classified as a provider-materializable form target');
$assert('interactive_form' === ($newsletterFallbackDiagnostic['pattern_family'] ?? ''), 'static newsletter form uses the interactive_form family');
$assert('form' === ($newsletterFallbackDiagnostic['suggested_primitive'] ?? ''), 'static newsletter form suggests a form primitive, not a fake native layout');
$assert('form_provider' === ($newsletterFallbackDiagnostic['materialization_target']['provider_role'] ?? ''), 'static newsletter form declares the form provider materialization role');
$assert(0 === substr_count((string) ($newsletterFallback['serialized_blocks'] ?? ''), '<!-- wp:html'), 'readable newsletter form output avoids core/html while keeping fallback metadata explicit');

$visibleFormCopy = ( new HtmlTransformer() )->transform(
    '<main><form class="react-form-contents"><label for="fname">First Name<span class="description required">(required)</span></label><input id="fname" name="fname" type="text" required aria-required="true"><label for="lname">Last Name<span class="description required">(required)</span></label><input id="lname" name="lname" type="text" required aria-required="true"><fieldset class="form-item fields phone"><legend id="phone-legend"><span>Phone</span></legend><label for="phone"></label><input id="phone" type="text" autocomplete="tel-national" inputmode="numeric" aria-labelledby="phone-legend"></fieldset><label for="message">Message<span class="description required">(required)</span></label><textarea id="message"></textarea><div aria-hidden="true"><input autocomplete="new-password" tabindex="-1" name="message-yui_hidden" type="text"></div><button type="submit"><span class="form-submit-button-label">Submit</span><span class="form-submit-button-state" aria-label="Submit"><span aria-hidden="true">Submit</span></span></button></form></main>'
)->toArray();
$visibleFormControls = $visibleFormCopy['fallbacks'][0]['controls'] ?? array();
$visibleFormNames = array_values(array_filter(array_map(static fn (array $control): string => (string) ($control['name'] ?? ''), $visibleFormControls)));
$visibleFormLabels = array_values(array_filter(array_map(static fn (array $control): string => (string) ($control['label'] ?? ''), $visibleFormControls)));
$visibleFormSubmit = array_values(array_filter($visibleFormControls, static fn (array $control): bool => 'submit' === ($control['type'] ?? '')));
$visibleFormPhone = array_values(array_filter($visibleFormControls, static fn (array $control): bool => 'tel' === ($control['type'] ?? '')));
$visibleFormMessage = array_values(array_filter($visibleFormControls, static fn (array $control): bool => 'textarea' === ($control['tag'] ?? '')));
$assert(! in_array('message-yui_hidden', $visibleFormNames, true), 'aria-hidden honeypot inputs are omitted from authored form controls');
$assert(array( 'First Name', 'Last Name', 'Phone', 'Message' ) === $visibleFormLabels, 'required markers stay off authored field labels');
$assert('Submit' === ($visibleFormSubmit[0]['text'] ?? ''), 'submit buttons keep the visible label instead of concatenating hidden state text');
$assert(1 === count($visibleFormPhone) && 'Phone' === ($visibleFormPhone[0]['label'] ?? ''), 'tel autocomplete fields keep legend labels and telephone type');
$assert(true === ($visibleFormMessage[0]['required'] ?? false) && 'Message' === ($visibleFormMessage[0]['label'] ?? ''), 'visual required captions on textareas become required without staying in the label');
$assert(! array_key_exists('required_indicator', $visibleFormMessage[0] ?? array()), 'visible required captions keep the provider required marker enabled');
$assert('2' === ($visibleFormMessage[0]['rows'] ?? ''), 'textareas without an authored rows report the HTML default intrinsic height');

$captionedGroupForm = ( new HtmlTransformer() )->transform(
    '<main><form class="wixui-form"><div class="wixui-radio-button-group"><fieldset role="radiogroup" aria-required="true"><legend><div data-testid="groupLabel">Meine Frage dreht sich um&hellip;</div></legend><div data-testid="radioGroup"><label><input type="radio" required name="topic" value="kinder"><span>Kinder</span></label><label><input type="radio" name="topic" value="erwachsene"><span>Erwachsene</span></label></div></fieldset></div><label>Name<input type="text" name="name"></label><button type="submit">Senden</button></form></main>'
)->toArray();
$captionedGroupNodes = $captionedGroupForm['fallbacks'][0]['control_topology']['nodes'] ?? array();
$captionedGroupFieldsets = array_values(array_filter($captionedGroupNodes, static fn (array $node): bool => 'fieldset' === ($node['tag'] ?? '')));
$assert(1 === count($captionedGroupFieldsets) && 'labelled_group' === ($captionedGroupFieldsets[0]['fieldset_semantics'] ?? ''), 'captioned radio fieldsets reach the fallback topology as a labelled group');
$assert('Meine Frage dreht sich um…' === ($captionedGroupFieldsets[0]['legend'] ?? ''), 'a labelled group carries the caption a consumer needs to name the group');

$authoredRowsForm = ( new HtmlTransformer() )->transform(
    '<main><form class="notes"><label for="notes">Notes</label><textarea id="notes" rows="6"></textarea><button type="submit">Send</button></form></main>'
)->toArray();
$authoredRowsControl = array_values(array_filter($authoredRowsForm['fallbacks'][0]['controls'] ?? array(), static fn (array $control): bool => 'textarea' === ($control['tag'] ?? '')))[0] ?? array();
$assert('6' === ($authoredRowsControl['rows'] ?? ''), 'authored textarea rows are reported unchanged');

$honeypotGraphCss = '.contact{display:flex;flex-direction:column}.hp-trap-wrap{height:1px;width:1px}.hp-real{width:100%}.hp-send{width:auto}';
$honeypotGraphForm = ( new HtmlTransformer() )->transform(
    '<main><form class="contact"><label for="hp-email">Email</label><input id="hp-email" class="hp-real" name="email" type="email"><div class="hp-trap-wrap" aria-hidden="true"><input autocomplete="new-password" tabindex="-1" name="hp-trap" type="text"></div><button class="hp-send" type="submit">Send</button></form></main>',
    array( 'static_css' => $honeypotGraphCss )
)->toArray();
$honeypotGraphFallback = $honeypotGraphForm['fallbacks'][0] ?? array();
$honeypotGraphNodes = $honeypotGraphFallback['layout_graph']['nodes'] ?? array();
$honeypotGraphControls = array_values(array_filter($honeypotGraphNodes, static fn (array $node): bool => 'control' === ($node['kind'] ?? '')));
$honeypotGraphIds = array_map(static fn (array $node): string => (string) ($node['id'] ?? ''), $honeypotGraphControls);
$honeypotReportedCount = count($honeypotGraphFallback['controls'] ?? array());
$honeypotGraphGeometry = array_values(array_filter($honeypotGraphNodes, static fn (array $node): bool => '1px' === ($node['layout']['width'] ?? null)));
$assert(count($honeypotGraphControls) === $honeypotReportedCount, 'layout graph enumerates exactly the reported authored controls');
$assert(array( 'control-0', 'control-1' ) === $honeypotGraphIds, 'layout graph control ids stay aligned with reported control order');
$assert(array() === $honeypotGraphGeometry, 'wrappers that exist only to hide a non-authored control contribute no layout');
$honeypotPresentationIndexes = array_column($honeypotGraphFallback['presentation_graph']['controls'] ?? array(), 'index');
$assert(array( 0, 1 ) === $honeypotPresentationIndexes, 'presentation graph control indexes stay aligned with reported control order');

$placeholderEmail = ( new HtmlTransformer() )->transform(
    '<main><form class="newsletter-form"><label class="title" for="email"></label><input id="email" class="field-element" type="text" name="email" x-autocompletetype="email" placeholder="Email Address"><button type="submit">Claim My Reward</button></form></main>'
)->toArray();
$placeholderEmailControl = array_values(array_filter($placeholderEmail['fallbacks'][0]['controls'] ?? array(), static fn (array $control): bool => 'email' === ($control['name'] ?? '')))[0] ?? array();
$assert('email' === ($placeholderEmailControl['type'] ?? ''), 'email-named text inputs with email autocomplete become email controls');
$assert(! isset($placeholderEmailControl['label']) || '' === ($placeholderEmailControl['label'] ?? 'x'), 'empty source labels stay empty instead of copying the placeholder');

$nestedPseudoForm = ( new HtmlTransformer() )->transform(
    '<article><nav aria-label="Blog"><a href="/posts">Posts</a></nav><div class="content-wrapper"><h1>Article title</h1><p>Article copy stays editable.</p><div class="contact-panel" action="/contact"><label for="contact-email">Email</label><input id="contact-email" name="email" type="email"><button>Send message</button><p role="status">Thanks, we will reply shortly.</p></div><p>Related reading.</p></div></article>'
)->toArray();
$nestedPseudoFallback = $nestedPseudoForm['fallbacks'][0] ?? array();
$nestedPseudoBoundary = $nestedPseudoFallback['form_boundary'] ?? array();
$assert(1 === count($nestedPseudoForm['fallbacks'] ?? array()) && 'contact-panel' === ($nestedPseudoFallback['form']['class'] ?? ''), 'nested pseudo-form selects the local control region instead of its article wrapper');
$assert('/contact' === ($nestedPseudoFallback['form']['action'] ?? '') && 'Email' === ($nestedPseudoFallback['controls'][0]['label'] ?? '') && 'Send message' === ($nestedPseudoFallback['controls'][1]['text'] ?? '') && 'Thanks, we will reply shortly.' === ($nestedPseudoFallback['success_panel']['text'] ?? ''), 'nested pseudo-form preserves action, associated label, submit text, and success-state metadata');
$assert('generic/form-boundary/v1' === ($nestedPseudoBoundary['schema'] ?? '') && array( 'local_controls', 'associated_label', 'submit_semantics' ) === ($nestedPseudoBoundary['selection_basis'] ?? array()) && in_array('contains_unrelated_landmark', array_column($nestedPseudoBoundary['rejected_ancestors'] ?? array(), 'reason'), true), 'pseudo-form diagnostics explain the local boundary and rejected editorial ancestors');
$assert(str_contains((string) ($nestedPseudoForm['serialized_blocks'] ?? ''), 'Article title') && str_contains((string) ($nestedPseudoForm['serialized_blocks'] ?? ''), 'Related reading.') && ! str_contains((string) ($nestedPseudoFallback['html'] ?? ''), 'Article title'), 'surrounding article content remains native blocks and outside pseudo-form fallback metadata');
$actionPseudoForm = ( new HtmlTransformer() )->transform('<div action="/request-quote"><label for="quote-email">Email</label><input id="quote-email" name="email" type="email"><button>Continue</button></div>')->toArray();
$assert('/request-quote' === ($actionPseudoForm['fallbacks'][0]['form']['action'] ?? '') && 'Continue' === ($actionPseudoForm['fallbacks'][0]['controls'][1]['text'] ?? ''), 'explicit local action semantics retain a coherent pseudo-form with a neutral submit label');

$broadPseudoForm = ( new HtmlTransformer() )->transform(
    '<div id="content-wrapper"><nav aria-label="Blog"><a href="/posts">Posts</a></nav><article><h1>Post title</h1><div class="search"><input class="search-input" type="text" placeholder="Search"></div><button aria-label="Share via Facebook">Share</button><p>Long article copy.</p></article></div>'
)->toArray();
$assert(array() === array_values(array_filter($broadPseudoForm['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? ''))), 'search fields and unrelated buttons never promote a content wrapper to a pseudo-form');

$quantityCartControls = ( new HtmlTransformer() )->transform(
    '<main><div class="product-purchase-controls-wrapper"><div aria-label="Quantity"><button type="button" aria-label="Decrease quantity by 1">-</button><input name="quantity-input" type="number" value="1" min="1"><button type="button" aria-label="Increase quantity by 1">+</button></div><button class="sqs-add-to-cart-button">Get My Bagels</button></div></main>'
)->toArray();
$assert(array() === array_values(array_filter($quantityCartControls['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_form_fallback' === ($fallback['diagnostic_code'] ?? ''))), 'product quantity steppers with a typeless cart button are not contact-form fallbacks');
$assert(str_contains((string) ($broadPseudoForm['serialized_blocks'] ?? ''), 'Post title') && str_contains((string) ($broadPseudoForm['serialized_blocks'] ?? ''), 'Long article copy.'), 'rejected broad pseudo-form candidates remain ordinary native content');

$commerceControls = ( new HtmlTransformer() )->transform(
    '<main><ul class="products"><li><article class="product-card"><h3>Tour Tee</h3><p>Heavy cotton shirt.</p><div class="price">$30</div><div aria-label="Quantity"><button data-dir="down" aria-label="Decrease quantity">-</button><span aria-live="polite">1</span><button data-dir="up" aria-label="Increase quantity">+</button></div><button class="add-to-cart">Add to cart</button></article></li><li><article class="product-card"><h3>Signed CD</h3><p>Hand-signed disc.</p><div class="price">$15</div><div aria-label="Quantity"><button data-dir="down" aria-label="Decrease quantity">-</button><span aria-live="polite">1</span><button data-dir="up" aria-label="Increase quantity">+</button></div><button class="add-to-cart">Add to cart</button></article></li></ul></main>'
)->toArray();
$commerceDiagnostics = array();
foreach ( $commerceControls['fallbacks'] ?? array() as $fallback ) {
    $commerceDiagnostics[(string) ($fallback['diagnostic_code'] ?? '')] = $fallback;
}
$assert(isset($commerceDiagnostics['html_product_grid_fallback']), 'commerce cards still expose product-grid materialization metadata');
$assert(isset($commerceDiagnostics['html_commerce_controls_fallback']), 'commerce quantity/cart controls expose a dedicated runtime diagnostic');
$assert('commerce_product_provider' === ($commerceDiagnostics['html_product_grid_fallback']['materialization_target']['provider_role'] ?? ''), 'commerce product grid targets product materialization through a shop provider');
$assert('product' === ($commerceDiagnostics['html_product_grid_fallback']['materialization_target']['entity'] ?? ''), 'commerce product grid materialization target is product data');
$commerceReportDiagnostics = array();
foreach ( $commerceControls['source_reports']['conversion_report']['fallback_diagnostics'] ?? array() as $diagnostic ) {
    $commerceReportDiagnostics[(string) ($diagnostic['diagnostic_code'] ?? '')] = $diagnostic;
}
$assert(2 === ($commerceReportDiagnostics['html_product_grid_fallback']['product_count'] ?? 0), 'conversion report preserves product-grid product count');
$assert('Tour Tee' === ($commerceReportDiagnostics['html_product_grid_fallback']['products'][0]['name'] ?? ''), 'conversion report preserves product data for shop-provider materialization');
$assert('commerce_product_provider' === ($commerceReportDiagnostics['html_product_grid_fallback']['materialization_target']['provider_role'] ?? ''), 'conversion report preserves shop-provider product target');
$assert('commerce_controls' === ($commerceDiagnostics['html_commerce_controls_fallback']['pattern_family'] ?? ''), 'commerce controls use the commerce_controls pattern family');
$assert('commerce_cart_runtime' === ($commerceDiagnostics['html_commerce_controls_fallback']['runtime_requirement'] ?? ''), 'commerce controls require a commerce cart runtime');
$assert('commerce_controls' === ($commerceDiagnostics['html_commerce_controls_fallback']['suggested_primitive'] ?? ''), 'commerce controls do not pretend to have a native core block path');
$assert('commerce_cart_runtime' === ($commerceDiagnostics['html_commerce_controls_fallback']['materialization_target']['provider_role'] ?? ''), 'commerce controls target cart runtime binding, not product data seeding');
$assert(true === ($commerceDiagnostics['html_commerce_controls_fallback']['controls'][0]['has_quantity_control'] ?? null), 'commerce controls preserve quantity-control evidence');

$contactLayout = ( new HtmlTransformer() )->transform(
    '<main><section class="contact-layout"><div><h2>Booking</h2><p>For shows, email <a href="mailto:booking@example.com">booking@example.com</a>.</p></div><div><h2>Follow</h2><p><a href="https://example.com">Instagram</a></p></div></section></main>'
)->toArray();
$assert(array() === ($contactLayout['fallbacks'] ?? array()), 'static contact layout decomposes without fallback diagnostics');
$assert(0 === substr_count((string) ($contactLayout['serialized_blocks'] ?? ''), '<!-- wp:html'), 'static contact layout emits native blocks only');

$scriptOnlyFormFallback = ( new HtmlTransformer() )->transform('<main><form action="/contact" method="post"><script>window.submitContact()</script></form></main>')->toArray();
$scriptOnlyFormDiagnostic = $scriptOnlyFormFallback['source_reports']['conversion_report']['fallback_diagnostics'][0] ?? array();
$assertNormalizedFallbackDiagnostic($scriptOnlyFormDiagnostic, 'html_form_fallback', 'warning', 'server_or_client_form_handler', 'form');
$assert('interactive_form' === ($scriptOnlyFormDiagnostic['pattern_family'] ?? ''), 'conversion report exposes form fallback pattern family');
$assert('inside_main' === ($scriptOnlyFormDiagnostic['parent_reason'] ?? ''), 'conversion report exposes fallback parent reason');
$assert('0,2,2' === ($scriptOnlyFormDiagnostic['source_selector_specificity']['score'] ?? ''), 'conversion report exposes fallback selector specificity');
$assert('preserve_runtime_island' === ($scriptOnlyFormDiagnostic['suggested_generic_repair_class'] ?? ''), 'conversion report exposes form fallback generic repair class');
$assert(array() === ($scriptOnlyFormFallback['blocks'] ?? array()), 'runtime form without readable controls still falls back only as metadata');

$rangeControlResult = ( new HtmlTransformer() )->transform(
    '<main><section><label for="density">Density</label><input type="range" id="density" min="6" max="60" step="2" value="28"></section></main>'
)->toArray();
$rangeControlText = (string) ($rangeControlResult['blocks'][0]['innerBlocks'][1]['attrs']['content'] ?? '');
$assert(array() === ($rangeControlResult['fallbacks'] ?? array()), 'standalone readable range input converts without unsupported-element fallback');
$assert(str_contains($rangeControlText, 'Density: 28'), 'range input summary preserves current value');
$assert(str_contains($rangeControlText, 'min 6, max 60, step 2'), 'range input summary preserves bounds');

$standaloneControls = ( new HtmlTransformer() )->transform(
    '<main><input id="donation" type="number" aria-label="Custom donation amount" placeholder="Enter amount"><label for="product-sort">Sort products</label><select id="product-sort" name="products" class="catalog-sort" placeholder="Sort products"><option value="" selected disabled>Choose an order</option><option value="featured">Featured</option><option value="price">Price: Low to High</option></select><select class="js-sort-select" aria-label="Runtime sort"><option>Newest</option></select></main>',
    array('runtime_dom_selectors' => array('.js-sort-select'), 'static_css' => '.catalog-sort{appearance:none;border:2px solid #123;padding:8px}')
)->toArray();
$standaloneControlBlocks = $standaloneControls['blocks'][0]['innerBlocks'] ?? array();
$assert(array() === ($standaloneControls['fallbacks'] ?? array()), 'standalone readable controls convert without unsupported-element fallback');
$assert('core/paragraph' === ($standaloneControlBlocks[0]['blockName'] ?? ''), 'standalone non-runtime input converts to readable paragraph');
$assert('custom/authored-label' === ($standaloneControlBlocks[1]['blockName'] ?? '') && 'product-sort' === ($standaloneControlBlocks[1]['attrs']['htmlFor'] ?? ''), 'source select label remains a sibling editable associated label');
$assert('custom/authored-select' === ($standaloneControlBlocks[2]['blockName'] ?? ''), 'standalone static select is a native-control block without a synthetic wrapper');
$authoredSelectBlocks = array_values(array_filter($standaloneControls['source_reports']['generated_blocks'] ?? array(), static fn (array $block): bool => 'authored-select' === ($block['name'] ?? '')));
$authoredSelectCss = (string) ($authoredSelectBlocks[0]['assets']['style.css'] ?? '');
$assert(str_contains($authoredSelectCss, '.wp-block-group.blocks-engine-authored-select-wrapper{display:contents}') && ! str_contains($authoredSelectCss, '!important'), 'authored-select companion wrapper CSS preserves display contents without important declarations');
$assert('custom/authored-select' === ($standaloneControlBlocks[3]['blockName'] ?? ''), 'runtime-targeted select stays a native authored select without a synthetic wrapper');
$assert(str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), '<option value="" selected disabled>Choose an order</option>'), 'compact select preserves selected placeholder option state');
$assert(str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), '<select id="product-sort" name="products" placeholder="Sort products" class="catalog-sort">'), 'compact select preserves native id, name, placeholder, and CSS selector identity');
$assert(1 === substr_count((string) ($standaloneControls['serialized_blocks'] ?? ''), '>Sort products</label>') && str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), '<label for="product-sort"'), 'styled select emits its source associated label exactly once without a duplicate wrapping label');
$assert(! str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), '<!-- wp:html') || str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), '<select class="js-sort-select"'), 'only the runtime-targeted select uses core/html');
$assert(1 === preg_match('/<select[^>]*\\sclass="js-sort-select"/', (string) ($standaloneControls['serialized_blocks'] ?? '')), 'runtime-targeted select renders native markup from core options');
$assert(str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), 'id="donation"'), 'readable input output preserves source id as a block anchor');
$assert(str_contains((string) ($standaloneControls['serialized_blocks'] ?? ''), 'js-sort-select'), 'runtime-targeted select keeps behavior-hook class on native markup');
$assert(1 === count($standaloneControls['source_reports']['runtime_islands'] ?? array()), 'runtime islands report only the explicitly runtime-targeted standalone control');
$assert('control' === ($standaloneControls['source_reports']['runtime_islands'][0]['kind'] ?? ''), 'runtime-targeted standalone control reports as a control island');
$assert('.js-sort-select' === ($standaloneControls['source_reports']['runtime_islands'][0]['selector'] ?? ''), 'runtime-targeted standalone control reports selector metadata');
$assert('select' === ($standaloneControls['source_reports']['runtime_islands'][0]['control']['tag'] ?? ''), 'runtime-targeted standalone control reports control metadata');
$assert(str_contains((string) ($standaloneControls['source_reports']['runtime_islands'][0]['source_snippet'] ?? ''), '<select class="js-sort-select"'), 'runtime-targeted standalone control preserves source snippet metadata');

$styledInputs = ( new HtmlTransformer() )->transform(
    '<main><input id="newsletter" class="footer-newsletter__input" type="email" name="email" value="member@example.com" placeholder="Trail updates + new kits" aria-label="Email for newsletter" required disabled readonly><input id="plain-input" class="plain-input" type="text" placeholder="Readable summary"><input class="js-filter" type="text" placeholder="Runtime filter"></main>',
    array('runtime_dom_selectors' => array('.js-filter'), 'static_css' => '.footer-newsletter__input{flex:1;border:1px solid #123;padding:10px}')
)->toArray();
$styledInputBlocks = $styledInputs['blocks'][0]['innerBlocks'] ?? array();
$styledInputMarkup = (string) ($styledInputs['serialized_blocks'] ?? '');
$assert('custom/authored-input' === ($styledInputBlocks[0]['blockName'] ?? ''), 'static input with authored presentation uses an authored-input editable native-control block');
$assert('core/paragraph' === ($styledInputBlocks[1]['blockName'] ?? ''), 'unstyled static input retains the readable-summary representation');
$assert('core/html' === ($styledInputBlocks[2]['blockName'] ?? ''), 'runtime-targeted input retains native runtime-island behavior');
$assert(str_contains($styledInputMarkup, '<input type="email" id="newsletter" name="email" value="member@example.com" placeholder="Trail updates + new kits" aria-label="Email for newsletter" class="footer-newsletter__input" required disabled readonly>'), 'compact input preserves authored type, identity, value, accessibility, state, and CSS selector attributes');
$assert(! str_contains($styledInputMarkup, '<!-- wp:html') || str_contains($styledInputMarkup, '<input class="js-filter"'), 'styled static input never uses core/html while runtime input remains compatible');
$assert('pass' === ($styledInputs['source_reports']['wp_block_validity']['status'] ?? ''), 'compact input serialization passes canonical Gutenberg validity');

$whitespaceInput = ( new HtmlTransformer() )->transform(
    '<input class="authored-input" type="text" name="expected-# of people " placeholder=" ">',
    array('static_css' => '.authored-input{border:1px solid;padding:1rem}')
)->toArray();
$whitespaceInputBlock = $whitespaceInput['blocks'][0] ?? array();
$assert('expected-# of people ' === ($whitespaceInputBlock['attrs']['name'] ?? null) && ' ' === ($whitespaceInputBlock['attrs']['placeholder'] ?? null) && str_contains((string) ($whitespaceInput['serialized_blocks'] ?? ''), 'name="expected-# of people " placeholder=" "'), 'compact input PHP markup preserves the same safe whitespace-bearing attributes as its companion save function');

$unstyledSelect = ( new HtmlTransformer() )->transform(
    '<main><select id="plain-sort" class="catalog-sort" name="products" aria-label="Sort products"><option selected>Featured</option><option>Price</option></select></main>'
)->toArray();
$unstyledSelectBlock = $unstyledSelect['blocks'][0] ?? array();
$assert('core/group' === ($unstyledSelectBlock['blockName'] ?? '') && 'core/list' === ($unstyledSelectBlock['innerBlocks'][1]['blockName'] ?? ''), 'static select without authored presentation evidence retains the readable-list representation');
$assert(! str_contains((string) ($unstyledSelect['serialized_blocks'] ?? ''), '<!-- wp:custom/authored-select'), 'unstyled static select does not generate an authored-select native-control block from class identity alone');

$gridSelect = ( new HtmlTransformer() )->transform(
    '<main><div class="control-grid"><select id="grid-sort" class="catalog-sort"><option>Featured</option></select></div></main>',
    array('static_css' => '.control-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.catalog-sort{width:100%;padding:8px}')
)->toArray();
$gridSelectBlock = $gridSelect['blocks'][0]['innerBlocks'][0] ?? array();
$assert('core/group' === ($gridSelect['blocks'][0]['blockName'] ?? '') && 'grid' === ($gridSelect['blocks'][0]['attrs']['layout']['type'] ?? '') && 'custom/authored-select' === ($gridSelectBlock['blockName'] ?? ''), 'source grid directly contains its native select without a compatibility wrapper');

$standaloneSearch = ( new HtmlTransformer() )->transform(
    '<div class="site-search"><input type="search" name="s" placeholder="Search articles" aria-label="Search articles"></div>'
)->toArray();
$standaloneSearchBlock = $standaloneSearch['blocks'][0] ?? array();
$assert('core/search' === ($standaloneSearchBlock['blockName'] ?? ''), 'script-free standalone search input converts to core/search');
$assert('Search articles' === ($standaloneSearchBlock['attrs']['placeholder'] ?? ''), 'standalone core/search preserves the source placeholder');
$assert('no-button' === ($standaloneSearchBlock['attrs']['buttonPosition'] ?? ''), 'standalone input-only search keeps the no-button presentation');
$assert(! str_contains((string) ($standaloneSearch['serialized_blocks'] ?? ''), '<!-- wp:html'), 'standalone search input avoids core/html');

$runtimeDescendantSearch = ( new HtmlTransformer() )->transform(
    '<div class="site-search"><input type="search" name="s" placeholder="Search"><span id="search-status" aria-live="polite"></span></div>',
    array('runtime_dom_selectors' => array('#search-status'))
)->toArray();
$assert(! str_contains((string) ($runtimeDescendantSearch['serialized_blocks'] ?? ''), '<!-- wp:search'), 'synthetic search with an additional runtime descendant is not collapsed to core/search');
$assert(str_contains((string) ($runtimeDescendantSearch['serialized_blocks'] ?? ''), 'search-status'), 'synthetic search preserves an additional runtime descendant');
$assert(1 === count($runtimeDescendantSearch['source_reports']['runtime_islands'] ?? array()), 'synthetic search reports its preserved runtime descendant');

$runtimeSearchInput = ( new HtmlTransformer() )->transform(
    '<div class="site-search"><input type="search" aria-label="Search this site" jsaction="input:search"><div aria-hidden="true">Search this site</div></div>'
)->toArray();
$runtimeSearchInputBlock = $runtimeSearchInput['blocks'][0] ?? array();
$assert('core/search' === ($runtimeSearchInputBlock['blockName'] ?? ''), 'bounded runtime search input converts to core/search');
$assert('Search this site' === ($runtimeSearchInputBlock['attrs']['label'] ?? '') && 'button-inside' === ($runtimeSearchInputBlock['attrs']['buttonPosition'] ?? '') && true === ($runtimeSearchInputBlock['attrs']['buttonUseIcon'] ?? null), 'native runtime search keeps an accessible label and native icon submission control');
$assert(! str_contains((string) ($runtimeSearchInput['serialized_blocks'] ?? ''), 'jsaction='), 'native runtime search removes source-only input event bindings');

$runtimeSearchWithInteractiveSibling = ( new HtmlTransformer() )->transform(
    '<div class="site-search"><input type="search" aria-label="Search this site" jsaction="input:search"><button aria-label="Clear search">Clear</button></div>'
)->toArray();
$assert(! str_contains((string) ($runtimeSearchWithInteractiveSibling['serialized_blocks'] ?? ''), '<!-- wp:search'), 'standalone search preserves clusters with an additional interactive control');

$standaloneSearchTrigger = ( new HtmlTransformer() )->transform(
    '<header><div role="button" class="open-search" aria-label="Open search bar" tabindex="0"><svg viewBox="0 0 12 13"><path d="M1 1"></path></svg></div></header><div class="search-panel"><div class="search-input"><input type="search" aria-label="Search this site"><div aria-hidden="true">Search this site</div></div></div>'
)->toArray();
$standaloneSearchTriggerSerialized = (string) ($standaloneSearchTrigger['serialized_blocks'] ?? '');
$assert(1 === substr_count($standaloneSearchTriggerSerialized, '<!-- wp:search'), 'a separate standalone trigger and input cluster emits one native search block');
$assert(str_contains($standaloneSearchTriggerSerialized, '"className":"open-search blocks-engine-source-search-icon-') && str_contains($standaloneSearchTriggerSerialized, '"buttonPosition":"button-only"') && str_contains($standaloneSearchTriggerSerialized, '"buttonUseIcon":true'), 'standalone search is anchored at its visible icon trigger with native expansion behavior');
$assert(! str_contains($standaloneSearchTriggerSerialized, 'jsaction='), 'standalone search trigger replaces source-only behavior bindings');

$multipleStandaloneSearchInputs = ( new HtmlTransformer() )->transform(
    '<div role="button" aria-label="Open search bar" tabindex="0"><svg viewBox="0 0 12 13"></svg></div><input type="search" aria-label="Search one"><input type="search" aria-label="Search two">'
)->toArray();
$assert(! str_contains((string) ($multipleStandaloneSearchInputs['serialized_blocks'] ?? ''), '<!-- wp:search'), 'ambiguous standalone search triggers remain unconverted');

$responsiveStandaloneSearchTriggers = ( new HtmlTransformer() )->transform(
    '<div class="desktop"><input type="search" aria-label="Search desktop"><div role="button" class="open-search" aria-label="Open search bar" tabindex="0"><svg viewBox="0 0 12 13"></svg></div></div><div class="mobile"><input type="search" aria-label="Search mobile"><div role="button" class="open-search" aria-label="Open search bar" tabindex="0"><svg viewBox="0 0 12 13"></svg></div></div>'
)->toArray();
$responsiveStandaloneSearchSerialized = (string) ($responsiveStandaloneSearchTriggers['serialized_blocks'] ?? '');
$assert(2 === substr_count($responsiveStandaloneSearchSerialized, '<!-- wp:search') && 2 === substr_count($responsiveStandaloneSearchSerialized, '"buttonPosition":"button-only"'), 'matching responsive standalone search copies each anchor a native search at their trigger');

$runtimeTargetedSearch = ( new HtmlTransformer() )->transform(
    '<div class="site-search"><input class="js-search" type="search" name="s" placeholder="Search"></div>',
    array('runtime_dom_selectors' => array('.js-search'))
)->toArray();
$assert(! str_contains((string) ($runtimeTargetedSearch['serialized_blocks'] ?? ''), '<!-- wp:search') && str_contains((string) ($runtimeTargetedSearch['serialized_blocks'] ?? ''), '<input class="js-search"'), 'runtime-targeted standalone search input retains native markup instead of collapsing to core/search');
