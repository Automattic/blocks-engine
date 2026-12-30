<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformerAnalysisCache;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        throw new RuntimeException($message);
    }
};
$withoutDurations = static function (array $value) use (&$withoutDurations): array {
    foreach ( $value as $key => &$item ) {
        if ( 'transform_duration_ms' === $key || 'step_timings' === $key ) {
            unset($value[$key]);
            continue;
        }
        if ( is_array($item) ) {
            $item = $withoutDurations($item);
        }
    }
    unset($item);

    return $value;
};
$withoutObservationalMetrics = static function (array $value) use (&$withoutObservationalMetrics): array {
    foreach ( $value as $key => &$item ) {
        if ( 'transform_duration_ms' === $key || 'step_timings' === $key || str_contains((string) $key, '_cache_') ) {
            unset($value[$key]);
            continue;
        }
        if ( is_array($item) ) {
            $item = $withoutObservationalMetrics($item);
        }
    }
    unset($item);

    return $value;
};

$css = ':root{--brand:#123456}.card{display:grid;color:var(--brand)}.card img{aspect-ratio:4/3;object-fit:cover}';
$options = array('static_css' => $css, 'skip_author_stylesheet_materialization' => true);
$pageCount = 16; // One shared payload plus 16 page-local payloads crosses the 16-entry window.
$pages = array();
for ( $index = 0; $index < $pageCount; ++$index ) {
    $pages[] = '<style>.page-' . $index . '{padding:' . $index . 'px}</style><main class="card page-' . $index . '"><h1>Page ' . $index . '</h1><img src="page-' . $index . '.jpg" alt="Page ' . $index . '"></main>';
}
$cache = new HtmlTransformerAnalysisCache();

foreach ( $pages as $html ) {
    $shared = (new HtmlTransformer(analysisCache: $cache))->transform($html, $options)->toArray();
    $isolated = (new HtmlTransformer())->transform($html, $options)->toArray();
    $assert(
        $withoutDurations($isolated) === $withoutDurations($shared),
        'Shared stylesheet analysis must preserve the isolated transform output.'
    );
}

$assert($pageCount + 1 === $cache->styleBuilds && $pageCount - 1 === $cache->styleHits, 'Each unique payload is analyzed once, and subsequent pages hit the shared analysis.');
$assert($pageCount + 1 === $cache->authorSelectorBuilds && $pageCount - 1 === $cache->authorSelectorHits, 'Author selector analysis must reuse the shared payload independently of page-local CSS.');
$assert($pageCount + 1 === $cache->authorStyleRuleBuilds, 'Author stylesheet rules and declaration maps must be built once per immutable payload.');
$assert(16 === count($cache->styles) && 16 === count($cache->authorSelectorAnalyses), 'Payload analysis caches retain at most sixteen parsed graphs.');
$assert($pageCount + 1 - 16 === $cache->styleEvictions && $pageCount + 1 - 16 === $cache->authorSelectorEvictions, 'Route-local payloads must evict only least-recently-used payload analyses.');
$assert($cache->styleBytes > 0 && $cache->authorSelectorBytes > 0, 'Retained analysis byte estimates are observable.');

$semanticCases = array(
    array('html' => '<style>.card{color:blue}</style><main class="card">Cascade</main>', 'options' => array('static_css' => '.card{color:red}', 'stylesheet_payloads' => array(array('content' => '.card{color:red}')))),
    array('html' => '<style>.scope{--tone:scoped}</style><main class="card scope">Variables</main>', 'options' => array('static_css' => ':root{--tone:root}.card{color:var(--tone)}', 'stylesheet_payloads' => array(array('content' => ':root{--tone:root}'), array('content' => '.card{color:var(--tone)}')))),
    array('html' => '<style>@media (min-width:1px){.card{color:blue}}.card{color:green}</style><main class="card">Media</main>', 'options' => array('static_css' => '.card{color:red}', 'stylesheet_payloads' => array(array('content' => '.card{color:red}')))),
    array('html' => '<style>.card{color:blue}</style><main class="card">Duplicate</main>', 'options' => array('static_css' => '.card{color:red}.card{color:purple}', 'stylesheet_payloads' => array(array('content' => '.card{color:red}'), array('content' => '.card{color:purple}')))),
    array('html' => '<style>color:blue}</style><main class="card">Malformed</main>', 'options' => array('static_css' => '.card{', 'stylesheet_payloads' => array(array('content' => '.card{')))),
);
foreach ( $semanticCases as $case ) {
    $caseCache = new HtmlTransformerAnalysisCache();
    $cached = (new HtmlTransformer(analysisCache: $caseCache))->transform($case['html'], $case['options'])->toArray();
    $isolated = (new HtmlTransformer())->transform($case['html'], $case['options'])->toArray();
    $assert($withoutDurations($isolated) === $withoutDurations($cached), 'Payload composition must preserve cascade, variables, conditions, duplicate rules, provenance, and malformed-stream recovery.');
}

