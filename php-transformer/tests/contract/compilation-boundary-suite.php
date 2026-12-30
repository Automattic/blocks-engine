<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\HtmlValidationOutcome;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatBridge;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\DiagnosticsCollector;

$boundaryHtml = '<html class="dark"><body><button class="theme-toggle-btn" aria-label="Toggle theme"><svg class="lucide lucide-sun" data-lucide="sun" viewBox="0 0 24 24"><path d="M12 1v2"></path></svg><span class="theme-toggle-label">Light Mode</span></button></body></html>';
$boundaryCss = '.dark .theme-toggle-btn{color:white}:root:not(.dark) .theme-toggle-btn{color:black}';
$boundaryResult = ( new HtmlTransformer() )->transform($boundaryHtml, array(
    'static_css' => $boundaryCss,
));
$boundaryEnvelope = $boundaryResult->toArray();
$boundaryOutput = $boundaryResult->blockCompilationOutput;
$assert(
    null !== $boundaryOutput
        && array() !== $boundaryOutput->generatedBlocks
        && $boundaryOutput->generatedBlocks === ($boundaryEnvelope['source_reports']['generated_blocks'] ?? null)
        && $boundaryOutput->runtimeIslands === ($boundaryEnvelope['source_reports']['runtime_islands'] ?? null)
        && $boundaryOutput->editabilityReport === ($boundaryEnvelope['source_reports']['editability_report'] ?? null),
    'HTML compilation retains artifact-required facts separately while source reports remain their compatible projection'
);
$boundaryArtifact = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => str_replace('<body>', '<head><link rel="stylesheet" href="site.css"></head><body>', $boundaryHtml),
        'site.css' => $boundaryCss,
    ),
))->toArray();
$assert(
    'success' === $boundaryArtifact['status']
        && count($boundaryArtifact['source_reports']['companion_plugin_payload']['blocks'] ?? array()) > 0
        && isset($boundaryArtifact['source_reports']['wordpress_site_plan']),
    'artifact compilation consumes the producer output to retain generated companions and a canonical block site plan'
);
$semanticRegionArtifact = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<!doctype html><html><body><main><section id="feature" class="feature"><div class="copy"><div class="rich"><h2>Editable heading</h2><img src="hero.jpg" alt="Hero"><nav><a href="/">Home</a></nav><form method="get" action="/"><label>Search <input type="search" name="s"></label><button type="submit">Send</button></form></div></div></section></main></body></html>',
        'hero.jpg' => 'image',
    ),
))->toArray();
$semanticRegionPageMarkup = (string) ($semanticRegionArtifact['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$assert(
    'success' === ($semanticRegionArtifact['status'] ?? '')
        && ! str_contains($semanticRegionPageMarkup, 'layout-shell')
        && 2 === substr_count($semanticRegionPageMarkup, '<!-- wp:group')
        && str_contains($semanticRegionPageMarkup, '"tagName":"section"')
        && str_contains($semanticRegionPageMarkup, '<div class="wp-block-group copy rich">')
        && str_contains($semanticRegionPageMarkup, 'Editable heading')
        && str_contains($semanticRegionPageMarkup, 'alt="Hero"')
        && str_contains($semanticRegionPageMarkup, '{{wordpress-site-plan:navigation:' . $semanticRegionArtifact['source_reports']['wordpress_site_plan']['menus'][0]['token'] . '}}')
        && str_contains($semanticRegionArtifact['source_reports']['wordpress_site_plan']['menus'][0]['block_markup'], '"label":"Home"')
        && str_contains($semanticRegionPageMarkup, '"label":"Search"')
        && str_contains($semanticRegionPageMarkup, '"buttonText":"Send"'),
    'artifact page serialization keeps unary semantic wrappers as native Groups around native heading, image, navigation, and form blocks'
);
$assert(
    array(
        'schema',
        'status',
        'components',
        'block_types',
        'source_reports',
        'blocks',
        'serialized_blocks',
        'documents',
        'assets',
        'diagnostics',
        'fallbacks',
        'provenance',
        'coverage',
        'context',
        'metrics',
    ) === array_keys($boundaryEnvelope),
    'internal block-compilation output does not change the public result-envelope keys or ordering'
);
$emptyCompilationOutput = \Automattic\BlocksEngine\PhpTransformer\Contract\BlockCompilationOutput::empty();
$assert(
    array() === $emptyCompilationOutput->sourceProvenance
        && array() === $emptyCompilationOutput->runtimeBlockPaths
        && array() === $emptyCompilationOutput->visualBlockPaths
        && 'not_evaluated' === $emptyCompilationOutput->validationOutcome->blockValidityStatus
        && array() === $emptyCompilationOutput->validationOutcome->blockValidityFindings,
    'uncomputed HTML compilation paths carry explicit empty and not-evaluated validation outcomes rather than manufactured validation proof'
);
$validationOutcomeResult = ( new HtmlTransformer() )->transform('<nav><a href="/one">One</a><a href="/two">Two</a></nav>');
$validationOutcome = $validationOutcomeResult->blockCompilationOutput->validationOutcome;
$validationOutcomeReports = $validationOutcomeResult->sourceReports;
$assert(
    $validationOutcome->blockValidityStatus === ($validationOutcomeReports['wp_block_validity']['status'] ?? null)
        && $validationOutcome->semanticParityStatus === ($validationOutcomeReports['semantic_parity']['status'] ?? null)
        && $validationOutcome->contentRoundTripStatus === ($validationOutcomeReports['content_round_trip']['status'] ?? null)
        && array_map(static fn (array $finding): string => $finding['code'], $validationOutcome->blockValidityFindings) === array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $validationOutcomeReports['wp_block_validity']['findings'] ?? array())
        && array_map(static fn (array $finding): string => $finding['code'], $validationOutcome->semanticParityFindings) === array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $validationOutcomeReports['semantic_parity']['findings'] ?? array())
        && $validationOutcome->semanticParityFindings === array_map(
            static fn (array $finding): array => array_intersect_key($finding, array_flip(array('code', 'summary', 'severity', 'selector'))),
            $validationOutcomeReports['semantic_parity']['findings'] ?? array()
        )
        && array_map(static fn (array $finding): string => $finding['code'], $validationOutcome->contentRoundTripFindings) === array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $validationOutcomeReports['content_round_trip']['findings'] ?? array()),
    'semantic evaluation directly supplies required diagnostic facts while its full report remains an identical projection'
);
$validationFailureOutcome = new HtmlValidationOutcome(
    blockValidityStatus: 'fail',
    blockValidityFindings: array(array('code' => 'invalid_save', 'summary' => null, 'severity' => 0, 'block_name' => false, 'path' => 12)),
    semanticParityStatus: 'fail',
    semanticParityFindings: array(array('code' => 'missing_landmark', 'severity' => null, 'selector' => 0)),
    contentRoundTripStatus: 'fail',
    contentRoundTripFindings: array(array('code' => 'invented_text', 'summary' => null, 'severity' => false, 'text' => array('unexpected')))
);
$validationFailureDiagnostics = (new DiagnosticsCollector())->collect('Example\\Transformer', array(), array(), array(), array(), array(), $validationFailureOutcome);
$validationDiagnosticsByCode = array_column($validationFailureDiagnostics, null, 'code');
$assert(
    'fail' === $validationFailureOutcome->blockValidityStatus
        && 'fail' === $validationFailureOutcome->semanticParityStatus
        && 'fail' === $validationFailureOutcome->contentRoundTripStatus
        && 'Generated block serialization may trigger WordPress block invalidity warnings.' === ($validationDiagnosticsByCode['wp_block_validity_invalid_save']['message'] ?? null)
        && 0 === ($validationDiagnosticsByCode['wp_block_validity_invalid_save']['severity'] ?? null)
        && false === ($validationDiagnosticsByCode['wp_block_validity_invalid_save']['block_name'] ?? null)
        && 12 === ($validationDiagnosticsByCode['wp_block_validity_invalid_save']['path'] ?? null)
        && 'Generated blocks differ from source semantic structure.' === ($validationDiagnosticsByCode['html_semantic_parity_missing_landmark']['message'] ?? null)
        && 'warning' === ($validationDiagnosticsByCode['html_semantic_parity_missing_landmark']['severity'] ?? null)
        && 0 === ($validationDiagnosticsByCode['html_semantic_parity_missing_landmark']['selector'] ?? null)
        && 'Generated block text does not appear in the source content.' === ($validationDiagnosticsByCode['html_content_round_trip_invented_text']['message'] ?? null)
        && false === ($validationDiagnosticsByCode['html_content_round_trip_invented_text']['severity'] ?? null)
        && array('unexpected') === ($validationDiagnosticsByCode['html_content_round_trip_invented_text']['text'] ?? null),
    'required validation outcomes preserve failure diagnostics, existing fallback messages, and mixed severity and location values without retaining verbose report evidence'
);
$notEvaluatedOutcome = HtmlValidationOutcome::fromValidationFacts('not_evaluated', array(), 'not_evaluated', array(), 'not_evaluated', array());
$notEvaluatedDiagnostics = (new DiagnosticsCollector())->collect('Example\\Transformer', array(), array(), array(), array(), array(), $notEvaluatedOutcome);
$assert(
    'not_evaluated' === $notEvaluatedOutcome->blockValidityStatus
        && 'not_evaluated' === $notEvaluatedOutcome->semanticParityStatus
        && 'not_evaluated' === $notEvaluatedOutcome->contentRoundTripStatus
        && array('html_to_blocks_core_slice') === array_column($notEvaluatedDiagnostics, 'code'),
    'missing validator reports remain explicitly not evaluated and do not emit manufactured validation diagnostics'
);
$validationEvidenceHtml = '<header>Header</header><nav><a href="/one">One</a></nav><main>Body</main><footer>Footer</footer>';
$defaultValidationEvidenceResult = (new HtmlTransformer())->transform($validationEvidenceHtml);
$fullValidationEvidenceResult = (new HtmlTransformer())->transform($validationEvidenceHtml, array('validation_evidence' => 'full'));
$compactValidationEvidenceResult = (new HtmlTransformer())->transform($validationEvidenceHtml, array('validation_evidence' => 'compact'));
$defaultValidationEvidence = $defaultValidationEvidenceResult->toArray();
$fullValidationEvidence = $fullValidationEvidenceResult->toArray();
$compactValidationEvidence = $compactValidationEvidenceResult->toArray();
$withoutDuration = static function (array $result): array {
    $stripDuration = static function (mixed $value) use (&$stripDuration): mixed {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['transform_duration_ms'], $value['step_timings']);
        foreach ($value as $key => $child) {
            $value[$key] = $stripDuration($child);
        }
        return $value;
    };
    $result = $stripDuration($result);
    return $result;
};
$compactSemanticParity = $compactValidationEvidence['source_reports']['semantic_parity'] ?? array();
$compactConversionSemanticParity = $compactValidationEvidence['source_reports']['conversion_report']['semantic_parity'] ?? array();
$fullSemanticParity = $fullValidationEvidence['source_reports']['semantic_parity'];
$fullSemanticEvaluation = new \Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\SemanticParityEvaluation(
    $fullSemanticParity['landmarks']['source'],
    $fullSemanticParity['landmarks']['blocks'],
    $fullSemanticParity['navigation_menus']['source'],
    $fullSemanticParity['navigation_menus']['blocks'],
    $fullSemanticParity['findings']
);
$assert($fullSemanticParity === $fullSemanticEvaluation->report(), 'existing no-argument semantic report projection retains the complete full default');
$assert(
    $withoutDuration($defaultValidationEvidence) === $withoutDuration($fullValidationEvidence),
    'explicit full validation evidence preserves the default envelope except transform duration'
);
$assert(
    $defaultValidationEvidence['blocks'] === $compactValidationEvidence['blocks']
        && $defaultValidationEvidence['diagnostics'] === $compactValidationEvidence['diagnostics']
        && $defaultValidationEvidence['source_reports']['wp_block_validity'] === $compactValidationEvidence['source_reports']['wp_block_validity']
        && $defaultValidationEvidence['source_reports']['content_round_trip'] === $compactValidationEvidence['source_reports']['content_round_trip']
        && $defaultValidationEvidence['source_reports']['semantic_parity']['status'] === ($compactSemanticParity['status'] ?? null)
        && $defaultValidationEvidence['source_reports']['semantic_parity']['findings'] === ($compactSemanticParity['findings'] ?? null)
        && array('detail' => 'compact', 'omitted' => array('landmarks', 'navigation_menus')) === ($compactSemanticParity['evidence'] ?? null)
        && !array_key_exists('landmarks', $compactSemanticParity)
        && !array_key_exists('navigation_menus', $compactSemanticParity)
        && $compactSemanticParity === $compactConversionSemanticParity
        && $defaultValidationEvidenceResult->blockCompilationOutput->validationOutcome == $compactValidationEvidenceResult->blockCompilationOutput->validationOutcome,
    'compact validation evidence omits only declared semantic inventories while preserving required validation facts'
);
$compactBridgeEvidence = (new FormatBridge())->convertResult($validationEvidenceHtml, 'html', 'blocks', array('validation_evidence' => 'compact'))->toArray();
$assert(
    'compact' === ($compactBridgeEvidence['source_reports']['semantic_parity']['evidence']['detail'] ?? null),
    'format bridge forwards compact validation evidence to HTML conversion'
);
$compactFragmentEvidence = (new ArtifactCompiler())->compileFragment($validationEvidenceHtml, 'fixture:compact-fragment', 'html', array('validation_evidence' => 'compact'))->toArray();
$assert(
    $compactBridgeEvidence['source_reports']['semantic_parity'] === $compactFragmentEvidence['source_reports']['semantic_parity'],
    'artifact compiler compileFragment forwards compact validation evidence to HTML conversion'
);
try {
    (new HtmlTransformer())->transform('<main>Invalid option</main>', array('validation_evidence' => 'summary'));
    $invalidValidationEvidenceRejected = false;
} catch (\InvalidArgumentException $exception) {
    $invalidValidationEvidenceRejected = 'validation_evidence must be "full" or "compact".' === $exception->getMessage();
}
$assert($invalidValidationEvidenceRejected, 'invalid validation evidence detail is rejected explicitly');
foreach (array(null, false, 1, array('compact')) as $invalidValidationEvidence) {
    try {
        (new HtmlTransformer())->transform('<main>Invalid option</main>', array('validation_evidence' => $invalidValidationEvidence));
        $invalidValidationEvidenceRejected = false;
    } catch (\InvalidArgumentException $exception) {
        $invalidValidationEvidenceRejected = 'validation_evidence must be "full" or "compact".' === $exception->getMessage();
    }
    $assert($invalidValidationEvidenceRejected, 'null and non-string validation evidence details are rejected explicitly');
}
$ownershipProvenance = array(
    array('block_path' => '0', 'editability_runtime_owned' => true),
    array('block_path' => '', 'editability_visual_owned' => true),
    array('block_path' => 1, 'editability_runtime_owned' => true),
    array('block_path' => '0.1', 'editability_runtime_owned' => true, 'editability_visual_owned' => true),
    array('block_path' => null, 'editability_runtime_owned' => true, 'editability_visual_owned' => true),
    array('block_path' => 'ignored', 'editability_runtime_owned' => false, 'editability_visual_owned' => false),
    'malformed',
);
$ownershipPaths = \Automattic\BlocksEngine\PhpTransformer\Contract\BlockCompilationOutput::editabilityOwnershipPaths($ownershipProvenance);
$ownershipOutput = new \Automattic\BlocksEngine\PhpTransformer\Contract\BlockCompilationOutput(sourceProvenance: $ownershipProvenance);
$assert(
    array('0', '0.1') === $ownershipPaths['runtime']
        && array('', '0.1') === $ownershipPaths['visual']
        && $ownershipPaths['runtime'] === $ownershipOutput->runtimeBlockPaths
        && $ownershipPaths['visual'] === $ownershipOutput->visualBlockPaths,
    'compiler ownership paths retain root and empty strings, reject malformed paths, and drive artifact handoff identically'
);

fwrite(STDOUT, "compilation-boundary contract passed.\n");
