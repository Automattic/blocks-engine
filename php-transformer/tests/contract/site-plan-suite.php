<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\MaterializationPlanBuilder;

$simple = $compiler->compile(
    array(
        'schema'         => ArtifactCompiler::INPUT_SCHEMA,
        'generated_html' => '<main><article data-component="Hero"><h1>Hello artifact</h1></article></main>',
    )
)->toArray();
TransformerResult::assertCanonicalEnvelope($simple);
$assert('success' === $simple['status'], 'simple artifact compiles successfully', (string) $simple['status']);
$simplePlanView = ( new WordPressSitePlanView() )->fromResult($simple);
$boundedHandoffResult = $compiler->compile(array('generated_html' => '<main><h1>Bounded handoff</h1></main>'));
$simpleObjectPlanView = $boundedHandoffResult->toWordPressSitePlanView();
$assert(WordPressSitePlanView::SCHEMA === ($simplePlanView['schema'] ?? ''), 'WordPress site plan view exposes its own schema');
$assert(WordPressSitePlanView::SCHEMA === ($simpleObjectPlanView['schema'] ?? ''), 'Transformer result exposes the bounded WordPress site plan view directly');
$assert(($simple['source_reports']['wordpress_site_plan'] ?? array()) === ($simplePlanView['wordpress_site_plan'] ?? null), 'WordPress site plan view preserves the exact canonical plan');
$assert(($boundedHandoffResult->toArray()['source_reports']['wordpress_site_plan'] ?? array()) === ($simpleObjectPlanView['wordpress_site_plan'] ?? null), 'TransformerResult handoff preserves the exact canonical plan without a compatibility projection');
$assert(!isset($simple['source_reports']['wordpress_site_plan']['theme']['font_materialization']), 'legacy no-font plans remain valid without an additive font materialization field');
$fontBearingResult = $compiler->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap"><main><h1>Font-bearing plan</h1></main>')))->toArray();
$fontBearingPlan = $fontBearingResult['source_reports']['wordpress_site_plan'] ?? array();
$fontBearingView = (new WordPressSitePlanView())->fromResult($fontBearingResult);
$assert(($fontBearingPlan['theme']['font_materialization'] ?? null) === ($fontBearingResult['source_reports']['font_materialization'] ?? null) && ($fontBearingPlan['theme']['font_materialization'] ?? null) === ($fontBearingView['font_materialization'] ?? null), 'font materialization compatibility reports project the canonical plan exactly');
$changedFontBearingPlan = $fontBearingPlan;
$changedFontBearingPlan['theme']['font_materialization']['fonts'][0]['weights'][] = 900;
$assert(WordPressSitePlan::planIdentity($fontBearingPlan)['hash'] !== WordPressSitePlan::planIdentity($changedFontBearingPlan)['hash'], 'font materialization payload changes affect the canonical plan identity');
$invalidFontBearingPlan = $fontBearingPlan;
$invalidFontBearingPlan['theme']['font_materialization']['fonts'][0]['weights'] = array(700, 400);
assertThrows(static fn () => WordPressSitePlan::assertValid($invalidFontBearingPlan), 'Font materialization plan has invalid typed fonts.');
$invalidStylesheetFontPlan = $fontBearingPlan;
$invalidStylesheetFontPlan['theme']['font_materialization']['stylesheets'][0]['path'] = '../fonts.css';
assertThrows(static fn () => WordPressSitePlan::assertValid($invalidStylesheetFontPlan), 'Font materialization plan stylesheet is malformed.');
$invalidWebFontGraphPlan = $fontBearingPlan;
$invalidWebFontGraphPlan['theme']['font_materialization']['webfont_contract']['faces'][0]['receipt_id'] = 'webfont-receipt-detached';
assertThrows(static fn () => WordPressSitePlan::assertValid($invalidWebFontGraphPlan), 'Webfont materialization face or receipt graph is inconsistent.');
$invalidSvgFontPlan = $fontBearingPlan;
$invalidSvgFontPlan['theme']['font_materialization']['webfont_contract']['svg_consumers'][] = array('source_path' => 'missing.svg', 'write_path' => 'missing.svg');
assertThrows(static fn () => WordPressSitePlan::assertValid($invalidSvgFontPlan), 'WordPress site plan webfont SVG consumer is detached from canonical assets or writes.');
$assertThrowsResolver = static function (array $plan): bool { try { (new WordPressSitePlanResolver())->resolve($plan, array('theme_uri' => 'https://example.test/theme')); } catch (InvalidArgumentException) { return true; } return false; };
$assert($assertThrowsResolver($changedFontBearingPlan), 'WordPress site plan resolver rejects a stale identity after a valid font payload mutation.');
$fontBearingCompactView = (new WordPressSitePlanView())->compact($fontBearingView);
$serializedFontBearingView = json_decode(json_encode($fontBearingView, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$assert($serializedFontBearingView === WordPressSitePlanView::materialize(json_decode(json_encode($fontBearingCompactView, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)), 'font-bearing compact v2 views round-trip to the exact persisted v1 compatibility projection');
$wideWeightFontResult = $compiler->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@1200&display=swap"><main>Wide font</main>')))->toArray();
$assert('success' === ($wideWeightFontResult['status'] ?? null) && array(1200) === ($wideWeightFontResult['source_reports']['wordpress_site_plan']['theme']['font_materialization']['fonts'][0]['weights'] ?? null), 'font materialization retains existing numeric weights above 1000.');
$minimumWeightFontResult = $compiler->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@1&display=swap"><main>Minimum font</main>')))->toArray();
$assert('success' === ($minimumWeightFontResult['status'] ?? null) && array(1) === ($minimumWeightFontResult['source_reports']['wordpress_site_plan']['theme']['font_materialization']['fonts'][0]['weights'] ?? null), 'font materialization retains the lowest numeric weight emitted by the parser.');
// Missing media is recovered as a placeholder, so a missing script is the
// remaining reference class that leaves no materializable plan.
$failedFontResult = $compiler->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap"><main><script src="missing.js"></script>Missing</main>')))->toArray();
$failedFontView = (new WordPressSitePlanView())->fromResult($failedFontResult);
$assert('failed' === ($failedFontResult['status'] ?? null) && !isset($failedFontResult['source_reports']['wordpress_site_plan']) && array() !== ($failedFontResult['source_reports']['font_materialization'] ?? array()) && ($failedFontResult['source_reports']['font_materialization'] ?? null) === ($failedFontView['font_materialization'] ?? null), 'failed no-plan results retain the established font report projection.');
$payloadPlanView = $compiler->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => '<link rel="stylesheet" href="assets/site.css"><main>Payload view</main>', 'assets/site.css' => '.payload{color:#123}')))->toWordPressSitePlanView();
$payloadPlanView['wordpress_site_plan']['assets'] = array(
    array('path' => 'assets/authored-base64.css', 'content_base64' => base64_encode('.base64-css{color:#1354}'), 'transport_sha256' => 'authored-base64-transport'),
    array('path' => 'assets/authored-base64.txt', 'content_base64' => base64_encode("base64 text\n"), 'transport_sha256' => 'authored-text-transport'),
    array('path' => 'assets/binary.bin', 'content_base64' => base64_encode("\x00\xffbinary\x00"), 'binary' => true, 'transport_sha256' => 'binary-transport'),
    array('path' => 'assets/utf8.css', 'content' => '.utf8{content:"cafe"}', 'transport_sha256' => 'utf8-transport'),
);
$payloadPlanView['wordpress_site_plan']['writes'] = array(
    array('payload' => array('encoding' => 'base64', 'data' => base64_encode('write bytes'), 'transport' => 'authored')),
    array('payload' => array('encoding' => 'utf8', 'data' => 'write text', 'transport' => 'authored')),
);
$compactPlanView = (new WordPressSitePlanView())->compact($payloadPlanView);
$materializedCompactPlanView = WordPressSitePlanView::materialize(json_decode(json_encode($compactPlanView, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
$serializedPayloadPlanView = json_decode(json_encode($payloadPlanView, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$assert(WordPressSitePlanView::COMPACT_SCHEMA === ($compactPlanView['schema'] ?? null) && !isset($compactPlanView['wordpress_site_plan']['assets'][0]['content_base64']), 'WordPress site plan compact view removes base64 asset transports');
$assert($payloadPlanView['wordpress_site_plan']['assets'] === $materializedCompactPlanView['wordpress_site_plan']['assets'], 'WordPress site plan compact view exactly restores asset payload transports');
$assert($payloadPlanView['wordpress_site_plan']['writes'] === $materializedCompactPlanView['wordpress_site_plan']['writes'], 'WordPress site plan compact view exactly restores write payload transports');
$assert($serializedPayloadPlanView === $materializedCompactPlanView, 'WordPress site plan compact view exactly restores the complete persisted v1 view');
$assert("\x00\xffbinary\x00" === base64_decode($materializedCompactPlanView['wordpress_site_plan']['assets'][2]['content_base64'], true) && '.base64-css{color:#1354}' === base64_decode($materializedCompactPlanView['wordpress_site_plan']['assets'][0]['content_base64'], true), 'WordPress site plan compact view preserves binary and base64 payload bytes');
$assert(WordPressSitePlan::canonicalHash($payloadPlanView['wordpress_site_plan']) === WordPressSitePlan::canonicalHash($materializedCompactPlanView['wordpress_site_plan']), 'WordPress site plan compact view preserves the canonical plan hash');
$tamperedCompactPlanView = $compactPlanView;
$tamperedCompactPlanView['wordpress_site_plan']['assets'][0]['view_payload_field'] = 'binary';
try { WordPressSitePlanView::materialize($tamperedCompactPlanView); $tamperedCompactRejected = false; } catch (InvalidArgumentException) { $tamperedCompactRejected = true; }
$assert($tamperedCompactRejected, 'WordPress site plan compact view rejects tampered payload transport metadata');
try { WordPressSitePlanView::materialize($payloadPlanView); $canonicalViewRejected = false; } catch (InvalidArgumentException) { $canonicalViewRejected = true; }
$assert($canonicalViewRejected, 'WordPress site plan materialization rejects canonical v1 views');
try { (new WordPressSitePlanView())->compact($compactPlanView); $compactViewRejected = false; } catch (InvalidArgumentException) { $compactViewRejected = true; }
$assert($compactViewRejected, 'WordPress site plan compaction rejects compact v2 views');
$assert(($simple['source_reports']['editability_report'] ?? null) === ($simplePlanView['editability_report'] ?? null), 'WordPress site plan view preserves the producer-owned editability report exactly');
$assert(array('schema', 'metrics', 'block_types', 'documents', 'signals', 'signal_totals', 'design_system') === array_values(array_diff(array_keys($simplePlanView['editability_report'] ?? array()), array('kept_wrappers'))) && EditabilityReport::SCHEMA === ($simplePlanView['editability_report']['schema'] ?? null), 'WordPress site plan view exposes the current versioned editability report shape');
$boundedEditabilityReport = (new EditabilityReport())->fromDocuments(array('large.html' => array('blocks' => array_fill(0, 101, array('blockName' => 'core/group', 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => '')))));
$boundedPlanResult = $simple;
$boundedPlanResult['source_reports']['editability_report'] = $boundedEditabilityReport;
$boundedPlanView = (new WordPressSitePlanView())->fromResult($boundedPlanResult);
$assert($boundedEditabilityReport === ($boundedPlanView['editability_report'] ?? null) && 101 === ($boundedPlanView['editability_report']['signal_totals']['observed'] ?? null) && 100 === ($boundedPlanView['editability_report']['signal_totals']['reported'] ?? null) && 1 === ($boundedPlanView['editability_report']['signal_totals']['omitted'] ?? null) && true === ($boundedPlanView['editability_report']['signal_totals']['truncated'] ?? null) && 100 === count($boundedPlanView['editability_report']['signals'] ?? array()), 'WordPress site plan view preserves bounded editability evidence without reprojecting it');
$assert(array('schema', 'result_schema', 'status', 'wordpress_site_plan', 'gutenberg_gaps', 'companion_plugin_payload', 'font_materialization', 'editability_report', 'diagnostics') === array_keys($simplePlanView), 'WordPress site plan view has a stable bounded shape');
$assert(!isset($simplePlanView['compiled_site'], $simplePlanView['materialization_plan'], $simplePlanView['assets'], $simplePlanView['documents'], $simplePlanView['blocks']), 'WordPress site plan view omits duplicate legacy and root projections');
$failedPlanResult = $simple;
$failedPlanResult['status'] = 'failed';
unset($failedPlanResult['source_reports']['wordpress_site_plan'], $failedPlanResult['source_reports']['wordpress_site_plan_diagnostics']);
$failedPlanResult['diagnostics'] = array(
    array('code' => 'non_plan_warning', 'severity' => 'warning', 'message' => 'Not actionable for a failed handoff.'),
    array('code' => 'non_plan_failure', 'severity' => 'error', 'message' => 'Canonical compiler failure.'),
);
$failedPlanView = (new WordPressSitePlanView())->fromResult($failedPlanResult);
$assert(array('non_plan_failure') === array_column($failedPlanView['diagnostics'], 'code'), 'failed WordPress site plan view retains canonical compiler errors when no plan-specific diagnostic exists');
$planSpecificDiagnostic = array('code' => 'wordpress_site_plan_invalid', 'severity' => 'error', 'message' => 'Plan-specific failure.');
$failedPlanResult['source_reports']['wordpress_site_plan_diagnostics'] = array($planSpecificDiagnostic);
$failedPlanView = (new WordPressSitePlanView())->fromResult($failedPlanResult);
$assert(array($planSpecificDiagnostic) === $failedPlanView['diagnostics'], 'failed WordPress site plan view preserves existing plan-specific diagnostics exactly');
unset($failedPlanResult['source_reports']['wordpress_site_plan_diagnostics']);
$failedPlanResult['diagnostics'] = array_map(
    static fn (int $index): array => array('code' => 'compiler_error_' . $index, 'severity' => 'error', 'message' => 'Compiler error.'),
    range(1, WordPressSitePlanView::MAX_FAILURE_DIAGNOSTICS + 5)
);
$failedPlanView = (new WordPressSitePlanView())->fromResult($failedPlanResult);
$truncationDiagnostic = $failedPlanView['diagnostics'][WordPressSitePlanView::MAX_FAILURE_DIAGNOSTICS - 1] ?? array();
$assert(WordPressSitePlanView::MAX_FAILURE_DIAGNOSTICS === count($failedPlanView['diagnostics']) && 'compiler_error_1' === ($failedPlanView['diagnostics'][0]['code'] ?? '') && 'compiler_error_99' === ($failedPlanView['diagnostics'][98]['code'] ?? '') && 'wordpress_site_plan_view_diagnostics_truncated' === ($truncationDiagnostic['code'] ?? '') && 99 === ($truncationDiagnostic['retained_count'] ?? null) && 6 === ($truncationDiagnostic['omitted_count'] ?? null), 'failed WordPress site plan view deterministically bounds canonical compiler errors with explicit truncation evidence');
$assert(ArtifactCompiler::INPUT_SCHEMA === ($simple['source_reports']['artifact']['schema'] ?? ''), 'artifact report exposes canonical site artifact schema');
$assert(ArtifactCompiler::INPUT_SCHEMA === ($simple['source_reports']['artifact']['original_schema'] ?? ''), 'canonical site artifact input schema is accepted and preserved');
$assert('index.html' === ($simple['source_reports']['artifact']['entry_path'] ?? ''), 'generated HTML becomes an index entry');
$assert(str_contains((string) $simple['serialized_blocks'], '<!-- wp:heading'), 'artifact HTML is transformed into native serialized block markup');
$assert(! str_contains((string) $simple['serialized_blocks'], '<!-- wp:html -->'), 'artifact HTML does not fall back to raw HTML when transformer-safe');
$assert('hero' === ($simple['components'][0]['name'] ?? ''), 'component candidates are exposed');
$assert(! array_key_exists('legacy_mapping', $simple), 'artifact result omits compatibility-only legacy mapping');
$assert(strlen('<main><article data-component="Hero"><h1>Hello artifact</h1></article></main>') === ($simple['metrics']['input_bytes'] ?? null), 'artifact metrics expose input bytes');
$assert(strlen((string) $simple['serialized_blocks']) === ($simple['metrics']['output_bytes'] ?? null), 'artifact metrics expose output bytes');
$assert(2 === ($simple['metrics']['block_count'] ?? null), 'artifact metrics expose nested block count');
$assert(0 === ($simple['metrics']['fallback_count'] ?? null), 'artifact metrics expose fallback count');
$assert(0 === ($simple['metrics']['diagnostic_count'] ?? null), 'artifact metrics expose diagnostic count');
$assert(is_float($simple['metrics']['transform_duration_ms'] ?? null), 'artifact metrics expose transform duration', get_debug_type($simple['metrics']['transform_duration_ms'] ?? null) . ' ' . var_export($simple['metrics']['transform_duration_ms'] ?? null, true));
$assert(!isset($simple['source_reports']['materialization_plan']), 'artifact omits the superseded materialization plan projection');
$assert('index.html' === ($simple['source_reports']['wordpress_site_plan']['source']['entry_path'] ?? ''), 'canonical plan exposes entry path');

$assert(1 === count($simple['source_reports']['wordpress_site_plan']['pages'] ?? array()), 'canonical plan counts pages');
$assert('home' === ($simple['source_reports']['wordpress_site_plan']['pages'][0]['slug'] ?? ''), 'canonical plan exposes the front page slug as home, not the filename index');
$assert(str_contains((string) ($simple['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), '<!-- wp:'), 'canonical plan exposes converted block markup');

$staticSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<link rel="stylesheet" href="visual-repair.css"><main><img src="assets/logo.png" alt="Logo"></main>',
            'parts/header.html' => '<header><nav><a href="/">Home</a><a href="/about.html">About</a></nav><img src="assets/logo.png" alt="Logo"></header>',
            'about.html' => '<main><h1>About</h1></main>',
            'assets/logo.png' => array(
                'content_base64' => base64_encode("\x89PNG\r\n\x1a\n"),
                'mime_type'      => 'image/png',
            ),
            'visual-repair.css' => '.wp-site-blocks{min-height:100vh}',
        ),
    )
)->toArray();
$staticPlan = $staticSite['source_reports']['wordpress_site_plan'] ?? array();
$aboutCompiledPage = null;
foreach ( $staticSite['source_reports']['compiled_site']['pages'] ?? array() as $compiledPage ) {
    if ( 'about.html' === ($compiledPage['source_path'] ?? '') ) {
        $aboutCompiledPage = $compiledPage;
    }
}
$aboutPlanPage = null;
foreach ( $staticPlan['pages'] ?? array() as $planPage ) {
    if ( 'about.html' === ($planPage['source_path'] ?? '') ) {
        $aboutPlanPage = $planPage;
    }
}
$assert(str_contains((string) ($aboutCompiledPage['block_markup'] ?? ''), '<!-- wp:heading'), 'compiled site transforms non-entry HTML pages into semantic block markup');
$assert(! str_contains((string) ($aboutCompiledPage['block_markup'] ?? ''), '<!-- wp:html -->'), 'compiled site avoids full-document core/html wrappers for transformer-safe non-entry HTML pages');
$assert(str_contains((string) ($aboutPlanPage['canonical_block_markup'] ?? ''), '<!-- wp:heading'), 'canonical plan preserves transformed non-entry HTML page markup');
$assert('parts/header.html' === ($staticPlan['template_parts'][0]['source_path'] ?? ''), 'canonical plan exposes template parts');
$assert('theme_template_part' === ($staticPlan['writes'][2]['kind'] ?? '') || !empty($staticPlan['template_parts']), 'canonical plan exposes template part writes');
$assert(str_contains((string) ($staticPlan['visual_repair']['css'] ?? ''), 'min-height:100vh'), 'canonical plan exposes visual repair CSS');
$assert('/' === ($staticPlan['routes'][0]['target_path'] ?? ''), 'canonical plan exposes entry route path');
$assert('/about' === ($staticPlan['routes'][1]['target_path'] ?? ''), 'canonical plan exposes document route path');
$assert(empty(array_filter($staticPlan['assets'] ?? array(), static fn (array $asset): bool => 'html' === ($asset['kind'] ?? '') || str_ends_with((string) ($asset['source_path'] ?? ''), '.html'))), 'canonical plan omits HTML documents from asset rows');
$assert('navigation_link' === ($staticPlan['navigation_links'][0]['kind'] ?? ''), 'canonical plan exposes generic navigation link rows');
$assert('About' === ($staticPlan['navigation_links'][1]['label'] ?? ''), 'canonical plan exposes navigation link labels');
$assert('/about' === ($staticPlan['navigation_links'][1]['target_path'] ?? ''), 'canonical plan exposes navigation target paths');
$assert('menu' === ($staticPlan['menus'][0]['kind'] ?? ''), 'canonical plan exposes generic menu rows');
$assert(2 === ($staticPlan['menus'][0]['items'] ?? null), 'canonical plan counts menu items');
$staticSummary = $staticSite['source_reports']['conversion_report']['source_summary'] ?? array();
$assert(count($staticPlan['pages'] ?? array()) === ($staticSummary['page_count'] ?? null), 'conversion report page count matches canonical plan');
$assert(count($staticPlan['assets'] ?? array()) === ($staticSummary['asset_count'] ?? null), 'conversion report asset count matches canonical plan');
$assert(count($staticPlan['routes'] ?? array()) === ($staticSummary['route_count'] ?? null), 'conversion report route count matches canonical plan');
$assert(count($staticPlan['navigation_links'] ?? array()) === ($staticSummary['navigation_link_count'] ?? null), 'conversion report navigation link count matches canonical plan');
$assert(count($staticPlan['menus'] ?? array()) === ($staticSummary['menu_count'] ?? null), 'conversion report menu count matches canonical plan');

$footerShellSite = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><body><main><h1>Home</h1><p>Body copy</p></main><footer class="site-footer"><nav><a href="/privacy">Privacy</a></nav><p>Global footer copy</p></footer></body></html>',
            'about.html' => '<!doctype html><html><body><main><article><h1>About</h1><footer class="article-footer"><p>Article byline footer</p></footer></article></main><footer class="site-footer"><p>Global footer copy</p></footer></body></html>',
            'parts/footer.html' => '<footer class="site-footer"><nav><a href="/privacy">Privacy</a></nav><p>Global footer copy</p></footer>',
        ),
    )
)->toArray();
$footerShellPages = $footerShellSite['source_reports']['compiled_site']['pages'] ?? array();
$footerShellTemplateParts = $footerShellSite['source_reports']['compiled_site']['template_parts'] ?? array();
$footerShellIndexPage = array_values(array_filter($footerShellPages, static fn (array $page): bool => 'index.html' === ($page['source_path'] ?? '')))[0] ?? array();
$footerShellAboutPage = array_values(array_filter($footerShellPages, static fn (array $page): bool => 'about.html' === ($page['source_path'] ?? '')))[0] ?? array();
$footerShellPart = $footerShellTemplateParts[0] ?? array();
$assert(str_contains((string) ($footerShellIndexPage['block_markup'] ?? ''), 'Global footer copy'), 'compiled site retains footer evidence for canonical explicit-part binding');
$assert(str_contains((string) ($footerShellPart['block_markup'] ?? ''), 'Global footer copy'), 'compiled site preserves global footer copy in the footer template part');
$assert(str_contains((string) ($footerShellAboutPage['block_markup'] ?? ''), 'Article byline footer'), 'compiled site preserves page-local article footer content');
$assert(str_contains((string) ($footerShellAboutPage['block_markup'] ?? ''), 'Global footer copy'), 'compiled site retains nonmatching footer evidence rather than deleting it by area');
$footerPlan = $footerShellSite['source_reports']['wordpress_site_plan'];
$footerPart = array_values(array_filter($footerPlan['template_parts'], static fn(array $part): bool => 'parts/footer.html' === $part['source_path']))[0];
$assert('inline_shared_shell' === $footerPart['placement']['kind'], 'The matching producer footer binds in the canonical plan');
$assert(in_array('index.html', $footerPart['placement']['source_paths'], true) && !in_array('about.html', $footerPart['placement']['source_paths'], true), 'Explicit binding requires equivalent chrome, not merely a shared area');

$canonicalShellSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files' => array(
            'index.html' => '<style>header{position:sticky;background:#fff}footer{padding:24px}.site-nav{display:flex}.nav-links{display:flex}.btn{display:inline-flex;padding:9px 20px;background:#e8a020}</style><header><nav class="site-nav"><a class="nav-logo" href="/">Brand</a><ul class="nav-links" role="list"><li><a href="/product">Product</a></li></ul><a class="btn nav-cta" href="/start">Get started</a></nav></header><main><h1>Home</h1></main><footer><p>Global footer</p></footer>',
        ),
    )
)->toArray();
$canonicalShellPlan = $canonicalShellSite['source_reports']['wordpress_site_plan'] ?? array();
$canonicalHeaderPart = array_values(array_filter($canonicalShellPlan['template_parts'] ?? array(), static fn (array $part): bool => 'header' === ($part['area'] ?? '')))[0] ?? array();
$canonicalFooterPart = array_values(array_filter($canonicalShellPlan['template_parts'] ?? array(), static fn (array $part): bool => 'footer' === ($part['area'] ?? '')))[0] ?? array();
$canonicalEntryPage = array_values(array_filter($canonicalShellPlan['pages'] ?? array(), static fn (array $page): bool => 'index.html' === ($page['source_path'] ?? '')))[0] ?? array();
$assert(! str_contains((string) ($canonicalEntryPage['canonical_block_markup'] ?? ''), 'Get started') && str_contains((string) ($canonicalHeaderPart['canonical_block_markup'] ?? ''), 'Get started'), 'canonical entry header is projected only to its shell part, without duplicate post-content chrome');
$assert(str_contains((string) ($canonicalHeaderPart['canonical_block_markup'] ?? ''), '<!-- wp:') && ! str_contains((string) ($canonicalEntryPage['canonical_block_markup'] ?? ''), '<!-- wp:custom/layout-shell'), 'canonical shell extraction recognizes a semantic outer wrapper projected through a layout shell');
$assert(str_contains((string) ($canonicalFooterPart['canonical_block_markup'] ?? ''), 'Global footer'), 'canonical entry footer part preserves global footer content');
$assert(1 === substr_count((string) ($canonicalHeaderPart['canonical_block_markup'] ?? ''), '<header') && 1 === substr_count((string) ($canonicalFooterPart['canonical_block_markup'] ?? ''), '<footer') && 'div' === ($canonicalHeaderPart['tag_name'] ?? null) && 'div' === ($canonicalFooterPart['tag_name'] ?? null), 'canonical shell parts render exactly one landmark of their own behind div transport references');
$assert(2 === count(array_filter($canonicalShellPlan['writes'] ?? array(), static fn (array $write): bool => 'theme_template_part' === ($write['kind'] ?? ''))), 'WordPress site plan exposes canonical entry header and footer writes');