$manyPayloads = array();
for ( $payloadIndex = 0; $payloadIndex < 17; ++$payloadIndex ) {
    $manyPayloads[] = array('content' => '.many-' . $payloadIndex . '{padding:' . $payloadIndex . 'px}');
}
$manyPayloadHtml = '<main class="many-16">Consolidated</main>';
$manyPayloadOptions = array('static_css' => implode("\n", array_column($manyPayloads, 'content')), 'stylesheet_payloads' => $manyPayloads, 'skip_author_stylesheet_materialization' => true);
$manyPayloadCache = new HtmlTransformerAnalysisCache();
$manyPayloadShared = (new HtmlTransformer(analysisCache: $manyPayloadCache))->transform($manyPayloadHtml, $manyPayloadOptions)->toArray();
$manyPayloadIsolated = (new HtmlTransformer())->transform($manyPayloadHtml, array('static_css' => $manyPayloadOptions['static_css'], 'skip_author_stylesheet_materialization' => true))->toArray();
$assert($withoutDurations($manyPayloadIsolated) === $withoutDurations($manyPayloadShared), 'A safe stylesheet stream above the bounded payload window preserves byte-identical blocks and diagnostics.');
$assert(1 === $manyPayloadCache->styleBuilds && 0 === $manyPayloadCache->styleEvictions && 1 === count($manyPayloadCache->styles), 'A large safe stylesheet set is analyzed once as one bounded presentation stream.');

$artifactFiles = array('shared.css' => ':root{--brand:#123456}.card{display:grid;color:var(--brand)}@media (min-width:1px){.card{padding:1px}}');
for ( $index = 0; $index < $pageCount; ++$index ) {
    $path = 0 === $index ? 'index.html' : 'pages/' . $index . '.html';
    $artifactFiles[$path] = '<link rel="stylesheet" href="' . (0 === $index ? 'shared.css' : '../shared.css') . '"><style>.page-' . $index . '{padding:' . $index . 'px}</style><main class="card page-' . $index . '"><h1>Page ' . $index . '</h1></main>';
}
$artifact = array('entrypoint' => 'index.html', 'files' => $artifactFiles);
$cachedCompiler = new ArtifactCompiler();
$cachedPlan = $cachedCompiler->compile($artifact)->toArray();
$isolatedPlan = (new ArtifactCompiler(cacheHtmlAnalysis: false))->compile($artifact)->toArray();
$cachedSitePlan = $cachedPlan['source_reports']['wordpress_site_plan'] ?? array();
$isolatedSitePlan = $isolatedPlan['source_reports']['wordpress_site_plan'] ?? array();
$assert(array() !== $cachedSitePlan && array() !== $isolatedSitePlan, 'The repeated-CSS artifact must produce canonical WordPress site plans.');
$assert($withoutDurations($isolatedSitePlan) === $withoutDurations($cachedSitePlan), 'A repeated-CSS artifact must produce the same canonical WordPress site plan with cached and isolated stylesheet analysis.');
$artifactMetrics = $cachedCompiler->htmlAnalysisCacheMetrics();
$assert(($artifactMetrics['style_builds'] ?? 0) === $pageCount + 1 && ($artifactMetrics['style_hits'] ?? 0) >= $pageCount - 1 && ($artifactMetrics['style_bytes'] ?? 0) > 0, 'Artifact compiler exposes bounded source-payload cache build, hit, and byte counters.');
$assert($pageCount === ($artifactMetrics['stylesheet_asset_discoveries'] ?? null), 'A repeated-CSS artifact discovers each document stylesheet set once and reuses its occurrences for replay and site ordering: ' . json_encode($artifactMetrics));

$sequentialCompiler = new ArtifactCompiler();
$sequentialShared = $sequentialCompiler->prepareShared($artifact);
$sequentialPages = $sequentialCompiler->preparePages($artifact, $sequentialShared);
foreach ( $sequentialPages as $page ) {
    $sequentialCompiler->compilePreparedPages($sequentialShared, array($page));
}
$sequentialMetrics = $sequentialCompiler->htmlAnalysisCacheMetrics();
$assert(($sequentialMetrics['style_hits'] ?? 0) >= $pageCount - 1 && ($sequentialMetrics['author_hits'] ?? 0) >= $pageCount - 1, 'Sequential singleton page batches must retain immutable stylesheet analyses on the owning compiler.');

$byteBudgetCache = new HtmlTransformerAnalysisCache();
// Three style graphs cross 1 MiB; the larger author-selector graphs also
// exercise the oversized single-entry allowance.
$byteBudgetPayloads = array();
for ( $payloadIndex = 0; $payloadIndex < 3; ++$payloadIndex ) {
    $rules = array();
    for ( $ruleIndex = 0; $ruleIndex < 720; ++$ruleIndex ) {
        $rules[] = '.budget-' . $payloadIndex . '-noise-' . $ruleIndex . '{color:#123456;padding:1px;margin:2px}';
    }
    $rules[] = '.budget-' . $payloadIndex . '-target{color:blue}';
    $byteBudgetPayloads[] = implode('', $rules);
}
foreach ( $byteBudgetPayloads as $payloadIndex => $payload ) {
    (new HtmlTransformer(analysisCache: $byteBudgetCache))->transform('<main class="budget-' . $payloadIndex . '-target">Budget</main>', array('static_css' => $payload, 'skip_author_stylesheet_materialization' => true));
}
$rebuild = (new HtmlTransformer(analysisCache: $byteBudgetCache))->transform('<main class="budget-0-target">Budget</main>', array('static_css' => $byteBudgetPayloads[0], 'skip_author_stylesheet_materialization' => true))->toArray();
$isolatedRebuild = (new HtmlTransformer())->transform('<main class="budget-0-target">Budget</main>', array('static_css' => $byteBudgetPayloads[0], 'skip_author_stylesheet_materialization' => true))->toArray();
$assert($withoutDurations($isolatedRebuild) === $withoutDurations($rebuild), 'Byte-budget eviction rebuilds must preserve isolated canonical output.');
$styleBuildsBeforeReuse = $byteBudgetCache->styleBuilds;
$authorBuildsBeforeReuse = $byteBudgetCache->authorSelectorBuilds;
(new HtmlTransformer(analysisCache: $byteBudgetCache))->transform('<main class="budget-0-target">Budget again</main>', array('static_css' => $byteBudgetPayloads[0], 'skip_author_stylesheet_materialization' => true));
$assert($styleBuildsBeforeReuse === $byteBudgetCache->styleBuilds && $authorBuildsBeforeReuse === $byteBudgetCache->authorSelectorBuilds, 'A repeated oversized payload must hit its retained analysis instead of rebuilding it.');
$assert(1 === $byteBudgetCache->styleHits && 1 === $byteBudgetCache->authorSelectorHits, 'Oversized analysis reuse exposes the expected cross-page cache hits.');
$assert(count($byteBudgetPayloads) + 1 === $byteBudgetCache->styleBuilds && $byteBudgetCache->styleEvictions > 0, 'The byte-bound style LRU evicts the oldest payload and deterministically rebuilds it on a later miss.');
$assert($byteBudgetCache->styleBytes <= 17825792 && $byteBudgetCache->authorSelectorBytes <= 17825792, 'Each cache retains at most one 16 MiB oversized analysis plus the 1 MiB route-local budget.');
$assert($byteBudgetCache->styleBytes + $byteBudgetCache->styleEvictedBytes > 1048576 && $byteBudgetCache->authorSelectorEvictedBytes > 0, 'Eviction counters report analysis graphs beyond the retained 1 MiB byte budget.');
$assert($byteBudgetCache->authorSelectorBytes > 1048576, 'The repeated author-selector graph actually exceeds the regular cache budget.');