$logoAssetPlanRow = null;
$cssAssetPlanRow = null;
foreach ( $staticPlan['assets'] ?? array() as $assetPlanRow ) {
    if ( 'assets/logo.png' === ($assetPlanRow['source_path'] ?? '') ) {
        $logoAssetPlanRow = $assetPlanRow;
    }
    if ( 'visual-repair.css' === ($assetPlanRow['source_path'] ?? '') ) {
        $cssAssetPlanRow = $assetPlanRow;
    }
}
$assert('assets/assets/logo.png' === ($logoAssetPlanRow['target_path'] ?? ''), 'canonical plan asset rows expose materialized target paths');
$assert(base64_encode("\x89PNG\r\n\x1a\n") === ($logoAssetPlanRow['content_base64'] ?? ''), 'canonical plan asset rows expose base64 payloads for binary assets');
$assert('image/png' === ($logoAssetPlanRow['mime_type'] ?? ''), 'canonical plan asset rows expose media types');
$assert(! empty($logoAssetPlanRow['content_hash'] ?? ''), 'canonical plan asset rows expose stable payload hashes');
$assert('.wp-site-blocks{min-height:100vh}' === ($cssAssetPlanRow['content'] ?? ''), 'canonical plan asset rows expose text payloads for writable assets');

$neutralPlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(
    array(
        'products' => array(
            array('sku' => 'shirt-001', 'name' => 'Shirt'),
        ),
    )
);
$assert(! array_key_exists('products', $neutralPlan), 'materialization plan omits product-specific manifest buckets');

$capitalizedSlugPlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array('entry_path' => 'index.html', 'pages' => array(array('source_path' => 'index.html', 'block_markup' => '<!-- wp:paragraph --><p>Home</p><!-- /wp:paragraph -->'), array('source_path' => 'About.html', 'block_markup' => '<!-- wp:paragraph --><p>About</p><!-- /wp:paragraph -->'), array('source_path' => 'FAQ.html', 'block_markup' => '<!-- wp:paragraph --><p>FAQ</p><!-- /wp:paragraph -->'), array('source_path' => 'Contact_Us.html', 'block_markup' => '<!-- wp:paragraph --><p>Contact</p><!-- /wp:paragraph -->'))));
$capitalizedSlugs = array();
foreach ( $capitalizedSlugPlan['routes'] ?? array() as $capitalizedRoute ) {
    $capitalizedSlugs[(string) ($capitalizedRoute['source_path'] ?? '')] = (string) ($capitalizedRoute['target_slug'] ?? '');
}
$assert('about' === ($capitalizedSlugs['About.html'] ?? null) && 'faq' === ($capitalizedSlugs['FAQ.html'] ?? null) && 'contact_us' === ($capitalizedSlugs['Contact_Us.html'] ?? null), 'materialization plan route slugs lowercase capitalized source paths and keep underscores, matching the compiled page slug');

fwrite(STDOUT, "site-plan contract passed.\n");