$selectorCache = new HtmlTransformerAnalysisCache();
$selectorHtml = '<style>.card{color:red}.card.featured[data-state="ready"]{color:green}.card .title{font-weight:700}.card.featured .title{color:blue}</style><section class="card featured" data-state="ready"><h2 class="title">One</h2></section><section class="card featured" data-state="ready"><h2 class="title">Two</h2></section>';
(new HtmlTransformer(analysisCache: $selectorCache))->transform($selectorHtml);
$assert(4 === $selectorCache->authorSelectorClassTokenBuilds, 'Author selector matching tokenizes each immutable source element class list once.');
$assert(8 === $selectorCache->authorSelectorClassTokenHits, 'Author selector matching reuses class tokens across repeated selector checks.');
$assert(6 === $selectorCache->authorSelectorAttributeReads, 'Author selector matching records cached common-attribute reads deterministically.');
$assert(4 === $selectorCache->authorSelectorMatchResultBuilds && $selectorCache->authorSelectorMatchResultHits >= 12, 'Author selector result lists are built once and reused by later discovery passes.');

$sourceSelectorCache = new HtmlTransformerAnalysisCache();
$sourceSelectorHtml = '<style>.card{display:grid;color:red}.card.primary{gap:1rem}.card[data-kind="primary"]{padding:1rem}</style><section class="card primary" data-kind="primary"><p>Repeated source selector matching</p></section>';
$sourceSelectorResult = (new HtmlTransformer(analysisCache: $sourceSelectorCache))->transform($sourceSelectorHtml)->toArray();
// An element's matching rules per collection are remembered, so a repeated
// request for the same element and collection reaches neither the candidate
// list nor the element-selector results again.
$assert(3 === $sourceSelectorCache->sourceSelectorMatchExecutions && 1 === $sourceSelectorCache->sourceSelectorMatchHits, 'Indexed general style resolution executes three matcher calls and reuses one repeated element-selector result.');
// Candidate lists are keyed by each element's selector signature, which
// reads its cached class tokens once more per element, the html root included
// (Automattic/blocks-engine#3102).
$assert(5 === $sourceSelectorCache->sourceSelectorClassTokenBuilds && 13 === $sourceSelectorCache->sourceSelectorClassTokenHits && 11 === $sourceSelectorCache->sourceSelectorAttributeReads, 'General style resolution reuses immutable class and common-attribute inputs.');
// Each group reads its cached position once more for the editor layer marks.
$assert(3 === $sourceSelectorCache->sourceStructuralDeclarationBuilds && 9 === $sourceSelectorCache->sourceStructuralDeclarationHits, 'Structural declaration resolution builds each source state once and reuses repeated element results.');
// Repeat lookups for an element and collection (the grid parent's static
// rules, the root's conditional rules) are answered by the matched-rule memo,
// so they never reach the candidate cache.
$assert(1 === ($sourceSelectorResult['metrics']['selector_match_cache_hits'] ?? null) && 3 === ($sourceSelectorResult['metrics']['selector_match_cache_misses'] ?? null) && 0 === ($sourceSelectorResult['metrics']['selector_match_cache_evictions'] ?? null) && 3 === ($sourceSelectorResult['metrics']['selector_match_cache_peak_entries'] ?? null) && 0 === ($sourceSelectorResult['metrics']['style_rule_candidate_cache_hits'] ?? null) && 10 === ($sourceSelectorResult['metrics']['style_rule_candidate_cache_misses'] ?? null), 'Transform metrics expose selector and candidate-cache hit, miss, eviction, and peak counters without changing canonical blocks.');

$candidateCache = new HtmlTransformerAnalysisCache();
$noiseRules = array();
for ( $index = 0; $index < 2; ++$index ) {
    $noiseRules[] = '.noise-' . $index . '{color:#111}';
}
$candidateHtml = '<style>' . implode('', array_merge($noiseRules, array( '.target{color:red}', 'article{padding:1px}', '.target{color:blue}' ) )) . '</style><section class="target">Indexed target</section>';
$candidateResult = (new HtmlTransformer(analysisCache: $candidateCache))->transform($candidateHtml)->toArray();
$assert('blue' === ($candidateResult['blocks'][0]['attrs']['style']['color']['text'] ?? ''), 'Rightmost class candidates preserve duplicate matching-key cascade order.');
$assert(2 === $candidateCache->sourceStyleCandidateRuleChecks && 4 === $candidateCache->sourceStyleCandidateRulesSkipped, 'Indexed collection checks two relevant rule candidates, and the rules whose classes are absent from the source never enter the index.');

// A generated sheet can scope every rule by container. A rule whose container is
// not above an element is answered without matching it, so compiling 40 scoped
// rows takes a few matches per row, not one per rule and row.
$scopedHtml = '<main>';
$scopedCss = '';
for ($index = 0; $index < 40; ++$index) {
    $scopedHtml .= '<section id="shelf-' . $index . '" class="row-' . $index . '"><p class="loaf">Loaf ' . $index . '</p></section>';
    $scopedCss .= '.row-' . $index . ' p{margin-top:' . $index . 'px}#shelf-' . $index . ' > p{padding-left:' . $index . 'px}';
}
$scopedCache = new HtmlTransformerAnalysisCache();
$scopedMarkup = (string) (new HtmlTransformer(analysisCache: $scopedCache))->transform($scopedHtml . '</main>', array('static_css' => $scopedCss))->toArray()['serialized_blocks'];
$assert(40 === substr_count($scopedMarkup, 'Loaf '), 'All container-scoped rows survive compilation.');
$executions = $scopedCache->sourceSelectorMatchExecutions;
$assert($executions <= 400, "Rules scoped to another container are not matched against 40 rows (got {$executions}).");

// Readers of both the resting and responsive cascades share the component
// match lists; the combined collection must not match the same rules again.
$combinedCache = new HtmlTransformerAnalysisCache();
$combined = (new HtmlTransformer(analysisCache: $combinedCache))->transform(
    '<div class="board">' . str_repeat('<p>Fresh loaf</p>', 30) . '</div>',
    array('static_css' => '@media(max-width:600px){.board p{color:blue}} .board p{color:red}')
)->toArray();
$assert(30 === substr_count($combined['serialized_blocks'], 'style="color:red">Fresh loaf'), 'All rows retain the resting color at the reference viewport.');
$combinedLookups = $combinedCache->sourceSelectorMatchHits + $combinedCache->sourceSelectorMatchExecutions;
$assert($combinedLookups <= 90, "Combined rule reads must reuse their component matches (got {$combinedLookups} selector lookups).");

$hiddenStateCache = new HtmlTransformerAnalysisCache();
$hiddenStateNoise = array();
for ( $index = 0; $index < 2; ++$index ) {
    $hiddenStateNoise[] = '.hidden-noise-' . $index . '{display:none}';
}
$hiddenStateResult = (new HtmlTransformer(analysisCache: $hiddenStateCache))->transform(
    '<main><section class="hidden-target">Retained content</section></main>',
    array('static_css' => implode('', $hiddenStateNoise) . '.hidden-target{opacity:0}')
)->toArray();
$hiddenStateFindings = $hiddenStateResult['source_reports']['html']['frozen_hidden_state'] ?? array();
$assert(array() !== $hiddenStateFindings && in_array('opacity:0', $hiddenStateFindings[0]['declarations'] ?? array(), true), 'Indexed hidden-state collection preserves canonical frozen-state findings.');
$assert(6 === $hiddenStateCache->sourceStyleCandidateRulesSkipped && 1 === $hiddenStateCache->sourceSelectorMatchExecutions, 'Hidden-state collection skips irrelevant rightmost-selector candidates, and rules whose classes are absent from the source never enter the index.');

// A generated sheet can key many elements with a shared class and distinct
// attribute values. Compiling it must not match every rule against every card.
$keyedHtml = '<main>';
$keyedCss = '';
for ($index = 0; $index < 40; ++$index) {
    $keyedHtml .= '<section class="card" data-key="item-' . $index . '">Card ' . $index . '</section>';
    $keyedCss .= '.card[data-key="item-' . $index . '"]{color:' . (0 === $index % 2 ? 'blue' : 'red') . '}';
}
$keyedResult = (new HtmlTransformer())->transform($keyedHtml . '</main>', array('static_css' => $keyedCss))->toArray();
$keyedMarkup = (string) $keyedResult['serialized_blocks'];
$assert(40 === substr_count($keyedMarkup, '>Card '), 'All attribute-keyed cards survive compilation.');
$reads = $keyedResult['metrics']['selector_match_cache_hits'] + $keyedResult['metrics']['selector_match_cache_misses'];
$assert($reads <= 240, "Exact attribute values bound selector reads for 40 cards (got {$reads}).");

// Equal-signature elements exercise repeated resolution, without requiring
// thousands of DOM nodes: those nodes all shared the same cache key anyway.
$pressureElementCount = 3;
$pressureHtml = '<main class="pressure">' . str_repeat('<p class="pressure">cache pressure</p>', $pressureElementCount) . '</main>';
$pressureOptions = array('static_css' => '.pressure{color:#123456}', 'skip_author_stylesheet_materialization' => true);
$pressureCache = new HtmlTransformerAnalysisCache();
$pressureResult = (new HtmlTransformer(analysisCache: $pressureCache))->transform($pressureHtml, $pressureOptions)->toArray();
$pressureIsolatedResult = (new HtmlTransformer())->transform($pressureHtml, $pressureOptions)->toArray();
$pressureMetrics = $pressureResult['metrics'];
$assert(
    $withoutObservationalMetrics($pressureResult) === $withoutObservationalMetrics($pressureIsolatedResult),
    'Repeated selector lookups preserve the full isolated transform envelope after observational metrics are excluded.'
);
// Match results and candidate lists are shared by signature. Repeated
// requests for the same element and collection skip both lookups.
$assert(
    2 === ($pressureMetrics['selector_match_cache_misses'] ?? null)
    && $pressureElementCount - 1 === ($pressureMetrics['selector_match_cache_hits'] ?? null)
    && 0 === ($pressureMetrics['selector_match_cache_evictions'] ?? null)
    && 2 === ($pressureMetrics['selector_match_cache_peak_entries'] ?? null)
    && $pressureElementCount + 2 === $pressureCache->sourceStructuralDeclarationBuilds
    // Media gallery lowering no longer resolves a subtree without an image
    // (#6789), so one repeated pass per paragraph is gone. The group reads
    // its cached position once more for the editor layer marks.
    && $pressureElementCount + 8 === $pressureCache->sourceStructuralDeclarationHits,
    'Read-only conversion retains selector and structural declaration results across repeated passes.'
);
$assert(
    9 === ($pressureMetrics['style_rule_candidate_cache_misses'] ?? null)
    && 3 * ($pressureElementCount - 1) === ($pressureMetrics['style_rule_candidate_cache_hits'] ?? null)
    && 0 === ($pressureMetrics['style_rule_candidate_cache_evictions'] ?? null)
    && 9 === ($pressureMetrics['style_rule_candidate_cache_peak_entries'] ?? null)
    && 2 === ($pressureMetrics['style_rule_candidate_cache_peak_rule_references'] ?? null),
    'Repeated equal-signature elements share one candidate list per collection instead of exceeding the candidate bounds.'
);

fwrite(STDOUT, "HTML transformer shared analysis cache passed\n");
