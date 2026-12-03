<?php
declare(strict_types=1);

require_once __DIR__ . '/../fixtures/captured-components.php';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\ElementPresentationResolverFixture;
use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\Contract\EditabilityReport;
use Automattic\BlocksEngine\PhpTransformer\Contract\HtmlValidationOutcome;
use Automattic\BlocksEngine\PhpTransformer\Contract\VisualParityReportContract;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactNormalizer;
use Automattic\BlocksEngine\PhpTransformer\AssetAnalysis\ReferenceAnalyzer;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatAdapterInterface;
use Automattic\BlocksEngine\PhpTransformer\FormatBridge\FormatBridge;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\BlockFactory;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Diagnostics\DiagnosticsCollector;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Support\LinkUrlSanitizer;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\TableClassificationPolicy;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternContext;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognizerInterface;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognizerRegistry;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Patterns\PatternRecognitionResult;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\FontMaterialization\FontMaterializationPlanBuilder;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanView;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlanResolver;
use Automattic\BlocksEngine\PhpTransformer\StaticSite\MaterializationPlanBuilder;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\TypographyVisualProbe;
use Automattic\BlocksEngine\PhpTransformer\VisualParity\TypographyVisualProbeComparator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\BlockValidityValidator;
use Automattic\BlocksEngine\PhpTransformer\WordPress\CanonicalSaveShapeValidator;

if ( ! function_exists('serialize_blocks') ) {
    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    function serialize_blocks(array $blocks): string
    {
        $serialized = '';
        foreach ( $blocks as $block ) {
            $name         = $block['blockName'];
            $attrs        = empty($block['attrs']) ? '' : ' ' . json_encode($block['attrs'], JSON_UNESCAPED_SLASHES);
            $innerContent = $block['innerContent'] ?? array();
            $innerBlocks  = $block['innerBlocks'] ?? array();
            $inner        = '';

            foreach ( $innerContent as $part ) {
                if ( null === $part ) {
                    $inner .= serialize_blocks(array( array_shift($innerBlocks) ));
                    continue;
                }
                $inner .= $part;
            }

            $commentName = str_starts_with($name, 'core/') ? substr($name, 5) : $name;
            $serialized .= '<!-- wp:' . $commentName . $attrs . ' -->' . $inner . '<!-- /wp:' . $commentName . ' -->';
        }

        return $serialized;
    }
}

$assert = static function (bool $condition, string $message, string $detail = ''): void {
    if ( $condition ) {
        return;
    }

    fwrite(STDERR, 'FAIL: ' . $message . ('' !== $detail ? ' - ' . $detail : '') . PHP_EOL);
    exit(1);
};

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
$semanticShellArtifact = (new ArtifactCompiler())->compile(array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<!doctype html><html><body><main><section id="feature" class="feature"><div class="copy"><div class="rich"><h2>Editable heading</h2><img src="hero.jpg" alt="Hero"><nav><a href="/">Home</a></nav><form method="get" action="/"><label>Search <input type="search" name="s"></label><button type="submit">Send</button></form></div></div></section></main></body></html>',
        'hero.jpg' => 'image',
    ),
))->toArray();
$semanticShellPageMarkup = (string) ($semanticShellArtifact['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? '');
$assert(
    'success' === ($semanticShellArtifact['status'] ?? '')
        && 2 === substr_count($semanticShellPageMarkup, 'wp:custom/layout-shell')
        && 0 === substr_count($semanticShellPageMarkup, 'wp:group')
        && str_contains($semanticShellPageMarkup, '"tagName":"section"')
        && str_contains($semanticShellPageMarkup, '"tagName":"div"')
        && str_contains($semanticShellPageMarkup, 'Editable heading')
        && str_contains($semanticShellPageMarkup, 'alt="Hero"')
        && str_contains($semanticShellPageMarkup, '{{wordpress-site-plan:navigation:' . $semanticShellArtifact['source_reports']['wordpress_site_plan']['menus'][0]['token'] . '}}')
        && str_contains($semanticShellArtifact['source_reports']['wordpress_site_plan']['menus'][0]['block_markup'], '"label":"Home"')
        && str_contains($semanticShellPageMarkup, '"label":"Search"')
        && str_contains($semanticShellPageMarkup, '"buttonText":"Send"'),
    'artifact page serialization folds unary semantic wrappers into one layout shell while retaining native heading, image, navigation, and form blocks'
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

$videoResult = ( new HtmlTransformer() )->transform('<video src="hero.mp4" autoplay loop muted playsinline></video>')->toArray();
$assert(
    array(
        'autoplay'    => true,
        'loop'        => true,
        'muted'       => true,
        'playsInline' => true,
    ) === array_intersect_key($videoResult['blocks'][0]['attrs'] ?? array(), array_flip(array( 'autoplay', 'loop', 'muted', 'playsInline' ))),
    'video playback attributes should map to canonical core/video attributes'
);
$assert(
    str_contains($videoResult['blocks'][0]['innerHTML'] ?? '', '<video src="hero.mp4" autoplay="autoplay" loop="loop" muted="muted" playsinline="playsinline"></video>'),
    'video playback attributes should be preserved in native save markup'
);
$customHostVideoResult = ( new HtmlTransformer() )->transform('<media-host class="bg-video"><video class="player" src="hero.mp4" poster="hero.jpg" controls autoplay loop muted playsinline><track kind="captions" src="captions.vtt" srclang="en" label="English" default></video><div><img src="hero.jpg" alt=""></div></media-host>')->toArray();
$assert(
    'core/group' === ($customHostVideoResult['blocks'][0]['blockName'] ?? null)
        && 'bg-video' === ($customHostVideoResult['blocks'][0]['attrs']['className'] ?? null)
        && 'core/video' === ($customHostVideoResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null)
        && 'hero.jpg' === ($customHostVideoResult['blocks'][0]['innerBlocks'][0]['attrs']['poster'] ?? null)
        && array(array( 'kind' => 'captions', 'src' => 'captions.vtt', 'srcLang' => 'en', 'label' => 'English', 'default' => true )) === ($customHostVideoResult['blocks'][0]['innerBlocks'][0]['attrs']['tracks'] ?? null)
        && str_contains((string) ($customHostVideoResult['serialized_blocks'] ?? ''), '<track kind="captions" src="captions.vtt" srclang="en" label="English" default="default">')
        && array() === ($customHostVideoResult['fallbacks'] ?? array()),
    'a generic custom video host preserves its geometry wrapper and lowers its playable video to core/video'
);
$styledCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host style="display:block;width:320px;overflow:hidden;transform:scale(.9);border:1px solid red"><video src="hero.mp4"></video></media-host>')->toArray();
$assert(
    'core/group' === ($styledCustomVideoResult['blocks'][0]['blockName'] ?? null)
        && 'core/video' === ($styledCustomVideoResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null)
        && str_starts_with((string) ($styledCustomVideoResult['blocks'][0]['attrs']['className'] ?? ''), 'be-inline-geometry-')
        && '1px' === ($styledCustomVideoResult['blocks'][0]['attrs']['style']['border']['width'] ?? null)
        && ! str_contains((string) ($styledCustomVideoResult['serialized_blocks'] ?? ''), '<!-- wp:html'),
    'styled custom video hosts retain their wrapper presentation around editable core/video'
);
$ambiguousCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="hero.mp4"></video><video src="trailer.mp4"></video></media-host>')->toArray();
$assert(
    'core/video' !== ($ambiguousCustomVideoResult['blocks'][0]['blockName'] ?? null)
        && ! str_contains((string) ($ambiguousCustomVideoResult['serialized_blocks'] ?? ''), '<!-- wp:html'),
    'ambiguous custom media hosts remain typed gaps rather than raw HTML'
);
$unsafeCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="javascript:alert(1)" poster="hero.jpg"></video></media-host>')->toArray();
$assert(
    'core/video' !== ($unsafeCustomVideoResult['blocks'][0]['blockName'] ?? null),
    'custom video hosts with an unsafe source remain unpromoted'
);
$meaningfulCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="hero.mp4" poster="hero.jpg"></video><div aria-hidden="true">Poster label</div></media-host>')->toArray();
$assert(
    'media-host' === ($meaningfulCustomVideoResult['fallbacks'][0]['tag'] ?? null)
        && str_contains((string) ($meaningfulCustomVideoResult['fallbacks'][0]['html'] ?? ''), 'Poster label'),
    'aria-hidden alone does not discard meaningful custom video descendants'
);
$ariaHiddenPosterCustomVideoResult = ( new HtmlTransformer() )->transform('<media-host><video src="hero.mp4" poster="hero.jpg"></video><img src="hero.jpg" alt="" aria-hidden="true"></media-host>')->toArray();
$assert(
    str_starts_with((string) ($ariaHiddenPosterCustomVideoResult['blocks'][0]['blockName'] ?? ''), 'custom/')
        && str_contains((string) ($ariaHiddenPosterCustomVideoResult['blocks'][0]['attrs']['content'] ?? ''), 'aria-hidden="true"'),
    'aria-hidden poster media remains preserved instead of being discarded as redundant'
);
$accessibleCustomVideoHostResult = ( new HtmlTransformer() )->transform('<media-host aria-label="Featured video"><video src="hero.mp4"></video></media-host>')->toArray();
$assert(
    'media-host' === ($accessibleCustomVideoHostResult['fallbacks'][0]['tag'] ?? null)
        && str_contains((string) ($accessibleCustomVideoHostResult['fallbacks'][0]['html'] ?? ''), 'aria-label="Featured video"'),
    'accessible custom video hosts remain preserved when their wrapper semantics cannot be represented by core/group'
);

$runtimeMediaMaskFixture = file_get_contents(dirname(__DIR__) . '/fixtures/unsupported-runtime-media-mask.html');
$runtimeMediaMaskResult = ( new HtmlTransformer() )->transform((string) $runtimeMediaMaskFixture)->toArray();
$runtimeMediaMaskMarkup = (string) ($runtimeMediaMaskResult['serialized_blocks'] ?? '');
$runtimeMediaMaskFallback = $runtimeMediaMaskResult['fallbacks'][0] ?? array();
$runtimeMediaMaskReportFallback = $runtimeMediaMaskResult['source_reports']['conversion_report']['fallback_diagnostics'][0] ?? array();
$assert(
    'runtime-slideshow' === ($runtimeMediaMaskFallback['tag'] ?? null)
        && 'runtime_media_mask' === ($runtimeMediaMaskFallback['dependent_losses'][0]['relationship'] ?? null)
        && 'omitted' === ($runtimeMediaMaskFallback['dependent_losses'][0]['disposition'] ?? null)
        && ($runtimeMediaMaskFallback['dependent_losses'] ?? null) === ($runtimeMediaMaskReportFallback['dependent_losses'] ?? null),
    'unsupported runtime media records its adjacent decorative mask as an explicit dependent loss'
);
$assert(
    ! str_contains($runtimeMediaMaskMarkup, '334.611')
        && str_contains($runtimeMediaMaskMarkup, 'Quality one')
        && str_contains($runtimeMediaMaskMarkup, 'Quality two')
        && str_contains($runtimeMediaMaskMarkup, 'Quality three'),
    'a dependent mask is omitted without discarding independent sibling labels'
);
$assert(
    1 === count(array_filter($runtimeMediaMaskResult['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? null)))
        && str_contains($runtimeMediaMaskMarkup, '<img src="assets/materialized-svg/')
        && str_contains(implode("\n", array_column($runtimeMediaMaskResult['assets'] ?? array(), 'content')), 'Independent mark'),
    'an independent labeled SVG still follows the normal native image materialization path'
);

$responsiveImageResult = ( new HtmlTransformer() )->transform('<img src="hero.jpg" srcset="hero.jpg 1x, hero-2x.jpg 2x" sizes="100vw" alt="Hero">')->toArray();
$assert(
    'core/image' === ($responsiveImageResult['blocks'][0]['blockName'] ?? null)
        && 'hero.jpg 1x, hero-2x.jpg 2x' === ($responsiveImageResult['blocks'][0]['attrs']['metadata']['blocksEngineImageSelection']['srcset'] ?? null)
        && '100vw' === ($responsiveImageResult['blocks'][0]['attrs']['metadata']['blocksEngineImageSelection']['sizes'] ?? null)
        && array() === ($responsiveImageResult['fallbacks'] ?? array()),
    'a density family whose src is its 1x candidate lowers to core/image and retains its authored selection'
);
$customImageResult = ( new HtmlTransformer() )->transform('<media-image id="hero" class="media-frame"><img class="photo" src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP" data-src="hero.jpg" srcset="hero-small.jpg 340w, hero.jpg 680w" sizes="100vw" alt="Hero"></media-image>')->toArray();
$assert(
    'custom/responsive-media' === ($customImageResult['blocks'][0]['blockName'] ?? null)
        && str_contains((string) ($customImageResult['blocks'][0]['attrs']['content'] ?? ''), 'id="hero"')
        && str_contains((string) ($customImageResult['blocks'][0]['attrs']['content'] ?? ''), 'srcset="hero-small.jpg 340w, hero.jpg 680w"')
        && array() === ($customImageResult['fallbacks'] ?? array()),
    'image-only custom elements with identity and responsive source semantics remain responsive media'
);
$selectorBoundaryCustomElementResult = ( new HtmlTransformer() )->transform(
    '<style>.menu-host .menu-nav .menu-items{width:100%}.menu-items li{display:inline-block}</style><menu-host class="menu-host" data-mode="desktop"><nav class="menu-nav"><ul class="menu-items" style="text-align:right"><li>Home</li><li>About</li></ul></nav></menu-host>'
)->toArray();
$selectorBoundaryCustomElementMarkup = (string) ($selectorBoundaryCustomElementResult['serialized_blocks'] ?? '');
$selectorBoundaryCustomElementCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $selectorBoundaryCustomElementResult['assets'] ?? array()));
$assert(
    str_contains($selectorBoundaryCustomElementMarkup, '<!-- wp:custom/layout-shell')
        && str_contains($selectorBoundaryCustomElementMarkup, '<div class="menu-host" data-mode="desktop"><nav class="menu-nav">')
        && str_contains($selectorBoundaryCustomElementMarkup, '<!-- wp:list')
        && str_contains($selectorBoundaryCustomElementCss, 'text-align:right')
        && ! str_contains($selectorBoundaryCustomElementMarkup, '<!-- wp:html'),
    'static custom-element wrappers retain block display, selector boundaries, and alignment around editable blocks'
);
$dimensionedCustomImageResult = ( new HtmlTransformer() )->transform('<media-image style="display:block"><img src="hero.jpg" style="width:320px;height:281px;object-fit:cover" width="1951" height="1951" alt="Hero"></media-image>')->toArray();
$assert(
    str_contains((string) ($dimensionedCustomImageResult['serialized_blocks'] ?? ''), 'style="object-fit:cover;width:320px;height:281px"')
        && ! str_contains((string) ($dimensionedCustomImageResult['serialized_blocks'] ?? ''), 'width:1951px'),
    'explicit display dimensions override intrinsic HTML dimensions and serialize as valid CSS lengths'
);
$linkedDimensionedImageResult = ( new HtmlTransformer() )->transform('<a href="/profile"><img src="avatar.jpg" style="width:44px;height:44px" width="44" height="44" alt="Profile"></a>')->toArray();
$assert(
    'core/image' === ($linkedDimensionedImageResult['blocks'][0]['blockName'] ?? null)
        && '/profile' === ($linkedDimensionedImageResult['blocks'][0]['attrs']['href'] ?? null)
        && str_contains((string) ($linkedDimensionedImageResult['serialized_blocks'] ?? ''), 'style="width:44px;height:44px"'),
    'linked images use core/image while preserving native links and authored geometry'
);
$visualLayerImageResult = ( new HtmlTransformer() )->transform('<style>.media-column{position:relative}.visual-layer{position:absolute}</style><div class="media-column"><div class="visual-layer"><media-image><img src="hero.jpg" style="width:320px;height:281px" width="320" height="281" alt="Hero"></media-image></div></div>')->toArray();
$visualLayerImageCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $visualLayerImageResult['assets'] ?? array()));
// Render-safe geometry wrappers now fold into a shell without losing their CSS.
$assert(
    str_contains((string) ($visualLayerImageResult['serialized_blocks'] ?? ''), '<!-- wp:custom/layout-shell')
        && str_contains($visualLayerImageCss, 'min-height:281px')
        && str_contains($visualLayerImageCss, 'position:relative'),
    'a media-only container retains intrinsic height when its visual layer is out of flow'
);
$staticVisualMediaWrapperResult = ( new HtmlTransformer() )->transform('<style>.visual-layer{position:absolute}</style><div class="media-shell"><div class="visual-layer"><media-image><img src="hero.jpg" style="width:320px;height:281px" width="320" height="281" alt="Hero"></media-image></div></div>')->toArray();
$staticVisualMediaWrapperCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $staticVisualMediaWrapperResult['assets'] ?? array()));
// The geometry carrier stays on the native outer group.
$staticVisualMediaWrapperClass = (string) ($staticVisualMediaWrapperResult['blocks'][0]['attrs']['className'] ?? '');
preg_match('/(?:^|\s)(be-inline-geometry-[a-f0-9]+)(?:\s|$)/', $staticVisualMediaWrapperClass, $staticVisualMediaWrapperCarrier);
$assert(
    isset($staticVisualMediaWrapperCarrier[1])
        && str_contains($staticVisualMediaWrapperCss, 'min-height:281px')
        && ! preg_match('/\.' . preg_quote($staticVisualMediaWrapperCarrier[1], '/') . '\{[^}]*position:relative/', $staticVisualMediaWrapperCss),
    'a source-static visual media wrapper reserves intrinsic height without changing the absolute child containing block'
);
$stickyVisualLayerImageResult = ( new HtmlTransformer() )->transform('<style>.media-column{position:relative}.visual-layer{position:absolute}.sticky-image{position:sticky}</style><div class="media-column"><div class="visual-layer"><media-image class="sticky-image"><img src="hero.jpg" style="width:320px;height:281px" width="320" height="281" alt="Hero"></media-image></div><div class="content"><p>Caption establishes the section height.</p></div></div>')->toArray();
$stickyVisualLayerImageCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $stickyVisualLayerImageResult['assets'] ?? array()));
$assert(
    ! str_contains($stickyVisualLayerImageCss, 'min-height:281px'),
    'an absolute visual layer does not impose its image height when normal-flow content already establishes the section height'
);
$customPictureResult = ( new HtmlTransformer() )->transform('<media-image><picture><source media="(min-width: 800px)" srcset="hero-large.jpg 1200w"><img src="hero.jpg" alt="Hero"></picture></media-image>')->toArray();
$assert(
    'custom/responsive-media' === ($customPictureResult['blocks'][0]['blockName'] ?? null)
        && str_contains($customPictureResult['blocks'][0]['attrs']['content'] ?? '', '<media-image><picture>')
        && str_contains($customPictureResult['blocks'][0]['attrs']['content'] ?? '', 'media="(min-width: 800px)" srcset="hero-large.jpg 1200w"')
        && array() === ($customPictureResult['fallbacks'] ?? array()),
    'custom image wrappers preserve picture source selection in the reusable editable companion block'
);
$responsiveSrcsetSanitization = ( new HtmlTransformer() )->transform('<picture><source srcset="javascript:alert(1) 1x, safe.webp 2x"><img src="hero.jpg" srcset="data:image/png;base64,aGVsbG8= 1x, blob:https://example.com/id 2x, hero-2x.jpg 3x"></picture>')->toArray();
$responsiveSrcsetMarkup = (string) ($responsiveSrcsetSanitization['serialized_blocks'] ?? '');
$assert(
    str_contains($responsiveSrcsetMarkup, 'safe.webp 2x')
        && str_contains($responsiveSrcsetMarkup, 'data:image/png;base64,aGVsbG8= 1x')
        && str_contains($responsiveSrcsetMarkup, 'hero-2x.jpg 3x')
        && ! str_contains($responsiveSrcsetMarkup, 'javascript:')
        && ! str_contains($responsiveSrcsetMarkup, 'blob:'),
    'responsive core/html fallback strips unsafe srcset candidates while retaining safe URLs and descriptors'
);
$styledGenericFigure = (new HtmlTransformer())->transform('<style>.cap{font-weight:600;color:#715f53}</style><main><figure><div>Intro</div><figcaption class="cap">Pat Q.</figcaption></figure></main>')->toArray();
$assert(
    'cap' === ($styledGenericFigure['blocks'][0]['innerBlocks'][1]['attrs']['className'] ?? null),
    'generic figure caption paragraph retains its presentation class'
);
$responsiveGallery = ( new HtmlTransformer() )->transform('<div class="gallery"><figure><img src="one.jpg" srcset="one-2x.jpg 2x"></figure><figure><img src="two.jpg"></figure></div>')->toArray();
$assert(
    'core/group' === ($responsiveGallery['blocks'][0]['blockName'] ?? null)
        && array('core/image', 'core/image') === array_column($responsiveGallery['blocks'][0]['innerBlocks'] ?? array(), 'blockName')
        && array() === ($responsiveGallery['source_reports']['generated_blocks'] ?? array())
        && array() === ($responsiveGallery['fallbacks'] ?? array())
        && 'one-2x.jpg 2x' === ($responsiveGallery['blocks'][0]['innerBlocks'][0]['attrs']['metadata']['blocksEngineImageSelection']['srcset'] ?? null)
        && str_contains((string) ($responsiveGallery['serialized_blocks'] ?? ''), '"srcset":"one-2x.jpg 2x"')
        && ! str_contains((string) ($responsiveGallery['serialized_blocks'] ?? ''), 'custom/responsive-media')
        && ! str_contains((string) ($responsiveGallery['serialized_blocks'] ?? ''), '<!-- wp:html'),
    'responsive gallery figures lower to native editable images with serialized source selection and no companions or fallbacks'
);
$carouselSource = '<div class="service-carousel"><button aria-label="Previous slide">Previous</button><div role="list"><div role="listitem" aria-label="Back pain"><img src="back.jpg" alt="Back pain"><div class="title">Back pain</div><div class="description">Treatment for back pain.</div></div><div role="listitem" aria-label="Sciatica"><img src="sciatica.jpg" alt="Sciatica"><div class="title">Sciatica</div><div class="description">Treatment for sciatica.</div></div></div><button aria-label="Next slide">Next</button><div class="expanded-gallery"><div role="list"><div role="listitem"><img src="back-expanded.jpg" alt="Back pain expanded"></div><div role="listitem"><img src="sciatica-expanded.jpg" alt="Sciatica expanded"></div></div></div></div>';
$carouselResult = ( new HtmlTransformer() )->transform($carouselSource)->toArray();
$carouselBlock = $carouselResult['blocks'][0] ?? array();
$carouselMarkup = (string) ($carouselResult['serialized_blocks'] ?? '');
$carouselDefinitions = $carouselResult['source_reports']['generated_blocks'] ?? array();
$assert(
    'custom/authored-carousel' === ($carouselBlock['blockName'] ?? null)
        && 2 === count($carouselBlock['innerBlocks'] ?? array())
        && 'core/image' === ($carouselBlock['innerBlocks'][0]['blockName'] ?? null)
        && str_contains($carouselMarkup, 'back.jpg')
        && str_contains($carouselMarkup, 'sciatica.jpg')
        && str_contains($carouselMarkup, 'Treatment for back pain.')
        && ! str_contains($carouselMarkup, 'back-expanded.jpg')
        && ! str_contains($carouselMarkup, 'expanded-gallery'),
    'bounded carousel topology lowers one primary ordered rail to editable native slide blocks'
);
$assert(
    1 === count($carouselDefinitions)
        && 'authored-carousel' === ($carouselDefinitions[0]['name'] ?? null)
        && 'file:./view.js' === ($carouselDefinitions[0]['block_json']['viewScriptModule'] ?? null)
        && true === ($carouselDefinitions[0]['block_json']['supports']['interactivity'] ?? null)
        && str_contains((string) ($carouselDefinitions[0]['view_js'] ?? ''), "store( 'blocks-engine/carousel'")
        && isset($carouselDefinitions[0]['assets']['style.css']),
    'bounded carousel projection carries one generic editor block with scoped frontend behavior'
);
$staticGalleryResult = ( new HtmlTransformer() )->transform('<div class="service-gallery"><div role="list"><div role="listitem"><img src="one.jpg" alt="One"></div><div role="listitem"><img src="two.jpg" alt="Two"></div></div></div>')->toArray();
$assert(
    'custom/authored-carousel' !== ($staticGalleryResult['blocks'][0]['blockName'] ?? null),
    'an ordered image collection without previous and next controls is not promoted to an interactive carousel'
);
$themeToggleSource = '<html class="dark"><body><button class="theme-toggle-btn" aria-label="Toggle theme"><svg class="lucide lucide-sun" data-lucide="sun" viewBox="0 0 24 24"><path d="M12 1v2"></path></svg><span class="theme-toggle-label">Light Mode</span></button></body></html>';
$themeToggleResult = (new HtmlTransformer())->transform($themeToggleSource, array('static_css' => '.dark .theme-toggle-btn{color:white}:root:not(.dark) .theme-toggle-btn{color:black}'))->toArray();
$themeToggleDefinition = $themeToggleResult['source_reports']['generated_blocks'][0] ?? array();
$assert(
    'custom/theme-toggle' === ($themeToggleResult['blocks'][0]['blockName'] ?? null)
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), 'theme-toggle-btn')
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), '<svg')
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), '<path d="M12 1v2"></path>')
        && str_contains((string) ($themeToggleResult['serialized_blocks'] ?? ''), 'lucide-moon')
        && 'file:./view.js' === ($themeToggleDefinition['block_json']['viewScriptModule'] ?? null)
        && array('@wordpress/interactivity') === ($themeToggleDefinition['script_dependencies']['view.js'] ?? null),
    'corroborated dark-root theme controls lower to an editable companion with preserved authored markup and an Interactivity API runtime asset'
);
$themeToggleWithoutLightState = (new HtmlTransformer())->transform($themeToggleSource, array('static_css' => '.dark .theme-toggle-btn{color:white}'))->toArray();
$assert(
    'custom/theme-toggle' !== ($themeToggleWithoutLightState['blocks'][0]['blockName'] ?? null),
    'theme-looking buttons without both root CSS states remain ordinary buttons'
);

$referenceAnalyzer = new ReferenceAnalyzer();
$htmlCandidates = $referenceAnalyzer->htmlReferenceCandidates('<a href="about.html">About</a><img src="assets/logo.png" alt="Logo">', 'index.html');
$assert('href' === ($htmlCandidates[0]['attribute'] ?? ''), 'reference analyzer extracts HTML href references');
$assert('about.html' === ($htmlCandidates[0]['url'] ?? ''), 'reference analyzer preserves HTML href URL values');
$assert('src' === ($htmlCandidates[1]['attribute'] ?? ''), 'reference analyzer extracts HTML src references');
$assert('assets/logo.png' === ($htmlCandidates[1]['url'] ?? ''), 'reference analyzer preserves HTML src URL values');

$cssCandidates = $referenceAnalyzer->cssReferenceCandidates('@import "fonts/fonts.css"; body{background:url("../assets/paper.png")} @font-face{font-family:"Fixture Sans";src:url("FixtureSans.woff2") format("woff2")}', 'theme/site.css');
$assert('css-import' === ($cssCandidates[0]['context'] ?? ''), 'reference analyzer extracts CSS @import references');
$assert('fonts/fonts.css' === ($cssCandidates[0]['url'] ?? ''), 'reference analyzer preserves CSS @import URL values');
$assert('css-url' === ($cssCandidates[1]['context'] ?? ''), 'reference analyzer extracts CSS url() references');
$assert('../assets/paper.png' === ($cssCandidates[1]['url'] ?? ''), 'reference analyzer preserves CSS url() values');
$assert('css-font-face' === ($cssCandidates[2]['context'] ?? ''), 'reference analyzer marks @font-face url() references');
$assert('FixtureSans.woff2' === ($cssCandidates[2]['url'] ?? ''), 'reference analyzer preserves @font-face local font references');

$referenceReports = $referenceAnalyzer->referenceReports(array(
    array('path' => 'index.html', 'kind' => 'html', 'content' => '<a href="about.html">About</a><img src="assets/logo.png" alt="Logo">', 'binary' => false),
    array('path' => 'about.html', 'kind' => 'html', 'content' => '<h1>About</h1>', 'binary' => false),
    array('path' => 'theme/site.css', 'kind' => 'css', 'content' => '@import "fonts/fonts.css"; body{background:url("../assets/paper.png")} @font-face{font-family:"Fixture Sans";src:url("FixtureSans.woff2") format("woff2")}', 'binary' => false),
    array('path' => 'theme/fonts/fonts.css', 'kind' => 'css', 'content' => '', 'binary' => false, 'mime_type' => 'text/css', 'role' => 'style', 'bytes' => 0),
    array('path' => 'assets/logo.png', 'kind' => 'image', 'content_base64' => base64_encode('logo'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 4),
    array('path' => 'assets/paper.png', 'kind' => 'image', 'content_base64' => base64_encode('paper'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 5),
    array('path' => 'theme/FixtureSans.woff2', 'kind' => 'font', 'content_base64' => base64_encode('font'), 'binary' => true, 'mime_type' => 'font/woff2', 'role' => 'asset', 'bytes' => 4),
));
$assert('about.html' === ($referenceReports['internal_links'][0]['target_path'] ?? ''), 'reference analyzer assembles HTML href internal link reports');
$assert('assets/logo.png' === ($referenceReports['asset_references'][0]['asset_path'] ?? ''), 'reference analyzer assembles HTML src asset reference reports');
$assert('theme/fonts/fonts.css' === ($referenceReports['asset_references'][1]['asset_path'] ?? ''), 'reference analyzer assembles CSS @import asset reference reports');
$assert('assets/paper.png' === ($referenceReports['asset_references'][2]['asset_path'] ?? ''), 'reference analyzer resolves CSS url() reports relative to source CSS');
$assert('theme/FixtureSans.woff2' === ($referenceReports['asset_references'][3]['asset_path'] ?? ''), 'reference analyzer assembles @font-face local font reference reports');
$assert(2 === count($referenceReports['image_references']), 'reference analyzer projects HTML and CSS image asset references');
$assert('assets/paper.png' === ($referenceReports['image_references'][1]['asset_path'] ?? ''), 'reference analyzer projects CSS background images into image references');
$assert('css-url' === ($referenceReports['image_references'][1]['context'] ?? ''), 'reference analyzer preserves CSS background image context');

$imageReferenceReports = $referenceAnalyzer->referenceReports(array(
    array('path' => 'pages/index.html', 'kind' => 'html', 'content' => '<picture><source srcset="../assets/hero-small.png 480w, ../assets/hero-large.png 960w"><img src="../assets/logo.png" srcset="../assets/logo@2x.png 2x" alt="Logo"></picture><section style="background-image:url(../assets/panel.png)"></section><svg><image href="../assets/vector.png"></image></svg>', 'binary' => false),
    array('path' => 'assets/hero-small.png', 'kind' => 'image', 'content_base64' => base64_encode('small'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 5),
    array('path' => 'assets/hero-large.png', 'kind' => 'image', 'content_base64' => base64_encode('large'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 5),
    array('path' => 'assets/logo.png', 'kind' => 'image', 'content_base64' => base64_encode('logo'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 4),
    array('path' => 'assets/logo@2x.png', 'kind' => 'image', 'content_base64' => base64_encode('retina'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 6),
    array('path' => 'assets/panel.png', 'kind' => 'image', 'content_base64' => base64_encode('panel'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 5),
    array('path' => 'assets/vector.png', 'kind' => 'image', 'content_base64' => base64_encode('vector'), 'binary' => true, 'mime_type' => 'image/png', 'role' => 'asset', 'bytes' => 6),
));
$assert(6 === count($imageReferenceReports['image_references']), 'image reference analysis reports src, srcset, inline background, picture source, and SVG image href references');
$assert('source' === ($imageReferenceReports['image_references'][0]['element'] ?? ''), 'image reference analysis reports picture source elements');
$assert('srcset' === ($imageReferenceReports['image_references'][0]['attribute'] ?? ''), 'image reference analysis preserves srcset attributes');
$assert('assets/hero-small.png' === ($imageReferenceReports['image_references'][0]['asset_path'] ?? ''), 'image reference analysis resolves source srcset paths relative to the HTML document');
$assert('inline-style' === ($imageReferenceReports['image_references'][4]['context'] ?? ''), 'image reference analysis reports inline CSS background image references');
$assert('assets/panel.png' === ($imageReferenceReports['image_references'][4]['asset_path'] ?? ''), 'image reference analysis resolves inline style image paths relative to the HTML document');
$assert('image' === ($imageReferenceReports['image_references'][5]['element'] ?? ''), 'image reference analysis reports SVG image href elements');
$assert('assets/vector.png' === ($imageReferenceReports['image_references'][5]['asset_path'] ?? ''), 'image reference analysis resolves SVG image href paths relative to the HTML document');

$assertNormalizedFallbackDiagnostic = static function (array $diagnostic, string $code, string $severity, string $runtimeRequirement, string $suggestedPrimitive, string $conversionClassification = '') use ($assert): void {
    $assert($code === ($diagnostic['diagnostic_code'] ?? ''), "conversion report exposes {$code} diagnostic code");
    $assert($severity === ($diagnostic['severity'] ?? ''), "conversion report exposes {$code} severity");
    if ( '' !== $conversionClassification ) {
        $assert($conversionClassification === ($diagnostic['conversion_classification'] ?? ''), "conversion report exposes {$code} conversion classification");
        $assert(isset($diagnostic['preservation_strategy']) && '' !== $diagnostic['preservation_strategy'], "conversion report exposes {$code} preservation strategy");
    }
    $assert($runtimeRequirement === ($diagnostic['runtime_requirement'] ?? ''), "conversion report exposes {$code} runtime requirement");
    $assert(isset($diagnostic['recoverability']) && '' !== $diagnostic['recoverability'], "conversion report exposes {$code} recoverability");
    $assert(isset($diagnostic['actionability']) && '' !== $diagnostic['actionability'], "conversion report exposes {$code} actionability");
    $assert($suggestedPrimitive === ($diagnostic['suggested_primitive'] ?? ''), "conversion report exposes {$code} suggested primitive");
    $assert(isset($diagnostic['materialization_hint']) && '' !== $diagnostic['materialization_hint'], "conversion report exposes {$code} materialization hint");
};

$assertInvalidCanonicalEnvelope = static function (array $result, string $expectedMessage, string $message, bool $requireMaterializationPlan = false) use ($assert): void {
    try {
        TransformerResult::assertCanonicalEnvelope($result, $requireMaterializationPlan);
    } catch ( \InvalidArgumentException $exception ) {
        $assert(str_contains($exception->getMessage(), $expectedMessage), $message, $exception->getMessage());
        return;
    }

    $assert(false, $message, 'Canonical envelope validation unexpectedly passed.');
};

$visualParityFixture = array(
    'schema'     => VisualParityReportContract::FIXTURE_SCHEMA,
    'name'       => 'visual-parity-contract-fixture',
    'source'     => array('html_path' => 'source/index.html', 'renderer' => 'playwright'),
    'target'     => array('url' => 'https://example.test/', 'renderer' => 'wordpress'),
    'viewports'  => array(
        array('id' => 'mobile', 'width' => 390, 'height' => 844),
        array('id' => 'desktop', 'width' => 1440, 'height' => 1000),
    ),
    'capture'    => array(
        array('kind' => 'button', 'selector' => '.hero .button'),
        array('kind' => 'menu', 'selector' => 'nav'),
        array('kind' => 'card', 'selector' => '.feature-card'),
        array('kind' => 'form', 'selector' => 'form'),
    ),
    'matchers'   => array(
        array('kind' => 'selector', 'source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'min_confidence' => 0.9),
    ),
    'thresholds' => array('max_mismatch_percent' => 0.5, 'max_style_deltas' => 4, 'min_match_confidence' => 0.75, 'severity_gate' => 'error'),
);
VisualParityReportContract::assertFixture($visualParityFixture);

$visualParityReport = array(
    'schema'                => VisualParityReportContract::REPORT_SCHEMA,
    'status'                => 'warning',
    'severity'              => 'warning',
    'source_render'         => array('kind' => 'source', 'route' => '/', 'html_path' => 'source/index.html', 'renderer' => 'playwright', 'screenshot_path' => 'screens/source-desktop.png'),
    'target_render'         => array('kind' => 'target', 'route' => '/', 'url' => 'https://example.test/', 'renderer' => 'wordpress', 'screenshot_path' => 'screens/target-desktop.png'),
    'viewports'             => array(
        array('id' => 'desktop', 'width' => 1440, 'height' => 1000, 'source_screenshot_path' => 'screens/source-desktop.png', 'target_screenshot_path' => 'screens/target-desktop.png', 'diff_screenshot_path' => 'screens/diff-desktop.png'),
    ),
    'matches'               => array(
        array('kind' => 'button', 'source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'confidence' => 0.96, 'button' => array('label' => 'Book now', 'href' => '/book', 'variant' => 'primary', 'icon_position' => 'none')),
        array('kind' => 'menu', 'source_selector' => 'nav.primary', 'target_selector' => '.wp-block-navigation', 'confidence' => 0.92, 'menu' => array('orientation' => 'horizontal', 'item_count' => 3, 'labels' => array('Home', 'Services', 'Contact'), 'has_submenus' => false)),
        array('kind' => 'card', 'source_selector' => '.feature-card', 'target_selector' => '.wp-block-group.feature-card', 'confidence' => 0.88, 'card' => array('heading' => 'Therapy', 'media_present' => true, 'link_present' => true, 'action_count' => 1)),
        array('kind' => 'form', 'source_selector' => 'form.contact', 'target_selector' => '.wp-block-html form', 'confidence' => 0.84, 'form' => array('action' => '/contact', 'method' => 'post', 'control_count' => 3, 'control_types' => array('email', 'select', 'submit'), 'required_count' => 1)),
    ),
    'computed_style_deltas' => array(
        array('viewport_id' => 'desktop', 'source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'property' => 'border-radius', 'source_value' => '999px', 'target_value' => '4px', 'delta' => 'rounded-to-square', 'severity' => 'warning'),
    ),
    'visual_diff'           => array('available' => true, 'mismatch_percent' => 0.42, 'mismatch_pixels' => 420, 'total_pixels' => 100000, 'ssim' => 0.98, 'threshold' => 0.5, 'diff_screenshot_path' => 'screens/diff-desktop.png'),
    'capture_diagnostics'   => array('runner' => 'visual-parity-fixture-runner', 'browser' => 'chromium', 'timing_ms' => 123.4, 'artifact_paths' => array('screens/source-desktop.png', 'screens/target-desktop.png'), 'warnings' => array()),
    'findings'              => array(
        array(
            'id'                 => 'style-button-radius',
            'severity'           => 'warning',
            'category'           => 'style',
            'summary'            => 'Button radius changed.',
            'reason_code'        => 'button_radius_changed',
            'repair_bucket'      => 'style_token_alignment',
            'pattern_family'     => 'button_shape',
            'confidence'         => 0.91,
            'kind'               => 'button',
            'selector_evidence'  => array('source_selector' => '.hero .button', 'target_selector' => '.wp-block-button__link', 'source_text' => 'Book now', 'target_text' => 'Book now'),
            'property_evidence'  => array(array('property' => 'border-radius', 'source_value' => '999px', 'target_value' => '4px', 'delta' => 'rounded-to-square')),
            'recommendation_ids' => array('rec-button-radius'),
        ),
    ),
    'recommendations'       => array(
        array('id' => 'rec-button-radius', 'priority' => 'medium', 'summary' => 'Align target button radius with the source button treatment.', 'repair_bucket' => 'style_token_alignment', 'pattern_family' => 'button_shape', 'confidence' => 0.86, 'finding_ids' => array('style-button-radius')),
    ),
);
VisualParityReportContract::assertReport($visualParityReport);

$invalidVisualParityReport = $visualParityReport;
$invalidVisualParityReport['matches'][0]['kind'] = 'woocommerce-button';
try {
    VisualParityReportContract::assertReport($invalidVisualParityReport);
    $assert(false, 'visual parity report rejects product-specific match kinds');
} catch ( \InvalidArgumentException $exception ) {
    $assert(str_contains($exception->getMessage(), 'unsupported component kind'), 'visual parity report rejects product-specific match kinds', $exception->getMessage());
}

$invalidVisualParityReport = $visualParityReport;
$invalidVisualParityReport['findings'][0]['confidence'] = 1.5;
try {
    VisualParityReportContract::assertReport($invalidVisualParityReport);
    $assert(false, 'visual parity report rejects out-of-range finding confidence');
} catch ( \InvalidArgumentException $exception ) {
    $assert(str_contains($exception->getMessage(), 'numeric between 0 and 1'), 'visual parity report rejects out-of-range finding confidence', $exception->getMessage());
}

// Typography visual probe comparator emits reports through the shared
// VisualParityReportContract: findings when source vs target typography drifts,
// none when they align.
$typographyProbe = new TypographyVisualProbe();
$typographyComparator = new TypographyVisualProbeComparator();
$typographySource = '<style>body{font-family:"Inter",sans-serif}h1{font-family:"Playfair Display",serif;font-size:48px;font-weight:700}p{font-size:18px}</style><body><article><h1>Welcome Home</h1><p>Intro body copy here.</p></article></body>';
$typographyTarget = '<style>body{font-family:Arial,sans-serif}h1{font-size:32px;font-weight:400}p{font-size:18px}</style><body><article><h1>Welcome Home</h1><p>Intro body copy here.</p></article></body>';

$typographyMismatchReport = $typographyComparator->compare(
    $typographyProbe->extract($typographySource),
    $typographyProbe->extract($typographyTarget)
);
VisualParityReportContract::assertReport($typographyMismatchReport);
$assert(VisualParityReportContract::REPORT_SCHEMA === ($typographyMismatchReport['schema'] ?? ''), 'typography probe emits the visual parity report contract schema');
$assert('warning' === ($typographyMismatchReport['status'] ?? ''), 'typography probe report warns when source vs target typography differs');
$assert(count($typographyMismatchReport['findings'] ?? array()) > 0, 'typography probe emits findings on typography drift');
$typographyCategories = array_map(static fn (array $finding): string => (string) ($finding['category'] ?? ''), $typographyMismatchReport['findings'] ?? array());
$assert(in_array('typography', $typographyCategories, true), 'typography probe findings use the typography category');
$typographyMatchKinds = array_map(static fn (array $match): string => (string) ($match['kind'] ?? ''), $typographyMismatchReport['matches'] ?? array());
$assert(array() === array_diff($typographyMatchKinds, array('generic')), 'typography probe matches use the generic component kind');

$typographyMatchReport = $typographyComparator->compare(
    $typographyProbe->extract($typographySource),
    $typographyProbe->extract($typographySource)
);
VisualParityReportContract::assertReport($typographyMatchReport);
$assert('pass' === ($typographyMatchReport['status'] ?? ''), 'typography probe report passes when source and target typography match');
$assert(array() === ($typographyMatchReport['findings'] ?? array('non-empty')), 'typography probe emits no findings when typography matches');

$assert('assets/logo.png' === ArtifactPath::safeRelativePath(' ./assets//logo.png '), 'artifact paths trim relative markers and duplicate separators');
$assert('' === ArtifactPath::safeRelativePath('/assets/logo.png'), 'artifact paths reject root-absolute paths');
$assert('' === ArtifactPath::safeRelativePath('C:\\assets\\logo.png'), 'artifact paths reject drive-absolute paths');
$assert('' === ArtifactPath::safeRelativePath('../secrets/logo.png'), 'artifact paths reject traversal paths');
$assert('' === ArtifactPath::safeRelativePath("assets/\xFFlogo.png"), 'artifact paths reject raw invalid UTF-8 bytes');
$assert('assets/logo.png' === ArtifactPath::resolveRelativePath('../assets/logo.png?version=1#hash', 'pages/home.html'), 'artifact references resolve relative paths without query or fragment');
$assert('assets/JOHN-OATES-‘ARKANSAS.jpg' === ArtifactPath::resolveRelativePath('../assets/JOHN-OATES-%E2%80%98ARKANSAS.jpg', 'pages/home.html'), 'artifact references resolve percent-encoded Unicode path segments to canonical artifact paths');
$assert('assets/%FFlogo.png' === ArtifactPath::resolveRelativePath('../assets/%fflogo.png', 'pages/home.html'), 'artifact references retain malformed percent-encoded bytes as canonical ASCII provenance');
$assert('' === ArtifactPath::resolveRelativePath('../assets%2flogo.png', 'pages/home.html'), 'artifact references reject encoded path separators');
$assert('' === ArtifactPath::resolveRelativePath('../assets%ff%2flogo.png', 'pages/home.html'), 'artifact references reject encoded separators even when a malformed byte escape is retained');
$assert('' === ArtifactPath::resolveRelativePath('https://example.com/logo.png', 'pages/home.html'), 'artifact references reject URL references');
$assert('' === ArtifactPath::resolveRelativePath('../../logo.png', 'pages/home.html'), 'artifact references reject traversal above the artifact root');

$registryDocument = new DOMDocument();
$registryDocument->loadHTML('<div></div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
$registryElement = $registryDocument->getElementsByTagName('div')->item(0);
$registry = new PatternRecognizerRegistry(array(
    new class implements PatternRecognizerInterface {
        public function recognize(DOMElement $element, PatternContext $context): ?PatternRecognitionResult
        {
            return 'div' === strtolower($element->tagName) ? new PatternRecognitionResult(array('blockName' => 'core/group')) : null;
        }
    },
));
$registryContext = new PatternContext(
    new ElementPresentationResolverFixture(static fn (DOMElement $element): array => array())
);
$assert($registryElement instanceof DOMElement, 'pattern registry fixture element parses');
$assert('core/group' === ($registry->firstMatch($registryElement, $registryContext)?->block()['blockName'] ?? null), 'pattern registry returns the first recognizer match');

$tableElement = static function (string $html): DOMElement {
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?><body>' . $html . '</body>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $table = $document->getElementsByTagName('table')->item(0);
    if ( ! $table instanceof DOMElement ) {
        throw new RuntimeException('Fixture did not contain a table.');
    }

    return $table;
};
$tablePolicy = new TableClassificationPolicy();
$simpleDataTableClassification = $tablePolicy->classify($tableElement('<table><thead><tr><th>Name</th><th>Role</th></tr></thead><tbody><tr><td>Ada</td><td>Engineer</td></tr></tbody></table>'));
$assert(TableClassificationPolicy::DATA === ($simpleDataTableClassification['classification'] ?? null), 'table classifier identifies simple header tables as data tables');
$assert(true === ($simpleDataTableClassification['representable'] ?? null), 'table classifier marks simple data tables representable');
$assert(array(2, 2) === ($simpleDataTableClassification['signals']['column_counts'] ?? null), 'table classifier exposes direct-row column counts');
$layoutTableClassification = $tablePolicy->classify($tableElement('<table><tr><td>Legacy layout copy</td></tr></table>'));
$assert(TableClassificationPolicy::LAYOUT_SIMPLE === ($layoutTableClassification['classification'] ?? null), 'table classifier identifies rectangular tables without data semantics as simple layout tables');
$nestedTableClassification = $tablePolicy->classify($tableElement('<table><tr><td>Outer<table><tr><td>Inner</td></tr></table></td></tr></table>'));
$assert(TableClassificationPolicy::COMPLEX_NESTED === ($nestedTableClassification['classification'] ?? null), 'table classifier identifies descendant tables as complex nested');
$assert(false === ($nestedTableClassification['representable'] ?? null), 'table classifier marks descendant tables not representable as native tables');
$assert(array(1) === ($nestedTableClassification['signals']['column_counts'] ?? null), 'table classifier scopes row signals to the current table before nested fallback');
$spanningTableClassification = $tablePolicy->classify($tableElement('<table><tr><td colspan="2">Merged</td></tr><tr><td>A</td><td>B</td></tr></table>'));
$assert(true === ($spanningTableClassification['representable'] ?? null), 'table classifier marks colspan tables representable as native tables');
$assert(true === ($spanningTableClassification['signals']['has_colspan'] ?? null), 'table classifier exposes colspan signal');

$simpleDataTableResult = ( new HtmlTransformer() )->transform('<table><thead><tr><th>Name</th><th>Role</th></tr></thead><tbody><tr><td>Ada</td><td>Engineer</td></tr></tbody></table>')->toArray();
$assert('core/table' === ($simpleDataTableResult['blocks'][0]['blockName'] ?? null), 'simple data table converts to native core/table');
$assert(str_contains((string) ($simpleDataTableResult['serialized_blocks'] ?? ''), '<!-- wp:table'), 'simple data table serializes native table markup');
$assert(false === ($simpleDataTableResult['blocks'][0]['attrs']['hasFixedLayout'] ?? null) && str_contains((string) ($simpleDataTableResult['serialized_blocks'] ?? ''), '<table>') && ! str_contains((string) ($simpleDataTableResult['serialized_blocks'] ?? ''), 'has-fixed-layout'), 'source-auto tables retain native automatic column sizing');
$fixedSourceTableResult = ( new HtmlTransformer() )->transform('<style>table{table-layout:fixed}</style><table><tbody><tr><td>Fixed</td><td>Columns</td></tr></tbody></table>')->toArray();
$assert(true === ($fixedSourceTableResult['blocks'][0]['attrs']['hasFixedLayout'] ?? null) && str_contains((string) ($fixedSourceTableResult['serialized_blocks'] ?? ''), '<table class="has-fixed-layout">'), 'explicit source fixed table layout retains native fixed layout');
$styledTableResult = ( new HtmlTransformer() )->transform('<style>.services-table td.feature{width:40%;color:#123}.services-table tbody tr:last-child td:first-child{padding:12px}.services-table td.feature:hover{color:#456}.team-table th.role{font-weight:700}.multi-body tbody:nth-child(2) td{background:#eee}</style><table class="services-table"><tbody><tr><td>Label</td><td class="feature">Value</td></tr><tr><td>Last</td><td>Row</td></tr></tbody></table><table class="team-table"><thead><tr><th>Name</th><th class="role">Role</th></tr></thead></table><table class="multi-body"><tbody><tr><td>First</td></tr></tbody><tbody><tr><td>Second</td></tr></tbody></table>')->toArray();
$styledTableMarkup = (string) ($styledTableResult['serialized_blocks'] ?? '');
$styledTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $styledTableResult['assets'] ?? array()));
$assert(3 === count(array_filter($styledTableResult['blocks'] ?? array(), static fn (array $block): bool => 'core/table' === ($block['blockName'] ?? ''))), 'class-addressed native tables remain core/table blocks');
$assert(3 === count(array_filter($styledTableResult['blocks'] ?? array(), static fn (array $block): bool => str_contains((string) ($block['attrs']['className'] ?? ''), 'blocks-engine-table-'))) && ! str_contains($styledTableMarkup, '<td class=') && ! str_contains($styledTableMarkup, '<th class='), 'native table wrappers carry isolated projection markers without unsupported cell classes');
$assert(str_contains($styledTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(2)') && str_contains($styledTableCss, '>table>thead>tr:nth-child(1)>th:nth-child(2)'), 'cell-owned author selectors project to exact native table structure');
$assert(str_contains($styledTableCss, ':hover{color:#456}') && 1 === preg_match('/>table>tbody>tr:nth-child\(2\)>td:nth-child\(1\)(?::not\([^)]*\))*\{padding:12px\}/', $styledTableCss), 'projected table selectors retain pseudo-state and lift ancestor-scoped cell rules onto the same structural baseline');
$assert(str_contains($styledTableCss, '>table>tbody>tr:nth-child(2)>td:nth-child(1)') && str_contains($styledTableCss, '{background:#eee}'), 'section-position selectors retain the matched source rows when native table bodies merge');
$assert(3 === count(array_unique(array_map(static fn (array $block): string => (string) ($block['attrs']['className'] ?? ''), $styledTableResult['blocks'] ?? array()))), 'table projection markers isolate same-shaped native tables');
$assert('pass' === ($styledTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'structurally projected native tables remain editor-valid');
$inlineWidthTableResult = ( new HtmlTransformer() )->transform('<table class="layout-table"><tbody><tr><td style="width:27.5%">Left</td><td style="width:45%;color:red;vertical-align:top;font-size:10px">Center</td><td style="width:27.5%">Right</td></tr></tbody></table>')->toArray();
$inlineWidthTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $inlineWidthTableResult['assets'] ?? array()));
$assert('core/table' === ($inlineWidthTableResult['blocks'][0]['blockName'] ?? null), 'layout tables with authored cell widths remain editable native tables');
$assert(str_contains($inlineWidthTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(1){width:27.5%!important}') && str_contains($inlineWidthTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(2){width:45%!important'), 'native table geometry CSS preserves authored cell proportions');
$assert(str_contains($inlineWidthTableCss, '>table>tbody>tr:nth-child(1)>td:nth-child(2){width:45%!important;color:red!important;font-size:10px!important;vertical-align:top!important}'), 'native table cells keep the rest of their inline presentation (#4037)');
$assert('pass' === ($inlineWidthTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'inline-width native tables remain editor-valid');
$paddedTableResult = ( new HtmlTransformer() )->transform('<table><tbody><tr><td style="width:50%;padding:0 15px"><div style="text-align:center"><img src="centered.jpg" alt="Centered" style="width:auto;max-width:100%"></div></td><td style="width:50%;padding:0 15px">Copy</td></tr></tbody></table>')->toArray();
$paddedTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $paddedTableResult['assets'] ?? array()));
$assert('core/group' === ($paddedTableResult['blocks'][0]['blockName'] ?? null) && 'core/columns' === ($paddedTableResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) && str_contains($paddedTableCss, 'width:50% !important') && str_contains((string) ($paddedTableResult['serialized_blocks'] ?? ''), 'padding-right:15px'), 'image-and-copy layout tables lower to native columns with a shared table sizing owner while preserving authored cell geometry');
$assert('pass' === ($paddedTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'padded native image columns remain editor-valid');
$legacyMediaTableResult = ( new HtmlTransformer() )->transform('<table class="portfolio-row"><tbody><tr><td style="width:50%;text-align:right"><img src="dsc-9062.jpg" alt="Portrait" style="width:466"></td><td style="width:50%"><h2>Portfolio</h2><p>Selected work.</p></td></tr></tbody></table>')->toArray();
$legacyMediaTableMarkup = (string) ($legacyMediaTableResult['serialized_blocks'] ?? '');
$legacyMediaTableCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $legacyMediaTableResult['assets'] ?? array()));
$legacyMediaTableColumns = $legacyMediaTableResult['blocks'][0]['innerBlocks'][0]['innerBlocks'] ?? array();
$assert('core/group' === ($legacyMediaTableResult['blocks'][0]['blockName'] ?? null) && 'core/columns' === ($legacyMediaTableResult['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) && 2 === count($legacyMediaTableColumns) && 'core/column' === ($legacyMediaTableColumns[0]['blockName'] ?? null) && 'core/image' === ($legacyMediaTableColumns[0]['innerBlocks'][0]['blockName'] ?? null) && 'core/column' === ($legacyMediaTableColumns[1]['blockName'] ?? null) && 'core/heading' === ($legacyMediaTableColumns[1]['innerBlocks'][0]['blockName'] ?? null) && 'core/paragraph' === ($legacyMediaTableColumns[1]['innerBlocks'][1]['blockName'] ?? null) && str_contains($legacyMediaTableMarkup, '<!-- wp:columns'), 'legacy image table layouts retain a real core/columns row rather than folding it into a layout-shell wrapper');
$assert(! str_contains($legacyMediaTableMarkup, '<!-- wp:table') && ! str_contains($legacyMediaTableMarkup, '<!-- wp:html') && str_contains($legacyMediaTableMarkup, 'width:466px') && str_contains($legacyMediaTableCss, 'text-align:right') && str_contains($legacyMediaTableCss, 'width:466px !important'), 'legacy image table lowering removes opaque table HTML while preserving aligned valid image geometry');
$assert('pass' === ($legacyMediaTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'legacy image table columns remain Gutenberg-valid');
$multiRowMediaTableResult = ( new HtmlTransformer() )->transform('<table><tbody><tr><td><img src="one.jpg" alt="One"></td><td><h2>One</h2></td></tr><tr><td><img src="two.jpg" alt="Two"></td><td><p>Two</p></td></tr></tbody></table>')->toArray();
$assert('core/group' === ($multiRowMediaTableResult['blocks'][0]['blockName'] ?? null) && 2 === count($multiRowMediaTableResult['blocks'][0]['innerBlocks'] ?? array()) && array() === ($multiRowMediaTableResult['fallbacks'] ?? array()) && 'pass' === ($multiRowMediaTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'repeated legacy image rows retain their row topology as native Columns without fallbacks');
$maxWidthImageResult = ( new HtmlTransformer() )->transform('<img src="centered.jpg" alt="Centered" style="width:auto;max-width:100%">')->toArray();
$maxWidthImageMarkup = (string) ($maxWidthImageResult['serialized_blocks'] ?? '');
$maxWidthImageCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $maxWidthImageResult['assets'] ?? array()));
$assert(! str_contains($maxWidthImageMarkup, 'style="max-width:100%"'), 'native image save markup omits unsupported max-width block support');
$assert(str_contains($maxWidthImageCss, 'max-width:100%'), 'native image max-width remains in its generated geometry carrier');
$assert('pass' === ($maxWidthImageResult['source_reports']['wp_block_validity']['status'] ?? ''), 'max-width native image remains editor-valid');
$nestedTableResult = ( new HtmlTransformer() )->transform('<table><tr><td>Outer<table><tr><td>Inner</td></tr></table></td></tr></table>')->toArray();
$assert('core/columns' === ($nestedTableResult['blocks'][0]['blockName'] ?? null), 'nested single-row layout table lowers to responsive columns');
$assert(! str_contains((string) ($nestedTableResult['serialized_blocks'] ?? ''), '<!-- wp:html') && str_contains((string) ($nestedTableResult['serialized_blocks'] ?? ''), 'Outer') && str_contains((string) ($nestedTableResult['serialized_blocks'] ?? ''), 'Inner'), 'nested layout table lowering preserves content without an HTML fallback');
$nestedLayoutTableSource = '<table class="layout"><tbody><tr><td style="width:30%"><a href="/quote"><img src="quote.jpg" alt="Quote"></a></td><td style="width:70%"><table><tbody><tr><td style="width:20%"><img src="mark.jpg" alt="Mark"></td><td style="width:80%"><p>Layout copy</p></td></tr></tbody></table></td></tr></tbody></table>';
$nestedLayoutTableResult = ( new HtmlTransformer() )->transform($nestedLayoutTableSource)->toArray();
$nestedLayoutTableMarkup = (string) ($nestedLayoutTableResult['serialized_blocks'] ?? '');
$nestedLayoutTableLinkedMedia = $nestedLayoutTableResult['blocks'][0]['innerBlocks'][0]['innerBlocks'][0] ?? array();
$assert(TableClassificationPolicy::COMPLEX_NESTED === ($tablePolicy->classify($tableElement($nestedLayoutTableSource))['classification'] ?? null) && $tablePolicy->isNestedLayoutTable($tableElement($nestedLayoutTableSource)), 'nested single-row headerless tables are recognized as layout columns');
$assert('core/columns' === ($nestedLayoutTableResult['blocks'][0]['blockName'] ?? null) && 2 === count($nestedLayoutTableResult['blocks'][0]['innerBlocks'] ?? array()) && 'core/columns' === ($nestedLayoutTableResult['blocks'][0]['innerBlocks'][1]['innerBlocks'][0]['blockName'] ?? null), 'nested layout tables lower to responsive native column blocks');
$assert('30%' === ($nestedLayoutTableResult['blocks'][0]['innerBlocks'][0]['attrs']['width'] ?? null) && '70%' === ($nestedLayoutTableResult['blocks'][0]['innerBlocks'][1]['attrs']['width'] ?? null) && str_contains((string) ($nestedLayoutTableResult['serialized_blocks'] ?? ''), 'flex-basis:30%') && str_contains((string) ($nestedLayoutTableResult['serialized_blocks'] ?? ''), 'flex-basis:70%'), 'layout table cell percentages become rendered core/column widths');

$percentLayoutTable = ( new HtmlTransformer() )->transform('<table class="wsite-multicol-table"><tr><td style="width:18.5%">Left</td><td style="width:63%">Center</td><td style="width:18.5%">Right</td></tr></table>')->toArray();
$percentLayoutTableBlock = $percentLayoutTable['blocks'][0] ?? array();
$assert('core/columns' === ($percentLayoutTableBlock['blockName'] ?? null) && 3 === count($percentLayoutTableBlock['innerBlocks'] ?? array()), 'percent-width layout tables become core/columns');
$assert('18.5%' === ($percentLayoutTableBlock['innerBlocks'][0]['attrs']['width'] ?? null) && '63%' === ($percentLayoutTableBlock['innerBlocks'][1]['attrs']['width'] ?? null) && '18.5%' === ($percentLayoutTableBlock['innerBlocks'][2]['attrs']['width'] ?? null), 'percent-width layout tables preserve cell percentages as column widths');
$percentLayoutTableCss = implode("\n", array_column($percentLayoutTable['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($percentLayoutTable['serialized_blocks'] ?? ''), 'blocks-engine-layout-table-table') && str_contains($percentLayoutTableCss, '{display:table;margin:0}') && str_contains($percentLayoutTableCss, '{display:table-cell;box-sizing:content-box;word-break:normal;overflow-wrap:normal}'), 'auto layout-table columns retain native table tracks and content-box cell sizing');
$assert('core/table' === (( new HtmlTransformer() )->transform('<table><tr><td>A</td><td>B</td></tr></table>')->toArray()['blocks'][0]['blockName'] ?? null), 'headerless tables without cell percentages remain data tables');
$assert(! str_contains($nestedLayoutTableMarkup, '<!-- wp:html') && 'core/image' === ($nestedLayoutTableLinkedMedia['blockName'] ?? null) && '/quote' === ($nestedLayoutTableLinkedMedia['attrs']['href'] ?? null) && str_contains($nestedLayoutTableMarkup, 'src="mark.jpg"') && str_contains($nestedLayoutTableMarkup, 'Layout copy'), 'nested layout table lowering preserves native linked images and content order without HTML fallback');
$assert('pass' === ($nestedLayoutTableResult['source_reports']['wp_block_validity']['status'] ?? null), 'nested layout table columns remain Gutenberg-valid');
$nestedDataTableResult = ( new HtmlTransformer() )->transform('<table><tr><td><table><thead><tr><th>Name</th></tr></thead><tbody><tr><td>Ada</td></tr></tbody></table></td></tr></table>')->toArray();
$assert('core/html' === ($nestedDataTableResult['blocks'][0]['blockName'] ?? null), 'nested data tables retain conservative HTML fallback');
$metadataTableSource = '<table><tbody><tr><td colspan="2"><b>report.pdf</b></td></tr>'
    . '<tr style="display: none;"><td>File Size: </td><td>1013 kb</td></tr>'
    . '<tr style="display: none;"><td>File Type: </td><td>pdf</td></tr></tbody></table>';
$metadataTableResult = ( new HtmlTransformer() )->transform($metadataTableSource)->toArray();
$metadataTableMarkup = (string) ($metadataTableResult['serialized_blocks'] ?? '');
$metadataTableCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $metadataTableResult['assets'] ?? array()));
$assert($tablePolicy->isMetadataLayoutTable($tableElement($metadataTableSource)), 'a caption table whose only visible row spans the full width is not tabular data');
$assert(! str_contains($metadataTableMarkup, '<!-- wp:html') && ! str_contains($metadataTableMarkup, '<!-- wp:table') && str_contains($metadataTableMarkup, 'report.pdf'), 'a caption table lowers to native blocks instead of preserved table HTML');
$assert(1 === preg_match('/\.([a-z0-9-]*be-inline-geometry-[a-f0-9]+)\{[^}]*display:none[^}]*\}/i', $metadataTableCss), 'metadata rows the source hid stay hidden after lowering');
$assert('pass' === ($metadataTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'a lowered caption table stays editor-valid');
// A page header laid out as a table: every row is one cell that spans the
// declared grid, so no cell ever shares a row with another. The colspan is the
// only thing that made it a "spanning" table; the cell count per row is one.
$stackedHeaderTableSource = '<table class="header"><tbody><tr><td colspan="4"><h1>Site Name</h1><p>Tagline here<span>|</span></p></td></tr>'
    . '<tr><td colspan="4"><div><a href="/blog/">blog</a> <a href="/video/">video</a></div></td></tr></tbody></table>';
$stackedHeaderTableResult = ( new HtmlTransformer() )->transform($stackedHeaderTableSource)->toArray();
$stackedHeaderTableMarkup = (string) ($stackedHeaderTableResult['serialized_blocks'] ?? '');
$assert($tablePolicy->isMetadataLayoutTable($tableElement($stackedHeaderTableSource)), 'a table whose every row is one cell spanning the declared grid is not tabular data');
$assert(! str_contains($stackedHeaderTableMarkup, '<!-- wp:html') && ! str_contains($stackedHeaderTableMarkup, '<!-- wp:table') && str_contains($stackedHeaderTableMarkup, '<!-- wp:heading') && str_contains($stackedHeaderTableMarkup, 'Tagline here') && str_contains($stackedHeaderTableMarkup, 'href="/video/"'), 'a stacked single-cell header table lowers to native blocks in source order');
$assert('pass' === ($stackedHeaderTableResult['source_reports']['wp_block_validity']['status'] ?? ''), 'a lowered stacked header table stays editor-valid');
$assert(! $tablePolicy->isMetadataLayoutTable($tableElement('<table><tr><td>One</td></tr><tr><td>Two</td></tr></table>')), 'a one-column table without colspan is left to data-table classification');
$assert('core/table' === (( new HtmlTransformer() )->transform('<table><tr><td>One</td></tr><tr><td>Two</td></tr></table>')->toArray()['blocks'][0]['blockName'] ?? null), 'a one-column table without colspan still becomes core/table');

$metadataDefinitionList = ( new HtmlTransformer() )->transform(
    '<style>.facts{display:grid;grid-template-columns:8rem 1fr;gap:8px 18px}</style><dl class="facts"><dt>Office</dt><dd>North Hall</dd><dt>Hours</dt><dd>Weekdays</dd></dl>'
)->toArray();
$metadataDefinitionListMarkup = (string) ($metadataDefinitionList['serialized_blocks'] ?? '');
$metadataDefinitionListBlock = $metadataDefinitionList['blocks'][0] ?? array();
$assert('custom/description-list' === ($metadataDefinitionListBlock['blockName'] ?? null), 'direct definition lists use the semantic companion block');
$assert(str_contains($metadataDefinitionListMarkup, '<dl class="facts"><dt>Office</dt><dd>North Hall</dd>'), 'definition-list markup retains source dl, dt, and dd semantics');
$assert('pass' === ($metadataDefinitionList['source_reports']['wp_block_validity']['status'] ?? ''), 'description-list block emits editor-valid static markup');

$repeatedMetadataRows = ( new HtmlTransformer() )->transform(
    '<style>.record{display:grid;grid-template-columns:7rem 1fr;gap:6px 12px}</style><section><div class="record"><strong>Role</strong><span>Coordinator</span></div><div class="record"><strong>Location</strong><span>Remote</span></div></section>'
)->toArray();
$repeatedMetadataMarkup = (string) ($repeatedMetadataRows['serialized_blocks'] ?? '');
$assert(str_contains($repeatedMetadataMarkup, 'record') && ! str_contains($repeatedMetadataMarkup, 'is-layout-grid'), 'repeated visually labelled rows preserve their stylesheet-owned grids');
$assert(! str_contains($repeatedMetadataMarkup, '<strong>Role</strong> Coordinator'), 'repeated metadata rows do not flatten labels and values into prose');

$ordinaryDefinitionList = ( new HtmlTransformer() )->transform('<dl><dt>First topic</dt><dd>A full explanatory paragraph.</dd><dt>Second topic</dt><dd>Another explanatory paragraph.</dd></dl>')->toArray();
$assert('custom/description-list' === ($ordinaryDefinitionList['blocks'][0]['blockName'] ?? null), 'ordinary direct definition lists retain semantic markup');
$ordinaryProseRows = ( new HtmlTransformer() )->transform('<section><div style="display:grid;grid-template-columns:1fr 1fr"><p>First paragraph.</p><p>Second paragraph.</p></div><div style="display:grid;grid-template-columns:1fr 1fr"><p>Third paragraph.</p><p>Fourth paragraph.</p></div></section>')->toArray();
$assert(0 === substr_count((string) ($ordinaryProseRows['serialized_blocks'] ?? ''), 'margin-top:0;margin-bottom:0'), 'ordinary grid prose is not misclassified as metadata rows');
$horizontalFlexDefinitionList = ( new HtmlTransformer() )->transform('<style>.terms{display:flex;flex-direction:row;gap:1rem}</style><dl class="terms"><dt>One</dt><dd>First</dd><dt>Two</dt><dd>Second</dd></dl>')->toArray();
$assert('custom/description-list' === ($horizontalFlexDefinitionList['blocks'][0]['blockName'] ?? null), 'direct flex definition lists retain semantic markup');
$wrappingFlexDefinitionList = ( new HtmlTransformer() )->transform('<style>.terms{display:flex;flex-wrap:wrap;column-gap:18px;row-gap:8px}</style><dl class="terms"><dt>One</dt><dd>First</dd><dt>Two</dt><dd>Second</dd></dl>')->toArray();
$wrappingFlexMarkup = (string) ($wrappingFlexDefinitionList['serialized_blocks'] ?? '');
$assert('custom/description-list' === ($wrappingFlexDefinitionList['blocks'][0]['blockName'] ?? null), 'wrapping direct definition lists retain semantic markup');
$assert(str_contains($wrappingFlexMarkup, '<dl class="terms">') && ! str_contains($wrappingFlexMarkup, 'is-layout-flex'), 'wrapping definition lists preserve stylesheet classes without Gutenberg layout classes');

$navigationResult = ( new HtmlTransformer() )->transform('<nav class="primary"><a href="/about">About</a><a href="/contact">Contact</a></nav>')->toArray();
$navigationBlock = $navigationResult['blocks'][0] ?? array();
$assert('core/navigation' === ($navigationBlock['blockName'] ?? null), 'navigation conversion still emits a navigation block');
$assert(2 === count($navigationBlock['innerBlocks'] ?? array()), 'navigation conversion still preserves direct navigation links');
$assert('About' === ($navigationBlock['innerBlocks'][0]['attrs']['label'] ?? null), 'navigation conversion still preserves link labels');
$assert('/about' === ($navigationBlock['innerBlocks'][0]['attrs']['url'] ?? null), 'navigation conversion still preserves link URLs');

$anchorResponsiveNavigation = ( new HtmlTransformer() )->transform('<nav class="hidden md:flex"><a href="/about">About</a><a href="/contact">Contact</a><button class="md:hidden" aria-label="Menu" aria-expanded="false"><span></span><span></span><span></span></button></nav>')->toArray();
$listResponsiveNavigation = ( new HtmlTransformer() )->transform('<nav class="hidden md:flex"><ul><li><a href="/about">About</a></li><li><a href="/contact">Contact</a></li></ul><button class="md:hidden" aria-label="Menu" aria-expanded="false"><span></span><span></span><span></span></button></nav>')->toArray();
$anchorResponsiveClassName = (string) ( $anchorResponsiveNavigation['blocks'][0]['attrs']['className'] ?? '' );
$listResponsiveClassName = (string) ( $listResponsiveNavigation['blocks'][0]['attrs']['className'] ?? '' );
$assert(str_contains($anchorResponsiveClassName, 'blocks-engine-anchor-items-navigation'), 'responsive direct-anchor navigation is marked to preserve block link display');
$assert(! str_contains($listResponsiveClassName, 'blocks-engine-anchor-items-navigation'), 'responsive list navigation does not receive the direct-anchor marker');

$socialLinksResult = ( new HtmlTransformer() )->transform('<style>.social-links .social-item{display:inline-block;width:22px;height:22px;margin:0 11px 0 0}</style><ul class="social-links"><li class="social-item"><a href="https://github.com/Automattic" aria-label="GitHub"><svg width="22" height="22" aria-hidden="true"></svg></a></li><li class="social-item"><a href="https://www.instagram.com/wordpress/" title="Instagram"><svg width="22" height="22" aria-hidden="true"></svg></a></li></ul>')->toArray();
$socialLinksBlock = $socialLinksResult['blocks'][0] ?? array();
$assert('core/social-links' === ($socialLinksBlock['blockName'] ?? null), 'explicit social profile clusters convert to core/social-links instead of generic navigation');
$assert('github' === ($socialLinksBlock['innerBlocks'][0]['attrs']['service'] ?? null) && 'instagram' === ($socialLinksBlock['innerBlocks'][1]['attrs']['service'] ?? null), 'social profile hosts map to WordPress social-link service semantics');
$assert('GitHub' === ($socialLinksBlock['innerBlocks'][0]['attrs']['label'] ?? null) && 'Instagram' === ($socialLinksBlock['innerBlocks'][1]['attrs']['label'] ?? null), 'icon-only social links retain accessible profile labels');
$socialLinksMarkup = (string) ($socialLinksResult['serialized_blocks'] ?? '');
$assert(str_contains((string) ($socialLinksBlock['className'] ?? $socialLinksBlock['attrs']['className'] ?? ''), 'is-style-logos-only'), 'image-backed social clusters use core logos-only presentation instead of adding provider backgrounds');
$assert('has-normal-icon-size' === ($socialLinksBlock['attrs']['size'] ?? null) && str_contains($socialLinksMarkup, 'has-normal-icon-size'), 'explicit source icon dimensions select the nearest core Social Links size preset');
$assert('social-item' === ($socialLinksBlock['innerBlocks'][0]['attrs']['className'] ?? null), 'social-link children retain their structural item class where core renders it');
$assert(str_contains((string) ($socialLinksBlock['attrs']['className'] ?? ''), 'blocks-engine-source-social-item-spacing'), 'structural social items mark the wrapper so source item spacing remains authoritative');
$socialLinksCss = implode("\n", array_column($socialLinksResult['assets'] ?? array(), 'content'));
$assert(str_contains($socialLinksCss, '.wp-block-social-links.blocks-engine-source-social-item-spacing{gap:0}'), 'engine support CSS neutralizes the core default gap without adding invalid saved styles');
$assert(str_contains($socialLinksCss, '.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-style-logos-only .wp-social-link{background-image:none;background-color:transparent}'), 'logos-only social links drop source sprite backgrounds without !important');
$assert(! str_contains($socialLinksMarkup, 'style="gap:') && ! str_contains($socialLinksMarkup, '<li ') && ! str_contains($socialLinksMarkup, '<a href='), 'social-link children preserve their dynamic empty-save contract inside the canonical social-links wrapper');
$assert('pass' === ($socialLinksResult['source_reports']['wp_block_validity']['status'] ?? ''), 'dynamic social-link children and their static parent remain WordPress-valid');

$visibleSocialLabels = ( new HtmlTransformer() )->transform('<div class="social-links"><a href="https://github.com/Automattic/blocks-engine">Blocks Engine</a><a href="https://github.com/Automattic/static-site-importer">Static Site Importer</a></div>')->toArray();
$assert(str_contains((string) ($visibleSocialLabels['serialized_blocks'] ?? ''), 'class="wp-block-social-links has-visible-labels social-links blocks-engine-social-source-non-list blocks-engine-social-source-cluster"'), 'social-links save markup carries the canonical has-visible-labels class when labels are shown');

$spanSocialSource = '<span class="wsite-social wsite-social-default"><a class="wsite-social-item wsite-social-facebook" href="https://www.facebook.com/tasteandtravelitaly" aria-label="Facebook"><span class="wsite-social-item-inner"></span></a><a class="wsite-social-item wsite-social-twitter" href="//#" aria-label="Twitter"><span class="wsite-social-item-inner"></span></a><a class="wsite-social-item wsite-social-instagram" href="https://instagram.com/tasteandtravel_italy" aria-label="Instagram"><span class="wsite-social-item-inner"></span></a><a class="wsite-social-item wsite-social-mail" href="mailto:hello@example.com" aria-label="Mail"><span class="wsite-social-item-inner"></span></a></span>';
$spanSocialResult = ( new HtmlTransformer() )->transform($spanSocialSource)->toArray();
$spanSocialBlock = $spanSocialResult['blocks'][0] ?? array();
$spanSocialServices = array_map(static fn(array $link): string => (string) ($link['attrs']['service'] ?? ''), $spanSocialBlock['innerBlocks'] ?? array());
$assert('core/social-links' === ($spanSocialBlock['blockName'] ?? null), 'inline social clusters convert to core/social-links instead of empty mark hooks');
$assert(array( 'facebook', 'twitter', 'instagram', 'mail' ) === $spanSocialServices, 'explicit labeled social placeholders infer their service while mailto maps to mail', json_encode($spanSocialServices));
$assert(str_contains((string) ($spanSocialBlock['attrs']['className'] ?? ''), 'is-style-logos-only'), 'empty generated-content inners count as icon-only social presentation');
$assert('has-small-icon-size' === ($spanSocialBlock['attrs']['size'] ?? null), 'icon-font social clusters default to compact core size when source icons are not measured bitmaps');
$assert(! str_contains((string) ($spanSocialResult['serialized_blocks'] ?? ''), '<mark'), 'icon-font inner spans are not lowered to mark');

$placeholderSocialSource = '<style>.footer-social{display:flex;gap:14px}.footer-social a{display:inline-flex;width:32px;height:32px}</style><div class="footer-social"><a href="#" aria-label="LinkedIn"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="X / Twitter"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="YouTube"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="GitHub"><svg width="14" height="14" aria-hidden="true"><path d="M0 0h1v1z"/></svg></a></div>';
// Empty SVGs request core artwork; authored paths are covered by the SVG parity tests.
$placeholderSocialSource = str_replace('<path d="M0 0h1v1z"/>', '', $placeholderSocialSource);
$placeholderSocialResult = ( new HtmlTransformer() )->transform($placeholderSocialSource)->toArray();
$placeholderSocialBlock = $placeholderSocialResult['blocks'][0] ?? array();
$placeholderSocialServices = array_map(static fn(array $link): string => (string) ($link['attrs']['service'] ?? ''), $placeholderSocialBlock['innerBlocks'] ?? array());
$placeholderSocialUrls = array_map(static fn(array $link): string => (string) ($link['attrs']['url'] ?? ''), $placeholderSocialBlock['innerBlocks'] ?? array());
$placeholderSocialLabels = array_map(static fn(array $link): string => (string) ($link['attrs']['label'] ?? ''), $placeholderSocialBlock['innerBlocks'] ?? array());
$assert('core/social-links' === ($placeholderSocialBlock['blockName'] ?? null), 'explicit labeled social placeholders convert to core/social-links');
$assert(array( 'linkedin', 'x', 'youtube', 'github' ) === $placeholderSocialServices, 'social placeholder services infer from accessible labels', json_encode($placeholderSocialServices));
$assert(array( '#', '#', '#', '#' ) === $placeholderSocialUrls, 'social placeholder URLs survive unchanged', json_encode($placeholderSocialUrls));
$assert(array( 'LinkedIn', 'X / Twitter', 'YouTube', 'GitHub' ) === $placeholderSocialLabels, 'social placeholder accessible labels survive', json_encode($placeholderSocialLabels));
$assert(str_contains((string) ($placeholderSocialBlock['attrs']['className'] ?? ''), 'is-style-logos-only'), 'labeled SVG placeholders retain logos-only presentation');

$descriptiveSocialSource = '<div class="footer-socials"><a href="#" aria-label="Driftwood Roasters on Instagram"><svg><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="Driftwood Roasters on X / Twitter"><svg><path d="M0 0h1v1z"/></svg></a><a href="#" aria-label="Driftwood Roasters on Facebook"><svg><path d="M0 0h1v1z"/></svg></a></div>';
$descriptiveSocialSource = str_replace('<path d="M0 0h1v1z"/>', '', $descriptiveSocialSource);
$descriptiveSocialResult = ( new HtmlTransformer() )->transform($descriptiveSocialSource)->toArray();
$descriptiveSocialServices = array_map(static fn(array $link): string => (string) ($link['attrs']['service'] ?? ''), $descriptiveSocialResult['blocks'][0]['innerBlocks'] ?? array());
$assert(array( 'instagram', 'x', 'facebook' ) === $descriptiveSocialServices, 'descriptive accessible labels resolve complete social service tokens, including one-character aliases', json_encode($descriptiveSocialServices));

$unknownPlaceholderSocial = ( new HtmlTransformer() )->transform('<div class="footer-social"><a href="#" aria-label="Community"><svg aria-hidden="true"></svg></a></div>')->toArray();
$assert('core/social-links' !== ($unknownPlaceholderSocial['blocks'][0]['blockName'] ?? null), 'unknown placeholder labels do not fabricate social services');

$ordinaryFooterLinks = ( new HtmlTransformer() )->transform('<nav aria-label="Company"><a href="/about">About</a><a href="/contact">Contact</a></nav>')->toArray();
$assert('core/navigation' === ($ordinaryFooterLinks['blocks'][0]['blockName'] ?? null), 'ordinary navigation does not become social links without profile-host or social-cluster semantics');

// core/navigation emits its own item markup, so a builder wrapper that carried
// the menu's type and colour does not survive and its rule matches nothing.
// Recover that presentation onto the native counterpart, and deliver it as CSS:
// shell identity compares block markup across documents, so a per-page value in
// that markup would split one shared template part into several.
$navInherited = ( new HtmlTransformer() )->transform(
    '<style>body{font-family:Arial;font-size:10px;color:#000}.labelBox{color:rgb(238,255,255);font-family:helvetica-w01-roman;font-size:15.75px}</style>'
    . '<body><header><nav class="menu navbar" aria-label="Main"><ul>'
    . '<li><div class="labelBox"><a href="/features">Features</a></div></li>'
    . '<li><div class="labelBox"><a href="/benefits">Benefits</a></div></li>'
    . '</ul></nav></header></body>'
)->toArray();
$navInheritedCss = implode("\n", array_column($navInherited['assets'] ?? array(), 'content'));
$navInheritedMarkup = (string) ($navInherited['serialized_blocks'] ?? '');
$assert(str_contains($navInheritedCss, '.wp-block-navigation__container>.wp-block-navigation-item>div') && str_contains($navInheritedCss, '{color:rgb(238,255,255);font-family:helvetica-w01-roman;font-size:15.75px}') && str_contains($navInheritedMarkup, '"boxes":[{"tag":"div"'), 'menu presentation stays on its retained native source wrapper rather than freezing the inherited anchor');
$assert(! str_contains($navInheritedCss, '.wp-block-navigation.menu.navbar .wp-block-navigation-item__content{color:#000') && ! str_contains($navInheritedCss, 'font-family:Arial;font-size:10px}'), 'recovery reads the source menu rather than the document default that surrounds it');
preg_match('/<!--\s*wp:navigation\s*(\{.*?\})\s*-->/s', $navInheritedMarkup, $navInheritedAttrs);
$navInheritedBlock = $navInheritedAttrs[1] ?? '';
$assert('' !== $navInheritedBlock && ! str_contains($navInheritedBlock, 'customTextColor') && ! str_contains($navInheritedBlock, 'helvetica-w01-roman'), 'recovered navigation presentation stays out of the navigation block so documents sharing a shell keep identical markup: ' . $navInheritedBlock);
$navNoInheritance = ( new HtmlTransformer() )->transform(
    '<header><nav class="plain-nav" aria-label="Main"><ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li></ul></nav></header>'
)->toArray();
$assert(! str_contains(implode("\n", array_column($navNoInheritance['assets'] ?? array(), 'content')), '.wp-block-navigation.plain-nav '), 'a menu with no distinct presentation gets no fabricated rule');

// A source nav landmark keeps native menu semantics, so its icon-only anchors
// must not silently lose the artwork core/navigation-link cannot save.
$navIconResult = ( new HtmlTransformer() )->transform(
    '<style>.social-nav a svg{width:23px;height:23px}</style><nav class="social-nav" aria-label="Social"><a href="https://www.facebook.com/wix" aria-label="Facebook"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M0 0h24v24H0z"></path></svg></a><a href="https://x.com/wix" aria-label="Twitter"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle></svg></a></nav>'
)->toArray();
$navIconMarkup = (string) ($navIconResult['serialized_blocks'] ?? '');
$navIconCss = implode("\n", array_column($navIconResult['assets'] ?? array(), 'content'));
$assert('core/navigation' === ($navIconResult['blocks'][0]['blockName'] ?? null), 'icon-only anchors inside a nav landmark stay native navigation');
$assert(str_contains($navIconMarkup, 'screen-reader-text') && str_contains($navIconMarkup, 'Facebook') && str_contains($navIconMarkup, 'Twitter'), 'icon-only navigation links keep their accessible name as a hidden saved label');
$assert(1 === preg_match('/blocks-engine-navigation-link-icon-[a-f0-9]{12}/', $navIconMarkup), 'icon-only navigation links carry an opaque icon marker');
$assert(str_contains($navIconCss, 'background-image:url("data:image/svg+xml,') && str_contains($navIconCss, 'width:23px;height:23px'), 'recovered navigation icons project the source artwork at its source box');
$assert(str_contains($navIconMarkup, 'screen-reader-text') && ! str_contains($navIconCss, 'visibility:hidden;background-image'), 'recovered navigation icons hide the label without removing it from the accessibility tree');
$navTextLinks = ( new HtmlTransformer() )->transform(
    '<nav class="main-nav" aria-label="Main"><a href="/work">Work</a><a href="/about">About</a></nav>'
)->toArray();
$assert(! str_contains((string) ($navTextLinks['serialized_blocks'] ?? ''), 'blocks-engine-navigation-link-icon-'), 'text navigation links do not fabricate icon markers');

// A nav item whose anchor shows BOTH an icon and a text label (a builder's
// "icon left of label" pill) must keep the label AND get the icon back as a
// leading mark — neither the icon-only replacement (which would hide the
// word) nor silent icon loss (which was the prior behavior) is correct.
$navIconLabelResult = ( new HtmlTransformer() )->transform(
    '<style>.pill{display:flex;align-items:center;gap:0.375rem}</style>'
    . '<nav aria-label="Main"><a href="/Home"><div class="pill"><svg viewBox="0 0 24 24" width="14" height="14"><path d="M3 3h18v18H3z"></path></svg>Home</div></a>'
    . '<a href="/Browse"><div class="pill"><svg viewBox="0 0 24 24" width="14" height="14"><circle cx="11" cy="11" r="8"></circle></svg>Browse</div></a></nav>'
)->toArray();
$navIconLabelMarkup = (string) ($navIconLabelResult['serialized_blocks'] ?? '');
$navIconLabelCss = implode("\n", array_column($navIconLabelResult['assets'] ?? array(), 'content'));
$assert(
    str_contains($navIconLabelMarkup, '"label":"Home"') && str_contains($navIconLabelMarkup, '"label":"Browse"'),
    'an icon-plus-label navigation link keeps its plain text label',
    $navIconLabelMarkup
);
$assert(
    ! preg_match('/"label":"[^"]*<svg/', $navIconLabelMarkup),
    'an icon-plus-label navigation link does not leak raw SVG markup into the saved label',
    $navIconLabelMarkup
);
$assert(
    2 === preg_match_all('/blocks-engine-navigation-link-leading-icon-[a-f0-9]{12}/', $navIconLabelMarkup),
    'each icon-plus-label navigation link carries its own opaque leading-icon marker',
    $navIconLabelMarkup
);
$assert(
    str_contains($navIconLabelCss, '__content::before{content:"";display:inline-block')
        && str_contains($navIconLabelCss, 'background-image:url("data:image/svg+xml,')
        && str_contains($navIconLabelCss, 'margin-inline-end:0.375rem'),
    'the recovered leading icon projects as a `::before` mark using the source icon-to-label gap',
    $navIconLabelCss
);

// A row of button-styled links whose container merely carries a `links` token is
// a call-to-action button group, not site navigation. It must convert to
// core/buttons (preserving pill geometry) instead of being flattened into a
// core/navigation menu of half-height text links.
$ctaLinkRowResult = ( new HtmlTransformer() )->transform('<style>.stream-btn{display:inline-flex;padding:10px 16px;background:#135e96;color:#fff;border-radius:4px}</style><div class="stream-links"><a class="stream-btn" href="#">Spotify</a><a class="stream-btn" href="#">Bandcamp</a><a class="stream-btn" href="#">Apple Music</a></div>')->toArray();
$ctaSerialized = (string) ($ctaLinkRowResult['serialized_blocks'] ?? '');
$assert(str_contains($ctaSerialized, '<!-- wp:buttons'), 'button-styled link row converts to core/buttons instead of navigation');
$assert(! str_contains($ctaSerialized, '<!-- wp:navigation'), 'button-styled link row is not misclassified as core/navigation');
$assert(str_contains($ctaSerialized, 'stream-links'), 'the converted button group preserves the container class');

$accordionResult = ( new HtmlTransformer() )->transform('<section class="faq"><div class="faq-item active"><button class="faq-question" aria-expanded="true" aria-controls="answer-a">What is covered?</button><div id="answer-a" class="faq-answer"><p>Assessment and treatment planning.</p></div></div><div class="faq-item"><button class="faq-question" aria-expanded="false" aria-controls="answer-b">How long is a visit?</button><div id="answer-b" class="faq-answer"><p>Most visits take 45 minutes.</p></div></div></section>')->toArray();
$accordionBlock = $accordionResult['blocks'][0] ?? array();
$accordionItems = $accordionBlock['innerBlocks'] ?? array();
$assert('core/accordion' === ($accordionBlock['blockName'] ?? null), 'clean FAQ containers convert to core accordion');
$assert(2 === count($accordionItems), 'accordion conversion preserves repeated items');
$assert('core/accordion-item' === ($accordionItems[0]['blockName'] ?? null), 'accordion conversion emits core accordion items');
$assert(true === ($accordionItems[0]['attrs']['openByDefault'] ?? null), 'accordion conversion maps obvious expanded state');
$assert('What is covered?' === ($accordionItems[0]['innerBlocks'][0]['attrs']['title'] ?? null), 'accordion conversion preserves item heading text');
$assert('core/accordion-panel' === ($accordionItems[0]['innerBlocks'][1]['blockName'] ?? null), 'accordion conversion emits core accordion panels');
$assert('Assessment and treatment planning.' === ($accordionItems[0]['innerBlocks'][1]['innerBlocks'][0]['attrs']['content'] ?? null), 'accordion conversion preserves panel text');
$assert(str_contains((string) ($accordionResult['serialized_blocks'] ?? ''), '<!-- wp:accordion '), 'accordion conversion serializes native accordion block comments');

$decorativeAccordionResult = ( new HtmlTransformer() )->transform('<section class="faq"><div class="faq-item"><button aria-controls="answer-a"><svg aria-hidden="true"></svg><span aria-hidden="true">Question:</span> What is covered?</button><div id="answer-a"><p>Assessment and treatment planning.</p></div></div><div class="faq-item"><button aria-controls="answer-b">How long is a visit?</button><div id="answer-b"><p>Most visits take 45 minutes.</p></div></div></section>')->toArray();
$assert('What is covered?' === ($decorativeAccordionResult['blocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['title'] ?? null), 'accordion labels omit decorative SVG and hidden text');

$complexAccordionResult = ( new HtmlTransformer() )->transform('<section class="faq"><div class="faq-item"><button aria-controls="a">Question A</button><div id="a"><script src="accordion.js"></script><p>Answer A</p></div></div><div class="faq-item"><button aria-controls="b">Question B</button><div id="b"><p>Answer B</p></div></div></section>')->toArray();
$assert('core/accordion' !== (($complexAccordionResult['blocks'][0] ?? array())['blockName'] ?? null), 'runtime-heavy accordion markup is not forced into native accordion');

$detailsAccordionResult = ( new HtmlTransformer() )->transform('<div class="accordion"><details open><summary>Can I reschedule?</summary><p>Yes, with notice.</p></details><details><summary>Do you take cards?</summary><p>Yes.</p></details></div>')->toArray();
$detailsAccordionItems = $detailsAccordionResult['blocks'][0]['innerBlocks'] ?? array();
$assert('core/accordion' === (($detailsAccordionResult['blocks'][0] ?? array())['blockName'] ?? null), 'repeated details inside accordion wrappers convert to core accordion');
$assert(true === ($detailsAccordionItems[0]['attrs']['openByDefault'] ?? null), 'details open state maps to accordion item open state');
$assert('Can I reschedule?' === ($detailsAccordionItems[0]['innerBlocks'][0]['attrs']['title'] ?? null), 'details summary text maps to accordion heading');
$assert('Yes, with notice.' === ($detailsAccordionItems[0]['innerBlocks'][1]['innerBlocks'][0]['attrs']['content'] ?? null), 'details body text maps to accordion panel');

$openDetailsResult = ( new HtmlTransformer() )->transform('<details open><summary>Open summary</summary><p>Open content.</p></details>')->toArray();
$openDetailsBlock = $openDetailsResult['blocks'][0] ?? array();
$openDetailsMarkup = (string) ($openDetailsResult['serialized_blocks'] ?? '');
$assert('core/details' === ($openDetailsBlock['blockName'] ?? null), 'open native details converts to core/details');
$assert(true === ($openDetailsBlock['attrs']['showContent'] ?? null), 'open native details maps to the core/details showContent attribute');
$assert(str_contains($openDetailsMarkup, '<details class="wp-block-details" open><summary>Open summary</summary>'), 'open native details serializes the frontend open attribute before its summary');
$assert(strpos($openDetailsMarkup, '<summary>Open summary</summary>') < strpos($openDetailsMarkup, '<p>Open content.</p>'), 'open native details preserves summary before content through final serialization');
$assert('pass' === ($openDetailsResult['source_reports']['wp_block_validity']['status'] ?? ''), 'open native details serialization remains Gutenberg-valid');

$closedDetailsResult = ( new HtmlTransformer() )->transform('<details><summary>Closed summary</summary><p>Closed content.</p></details>')->toArray();
$closedDetailsBlock = $closedDetailsResult['blocks'][0] ?? array();
$closedDetailsMarkup = (string) ($closedDetailsResult['serialized_blocks'] ?? '');
$assert('core/details' === ($closedDetailsBlock['blockName'] ?? null), 'closed native details converts to core/details');
$assert(false === ($closedDetailsBlock['attrs']['showContent'] ?? false), 'closed native details keeps the core/details default closed state');
$assert(str_contains($closedDetailsMarkup, '<details class="wp-block-details"><summary>Closed summary</summary>'), 'closed native details serializes without the frontend open attribute');
$assert(strpos($closedDetailsMarkup, '<summary>Closed summary</summary>') < strpos($closedDetailsMarkup, '<p>Closed content.</p>'), 'closed native details preserves summary before content through final serialization');
$assert('pass' === ($closedDetailsResult['source_reports']['wp_block_validity']['status'] ?? ''), 'closed native details serialization remains Gutenberg-valid');

// Native captured disclosures without explicit dialog trigger linkage retain their
// browser-native summary behavior through core/details.
$capturedDisclosureResult = ( new HtmlTransformer() )->transform('<div class="rich-text"><p>Copyright text</p><details class="data-blocks-engine-capture-disclosure"><summary>&nbsp;</summary><div class="data-blocks-engine-capture-dialog" role="dialog"><nav><a href="/about">About</a><a href="/contact">Contact</a></nav></div></details></div>')->toArray();
$capturedDisclosureRoot = $capturedDisclosureResult['blocks'][0] ?? array();
$capturedDisclosureChildren = $capturedDisclosureRoot['innerBlocks'] ?? array();
$capturedDisclosureDialog = $capturedDisclosureChildren[1] ?? array();
$capturedDisclosureMarkup = (string) ($capturedDisclosureResult['serialized_blocks'] ?? '');
$assert('core/group' === ($capturedDisclosureRoot['blockName'] ?? null) && 'core/paragraph' === (($capturedDisclosureChildren[0] ?? array())['blockName'] ?? null) && 'Copyright text' === (($capturedDisclosureChildren[0]['attrs']['content'] ?? null)), 'mixed rich text keeps ordinary sibling prose editable when an empty-summary disclosure is present');
$assert('core/details' === ($capturedDisclosureDialog['blockName'] ?? null) && 'core/navigation' === (($capturedDisclosureDialog['innerBlocks'][0]['innerBlocks'][0] ?? array())['blockName'] ?? null), 'bounded empty-summary dialog disclosures retain a native details trigger with navigation children');
$assert(str_contains($capturedDisclosureMarkup, '<!-- wp:details') && ! str_contains($capturedDisclosureMarkup, '/collection') && str_contains($capturedDisclosureMarkup, '<summary>'), 'empty-summary dialog disclosures preserve their source disclosure instead of lowering to a triggerless dialog');

$capturedMenuDisclosure = ( new HtmlTransformer() )->transform('<details class="data-blocks-engine-capture-disclosure"><summary aria-label="Menu"><svg aria-hidden="true"><path d="M0 0h1v1"></path></svg></summary><div class="data-blocks-engine-capture-dialog" role="dialog" aria-label="Site"><nav aria-label="Site"><a href="/">Home</a><a href="/contact">Contact</a></nav></div></details>')->toArray();
$capturedMenuDisclosureMarkup = (string) ($capturedMenuDisclosure['serialized_blocks'] ?? '');
$capturedMenuDisclosureBlock = $capturedMenuDisclosure['blocks'][0] ?? array();
$assert('core/details' === ($capturedMenuDisclosureBlock['blockName'] ?? null) && 'core/navigation' === (($capturedMenuDisclosureBlock['innerBlocks'][0]['innerBlocks'][0] ?? array())['blockName'] ?? null), 'icon-only menu disclosures preserve their native trigger and navigation content');
$assert(str_contains($capturedMenuDisclosureMarkup, '<summary><svg aria-hidden="true">') && str_contains($capturedMenuDisclosureMarkup, '>Menu</span></summary>') && str_contains($capturedMenuDisclosureMarkup, '<!-- wp:navigation'), 'icon-only menu disclosures retain an operable summary with editable navigation content');

$capturedMobileMenuDisclosure = ( new ArtifactCompiler() )->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<header><details class="data-blocks-engine-capture-disclosure"><summary aria-label="Menu"><svg aria-hidden="true"></svg></summary><div class="data-blocks-engine-capture-dialog" role="dialog"><nav class="mobile-nav"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></div></details></header>',
        ),
    )
)->toArray();
$capturedMobileMenuDisclosureMarkup = (string) ($capturedMobileMenuDisclosure['serialized_blocks'] ?? '');
$assert(str_contains($capturedMobileMenuDisclosureMarkup, '"overlayMenu":"never"') && ! str_contains($capturedMobileMenuDisclosureMarkup, 'blocks-engine-native-responsive-navigation'), 'navigation inside a captured native disclosure does not create a nested mobile overlay', $capturedMobileMenuDisclosureMarkup);

$structuralDisclosureReveal = ( new HtmlTransformer() )->transform(
    '<style>details.data-blocks-engine-capture-disclosure[open]>.data-blocks-engine-capture-dialog>:first-child{display:block!important;visibility:visible!important}</style>'
    . '<details class="data-blocks-engine-capture-disclosure"><summary>Menu</summary><div class="data-blocks-engine-capture-dialog"><button>Close</button><nav><a href="/">Home</a></nav></div></details>'
)->toArray();
$structuralDisclosureRevealCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $structuralDisclosureReveal['assets'] ?? array()));
$assert(str_contains($structuralDisclosureRevealCss, 'details.data-blocks-engine-capture-disclosure[open]>.data-blocks-engine-capture-dialog>:first-child{display:block!important;visibility:visible!important}'), 'universal structural child selectors preserve their relationship instead of binding to the captured child identity', $structuralDisclosureRevealCss);

// Separate desktop and mobile source surfaces are not an overlay pair when the
// mobile menu keeps its own native details interaction. In particular, the
// desktop menu must retain its authored display at desktop widths instead of
// receiving the global native-responsive display:flex bridge.
$separateResponsiveMenuArtifact = ( new ArtifactCompiler() )->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><style>'
                . '.data-blocks-engine-capture-mobile-document{display:none!important}'
                . '@media(max-width:768px){.data-blocks-engine-capture-desktop-document{display:none!important}.data-blocks-engine-capture-mobile-document{display:contents!important}}'
                . '@media(min-width:769px){.desktop-navbar{display:block}}'
                . '</style></head><body><div class="data-blocks-engine-capture-desktop-document"><header><nav class="desktop-navbar"><ul><li><a href="/">Home</a></li><li><a href="/contact">Contact</a></li></ul></nav></header></div>'
                . '<div class="data-blocks-engine-capture-mobile-document"><header><details class="data-blocks-engine-capture-disclosure"><summary aria-label="Menu"><svg aria-hidden="true"></svg></summary><div class="data-blocks-engine-capture-dialog" role="dialog"><nav class="mobile-navbar"><ul><li><a href="/">Home</a></li><li><a href="/contact">Contact</a></li></ul></nav></div></details></header></div></body></html>',
        ),
    )
)->toArray();
$separateResponsiveMenuMarkup = (string) ($separateResponsiveMenuArtifact['serialized_blocks'] ?? '');
$separateResponsiveMenuCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $separateResponsiveMenuArtifact['assets'] ?? array()));
$assert(! str_contains($separateResponsiveMenuMarkup, 'blocks-engine-native-responsive-navigation') && 2 === substr_count($separateResponsiveMenuMarkup, '"overlayMenu":"never"'), 'a separately preserved disclosure menu does not promote its desktop companion to native responsive navigation', $separateResponsiveMenuMarkup);
$assert(str_contains($separateResponsiveMenuMarkup, '<!-- wp:details') && str_contains($separateResponsiveMenuMarkup, '<summary><svg aria-hidden="true">'), 'the mobile source summary remains the emitted interactive menu control', $separateResponsiveMenuMarkup);
$assert(str_contains($separateResponsiveMenuCss, '@media(max-width:768px)') && str_contains($separateResponsiveMenuCss, '@media(min-width:769px)') && ! str_contains($separateResponsiveMenuCss, 'blocks-engine-native-responsive-navigation{display:flex!important}'), 'the emitted artifact retains authored mobile and desktop menu visibility without a native host override', $separateResponsiveMenuCss);

$linkedCapturedDisclosure = ( new HtmlTransformer() )->transform('<details><summary>&nbsp;</summary><div role="dialog" data-blocks-engine-triggers="menu-trigger"><nav><a href="/about">About</a></nav></div></details>')->toArray();
$linkedCapturedDisclosureBlock = $linkedCapturedDisclosure['blocks'][0] ?? array();
$assert('core/group' === ($linkedCapturedDisclosureBlock['blockName'] ?? '') && 'menu-trigger' === ($linkedCapturedDisclosureBlock['attrs']['metadata']['blocksEngineDialog']['attributes']['data-blocks-engine-triggers'] ?? null), 'explicitly linked captured disclosures lower to the typed dialog block');

$unsafeCapturedDisclosureResult = ( new HtmlTransformer() )->transform('<div class="rich-text"><p>Copyright text</p><details><summary>&nbsp;</summary><div role="dialog"><script>window.open()</script><nav><a href="/about">About</a></nav></div></details></div>')->toArray();
$unsafeCapturedDisclosureMarkup = (string) ($unsafeCapturedDisclosureResult['serialized_blocks'] ?? '');
$assert(! str_contains($unsafeCapturedDisclosureMarkup, '/captured-dialog') && str_contains($unsafeCapturedDisclosureMarkup, 'Copyright text'), 'runtime-heavy empty-summary dialogs fail closed without swallowing adjacent editable prose');

// A single disclosure widget (toggle control + collapsible region) carries no
// faq/accordion class, only the structural WAI-ARIA disclosure shape, and is
// converted to a native zero-JS core/details block instead of leaking a dead
// toggle button and an always-visible panel.
$disclosureResult = ( new HtmlTransformer() )->transform('<div><button aria-expanded="false" aria-controls="answer-1">What is your refund policy?</button><div id="answer-1" hidden><p>Full refund within 30 days.</p></div></div>')->toArray();
$disclosureBlock = $disclosureResult['blocks'][0] ?? array();
$assert('core/details' === ($disclosureBlock['blockName'] ?? null), 'a single aria disclosure widget converts to core/details');
$assert('What is your refund policy?' === ($disclosureBlock['attrs']['summary'] ?? null), 'disclosure toggle text maps to the details summary');
$assert('Full refund within 30 days.' === ($disclosureBlock['innerBlocks'][0]['attrs']['content'] ?? null), 'disclosure panel content is preserved inside core/details');
$assert(str_contains((string) ($disclosureResult['serialized_blocks'] ?? ''), '<!-- wp:details'), 'disclosure conversion serializes a native details block comment');

$decorativeDisclosureResult = ( new HtmlTransformer() )->transform('<div><button aria-expanded="false" aria-controls="answer-2"><svg aria-hidden="true"></svg><span aria-hidden="true">Question:</span> What is your refund policy?</button><div id="answer-2"><p>Full refund within 30 days.</p></div></div>')->toArray();
// aria-hidden excludes decoration from the accessible name, not the visible
// presentation. Keep that artwork and its ARIA semantics in the saved summary.
$decorativeDisclosureSummary = (string) ($decorativeDisclosureResult['blocks'][0]['attrs']['summary'] ?? '');
$assert('<svg aria-hidden="true"></svg><span aria-hidden="true">Question:</span> What is your refund policy?' === $decorativeDisclosureSummary, 'disclosure summaries preserve visible decoration with its aria-hidden semantics', $decorativeDisclosureSummary);
$decorativeDisclosureDocument = new DOMDocument();
$decorativeDisclosureDocument->loadHTML('<!doctype html><html><body><details><summary>' . $decorativeDisclosureSummary . '</summary></details></body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
$decorativeDisclosureXPath = new DOMXPath($decorativeDisclosureDocument);
foreach ( $decorativeDisclosureXPath->query('//summary//*[@aria-hidden="true"]') as $hiddenDecoration ) {
    $hiddenDecoration->parentNode->removeChild($hiddenDecoration);
}
$assert('What is your refund policy?' === trim($decorativeDisclosureDocument->getElementsByTagName('summary')->item(0)->textContent), 'disclosure accessible label text excludes aria-hidden decoration');

// A heading-wrapped toggle (button nested inside the header) is recognized by
// the same structural signal.
$headingDisclosureResult = ( new HtmlTransformer() )->transform('<div class="item"><h3><button aria-expanded="false" aria-controls="panel-1">Shipping times?</button></h3><div id="panel-1" role="region"><p>Ships in 2 days.</p></div></div>')->toArray();
$assert('core/details' === (($headingDisclosureResult['blocks'][0] ?? array())['blockName'] ?? null), 'a heading-wrapped disclosure toggle converts to core/details');
$assert('Shipping times?' === (($headingDisclosureResult['blocks'][0] ?? array())['attrs']['summary'] ?? null), 'heading-wrapped disclosure toggle text maps to the details summary');

// A nested navigation toggle cannot consume its page-container ancestor as a
// disclosure header and discard the sibling page content.
$pageShellDisclosureResult = ( new HtmlTransformer() )->transform('<div id="master-page"><div id="site-pages"><header><button aria-expanded="false">Open site navigation</button></header><main><h1>Portfolio heading</h1><p>Substantive page content.</p><img src="portrait.jpg" alt="Portrait"></main></div><div class="navigation-overlay"><nav><a href="/about">About</a></nav></div></div>')->toArray();
$pageShellDisclosureMarkup = (string) ($pageShellDisclosureResult['serialized_blocks'] ?? '');
$assert(! str_contains($pageShellDisclosureMarkup, '<!-- wp:details'), 'a page shell with a nested navigation toggle is not converted to core/details');
$assert(str_contains($pageShellDisclosureMarkup, 'Portfolio heading'), 'a false disclosure preserves the substantive page heading');
$assert(str_contains($pageShellDisclosureMarkup, 'Substantive page content.'), 'a false disclosure preserves the substantive page paragraph');
$assert(str_contains($pageShellDisclosureMarkup, '<!-- wp:image'), 'a false disclosure preserves the substantive page image');

// Negative guard: a plain heading followed by text is NOT a disclosure (no
// toggle control, aria-expanded, or aria-controls) and must stay as a heading +
// paragraph rather than being forced into core/details.
$plainResult = ( new HtmlTransformer() )->transform('<div><h3>About us</h3><p>We are a company.</p></div>')->toArray();
$plainBlock = $plainResult['blocks'][0] ?? array();
$assert('core/details' !== ($plainBlock['blockName'] ?? null), 'a plain heading followed by text is not converted to core/details');
$plainInner = $plainBlock['innerBlocks'] ?? array();
$assert('core/heading' === ($plainInner[0]['blockName'] ?? null), 'plain heading remains a core/heading');
$assert('core/paragraph' === ($plainInner[1]['blockName'] ?? null), 'plain body text remains a core/paragraph');

$fixture = file_get_contents(dirname(__DIR__) . '/fixtures/simple-html.html');
$result  = ( new HtmlTransformer() )->transform($fixture . "\n<ul><li>One</li><li><strong>Two</strong></li></ul><canvas>Fallback</canvas>")->toArray();

$assert(TransformerResult::SCHEMA === $result['schema'], 'result exposes schema');
TransformerResult::assertCanonicalEnvelope($result);

foreach ( array( 'status', 'components', 'block_types', 'source_reports', 'blocks', 'serialized_blocks', 'documents', 'assets', 'diagnostics', 'fallbacks', 'provenance', 'coverage', 'context', 'metrics' ) as $key ) {
    $assert(array_key_exists($key, $result), "Missing result key: {$key}");
}
$assert(! array_key_exists('legacy_mapping', $result), 'canonical result omits compatibility-only legacy mapping');
$assertInvalidCanonicalEnvelope(array_merge($result, array('legacy_mapping' => array())), 'legacy_mapping', 'canonical validation rejects legacy mapping aliases');
$assertInvalidCanonicalEnvelope(array_merge($result, array('conversion_report' => $result['source_reports']['conversion_report'])), 'only under source_reports', 'canonical validation rejects top-level conversion report aliases');
$assertInvalidCanonicalEnvelope(array_merge($result, array('materialization_plan' => array())), 'only under source_reports', 'canonical validation rejects top-level materialization plan aliases');
$coverage = $result['coverage'][0] ?? array();
$supportedBlocks = $coverage['supported_blocks'] ?? array();
$runtimeAvailableBlocks = $coverage['runtime_available_blocks'] ?? array();
$runtimeRegisteredBlocks = $coverage['runtime_registered_blocks'] ?? array();
$bundledSnapshotBlocks = $coverage['bundled_snapshot_blocks'] ?? array();
$capabilityMatrix = $coverage['capability_matrix'] ?? array();
$conversionReportNativeTargetBlocks = $result['source_reports']['conversion_report']['native_target_blocks'] ?? array();
$conversionReportBundledSnapshotBlocks = $result['source_reports']['conversion_report']['bundled_snapshot_blocks'] ?? array();
$conversionReportRuntimeRegisteredBlocks = $result['source_reports']['conversion_report']['runtime_registered_blocks'] ?? array();
$assert(in_array('core/paragraph', $supportedBlocks, true), 'coverage derives implemented, contract-tested block support from the capability matrix');
$assert(in_array('core/accordion', $runtimeAvailableBlocks, true), 'coverage exposes core/accordion as runtime availability rather than transformer support');
$assert(in_array('core/icon', $runtimeAvailableBlocks, true), 'coverage exposes core/icon as runtime availability');
$assert(in_array('core/math', $runtimeAvailableBlocks, true), 'coverage exposes core/math as runtime availability');
$assert('implemented' === ($capabilityMatrix['blocks']['core/accordion']['implementation'] ?? null) && 'contract_tested' === ($capabilityMatrix['blocks']['core/accordion']['verification'] ?? null), 'coverage derives native accordion support from its emitter contract');
$assert('7.1' === ($capabilityMatrix['blocks']['core/tabs']['minimum_runtime'] ?? null), 'matrix records the WordPress 7.1 Tabs runtime gate');
$assert($runtimeAvailableBlocks === ($capabilityMatrix['runtime_available_blocks'] ?? array()), 'coverage records runtime availability separately inside the matrix');
$assert($runtimeRegisteredBlocks === ($capabilityMatrix['runtime_registered_blocks'] ?? array()), 'coverage records live runtime registrations separately inside the matrix');
$assert($runtimeAvailableBlocks === $conversionReportNativeTargetBlocks, 'conversion report exposes runtime availability metadata');
$assert($bundledSnapshotBlocks === ($capabilityMatrix['bundled_snapshot_blocks'] ?? array()), 'coverage records bundled snapshot knowledge separately inside the matrix');
$assert($bundledSnapshotBlocks === $conversionReportBundledSnapshotBlocks, 'conversion report exposes bundled snapshot knowledge metadata');
$assert($runtimeRegisteredBlocks === $conversionReportRuntimeRegisteredBlocks, 'conversion report exposes live runtime registration metadata');
$assert(in_array('core/verse', $bundledSnapshotBlocks, true), 'coverage exposes known but unimplemented snapshot blocks');
$assert(! in_array('core/verse', $supportedBlocks, true), 'coverage does not report known but unimplemented snapshot blocks as transformer output');
$assert(in_array('core/accordion', $supportedBlocks, true), 'coverage reports the emitted native accordion family as converted support');
$assert(! in_array('core/icon', $supportedBlocks, true), 'coverage does not report runtime-only core/icon as transformer output');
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

$invalidStatus = $result;
$invalidStatus['status'] = 'ok';
$assertInvalidCanonicalEnvelope($invalidStatus, 'unsupported status', 'canonical validation rejects unsupported status values');

$invalidConversionReport = $result;
$invalidConversionReport['source_reports']['conversion_report']['source_format'] = '';
$assertInvalidCanonicalEnvelope($invalidConversionReport, 'source_format', 'canonical validation rejects conversion reports without a source format');

$missingConversionReport = $result;
unset($missingConversionReport['source_reports']['conversion_report']);
$assertInvalidCanonicalEnvelope($missingConversionReport, 'source_reports.conversion_report', 'canonical validation rejects results without conversion reports');

$assertInvalidCanonicalEnvelope($result, 'Materialization-plan validation was removed', 'canonical validation rejects removed materialization-plan requirements', true);

$contextual = ( new HtmlTransformer() )->transform(
    '<main><h1>Context</h1><canvas id="runtime-context">Fallback</canvas></main>',
    array(
        'source'          => 'fixture:contextual-html',
        'source_scope'    => 'contract-test',
        'strict'          => true,
        'allow_fallbacks' => false,
        'runtime_canvas_selectors' => array('#runtime-context'),
    )
)->toArray();
$assert('success' === $contextual['status'], 'strict HTML transform succeeds when runtime-targeted canvas is preserved without fallbacks', (string) $contextual['status']);
$assert(true === ($contextual['context']['strict'] ?? null), 'HTML transform context exposes strict mode');
$assert(false === ($contextual['context']['allow_fallbacks'] ?? null), 'HTML transform context exposes fallback policy');
$assert('fixture:contextual-html' === ($contextual['provenance'][0]['source'] ?? ''), 'HTML provenance exposes generic source metadata');
$assert('contract-test' === ($contextual['provenance'][0]['scope'] ?? ''), 'HTML provenance exposes generic scope metadata');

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

$canonicalLinkUrls = ( new HtmlTransformer() )->transform(
    '<main><p><a href="hello@richlynngroup.com&nbsp;">Entity whitespace</a><a href="hello@richlynngroup.com' . "\xC2\xA0" . '">Literal whitespace</a><a href="mailto:hello@richlynngroup.com?subject=Hello">Mail query</a><a href="martinguitar.com">Bare domain</a><a href="https://example.test/?x=&amp;copy;">Literal entity query</a><a href="&quot;quoted.local&quot;@example.test">Quoted mailbox</a><a href="δοκιμή@παράδειγμα.δοκιμή">Unicode mailbox</a><a href="members/hello@richlynngroup.com/profile">Relative path</a><a href="java&#x0A;script&#58;alert(1)">Obfuscated script</a><a href="data&#58;text/plain,unsafe">Data</a><a href="vbscript&#58;msgbox(1)">VBScript</a></p><nav><a href="hello@richlynngroup.com">Email</a></nav></main>'
)->toArray();
$canonicalLinkMarkup = (string) ($canonicalLinkUrls['serialized_blocks'] ?? '');
$canonicalNavigation = $canonicalLinkUrls['blocks'][0]['innerBlocks'][1]['innerBlocks'][0]['attrs']['url'] ?? null;
$quotedMailboxHref = '';
if ( 1 === preg_match('/href="([^"]+)">Quoted mailbox</', $canonicalLinkMarkup, $matches) ) {
    $quotedMailboxHref = rawurldecode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
$assert(2 === substr_count($canonicalLinkMarkup, 'href="mailto:hello@richlynngroup.com"') && str_contains($canonicalLinkMarkup, 'href="mailto:hello@richlynngroup.com?subject=Hello"') && str_contains($canonicalLinkMarkup, 'href="https://martinguitar.com"') && str_contains($canonicalLinkMarkup, 'href="https://example.test/?x=%C2%A9"') && 'mailto:"quoted.local"@example.test' === $quotedMailboxHref && str_contains($canonicalLinkMarkup, 'href="mailto:%CE%B4%CE%BF%CE%BA%CE%B9%CE%BC%CE%AE@%CF%80%CE%B1%CF%81%CE%AC%CE%B4%CE%B5%CE%B9%CE%B3%CE%BC%CE%B1.%CE%B4%CE%BF%CE%BA%CE%B9%CE%BC%CE%AE"') && str_contains($canonicalLinkMarkup, 'href="members/hello@richlynngroup.com/profile"') && ! str_contains($canonicalLinkMarkup, 'script:') && ! str_contains($canonicalLinkMarkup, 'data:') && ! str_contains($canonicalLinkMarkup, 'vbscript:'), 'link sanitization canonicalizes DOM-decoded NBSP-trimmed bare emails and web hosts, normalizes entity query text for Gutenberg and preserves relative @ paths, preserves quoted-mailbox URL semantics across HTML serializers, supports Unicode mailboxes, and rejects unsafe schemes');
$assert('mailto:hello@richlynngroup.com' === $canonicalNavigation, 'native navigation conversion shares bare-email link canonicalization');
$assert('https://example.test/?x=&copy;' === LinkUrlSanitizer::sanitize('https://example.test/?x=&copy;') && 'https://martinguitar.com' === LinkUrlSanitizer::sanitize('martinguitar.com') && 'guide.html' === LinkUrlSanitizer::sanitize('guide.html') && 'mailto:"quoted.local"@example.test' === LinkUrlSanitizer::sanitize('"quoted.local"@example.test') && 'mailto:δοκιμή@παράδειγμα.δοκιμή' === LinkUrlSanitizer::sanitize('δοκιμή@παράδειγμα.δοκιμή'), 'link sanitization recognizes bare web hosts without converting common relative file links and recognizes quoted and Unicode mailboxes without IDN conversion');
$safeLinkProtocols = array( 'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed', 'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn' );
foreach ( $safeLinkProtocols as $protocol ) $assert($protocol . ':value' === LinkUrlSanitizer::sanitize($protocol . ':value'), 'link sanitization permits WordPress-safe explicit scheme ' . $protocol);
foreach ( array( '/relative/path', '../relative', '//example.test/path', '#fragment', '?query=value' ) as $relativeUrl ) $assert($relativeUrl === LinkUrlSanitizer::sanitize($relativeUrl), 'link sanitization preserves relative, protocol-relative, fragment, and query URLs');
foreach ( array( 'data:text/plain,unsafe', 'vbscript:msgbox(1)', 'javascript:alert(1)', 'unknown:value', "java\nscript:alert(1)" ) as $unsafeUrl ) $assert('' === LinkUrlSanitizer::sanitize($unsafeUrl), 'link sanitization rejects unsafe or unknown explicit schemes and scheme obfuscation');

$numericImageDimensions = ( new HtmlTransformer() )->transform(
    '<main><img src="photo.jpg" alt="Photo" width="181" height="217" style="object-fit:cover;width:181;height:217"></main>'
)->toArray();
$numericImageAttrs = $numericImageDimensions['blocks'][0]['attrs'] ?? array();
$numericImageMarkup = (string) ($numericImageDimensions['serialized_blocks'] ?? '');
$assert('181px' === ($numericImageAttrs['width'] ?? null) && '217px' === ($numericImageAttrs['height'] ?? null) && str_contains($numericImageMarkup, 'style="object-fit:cover;width:181px;height:217px"'), 'numeric image display dimensions use canonical CSS lengths in both block attributes and saved markup');

$numericLinkedImageDimensions = ( new HtmlTransformer() )->transform(
    '<main><a href="https://example.com"><img src="photo.jpg" alt="Photo" width="44" height="44" style="object-fit:cover;width:44;height:44"></a></main>'
)->toArray();
$numericLinkedImageAttrs = $numericLinkedImageDimensions['blocks'][0]['attrs'] ?? array();
$numericLinkedImageMarkup = (string) ($numericLinkedImageDimensions['serialized_blocks'] ?? '');
$assert('core/image' === ($numericLinkedImageDimensions['blocks'][0]['blockName'] ?? null) && 'https://example.com' === ($numericLinkedImageAttrs['href'] ?? null) && str_contains($numericLinkedImageMarkup, 'style="object-fit:cover;width:44px;height:44px"'), 'numeric linked-image dimensions remain valid in native image markup');

$inlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<main><svg class="album-art" viewBox="0 0 100 100" role="img" aria-label="Album art"><rect width="100" height="100" fill="#111"/><circle cx="50" cy="50" r="30" fill="#c4581a"/></svg></main>'
)->toArray();
$inlineSvgMarkup = (string) ($inlineSvgArtwork['serialized_blocks'] ?? '');
$assert('core/image' === ($inlineSvgArtwork['blocks'][0]['blockName'] ?? ''), 'passive meaningful inline SVG artwork materializes as native core/image');
$assert(str_contains($inlineSvgMarkup, '<!-- wp:image'), 'passive meaningful inline SVG artwork serializes as core/image');
$assert(str_contains($inlineSvgMarkup, 'assets/materialized-svg/'), 'passive meaningful inline SVG artwork uses a materialized SVG asset URL');
$assert(str_contains((string) ($inlineSvgArtwork['assets'][0]['content'] ?? ''), '<svg'), 'passive meaningful inline SVG artwork carries sanitized SVG asset content');
$assert(str_contains($inlineSvgMarkup, 'class="wp-block-image album-art be-inline-geometry-'), 'passive meaningful inline SVG artwork preserves source class and inline line-box geometry on the image block wrapper');
$assert(str_contains($inlineSvgMarkup, 'alt="Album art"'), 'passive meaningful inline SVG artwork maps accessible label to image alt text');
$inlineSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $inlineSvgArtwork['assets'] ?? array()));
$assert(str_contains($inlineSvgMarkup, 'be-inline-geometry-') && ! str_contains($inlineSvgMarkup, 'line-height:0') && str_contains($inlineSvgCss, '>img{display:inline;vertical-align:baseline;width:100%;height:auto}'), 'default-inline SVG core/image restores the source baseline over WordPress image alignment');

foreach ( array( '512 512', '800 800', '448 512' ) as $shareViewBox ) {
    $shareSvg = ( new HtmlTransformer() )->transform(
        '<p><span style="display:flex;width:16px;height:16px;justify-content:center"><svg viewBox="0 0 ' . $shareViewBox . '"><path fill="#fff" d="M0 0h448v512H0z"/></svg></span></p>'
    )->toArray();
    $shareMarkup = (string) ($shareSvg['serialized_blocks'] ?? '');
    $shareCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $shareSvg['assets'] ?? array()));
    $assert(! str_contains($shareMarkup, 'height:512px') && ! str_contains($shareMarkup, 'height:800px'), 'flex SVG does not pin viewBox pixels: ' . $shareViewBox);
    $assert(str_contains($shareCss, 'width:auto;height:100%'), 'flex SVG transfers the stretched cross size through its intrinsic ratio: ' . $shareViewBox);
}

$externallyAnimatedSvg = ( new HtmlTransformer() )->transform(
    '<style>.steam{animation:steamRise 3s infinite}@keyframes steamRise{to{transform:translateY(-10px);opacity:0}}</style><svg viewBox="0 0 20 20" aria-hidden="true"><path class="steam" d="M10 18V2"/></svg>'
)->toArray();
$externallyAnimatedSvgMarkup = (string) ($externallyAnimatedSvg['serialized_blocks'] ?? '');
$externallyAnimatedSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $externallyAnimatedSvg['assets'] ?? array()));
$assert('custom/svg-artwork' === ($externallyAnimatedSvg['blocks'][0]['blockName'] ?? '') && str_contains((string) ($externallyAnimatedSvg['blocks'][0]['attrs']['svg'] ?? ''), '<path class="steam"') && ! str_contains($externallyAnimatedSvgMarkup, '<!-- wp:html') && str_contains($externallyAnimatedSvgCss, '.steam{animation:steamRise 3s infinite}'), 'page-CSS animated SVG descendants use a typed SVG artwork block in the parent document');

$exportedSvgArtwork = ( new HtmlTransformer() )->transform(
    '<main><svg version="1.1" class="quote-icon" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" x="0px" y="0px" viewBox="0 0 25.666 20.188" enable-background="new 0 0 25.666 20.188" xml:space="preserve"><g><path d="M9.33,9.33H4.814V0h9.33V9.33z"></path></g></svg></main>'
)->toArray();
$exportedSvgMarkup = (string) ($exportedSvgArtwork['serialized_blocks'] ?? '');
$assert('core/image' === ($exportedSvgArtwork['blocks'][0]['blockName'] ?? '') && ! str_contains($exportedSvgMarkup, '<!-- wp:html'), 'passive exported SVG metadata remains native core/image artwork');

$annotatedSvgArtwork = ( new HtmlTransformer() )->transform(
    '<main><svg viewBox="0 0 24 24" data-producer-node="vector" data-source-node-id="icon:1"><path d="M2 12h20"></path></svg></main>'
)->toArray();
$assert('core/image' === ($annotatedSvgArtwork['blocks'][0]['blockName'] ?? '') && array() === ($annotatedSvgArtwork['fallbacks'] ?? array()), 'passive SVG producer data attributes remain native core/image metadata');

$positionedFillSvg = ( new HtmlTransformer() )->transform(
    '<style>.hero-media{position:relative;width:1280px;height:760px}@media(max-width:700px){.hero-media{width:320px;height:240px}}</style><main><div class="hero-media"><svg class="hero-art" width="100%" height="100%" style="object-fit:cover" viewBox="0 0 1280 728.88"><rect width="1280" height="728.88" fill="#111"/></svg></div></main>'
)->toArray();
$positionedFillMarkup = (string) ($positionedFillSvg['serialized_blocks'] ?? '');
$positionedFillCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $positionedFillSvg['assets'] ?? array()));
$positionedFillRoundTrip = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->serializeBlocks(( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->parseBlocks($positionedFillMarkup));
$assert(str_contains($positionedFillMarkup, 'wp-block-image hero-art be-inline-geometry-') && str_contains($positionedFillCss, '.wp-block-image.be-inline-geometry-') && str_contains($positionedFillCss, '>img{width:100%;height:100%;-o-object-fit:cover;object-fit:cover}'), 'positioned SVG fill serializes native image wrapper and image rules with greater specificity than WordPress core intrinsic-image CSS');
$assert(str_contains($positionedFillRoundTrip, 'wp-block-image hero-art be-inline-geometry-'), 'positioned SVG fill survives the serialized WordPress block parse/save contract without dropping its native fill carrier');

// The parent-fill intent reads the same whether object-fit is authored inline or
// in a stylesheet: `object-fit` is a resolvable presentation declaration, so a
// `.hero-art svg{object-fit:cover}` rule drives the fill carrier exactly as the
// inline declaration above does, instead of collapsing to intrinsic geometry.
$stylesheetFillSvg = ( new HtmlTransformer() )->transform(
    '<style>.hero{position:relative;width:1280px;height:760px}.hero-art{position:absolute;inset:0;width:100%;height:100%}.hero-art svg{object-fit:cover}</style><main><section class="hero"><div class="hero-art"><svg width="100%" height="100%" viewBox="0 0 1280 728.88"><rect width="1280" height="728.88" fill="#111"/></svg></div></section></main>'
)->toArray();
$stylesheetFillMarkup = (string) ($stylesheetFillSvg['serialized_blocks'] ?? '');
$stylesheetFillCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $stylesheetFillSvg['assets'] ?? array()));
$assert(str_contains($stylesheetFillMarkup, 'class="wp-block-image be-inline-geometry-') && str_contains($stylesheetFillCss, 'line-height:0'), 'stylesheet-sourced object-fit drives the SVG parent-fill carrier and drops the image line box');
$assert(str_contains($stylesheetFillCss, '{margin:0;width:100%;height:100%;line-height:0}') && str_contains($stylesheetFillCss, '>img{width:100%;height:100%;-o-object-fit:cover;object-fit:cover}'), 'stylesheet-sourced object-fit projects the same fill rules as an inline object-fit declaration');
$assert(! str_contains($stylesheetFillMarkup, 'is-resized') && ! str_contains($stylesheetFillMarkup, 'style="width:100%"'), 'stylesheet-sourced object-fit no longer falls back to intrinsic resized geometry');

$cssOwnedSvgFill = ( new HtmlTransformer() )->transform(
    '<style>.grid-scene,.flex-scene{width:640px;height:1496px}.grid-scene{display:grid}.flex-scene{display:flex}.grid-scene svg,.flex-scene svg{width:100%;height:100%}</style><main><div class="grid-scene"><svg class="grid-art" viewBox="0 0 700 780" preserveAspectRatio="xMidYMid slice"><rect width="700" height="780" fill="#111"/></svg></div><div class="flex-scene"><svg class="flex-art" viewBox="0 0 700 780" preserveAspectRatio="xMidYMid slice"><rect width="700" height="780" fill="#111"/></svg></div></main>'
)->toArray();
$cssOwnedSvgFillCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $cssOwnedSvgFill['assets'] ?? array()));
$assert(str_contains($cssOwnedSvgFillCss, ':is(.grid-scene,.flex-scene) :where(figure)') && str_contains($cssOwnedSvgFillCss, '.wp-block-image > img,') && str_contains($cssOwnedSvgFillCss, '.wp-block-image > a > img{display:block;width:100%;height:100%;object-fit:inherit'), 'CSS-owned slice SVG selectors project their media box onto native images in sized grid and flex parents');
$assert(str_contains($cssOwnedSvgFillCss, '.wp-block-image > img,') && str_contains($cssOwnedSvgFillCss, '.wp-block-image > a > img{display:block;width:100%;height:100%;object-fit:inherit'), 'CSS-owned slice SVG projection does not add object-fit over the source preserveAspectRatio behavior');

$viewportBoundSvg = ( new HtmlTransformer() )->transform(
    '<style>.desktop-target-2{position:absolute;width:30px;height:35px}.desktop-target-2 svg{width:var(--svg-calculated-width,100%);height:var(--svg-calculated-height,100%);margin:auto;position:absolute;inset:0}</style><main><div class="desktop-target-2"><svg preserveAspectRatio="none" viewBox="29.524 20 140.952 159.999" width="200" height="200" role="presentation"><path d="M30 20h140v160z"/></svg></div></main>'
)->toArray();
$viewportBoundSvgMarkup = (string) ($viewportBoundSvg['serialized_blocks'] ?? '');
$viewportBoundSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $viewportBoundSvg['assets'] ?? array()));
$assert(! str_contains($viewportBoundSvgMarkup, 'style="width:200px;height:200px"') && ! str_contains($viewportBoundSvgMarkup, '"width":"200px"'), 'CSS-owned viewport-bound SVGs do not serialize their intrinsic canvas dimensions over authored layout');
$assert(str_contains($viewportBoundSvgCss, '>img{display:inline;vertical-align:baseline;width:var(--svg-calculated-width,100%);height:var(--svg-calculated-height,100%)}'), 'CSS-owned viewport-bound SVGs retain their responsive media-box rule on the native image');
$assert(str_contains((string) ($viewportBoundSvg['assets'][0]['content'] ?? ''), 'preserveAspectRatio="none"') && str_contains((string) ($viewportBoundSvg['assets'][0]['content'] ?? ''), 'viewBox="29.524 20 140.952 159.999"'), 'viewport-bound SVG assets retain their source viewport behavior and viewBox');

$retainedViewportArtifact = ( new ArtifactCompiler() )->compile(array(
    'entrypoint' => 'website/index.html',
    'files' => array(
        'website/index.html' => '<html><body><main>Desktop</main></body></html>',
        'website/mobile.html' => '<html><head><style>.iL7Pq5 svg{width:var(--svg-calculated-width,100%);height:var(--svg-calculated-height,100%);margin:auto;position:absolute;inset:0}</style></head><body class="data-blocks-engine-capture-mobile-document"><main><div id="comp-m1yrz8m1"><div class="iL7Pq5 gx51wo"><svg preserveAspectRatio="none" viewBox="29.524 20 140.952 159.999" width="200" height="200"><path/></svg></div></div></main></body></html>',
    ),
    'document_variants' => array(array(
        'source_path' => 'website/index.html',
        'variants' => array(array('id' => 'mobile', 'source_path' => 'website/mobile.html', 'media' => '(max-width:980px)')),
    )),
))->toArray();
$retainedViewportMarkup = (string) ($retainedViewportArtifact['source_reports']['compiled_site']['pages'][0]['block_markup'] ?? '');
preg_match('~id="comp-m1yrz8m1".*?<img\b[^>]*~s', $retainedViewportMarkup, $retainedViewportImage);
$assert(isset($retainedViewportImage[0]) && ! str_contains($retainedViewportImage[0], 'width:200px') && ! str_contains($retainedViewportImage[0], '"width":"200px"'), 'retained responsive artifact SVGs preserve the CSS-owned viewport instead of serializing their 200px source canvas');

$intrinsicSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.intrinsic-scene{display:grid;width:640px;height:1496px}.intrinsic-scene svg{color:#111}</style><main><div class="intrinsic-scene"><svg class="intrinsic-art" viewBox="0 0 700 780" preserveAspectRatio="xMidYMid slice"><rect width="700" height="780" fill="currentColor"/></svg></div></main>'
)->toArray();
$intrinsicSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $intrinsicSvgArtwork['assets'] ?? array()));
$assert(! str_contains($intrinsicSvgCss, '.intrinsic-scene .wp-block-image > img'), 'intrinsic slice SVGs without CSS-owned width and height do not receive fill-image projection');

$flexItemSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.signal-icon{width:26px;height:26px;display:flex;align-items:center;justify-content:center}</style><div class="signal-icon" style="background:#7657ff"><svg width="14" height="14" viewBox="0 0 14 14"><circle cx="7" cy="7" r="6"/></svg></div>'
)->toArray();
$flexItemSvgWrapper = $flexItemSvgArtwork['blocks'][0] ?? array();
$flexItemSvg = $flexItemSvgArtwork['blocks'][0]['innerBlocks'][0] ?? array();
$assert('core/group' === ($flexItemSvgWrapper['blockName'] ?? '') && array() === ($flexItemSvgArtwork['source_reports']['generated_blocks'] ?? array()), 'single-child flex media wrappers retain source layout ownership through core/group');
$assert(str_contains((string) ($flexItemSvg['attrs']['className'] ?? ''), 'be-inline-geometry-') && ! isset($flexItemSvg['attrs']['style']['typography']['lineHeight']), 'standalone SVG flex items carry metadata-skipped baseline styling outside native image attributes');

$classSizedInlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.map-art{width:100%}</style><main><div><svg class="map-art" viewBox="0 0 440 280" role="img" aria-label="Map"><rect width="440" height="280" fill="#111"/></svg></div></main>'
)->toArray();
$classSizedInlineSvgCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $classSizedInlineSvgArtwork['assets'] ?? array()));
$assert(str_contains($classSizedInlineSvgCss, '>img{display:inline;vertical-align:baseline;width:100%;height:auto}'), 'inline SVG core/image applies class-owned responsive width to the image element and frees the axis the box does not size');

$spacerCases = array(
    'height only' => array( '<div style="height:24px"></div>', 'core/spacer', 'height', '24px' ),
    'painted box' => array( '<style>.painted-gap{background:#123456}</style><div class="painted-gap" style="height:24px"></div>', 'core/group', null, null ),
    'box with content' => array( '<div style="height:24px"><span>Visible content</span></div>', 'core/paragraph', 'content', '<span>Visible content</span>' ),
);
foreach ( $spacerCases as $label => [$html, $name, $attribute, $value] ) {
    $spacerBlocks = ( new HtmlTransformer() )->transform($html)->toArray()['blocks'];
    $assert(array( $name ) === array_column($spacerBlocks, 'blockName'), "Structural spacer ($label): expected $name");
    if ( null !== $attribute ) {
        $assert($value === ($spacerBlocks[0]['attrs'][$attribute] ?? null), "Structural spacer ($label): preserves $attribute");
    }
}

$emptyVisualCluster = ( new HtmlTransformer() )->transform(
    '<style>.titlebar-dots{display:flex;gap:5px}.titlebar-dots span{width:10px;height:10px;border-radius:50%}.titlebar-dots span:nth-child(1){background:#ff5f57}.titlebar-dots span:nth-child(2){background:#ffbd2e}.titlebar-dots span:nth-child(3){background:#28ca41}</style><div class="titlebar-dots"><span></span><span></span><span></span></div>'
)->toArray();
$emptyVisualItems = $emptyVisualCluster['blocks'][0]['innerBlocks'] ?? array();
$emptyVisualCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyVisualCluster['assets'] ?? array()));
$assert(3 === count($emptyVisualItems), 'classless empty inline items in a decorative cluster remain native blocks');
$assert(! array_filter($emptyVisualItems, static fn (array $block): bool => 'core/spacer' !== ($block['blockName'] ?? '') || '10px' !== ($block['attrs']['height'] ?? '') || '10px' !== ($block['attrs']['width'] ?? '')), 'decorative cluster items use direct native spacer carriers with source dimensions');
$assert(str_contains($emptyVisualCss, 'blocks-engine-semantic-') && str_contains($emptyVisualCss, '{width:10px;height:10px;border-radius:50%}') && str_contains($emptyVisualCss, 'background:#ff5f57') && str_contains($emptyVisualCss, 'background:#ffbd2e') && str_contains($emptyVisualCss, 'background:#28ca41'), 'decorative cluster items preserve projected selectors, dimensions, and background paint through author CSS');
$assert(str_contains($emptyVisualCss, 'blocks-engine-css-owned-flow') && str_contains($emptyVisualCss, 'margin-block-start:revert'), 'decorative cluster neutralizes only the marked core group flow defaults');

$cssSizedInlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.album-cover{width:100%;max-width:380px;aspect-ratio:1;display:block;box-shadow:0 40px 80px rgba(0,0,0,.6)}</style><main><div class="album-card"><svg class="album-cover" viewBox="0 0 500 500" role="img" aria-label="Album cover"><rect width="500" height="500" fill="#111"/></svg></div></main>'
)->toArray();
$cssSizedInlineSvgArtworkMarkup = (string) ($cssSizedInlineSvgArtwork['serialized_blocks'] ?? '');
$cssSizedInlineSvgArtworkCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $cssSizedInlineSvgArtwork['assets'] ?? array()));
$assert(str_contains($cssSizedInlineSvgArtworkMarkup, 'wp-block-image') && str_contains($cssSizedInlineSvgArtworkMarkup, 'album-cover') && str_contains($cssSizedInlineSvgArtworkMarkup, 'be-inline-geometry-') && str_contains($cssSizedInlineSvgArtworkMarkup, 'blocks-engine-synthetic-image-figure'), 'CSS-sized inline SVG artwork preserves the media class on the native image wrapper');
$assert(! str_contains($cssSizedInlineSvgArtworkMarkup, 'is-resized album-cover'), 'CSS-sized inline SVG artwork does not add resized wrapper geometry over source CSS');
$assert(! str_contains($cssSizedInlineSvgArtworkMarkup, 'style="width:500px;height:500px"'), 'CSS-sized inline SVG artwork does not force intrinsic SVG dimensions over source CSS sizing');
$assert(str_contains($cssSizedInlineSvgArtworkCss, 'line-height:0') && str_contains($cssSizedInlineSvgArtworkCss, '>img{display:block;width:100%;max-width:380px;aspect-ratio:1;height:auto}'), 'explicit block SVG core/image carries metadata-skipped line-box geometry with its materialized image rules');

$artifactInlineSvg = ( new ArtifactCompiler() )->compile(
    array(
        'entrypoint' => 'website/index.html',
        'files'      => array(
            'website/index.html' => '<main><div><svg class="feature-icon" viewBox="0 0 48 48" aria-hidden="true"><rect width="48" height="48"/></svg><h3>Feature</h3></div></main>',
        ),
    )
)->toArray();
$artifactInlineSvgMarkup = (string) ($artifactInlineSvg['serialized_blocks'] ?? '');
$assert(str_contains($artifactInlineSvgMarkup, '<!-- wp:paragraph') && str_contains($artifactInlineSvgMarkup, 'assets/materialized-svg/'), 'source-relative materialized SVG remains a native RichText image object');
$assert(! str_contains($artifactInlineSvgMarkup, '<!-- wp:html'), 'source-relative materialized SVG does not fall back to core/html');

$largeCssSizedInlineSvgArtwork = ( new HtmlTransformer() )->transform(
    '<style>.hero-cover{width:100%;max-width:380px;aspect-ratio:1;display:block}</style><main><svg class="hero-cover" viewBox="0 0 500 500" role="img" aria-label="Hero cover">' . str_repeat('<rect width="500" height="500" fill="#111"/>', 2000) . '</svg></main>'
)->toArray();
$largeCssSizedInlineSvgArtworkMarkup = (string) ($largeCssSizedInlineSvgArtwork['serialized_blocks'] ?? '');
$assert(str_contains($largeCssSizedInlineSvgArtworkMarkup, '<!-- wp:image'), 'large CSS-sized inline SVG artwork materializes as native image without a data URI budget');
$assert(! str_contains($largeCssSizedInlineSvgArtworkMarkup, '<svg class="hero-cover" viewBox="0 0 500 500" role="img" aria-label="Hero cover" width="500" height="500"'), 'large CSS-sized inline SVG artwork does not inject intrinsic SVG dimensions over source CSS sizing');

$percentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="100%" viewBox="0 0 620 380" role="img" aria-label="Responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$percentageWidthSvgMarkup = (string) ($percentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($percentageWidthSvgMarkup, 'style="width:100%;height:auto"') && ! str_contains($percentageWidthSvgMarkup, 'height:380px') && str_contains((string) ($percentageWidthSvg['assets'][0]['content'] ?? ''), 'viewBox="0 0 620 380"'), 'percentage-width inline SVG core/image matches the WordPress 7.0.4 width-only save shape');

$fractionalPercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width=".5%" viewBox="0 0 620 380" role="img" aria-label="Fractional responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$fractionalPercentageWidthSvgMarkup = (string) ($fractionalPercentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($fractionalPercentageWidthSvgMarkup, 'style="width:.5%;height:auto"') && ! str_contains($fractionalPercentageWidthSvgMarkup, 'height:380px'), 'fractional percentage-width inline SVG core/image uses the WordPress width-only save shape');

$signedPercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="+.5%" viewBox="0 0 620 380" role="img" aria-label="Signed responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$signedPercentageWidthSvgMarkup = (string) ($signedPercentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($signedPercentageWidthSvgMarkup, 'style="width:+.5%;height:auto"') && ! str_contains($signedPercentageWidthSvgMarkup, 'height:380px'), 'signed fractional percentage-width inline SVG core/image uses the WordPress width-only save shape');

$exponentPercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="1e2%" viewBox="0 0 620 380" role="img" aria-label="Exponent responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$exponentPercentageWidthSvgMarkup = (string) ($exponentPercentageWidthSvg['serialized_blocks'] ?? '');
$assert(str_contains($exponentPercentageWidthSvgMarkup, 'style="width:1e2%;height:auto"') && ! str_contains($exponentPercentageWidthSvgMarkup, 'height:380px'), 'exponent percentage-width inline SVG core/image uses the WordPress width-only save shape');

$negativePercentageWidthSvg = ( new HtmlTransformer() )->transform('<main><svg width="-1%" viewBox="0 0 620 380" role="img" aria-label="Invalid negative responsive map"><rect width="620" height="380" fill="#111"/></svg></main>')->toArray();
$negativePercentageWidthSvgMarkup = (string) ($negativePercentageWidthSvg['serialized_blocks'] ?? '');
$assert(! str_contains($negativePercentageWidthSvgMarkup, 'width:-1%') && str_contains($negativePercentageWidthSvgMarkup, 'height:380px'), 'negative SVG percentage width is rejected as invalid non-negative SVG geometry');

$fixedBackgroundLayer = ( new HtmlTransformer() )->transform(
    '<style>.page-bg{position:fixed;inset:0;z-index:-1;background:linear-gradient(180deg,#211,#000)}</style><main><div class="page-bg" aria-hidden="true"></div><section class="hero"><h1>Hero</h1></section></main>'
)->toArray();
$fixedBackgroundLayerMarkup = (string) ($fixedBackgroundLayer['serialized_blocks'] ?? '');
$assert(str_contains($fixedBackgroundLayerMarkup, 'page-bg'), 'fixed background visual layer keeps its CSS-addressable class');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*page-bg[^"]*"/', $fixedBackgroundLayerMarkup), 'fixed background visual layer materializes as an empty group wrapper for source CSS');
$fixedBackgroundEditorCss = implode("\n", array_map(static fn (array $asset): string => 'editor-static-state' === ($asset['source'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fixedBackgroundLayer['assets'] ?? array()));
$assert(str_contains($fixedBackgroundLayerMarkup, 'blocks-engine-empty-visual-group') && str_contains($fixedBackgroundEditorCss, '.blocks-engine-empty-visual-group.wp-block-group__placeholder{min-height:0!important;overflow:hidden!important}') && str_contains($fixedBackgroundEditorCss, '.block-editor-block-list__block>div:not([class]):not([id]):not([style]):has(>.blocks-engine-empty-visual-group.wp-block-group__placeholder){display:contents}'), 'empty painted groups retain source positioning while their WordPress transport wrapper cannot reserve flow geometry');
$assert(str_contains($fixedBackgroundEditorCss, '.blocks-engine-empty-visual-group.wp-block-group__placeholder>*{display:none!important}'), 'painted source layers withhold core empty-group variation pickers so they do not stack layout controls in the editor');
$assert(str_contains($fixedBackgroundEditorCss, '.blocks-engine-empty-visual-group.wp-block-group__placeholder>.components-placeholder.is-large{display:none!important}'), 'painted source layers override Core’s large empty-group placeholder display rule in the editor');
// Reserving height for a withheld picker displaces every following block, which
// moves the whole source composition down the editor canvas.

$authoredLayoutBackgroundLayer = ( new HtmlTransformer() )->transform(
    '<style>.hero{display:flex;position:relative}.hero-bg{position:absolute;inset:0;z-index:-1;background:linear-gradient(180deg,#211,#000)}</style><main><div class="hero"><div class="hero-bg"></div><h1>Hero</h1></div></main>'
)->toArray();
$authoredLayoutBackgroundLayerMarkup = (string) ($authoredLayoutBackgroundLayer['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*hero-bg[^"]*blocks-engine-empty-visual-group[^"]*"/', $authoredLayoutBackgroundLayerMarkup) || 1 === preg_match('/<div class="[^"]*wp-block-group[^"]*blocks-engine-empty-visual-group[^"]*hero-bg[^"]*"/', $authoredLayoutBackgroundLayerMarkup), 'contentless painted layers inside authored flex layouts use the empty-visual-group classification');
$assert(str_contains($authoredLayoutBackgroundLayerMarkup, '<h1') && str_contains($authoredLayoutBackgroundLayerMarkup, 'Hero'), 'authored flex content beside a painted empty layer remains native');

$styleOnlyVisualShell = ( new HtmlTransformer() )->transform(
    '<style>.footer-wrap{background:#000}.footer-wrap .container{padding:40px 0}</style><main><div class="footer-wrap"><div class="container"><style>.footer-wrap{min-height:80px}</style></div></div></main>'
)->toArray();
$styleOnlyVisualShellMarkup = (string) ($styleOnlyVisualShell['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*footer-wrap[^"]*"/', $styleOnlyVisualShellMarkup), 'visual shell containing only stylesheet metadata keeps its outer source wrapper');
$assert(1 === preg_match('/<div class="[^"]*wp-block-group[^"]*container[^"]*"/', $styleOnlyVisualShellMarkup), 'visual shell containing only stylesheet metadata keeps its nested source wrapper');
$assert(! str_contains($styleOnlyVisualShellMarkup, '<style') && ! str_contains($styleOnlyVisualShellMarkup, '<!-- wp:html'), 'stylesheet metadata does not materialize as visible block content');

// Theme options can mention columns without making their wrapper a column layout.
foreach ( array( 'theme-single-column-width-full', 'theme_single_columns_width_full' ) as $unrelatedColumnClass ) {
    $ordinaryDocument = ( new HtmlTransformer() )->transform(
        '<div class="document ' . $unrelatedColumnClass . '"><div class="page"><h1>About</h1><p>Story</p></div><div class="notice"><p>Notice</p></div><div class="widget"><p>Widget</p></div></div>'
    )->toArray();
    $assert('core/group' === ($ordinaryDocument['blocks'][0]['blockName'] ?? ''), 'an unrelated column fragment in ' . $unrelatedColumnClass . ' keeps normal document flow');
    $assert(
        array( 'core/group', 'core/group', 'core/group' ) === array_column($ordinaryDocument['blocks'][0]['innerBlocks'] ?? array(), 'blockName'),
        'ordinary document children do not become equal-width columns for ' . $unrelatedColumnClass
    );
}

$explicitColumnClass = ( new HtmlTransformer() )->transform(
    '<div class="layout columns featured"><div><p>First</p></div><div><p>Second</p></div></div>'
)->toArray();
$assert('core/columns' === ($explicitColumnClass['blocks'][0]['blockName'] ?? ''), 'a complete columns class token retains semantic column recognition');

$classOwnedGrid = ( new HtmlTransformer() )->transform('<style>.hero-inner{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(260px,.9fr);gap:4rem}</style><main><div class="hero-inner"><div>Text</div><div>Art</div></div></main>')->toArray();
$classOwnedGridMarkup = (string) ($classOwnedGrid['serialized_blocks'] ?? '');
$assert(str_contains($classOwnedGridMarkup, 'hero-inner'), 'class-owned CSS grid keeps the source class');
$assert(! str_contains($classOwnedGridMarkup, 'is-layout-grid'), 'class-owned CSS grid avoids WP layout classes that override exact source tracks');

$explicitGridPlacement = ( new HtmlTransformer() )->transform('<style>.essay{display:grid;grid-template-columns:1fr minmax(0,900px) 320px;gap:3rem}.essay__body{grid-column:2}.essay__side{grid-column:3}</style><main><div class="essay"><article class="essay__body">Body</article><aside class="essay__side">Sidebar</aside></div></main>')->toArray();
$explicitGridPlacementMarkup = (string) ($explicitGridPlacement['serialized_blocks'] ?? '');
$assert(str_contains($explicitGridPlacementMarkup, 'wp-block-group') && str_contains($explicitGridPlacementMarkup, 'essay') && str_contains($explicitGridPlacementMarkup, 'blocks-engine-css-owned-layout'), 'explicitly positioned grid children retain their core group track container');
$assert(! str_contains($explicitGridPlacementMarkup, '<!-- wp:columns'), 'explicitly positioned grid children do not become flex-based core columns');

$classOwnedFlex = ( new HtmlTransformer() )->transform('<style>.hero{display:flex;align-items:center;min-height:100vh}</style><main><section class="hero"><div>Text</div></section></main>')->toArray();
$classOwnedFlexMarkup = (string) ($classOwnedFlex['serialized_blocks'] ?? '');
$assert(str_contains($classOwnedFlexMarkup, 'hero'), 'class-owned CSS flex keeps the source class');
$assert(! str_contains($classOwnedFlexMarkup, 'is-layout-flex'), 'class-owned CSS flex avoids WP layout classes that override exact source layout');

$inlineBreadcrumb = ( new HtmlTransformer() )->transform(
    '<style>.crumb{display:flex;gap:.5rem;padding:20px 0 0}.crumb > a{color:blue}.crumb > .sep{color:#666}</style><main><nav class="crumb" aria-label="Breadcrumb"><a href="/exhibitions">Exhibitions</a><span class="sep">/</span><span>Current</span></nav><section>Exhibition</section></main>'
)->toArray();
$inlineBreadcrumbMarkup = (string) ($inlineBreadcrumb['serialized_blocks'] ?? '');
$inlineBreadcrumbCss = implode("\n", array_column($inlineBreadcrumb['assets'] ?? array(), 'content'));
$inlineBreadcrumbNavMarkup = strstr($inlineBreadcrumbMarkup, '</nav>', true) ?: '';
$assert(str_contains($inlineBreadcrumbMarkup, '<nav class="wp-block-group crumb '), 'inline-only semantic navigation retains its nav group wrapper');
$assert(1 === substr_count($inlineBreadcrumbNavMarkup, '<p class="blocks-engine-inline-layout-carrier">') && 2 === preg_match_all('/<p class="[^"]*\bblocks-engine-synthetic-paragraph\b[^"]*\bblocks-engine-semantic-/', $inlineBreadcrumbNavMarkup), 'authored flex navigation keeps each direct token as an atomic layout item: the link in a carrier, each text span as its own paragraph');
$assert(str_contains($inlineBreadcrumbMarkup, '<a href="/exhibitions">Exhibitions</a>') && str_contains($inlineBreadcrumbMarkup, '>Current<'), 'inline-only semantic navigation preserves link and text token order');
$assert(str_contains($inlineBreadcrumbCss, '.crumb > p.blocks-engine-inline-layout-carrier > a{color:blue}') && 1 === preg_match('/:where\(\.blocks-engine-semantic-[^)]*\)[^{]*\{color:#666\}/', $inlineBreadcrumbCss), 'authored flex navigation projects direct-child selectors through the link carrier and the separator paragraph');
$assert('pass' === ($inlineBreadcrumb['source_reports']['wp_block_validity']['status'] ?? ''), 'authored flex navigation carriers remain editor-valid');

$anchorMenu = ( new HtmlTransformer() )->transform(
    '<style>.site-header nav{display:flex}.site-header .nav-action{padding:.58rem .9rem;border:1px solid #fff}</style><header class="site-header"><nav><a href="#pipeline">Pipeline</a><a class="nav-action" href="#maintenance">Maintenance</a></nav></header>'
)->toArray();
$anchorMenuMarkup = (string) ($anchorMenu['serialized_blocks'] ?? '');
$anchorMenuCss = implode("\n", array_column($anchorMenu['assets'] ?? array(), 'content'));
$assert(str_contains($anchorMenuMarkup, '<!-- wp:navigation '), 'all-anchor flex navigation remains a native navigation block');
$assert(str_contains($anchorMenuCss, '.site-header .nav-action{padding:.58rem .9rem;border:1px solid #fff}'), 'all-anchor navigation preserves class selectors on native navigation items');
$assert(! str_contains($anchorMenuCss, 'blocks-engine-inline-layout-carrier > .nav-action'), 'all-anchor navigation selectors are not projected through absent inline carriers');

$leadingFlowFormat = ( new HtmlTransformer() )->transform(
    '<main><div class="callout"><strong>Private beta</strong><p>Use your workspace token.</p></div><p>Ordinary <strong>inline prose</strong> remains together.</p></main>'
)->toArray();
$leadingFlowFormatMarkup = (string) ($leadingFlowFormat['serialized_blocks'] ?? '');
$assert(str_contains($leadingFlowFormatMarkup, '<p class="blocks-engine-inline-layout-carrier"><strong>Private beta</strong></p>'), 'a leading semantic format before a block uses a boxless valid carrier');
$assert(str_contains($leadingFlowFormatMarkup, '<p>Ordinary <strong>inline prose</strong> remains together.</p>'), 'ordinary inline prose remains one RichText flow');
$assert('pass' === ($leadingFlowFormat['source_reports']['wp_block_validity']['status'] ?? ''), 'leading semantic flow carriers remain editor-valid');

$loneStyledInline = ( new HtmlTransformer() )->transform(
    '<style>.label-row{padding:.5rem 1rem;border-bottom:1px solid #242424}.label{font-size:10px;line-height:15px;letter-spacing:1px;font-weight:500}</style>'
    . '<div class="card"><div class="label-row"><span class="label">01 / 05</span></div><p>Script vidéo 20 secondes</p></div>'
)->toArray();
$loneStyledInlineMarkup = (string) ($loneStyledInline['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<p class="label blocks-engine-synthetic-paragraph [^"]*">01 \/ 05<\/p>/', $loneStyledInlineMarkup) && ! str_contains($loneStyledInlineMarkup, 'blocks-engine-inline-layout-carrier'), 'a lone styled span in a padded flow wrapper is its own inline paragraph');
$assert(! str_contains($loneStyledInlineMarkup, '<p class="blocks-engine-synthetic-paragraph"><mark'), 'the span is not rewrapped as a synthetic paragraph host');
$assert('pass' === ($loneStyledInline['source_reports']['wp_block_validity']['status'] ?? ''), 'lone styled inline carriers remain editor-valid');

$addressableInline = (new HtmlTransformer())->transform(
    '<style>.facts{display:flex}.value {display:inline-block;font-weight:700}#status-value {min-width:12ch}</style>'
    . '<section class="facts"><span id="status-value" class="value">Current editable text</span><span id="status-label" style="visibility:visible">Label</span></section>'
)->toArray();
$addressableMarkup = (string) ($addressableInline['serialized_blocks'] ?? '');
$addressableCss = implode("\n", array_column($addressableInline['assets'] ?? array(), 'content'));
$assert(str_contains($addressableMarkup, '<p id="status-value" class="blocks-engine-inline-layout-carrier blocks-engine-addressable-inline-block value">Current editable text</p>'), 'simple standalone span identity moves onto a native paragraph anchor so RichText edits preserve it');
$assert(!str_contains($addressableMarkup, '<span id="status-value"') && str_contains($addressableMarkup, '<span id="status-label" style="visibility:visible">Label</span>'), 'addressable inline conversion keeps complex or styled spans on the existing preservation path');
$assert(str_contains($addressableCss, 'p.blocks-engine-addressable-inline-block){display:inline-block!important}') && 'pass' === ($addressableInline['source_reports']['wp_block_validity']['status'] ?? ''), 'addressable native paragraph retains inline sizing and editor-valid serialization');
$assert(str_contains($addressableCss, 'p.blocks-engine-inline-layout-carrier.value{display:inline-block;font-weight:700}') && str_contains($addressableCss, 'p.blocks-engine-inline-layout-carrier#status-value{min-width:12ch}'), 'source class and ID rules with whitespace still style the moved inline target after RichText edits');

$paddedTextWrapper = ( new HtmlTransformer() )->transform(
    '<style>.copy{padding:1rem;font-size:.875rem;line-height:1.625}</style><div class="copy">PLAN 1 (0-3s)</div>'
)->toArray();
$paddedTextWrapperMarkup = (string) ($paddedTextWrapper['serialized_blocks'] ?? '');
$assert(str_contains($paddedTextWrapperMarkup, '<p class="copy blocks-engine-lowered-paragraph">PLAN 1 (0-3s)</p>'), 'a childless padded text wrapper is one lowered paragraph that keeps its padded box');
$assert('pass' === ($paddedTextWrapper['source_reports']['wp_block_validity']['status'] ?? ''), 'padded text wrapper paragraphs remain editor-valid');

$outlineButton = ( new HtmlTransformer() )->transform(
    '<main><a class="btn btn-secondary" style="display:inline-block;padding:1rem 2rem;border:1px solid #c4a070;background:transparent;color:#eee;text-transform:uppercase" href="/tickets"><span>Tickets</span></a></main>'
)->toArray();
$outlineButtonMarkup = (string) ($outlineButton['serialized_blocks'] ?? '');
$outlineButtonCss = implode("\n", array_column($outlineButton['assets'] ?? array(), 'content'));
$assert(str_contains($outlineButtonMarkup, '<!-- wp:button'), 'styled anchor with presentational span materializes as core/button');
$assert(str_contains($outlineButtonMarkup, 'background-color:transparent'), 'outline button carries transparent background to suppress default theme fill');
$assert(! str_contains($outlineButtonCss, 'border-radius:0'), 'outline button does not infer a square radius from its border declarations');
$assert(! str_contains($outlineButtonMarkup, '<div class="wp-block-button btn btn-secondary'), 'outline button with native styles avoids duplicating source button chrome on the outer wrapper');
$assert(! str_contains($outlineButtonMarkup, '<span>Tickets</span>'), 'button label unwraps presentational span to avoid nested default styling');
$squareDefaultAnchor = ( new HtmlTransformer() )->transform('<style>.btn{display:inline-flex;padding:1rem 2rem}.btn-fire{background:#d24a24;color:white}</style><a class="btn btn-fire" href="/menu">Menu</a>')->toArray();
$squareDefaultAnchorCss = implode("\n", array_column($squareDefaultAnchor['assets'] ?? array(), 'content'));
$assert(str_contains($squareDefaultAnchorCss, 'border-radius:0!important'), 'direct button-like anchors suppress native theme rounding when the source declares no radius');
$shorthandRadiusAnchor = ( new HtmlTransformer() )->transform('<style>#pill{--rd:100px 100px 100px 100px}.pill .cta{display:inline-flex;padding:1rem 2rem;background:#eec355;border-radius:var(--corvid-border-radius,var(--rd,0))}</style><div id="pill" class="pill"><a class="cta" href="/talk">Lets talk</a></div>')->toArray();
$shorthandRadiusCss = implode("\n", array_column($shorthandRadiusAnchor['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($shorthandRadiusAnchor['serialized_blocks'] ?? ''), 'style="border-radius:100px 100px 100px 100px;') && ! str_contains($shorthandRadiusCss, 'border-radius:0!important'), 'a source shorthand radius replaces the theme default instead of being squared off', $shorthandRadiusCss);

$descendantSurfaceButton = ( new HtmlTransformer() )->transform(
    '<style>.cta{display:inline-block;border:1px solid #000}.cta .cta-inner{display:inline-block;box-sizing:border-box;min-width:170px;padding:22px 26px;background:#fff;color:#000;font:700 16px/16px Montserrat}</style><div style="text-align:center"><a class="cta" href="/learn"><span class="cta-inner">Learn more</span></a></div>'
)->toArray();
$descendantSurfaceButtonMarkup = (string) ($descendantSurfaceButton['serialized_blocks'] ?? '');
$descendantSurfaceButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $descendantSurfaceButton['assets'] ?? array()));
$assert(str_contains($descendantSurfaceButtonMarkup, '<!-- wp:button') && str_contains($descendantSurfaceButtonMarkup, '"justifyContent":"center"'), 'composite button surfaces remain native and inherit source wrapper alignment');
$assert(str_contains($descendantSurfaceButtonCss, '> :where(.wp-block-button__link)') && str_contains($descendantSurfaceButtonCss, 'min-width:170px') && str_contains($descendantSurfaceButtonCss, 'padding:22px 26px'), 'composite button descendant selectors project their complete painted geometry onto the native link');
$assert('pass' === ($descendantSurfaceButton['source_reports']['wp_block_validity']['status'] ?? ''), 'composite button surface conversion remains editor-valid');

$flexAnchorButton = ( new HtmlTransformer() )->transform(
    '<style>.product-row{display:flex;align-items:center;gap:1rem;padding:1rem;background:#123456}.product-row__name{flex:1}</style><main><a class="product-row" href="/product"><span class="product-row__name">Product</span><span>$25</span></a></main>'
)->toArray();
$flexAnchorButtonAttrs = $flexAnchorButton['blocks'][0]['innerBlocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$flexAnchorButtonMarkup = (string) ($flexAnchorButton['serialized_blocks'] ?? '');
$flexAnchorButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexAnchorButton['assets'] ?? array()));
$assert(str_contains((string) ($flexAnchorButtonAttrs['className'] ?? ''), 'blocks-engine-control-') && ! str_contains((string) ($flexAnchorButtonAttrs['className'] ?? ''), 'product-row'), 'styled anchor button uses a generated control marker instead of its source anchor class');
$assert(! str_contains($flexAnchorButtonMarkup, 'wp-block-button product-row') && ! str_contains($flexAnchorButtonMarkup, 'wp-element-button product-row'), 'styled anchor button keeps source anchor classes out of canonical core/button markup');
$assert(str_contains($flexAnchorButtonCss, '> :where(.wp-block-button__link):not(be-t-0){display:flex;align-items:center;gap:1rem') && str_contains($flexAnchorButtonCss, 'blocks-engine-richtext-marker') && str_contains($flexAnchorButtonCss, '{flex:1}'), 'styled anchor root and descendant selectors project through the generated marker with priority over core button defaults');
$assert(1 === preg_match('/class="product-row__name[ "]/', $flexAnchorButtonMarkup), 'styled anchor button preserves descendant classes in its RichText content');
$assert('pass' === ($flexAnchorButton['source_reports']['wp_block_validity']['status'] ?? ''), 'styled anchor button remains editor-valid with marker-projected source selectors');

$flexChainButton = ( new HtmlTransformer() )->transform(
    '<style>.stack{display:flex;flex-direction:column;gap:2rem}.row{display:flex;align-items:center;gap:1rem;padding:1rem;background:#123456}.row__name{flex:1}</style><main><div class="stack"><a class="row" href="/product"><span class="row__name">Product</span><span>$25</span></a></div></main>'
)->toArray();
$flexChainButtonMarkup = (string) ($flexChainButton['serialized_blocks'] ?? '');
$flexChainButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexChainButton['assets'] ?? array()));
$assert(str_contains($flexChainButtonMarkup, 'wp-block-buttons blocks-engine-control-') && str_contains($flexChainButtonMarkup, 'wp-block-button blocks-engine-control-'), 'direct flex-child anchor carries one generated marker across both synthetic wrappers');
$assert(str_contains($flexChainButtonCss, '.wp-block-buttons){width:auto!important}') && str_contains($flexChainButtonCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0;width:100%!important}') && str_contains($flexChainButtonCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'), 'direct column flex-child anchor follows parent sizing while only the synthetic inner wrapper has neutral margin');
$assert('pass' === ($flexChainButton['source_reports']['wp_block_validity']['status'] ?? ''), 'direct flex-child wrapper chain remains editor-valid');

// A column flex parent with a keyword `align-items` (not the stretch default)
// does not stretch its children on the cross axis, so a content-sized source
// anchor must keep hugging its label instead of filling the row (issue: a
// centered hero CTA rendered 6.7x too wide -- 209px source vs 1392px import).
$flexChainButtonCentered = ( new HtmlTransformer() )->transform(
    '<style>.stack{display:flex;flex-direction:column;align-items:center;gap:2rem}.cta{border:1px solid #111;padding:12px 32px;text-transform:uppercase}</style><main><div class="stack"><a class="cta" href="/listen">Listen on Spotify</a></div></main>'
)->toArray();
$flexChainButtonCenteredMarkup = (string) ($flexChainButtonCentered['serialized_blocks'] ?? '');
$flexChainButtonCenteredCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexChainButtonCentered['assets'] ?? array()));
$assert(
    str_contains($flexChainButtonCenteredMarkup, 'wp-block-buttons blocks-engine-control-')
        && 1 === preg_match('/wp-block-button\b[^"]*\bblocks-engine-control-/', $flexChainButtonCenteredMarkup),
    'centered column flex-child anchor still carries one generated marker across both synthetic wrappers',
    $flexChainButtonCenteredMarkup
);
$assert(
    str_contains($flexChainButtonCenteredCss, '.wp-block-buttons){display:block!important;gap:0!important}')
        && str_contains($flexChainButtonCenteredCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0}')
        && str_contains($flexChainButtonCenteredCss, '.wp-block-button__link){box-sizing:border-box}')
        && ! preg_match('/\.wp-block-buttons\)\{[^}]*width:100%!important/', $flexChainButtonCenteredCss)
        && ! str_contains($flexChainButtonCenteredCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'),
    'a centered column flex parent does not stretch a content-sized source anchor to fill the row',
    $flexChainButtonCenteredCss
);
$assert('pass' === ($flexChainButtonCentered['source_reports']['wp_block_validity']['status'] ?? ''), 'centered direct flex-child wrapper chain remains editor-valid');

$flexAnchorAutoMargin = ( new HtmlTransformer() )->transform(
    '<style>.nav{display:flex;align-items:center;gap:1rem}.nav__brand{font-weight:700}.nav__cta{display:inline-flex;padding:.5rem 1rem;background:#123456;color:#fff;margin-right:auto}.nav__action{display:inline-flex;padding:.5rem 1rem;background:#456789;color:#fff}</style><main><nav class="nav"><a class="nav__brand" href="/">Brand</a><a class="nav__cta" href="/start">Start</a><button class="nav__action" type="button">Menu</button></nav></main>'
)->toArray();
$flexAnchorAutoMarginMarkup = (string) ($flexAnchorAutoMargin['serialized_blocks'] ?? '');
$flexAnchorAutoMarginCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $flexAnchorAutoMargin['assets'] ?? array()));
$assert(preg_match('/\.wp-block-buttons\.blocks-engine-control-[^{]+\{margin-right:auto\}/', $flexAnchorAutoMarginCss) && 2 === substr_count($flexAnchorAutoMarginMarkup, 'wp-block-buttons'), 'direct flex anchor preserves its authored auto margin on the lowered source flex-item wrapper beside navigation and button siblings');
$assert(str_contains($flexAnchorAutoMarginCss, '.wp-block-buttons){display:block!important;gap:0!important}') && ! str_contains($flexAnchorAutoMarginCss, '.wp-block-buttons){display:block!important;gap:0!important;margin:0!important}') && str_contains($flexAnchorAutoMarginCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0}'), 'direct flex bridge leaves source wrapper margins intact while neutralizing only the synthetic inner wrapper');
$assert('pass' === ($flexAnchorAutoMargin['source_reports']['wp_block_validity']['status'] ?? ''), 'direct flex anchor with auto margin remains editor-valid beside navigation and button siblings');

$anchorButtonMarginCases = array(
    'directional' => array(
        'source'   => 'margin-left:2rem;margin-right:3rem',
        'expected' => array( 'right' => '3rem', 'left' => '2rem' ),
        'css'      => 'margin-left:2rem;margin-right:3rem',
    ),
    'shorthand' => array(
        'source'   => 'margin:1rem 2rem 3rem 4rem',
        'expected' => array( 'top' => '1rem', 'right' => '2rem', 'bottom' => '3rem', 'left' => '4rem' ),
        'css'      => 'margin:1rem 2rem 3rem 4rem',
    ),
);
foreach ( $anchorButtonMarginCases as $marginCase => $margin ) {
    $directFlexMarginButton = ( new HtmlTransformer() )->transform(
        '<style>.stack{display:flex;flex-direction:column}.cta{display:inline-flex;padding:1rem;background:#123456;' . $margin['source'] . '}</style><main><div class="stack"><a class="cta" href="/start">Start</a></div></main>'
    )->toArray();
    $directFlexMarginWrapper = $directFlexMarginButton['blocks'][0]['innerBlocks'][0] ?? array();
    $directFlexMarginInner = $directFlexMarginWrapper['innerBlocks'][0] ?? array();
    $directFlexMarginCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $directFlexMarginButton['assets'] ?? array()));
    $assert(! isset($directFlexMarginInner['attrs']['style']['spacing']['margin']) && str_contains($directFlexMarginCss, '.wp-block-button){display:block!important;margin:0!important;min-width:0;width:100%!important}'), 'direct-flex ' . $marginCase . ' anchor keeps the synthetic inner core/button margin-neutral');
    $assert(str_contains($directFlexMarginCss, $margin['css']) && preg_match('/\.wp-block-buttons\.blocks-engine-control-[^{]+\{margin-right:' . preg_quote($margin['expected']['right'], '/') . ';margin-left:' . preg_quote($margin['expected']['left'], '/') . '\}/', $directFlexMarginCss), 'direct-flex ' . $marginCase . ' anchor preserves authored outer margin priority without !important');

    $fullWidthMarginButton = ( new HtmlTransformer() )->transform(
        '<style>.cta{display:inline-flex;padding:1rem;background:#123456;width:100%;' . $margin['source'] . '}</style><main><section><a class="cta" href="/start">Start</a></section></main>'
    )->toArray();
    $fullWidthMarginWrapper = $fullWidthMarginButton['blocks'][0] ?? array();
    $fullWidthMarginInner = $fullWidthMarginWrapper['innerBlocks'][0] ?? array();
    $fullWidthMarginCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fullWidthMarginButton['assets'] ?? array()));
    $assert(! isset($fullWidthMarginInner['attrs']['style']['spacing']['margin']) && str_contains($fullWidthMarginCss, '.wp-block-button){display:block!important;margin:0!important;width:100%!important}'), 'full-width ' . $marginCase . ' anchor keeps the synthetic inner core/button margin-neutral');
    $assert(str_contains($fullWidthMarginCss, $margin['css']) && preg_match('/\.wp-block-buttons\.blocks-engine-control-[^{]+\{margin-right:' . preg_quote($margin['expected']['right'], '/') . ';margin-left:' . preg_quote($margin['expected']['left'], '/') . '\}/', $fullWidthMarginCss), 'full-width ' . $marginCase . ' anchor preserves authored outer margin priority without !important');
}

$fullWidthAnchorButton = ( new HtmlTransformer() )->transform(
    '<style>.btn{display:inline-flex;align-items:center;padding:1rem;background:#123456}.btn--full{width:100%}</style><main><section><a class="btn btn--full selector-submit" href="/submit">Submit</a></section></main>'
)->toArray();
$fullWidthAnchorButtonMarkup = (string) ($fullWidthAnchorButton['serialized_blocks'] ?? '');
$fullWidthAnchorButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fullWidthAnchorButton['assets'] ?? array()));
$assert(! str_contains($fullWidthAnchorButtonMarkup, 'has-custom-width') && ! str_contains($fullWidthAnchorButtonMarkup, 'wp-block-button__width-100') && str_contains($fullWidthAnchorButtonMarkup, 'blocks-engine-control-'), 'styled full-width anchor uses the WordPress 7.1 core/button save shape and its generated marker');
$assert(! str_contains($fullWidthAnchorButtonMarkup, 'wp-block-button selector-submit') && ! str_contains($fullWidthAnchorButtonMarkup, 'wp-element-button selector-submit'), 'styled full-width anchor without descendants keeps authored root classes out of canonical button markup');
$assert(str_contains($fullWidthAnchorButtonCss, '.wp-block-buttons){display:block!important;gap:0!important;width:100%!important}') && str_contains($fullWidthAnchorButtonCss, '.wp-block-button){display:block!important;margin:0!important;width:100%!important}') && str_contains($fullWidthAnchorButtonCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'), 'styled full-width anchor bridges width through every synthetic wrapper while preserving source wrapper margins');
$assert('pass' === ($fullWidthAnchorButton['source_reports']['wp_block_validity']['status'] ?? ''), 'styled full-width anchor wrapper chain remains editor-valid');

$fullWidthNativeButton = ( new HtmlTransformer() )->transform(
    '<style>button{background:none;border:none}.btn{display:inline-flex;align-items:center;padding:1rem;background:#123456}.btn--full{width:100%}</style><main><section><button class="btn btn--full selector-submit" type="button">Submit</button></section></main>'
)->toArray();
$fullWidthNativeButtonMarkup = (string) ($fullWidthNativeButton['serialized_blocks'] ?? '');
$fullWidthNativeButtonAttrs = $fullWidthNativeButton['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$fullWidthNativeButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fullWidthNativeButton['assets'] ?? array()));
$assert(! isset($fullWidthNativeButtonAttrs['width']) && str_contains((string) ($fullWidthNativeButtonAttrs['className'] ?? ''), 'blocks-engine-control-') && ! str_contains((string) ($fullWidthNativeButtonAttrs['className'] ?? ''), 'selector-submit'), 'styled full-width native button omits the legacy width attribute and uses a generated marker instead of source root classes');
$assert(! str_contains($fullWidthNativeButtonMarkup, 'wp-block-button selector-submit') && ! str_contains($fullWidthNativeButtonMarkup, 'wp-element-button selector-submit'), 'styled full-width native button keeps source root classes out of canonical markup');
$assert(! str_contains((string) ($fullWidthNativeButtonAttrs['className'] ?? ''), 'is-style-outline') && '#123456' === ($fullWidthNativeButtonAttrs['style']['color']['background'] ?? null) && str_contains($fullWidthNativeButtonMarkup, 'border-radius:0px;background-color:#123456;') && str_contains($fullWidthNativeButtonCss, ':not([style*="background"]){background:none}'), 'a filled button variant carries its fill after an earlier native-button background reset without becoming an outline control');
$assert(str_contains($fullWidthNativeButtonMarkup, 'class="wp-block-button__link has-background wp-element-button"') && str_contains($fullWidthNativeButtonMarkup, 'background-color:#123456'), 'a filled button variant serializes its fill on the link, as core/button save() does');
$assert(str_contains($fullWidthNativeButtonCss, '.wp-block-buttons){display:block!important;gap:0!important;width:100%!important}') && str_contains($fullWidthNativeButtonCss, '.wp-block-button__link){box-sizing:border-box;width:100%!important}'), 'styled full-width native button projects root geometry through the wrapper chain without overriding source wrapper margins');
$assert('pass' === ($fullWidthNativeButton['source_reports']['wp_block_validity']['status'] ?? ''), 'styled full-width native button wrapper chain remains editor-valid');

$responsiveFullWidthButton = ( new HtmlTransformer() )->transform(
    '<style>.row{display:flex}.btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;padding:12px 20px;background:#fc0}@media(min-width:992px){.btn{width:auto;padding:8px 16px}}</style><main><div class="row"><a class="btn" href="/signup"><svg viewBox="0 0 24 24"><path d="M0 0"/></svg><span>Sign Up</span></a></div></main>'
)->toArray();
$responsiveFullWidthButtonMarkup = (string) ($responsiveFullWidthButton['serialized_blocks'] ?? '');
$responsiveFullWidthButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $responsiveFullWidthButton['assets'] ?? array()));
$responsiveFullWidthButtonMarker = preg_match('/\bblocks-engine-control-[^\s"]+/', $responsiveFullWidthButtonMarkup, $matches) ? $matches[0] : '';
$assert(str_contains($responsiveFullWidthButtonCss, '@media(min-width:992px)') && str_contains($responsiveFullWidthButtonCss, 'width:auto'), 'responsive full-width button retains its desktop intrinsic-width author rule');
$assert(str_contains($responsiveFullWidthButtonMarkup, '<img src="assets/materialized-svg/') && str_contains($responsiveFullWidthButtonMarkup, '<span>Sign Up</span>'), 'responsive full-width button retains nested icon and label content');
$assert(str_contains($responsiveFullWidthButtonCss, 'display:flex;align-items:center;justify-content:center;gap:8px') && str_contains($responsiveFullWidthButtonCss, '@media(min-width:992px)') && str_contains($responsiveFullWidthButtonCss, 'padding:8px 16px') && ! str_contains($responsiveFullWidthButtonCss, 'padding:8px 16px!important') && ! str_contains($responsiveFullWidthButtonCss, 'padding-top:12px!important'), 'responsive icon button keeps its authored flex row and stylesheet-owned desktop padding without overriding editor padding');
$assert('' !== $responsiveFullWidthButtonMarker && ! str_contains($responsiveFullWidthButtonCss, ':where(.' . $responsiveFullWidthButtonMarker . '.wp-block-buttons){display:block!important;gap:0!important;width:100%!important}'), 'responsive full-width button does not emit an unconditional generated full-width wrapper bridge');
$assert(str_contains($responsiveFullWidthButtonMarkup, 'wp-block-buttons blocks-engine-control-') && str_contains($responsiveFullWidthButtonMarkup, 'wp-block-button blocks-engine-control-') && 'pass' === ($responsiveFullWidthButton['source_reports']['wp_block_validity']['status'] ?? ''), 'responsive full-width button keeps the canonical wrapper save shape and validity');

$contextualSurfaceButton = ( new HtmlTransformer() )->transform(
    '<style>.cta{display:inline-block;border:1px solid #000}.cta .cta-inner{display:inline-block;min-width:170px;padding:22px 26px;border-radius:0;background-color:#00ff8e;color:#000;font-size:16px;line-height:1;font-weight:700}.highlight .cta-inner{background:#fff;color:#000}</style><div style="text-align:center"><a class="cta highlight" href="/learn"><span class="cta-inner">Learn more</span></a></div>'
)->toArray();
$contextualSurfaceButtonAttrs = $contextualSurfaceButton['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$contextualSurfaceButtonCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $contextualSurfaceButton['assets'] ?? array()));
$assert('#fff' === ($contextualSurfaceButtonAttrs['style']['color']['background'] ?? null) && 1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*background-color:#fff[;"]/', (string) ($contextualSurfaceButton['serialized_blocks'] ?? '')), 'later contextual background shorthand carries over an earlier descendant background color');
$assert('0' === ($contextualSurfaceButtonAttrs['style']['border']['radius'] ?? null) && 1 === preg_match('/<a class="wp-block-button__link[^"]*" style="border-radius:0;/', (string) ($contextualSurfaceButton['serialized_blocks'] ?? '')), 'authored square button borders carry the suppression of rounded theme defaults');
$assert(! str_contains((string) ($contextualSurfaceButtonAttrs['className'] ?? ''), 'cta-inner'), 'descendant presentation classes do not paint the structural core button wrapper');
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*color:#000;background-color:#fff[;"]/', (string) ($contextualSurfaceButton['serialized_blocks'] ?? '')), 'native button carries resolved source paint inline, where it outranks theme defaults and stays owner-editable');

$declarativeCounter = ( new HtmlTransformer() )->transform(
    '<div id="element-counter-one"><div class="counter-number"><div class="content-number-bold"></div></div><div>YEARS</div></div><script>var PlatformElementSettings = true; _Element.prototype.settings = new PlatformElementSettings({"end":1350,"duration":2}); _Element.prototype.element_id = "counter-one";</script>'
)->toArray();
$assert(str_contains((string) ($declarativeCounter['serialized_blocks'] ?? ''), '>1350<'), 'bounded declarative counter settings materialize their final numeric state as editable content');
$externalDeclarativeCounter = ( new HtmlTransformer() )->transform(
    '<div id="element-counter-two"><div class="content-number-bold"></div><div>CLIENTS</div></div>',
    array( 'declarative_state_html' => '<script>var PlatformElementSettings = true; _Element.prototype.settings = new PlatformElementSettings({"end":27000}); _Element.prototype.element_id = "counter-two";</script>' )
)->toArray();
$assert(str_contains((string) ($externalDeclarativeCounter['serialized_blocks'] ?? ''), '>27000<'), 'declarative counter state materializes when artifact safety removes executable scripts before conversion');

$unlinkedWrappedImage = ( new HtmlTransformer() )->transform('<div class="image"><a><img src="testimonial.jpg" alt="Clients"></a><div class="caption"></div></div>')->toArray();
$unlinkedWrappedImageMarkup = (string) ($unlinkedWrappedImage['serialized_blocks'] ?? '');
$assert(str_contains($unlinkedWrappedImageMarkup, '<!-- wp:image') && str_contains($unlinkedWrappedImageMarkup, 'src="testimonial.jpg"'), 'image-only anchors without href preserve their image as a native block');

$imageCarrierButton = ( new HtmlTransformer() )->transform('<main><button class="gallery-trigger" type="button"><div class="gallery-frame"><media-image class="source-image"><img src="product.jpg" alt="Product"></media-image></div><svg aria-hidden="true"><path d="M0 0h1v1z"/></svg></button></main>')->toArray();
$imageCarrierButtonMarkup = (string) ($imageCarrierButton['serialized_blocks'] ?? '');
$assert(str_contains($imageCarrierButtonMarkup, '<!-- wp:custom/responsive-media') && str_contains($imageCarrierButtonMarkup, 'product.jpg'), 'an unlabeled image carrier control retains its inline custom image host');
$assert(! str_contains($imageCarrierButtonMarkup, '<!-- wp:button'), 'an unlabeled image carrier control does not route media through core/button RichText');
$multiImageCarrierButton = ( new HtmlTransformer() )->transform('<main><button class="gallery-trigger" type="button"><media-image><img src="one.jpg" alt="Product"></media-image><media-image><img src="two.jpg" alt="Product"></media-image></button></main>')->toArray();
$multiImageCarrierButtonMarkup = (string) ($multiImageCarrierButton['serialized_blocks'] ?? '');
$assert(2 === substr_count($multiImageCarrierButtonMarkup, '<!-- wp:custom/responsive-media') && str_contains($multiImageCarrierButtonMarkup, 'one.jpg') && str_contains($multiImageCarrierButtonMarkup, 'two.jpg'), 'an unlabeled multi-image gallery control retains every custom image host');
$assert(! str_contains($multiImageCarrierButtonMarkup, '<!-- wp:button'), 'an unlabeled multi-image gallery control does not flatten image alternatives into button RichText');

$dataAncestryLayout = ( new HtmlTransformer() )->transform('<style>[data-layout="grid"]{display:grid;grid-template-rows:100px}[data-layout="grid"] > [id="hero"]{position:relative;grid-area:2 / 1 / 3 / 2}</style><main><div data-layout="grid"><section id="hero"><p>Hero</p></section></div></main>')->toArray();
$dataAncestryCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $dataAncestryLayout['assets'] ?? array()));
$assert(str_contains($dataAncestryCss, ':where(#hero)') && str_contains($dataAncestryCss, 'position:relative'), 'source-proven data-attribute ancestry projects onto a surviving matched element ID');
$assert(str_contains($dataAncestryCss, ':where(.blocks-engine-attribute-') && ! str_contains($dataAncestryCss, '[data-layout="grid"]{') && str_contains((string) ($dataAncestryLayout['serialized_blocks'] ?? ''), 'blocks-engine-attribute-'), 'direct data-attribute layout selectors project through deterministic structural marker classes');

$dataAttributeFlex = ( new HtmlTransformer() )->transform('<style>[data-label="copy"]{flex-grow:1}</style><main><div style="display:flex"><div data-label="copy"><p>A flexible label</p></div></div></main>')->toArray();
$dataAttributeFlexCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $dataAttributeFlex['assets'] ?? array()));
$assert(str_contains($dataAttributeFlexCss, ':where(.blocks-engine-attribute-') && str_contains($dataAttributeFlexCss, 'flex-grow:1') && ! str_contains($dataAttributeFlexCss, '[data-label="copy"]'), 'data-attribute selectors carrying flex growth project through deterministic structural marker classes');
$assert(str_contains((string) ($dataAttributeFlex['serialized_blocks'] ?? ''), 'blocks-engine-attribute-') && 'pass' === ($dataAttributeFlex['source_reports']['wp_block_validity']['status'] ?? ''), 'flex growth attribute projection survives valid Gutenberg serialization');

$dataAttributePointerTarget = ( new HtmlTransformer() )->transform('<style>[data-mesh-id$="inlineContent"]{pointer-events:none;position:relative}[data-mesh-id$="gridContainer"]{display:grid}[data-mesh-id$="gridContainer"] > *{pointer-events:auto}</style><main><div data-mesh-id="header-inlineContent"><div data-mesh-id="header-gridContainer"><div id="menu"><a href="/contact">Contact</a></div><p id="copy">Copy</p></div></div></main>')->toArray();
$dataAttributePointerTargetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $dataAttributePointerTarget['assets'] ?? array()));
$assert(str_contains($dataAttributePointerTargetCss, ':where(.blocks-engine-attribute-') && str_contains($dataAttributePointerTargetCss, ':where(#menu)') && str_contains($dataAttributePointerTargetCss, 'pointer-events:none') && str_contains($dataAttributePointerTargetCss, 'pointer-events:auto'), 'data-attribute interaction boundaries retain disabled-container and enabled-child hit targeting after selector projection');
$assert(str_contains((string) ($dataAttributePointerTarget['serialized_blocks'] ?? ''), 'blocks-engine-attribute-') && 'pass' === ($dataAttributePointerTarget['source_reports']['wp_block_validity']['status'] ?? ''), 'pointer-event attribute projection survives valid Gutenberg serialization');

$mixedIdentityPointerTarget = ( new HtmlTransformer() )->transform('<style>[data-mesh-id$="-gridContainer"] > *{pointer-events:auto}</style><main><div data-mesh-id="header-gridContainer"><div id="menu"><a href="/contact">Contact</a></div><div><p>Copy</p></div></div></main>')->toArray();
$mixedIdentityPointerCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $mixedIdentityPointerTarget['assets'] ?? array()));
$assert(str_contains($mixedIdentityPointerCss, ':where(#menu)') && str_contains($mixedIdentityPointerCss, ':where(.blocks-engine-attribute-') && ! str_contains($mixedIdentityPointerCss, '[data-mesh-id$="-gridContainer"]'), 'data-attribute ancestry projects mixed ID and marker targets without retaining dead source ancestry');
$assert(str_contains((string) ($mixedIdentityPointerTarget['serialized_blocks'] ?? ''), 'blocks-engine-attribute-') && 'pass' === ($mixedIdentityPointerTarget['source_reports']['wp_block_validity']['status'] ?? ''), 'mixed-identity pointer targets retain projection markers through valid Gutenberg serialization');

$fallbackAttributeFlex = ( new HtmlTransformer() )->transform('<style>label[data-hook="checkbox-core"] div[data-hook="label-wrapper"]{flex-grow:1}</style><form method="post" action="#"><label data-hook="checkbox-core"><input type="checkbox" name="consent"><div data-hook="label-wrapper">Consent copy</div></label><button type="submit">Send</button></form>')->toArray();
$fallbackAttributeFlexCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fallbackAttributeFlex['assets'] ?? array()));
$fallbackAttributeFlexHtml = implode("\n", array_map(static fn (array $fallback): string => (string) ($fallback['html'] ?? ''), $fallbackAttributeFlex['fallbacks'] ?? array()));
$assert(str_contains($fallbackAttributeFlexHtml, 'data-hook="label-wrapper"') && str_contains($fallbackAttributeFlexHtml, 'blocks-engine-attribute-'), 'data-attribute projection markers survive inside bounded fallback islands');
$assert(str_contains($fallbackAttributeFlexCss, ':where(.blocks-engine-attribute-') && str_contains($fallbackAttributeFlexCss, 'flex-grow:1') && 'pass' === ($fallbackAttributeFlex['source_reports']['wp_block_validity']['status'] ?? ''), 'bounded fallback attribute projection remains styled and Gutenberg-valid');

$fallbackTagReset = ( new HtmlTransformer() )->transform('<style>p{margin:0}label[data-hook="checkbox-core"] div[data-hook="label-wrapper"]{flex-grow:1}</style><form method="post" action="#"><label data-hook="checkbox-core"><input type="checkbox"><div data-hook="label-wrapper"><p>Consent copy</p></div></label><button type="submit">Send</button></form>')->toArray();
$fallbackTagResetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $fallbackTagReset['assets'] ?? array()));
$fallbackTagResetHtml = implode("\n", array_map(static fn (array $fallback): string => (string) ($fallback['html'] ?? ''), $fallbackTagReset['fallbacks'] ?? array()));
$assert(str_contains($fallbackTagResetHtml, '<p class="blocks-engine-source-p-') && str_contains($fallbackTagResetCss, ':where(.blocks-engine-source-p-') && str_contains($fallbackTagResetCss, '{margin:0}'), 'source tag projection markers preserve authored resets on descendants inside bounded fallback islands');

$settledAttributeState = ( new HtmlTransformer() )->transform('<style>.animated:not([data-state="done"]){animation:fade 1s backwards paused}@keyframes fade{from{opacity:0}to{opacity:1}}</style><main><div class="animated" data-state="done"><img src="hero.jpg" alt="Hero"></div><div class="animated"><p>Pending</p></div></main>')->toArray();
$settledAttributeStateCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $settledAttributeState['assets'] ?? array()));
$assert(str_contains($settledAttributeStateCss, ':not(.blocks-engine-attribute-state-') && str_contains((string) ($settledAttributeState['serialized_blocks'] ?? ''), 'blocks-engine-attribute-state-'), 'negated data-attribute state selectors preserve source matching through specificity-equivalent marker classes');
$assert('pass' === ($settledAttributeState['source_reports']['wp_block_validity']['status'] ?? ''), 'settled data-attribute state projection preserves valid Gutenberg serialization');

$emptyDataLayoutCarrier = ( new HtmlTransformer() )->transform('<style>[data-mesh-id="header"]{height:auto;min-height:83px}</style><header id="site-header"><div><div data-mesh-id="header"></div></div></header>')->toArray();
$emptyDataLayoutCarrierCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyDataLayoutCarrier['assets'] ?? array()));
$assert(str_contains((string) ($emptyDataLayoutCarrier['serialized_blocks'] ?? ''), 'blocks-engine-attribute-'), 'empty data-addressed layout carriers survive as editable structural groups');
$assert(str_contains($emptyDataLayoutCarrierCss, ':where(.blocks-engine-attribute-') && str_contains($emptyDataLayoutCarrierCss, 'min-height:83px'), 'empty data-addressed layout carriers retain projected box geometry');

$roundedOutlineButton = ( new HtmlTransformer() )->transform(
    '<main><a class="btn btn-secondary" style="display:inline-block;padding:1rem 2rem;border:1px solid #c4a070;border-radius:12px;background:transparent;color:#eee" href="/tickets">Tickets</a></main>'
)->toArray();
$roundedOutlineButtonMarkup = (string) ($roundedOutlineButton['serialized_blocks'] ?? '');
$roundedOutlineButtonCss = implode("\n", array_column($roundedOutlineButton['assets'] ?? array(), 'content'));
$assert(str_contains($roundedOutlineButtonMarkup, 'border-radius:12px'), 'outline button carries an explicit source border radius');
$assert(! str_contains($roundedOutlineButtonCss, 'border-radius:0!important'), 'outline button does not override an explicit source border radius');

$wrapperOwnedButton = ( new HtmlTransformer() )->transform(
    '<main><div class="hero-cta" role="button" style="display:inline-flex;align-items:center;padding:14px 24px;border-radius:999px;background:#2563eb;color:#ffffff;font-weight:700"><a href="/start"><span>Start free</span></a></div></main>'
)->toArray();
$wrapperOwnedButtonMarkup = (string) ($wrapperOwnedButton['serialized_blocks'] ?? '');
$wrapperOwnedButtonCss = implode("\n", array_column($wrapperOwnedButton['assets'] ?? array(), 'content'));
$assert(str_contains($wrapperOwnedButtonMarkup, '<!-- wp:button'), 'button-like wrapper with a single simple anchor materializes as core/button');
$assert(str_contains($wrapperOwnedButtonMarkup, 'href="/start"'), 'button-like wrapper preserves the nested anchor URL on the native button');
$assert(str_contains($wrapperOwnedButtonMarkup, 'Start free'), 'button-like wrapper preserves the nested anchor label');
$assert(str_contains($wrapperOwnedButtonMarkup, 'background-color:#2563eb'), 'button-like wrapper carries wrapper-owned fill color to the native button chrome');
$assert(str_contains($wrapperOwnedButtonMarkup, 'color:#ffffff'), 'button-like wrapper carries wrapper-owned text color to the native button chrome');
$assert(str_contains($wrapperOwnedButtonMarkup, 'border-radius:999px'), 'button-like wrapper carries wrapper-owned radius to the native button chrome');
$assert(str_contains($wrapperOwnedButtonMarkup, 'padding-top:14px'), 'button-like wrapper carries wrapper-owned padding to the native button chrome');
$assert('pass' === ($wrapperOwnedButton['source_reports']['wp_block_validity']['status'] ?? ''), 'button-like wrapper conversion emits valid native button markup');

$fullWidthButton = ( new HtmlTransformer() )->transform(
    '<main><a class="btn tier-cta" style="display:inline-flex;width:100%;justify-content:center;padding:10px 18px;background:#111827;color:#ffffff" href="/pricing">Start free</a></main>'
)->toArray();
$fullWidthButtonMarkup = (string) ($fullWidthButton['serialized_blocks'] ?? '');
$assert(! isset($fullWidthButton['blocks'][0]['innerBlocks'][0]['attrs']['width']), '100% source button width omits the legacy core/button width attribute');
$assert(str_contains($fullWidthButtonMarkup, '<div class="wp-block-button btn tier-cta blocks-engine-native-button-') && ! str_contains($fullWidthButtonMarkup, 'has-custom-width') && ! str_contains($fullWidthButtonMarkup, 'wp-block-button__width-100'), '100% source button width emits the WordPress 7.1 wrapper shape plus its scoped native style marker');
$assert('pass' === ($fullWidthButton['source_reports']['wp_block_validity']['status'] ?? ''), 'full-width button serialization passes generated WordPress block validity checks');

$cssVariableButton = ( new HtmlTransformer() )->transform(
    '<style>:root{--amber:#f0ac22;--ink:#050d1a;--radius:6px}.btn-primary{padding:9px 20px;border-radius:var(--radius);background:var(--amber);color:var(--ink)}</style><main><a class="btn btn-primary" href="/start">Start free</a></main>'
)->toArray();
$cssVariableButtonMarkup = (string) ($cssVariableButton['serialized_blocks'] ?? '');
$cssVariableButtonCss = implode("\n", array_column($cssVariableButton['assets'] ?? array(), 'content'));
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*background-color:#f0ac22[;"]/', $cssVariableButtonMarkup), 'button CSS variable fill resolves to a concrete carried background color');
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*(?<![-a-z])color:#050d1a[;"]/', $cssVariableButtonMarkup), 'button CSS variable text color resolves to a concrete carried text color');
$assert(1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*border-radius:6px[;"]/', $cssVariableButtonMarkup), 'button CSS variable radius resolves to a concrete carried radius');
$assert(! str_contains($cssVariableButtonMarkup, 'var(--amber)'), 'button fill avoids leaking source-local CSS custom properties into standalone block markup');
$assert('pass' === ($cssVariableButton['source_reports']['wp_block_validity']['status'] ?? ''), 'CSS-variable button serialization passes generated WordPress block validity checks');

$ancestorVariableButton = ( new HtmlTransformer() )->transform(
    '<style>.hero{--fill:#fefefe;--edge:#111111;--curve:10px}.hero .cta{display:block;background:var(--fill);border:1px solid var(--edge);border-radius:var(--curve);color:#111;padding:8px 16px}</style><main class="hero"><a class="cta" href="/contact">Contact</a></main>'
)->toArray();
$ancestorVariableButtonMarkup = (string) ($ancestorVariableButton['serialized_blocks'] ?? '');
$ancestorVariableButtonCss = implode("\n", array_column($ancestorVariableButton['assets'] ?? array(), 'content'));
$assert(! str_contains($ancestorVariableButtonMarkup, 'var(--fill)') && 1 === preg_match('/<a class="wp-block-button__link[^"]*" style="[^"]*border-radius:10px;[^"]*background-color:#fefefe[;"]|<a class="wp-block-button__link[^"]*" style="[^"]*background-color:#fefefe;[^"]*border-radius:10px[;"]/', $ancestorVariableButtonMarkup), 'button native presentation resolves custom properties from its source ancestor cascade', $ancestorVariableButtonMarkup . "\nCSS:\n" . $ancestorVariableButtonCss);
$assert('pass' === ($ancestorVariableButton['source_reports']['wp_block_validity']['status'] ?? ''), 'ancestor-variable button serialization passes generated WordPress block validity checks');

$borderWidthVariableCta = ( new HtmlTransformer() )->transform(
    '<style>:root{--corvid-border-width:var(--brw,0)}.cta{display:inline-block;width:142px;height:40px;background:#1684d6;color:#fff;border-color:var(--corvid-border-width,var(--brw,0))}</style><a class="cta" href="/more">Meer info</a>'
)->toArray();
$borderWidthVariableCtaMarkup = (string) ($borderWidthVariableCta['serialized_blocks'] ?? '');
$borderWidthVariableCtaCss = implode("\n", array_column($borderWidthVariableCta['assets'] ?? array(), 'content'));
$assert(! isset($borderWidthVariableCta['blocks'][0]['attrs']['style']['border']['color']) && ! str_contains($borderWidthVariableCtaMarkup, 'has-border-color'), 'dimension-valued custom properties do not activate Gutenberg border color support');
$assert(str_contains($borderWidthVariableCtaMarkup, 'Meer info') && str_contains($borderWidthVariableCtaCss, 'width:142px;height:40px;background:#1684d6') && str_contains($borderWidthVariableCtaCss, 'border-color:var(--corvid-border-width,var(--brw,0))'), 'rejected CTA border color remains in authored CSS with its label, source fill, and dimensions');
$assert('pass' === ($borderWidthVariableCta['source_reports']['wp_block_validity']['status'] ?? ''), 'dimension-valued CTA border variable preserves valid Gutenberg serialization');

$plainWrappedLink = ( new HtmlTransformer() )->transform('<main><div class="card-link"><a href="/docs">Read docs</a></div></main>')->toArray();
$assert(! str_contains((string) ($plainWrappedLink['serialized_blocks'] ?? ''), '<!-- wp:button'), 'plain single-anchor wrappers without button signals do not become buttons');

$separatorResult = ( new HtmlTransformer() )->transform('<main><hr class="wp-block-separator has-alpha-channel-opacity has-css-opacity divider"></main>')->toArray();
$separatorMarkup = (string) ($separatorResult['serialized_blocks'] ?? '');
$separatorAttrs = $separatorResult['blocks'][0]['attrs'] ?? array();
$assert('divider' === ($separatorAttrs['className'] ?? ''), 'separator filters generated core classes from promoted className');
$assert(str_contains($separatorMarkup, 'class="wp-block-separator has-alpha-channel-opacity has-css-opacity divider"'), 'separator emits canonical generated classes plus source divider class exactly once');
$assert(1 === substr_count($separatorMarkup, 'has-alpha-channel-opacity'), 'separator serialization emits has-alpha-channel-opacity exactly once');
$assert(1 === substr_count($separatorMarkup, 'has-css-opacity'), 'separator serialization emits has-css-opacity exactly once');
$assert(! str_contains($separatorMarkup, 'wp-block-separator divider wp-block-separator'), 'separator serialization does not duplicate generated classes');

$boundedSeparator = ( new HtmlTransformer() )->transform('<main><hr class="rule" style="max-width:var(--max);margin:0 auto"></main>')->toArray();
$boundedSeparatorAttrs = $boundedSeparator['blocks'][0]['attrs'] ?? array();
$boundedSeparatorMarkup = (string) ($boundedSeparator['serialized_blocks'] ?? '');
$boundedSeparatorCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $boundedSeparator['assets'] ?? array()));
$assert(array('top' => '0', 'bottom' => '0') === ($boundedSeparatorAttrs['style']['spacing']['margin'] ?? null) && ! isset($boundedSeparatorAttrs['style']['dimensions']), 'separator keeps only spacing supported by its canonical core block attributes');
$assert(! str_contains($boundedSeparatorMarkup, 'margin-left:auto') && ! str_contains($boundedSeparatorMarkup, 'max-width:var(--max)') && str_contains($boundedSeparatorCss, 'margin-left:auto !important') && str_contains($boundedSeparatorCss, 'margin-right:auto !important') && str_contains($boundedSeparatorCss, 'max-width:var(--max) !important'), 'separator moves unsupported horizontal and width geometry to its generated carrier stylesheet');

$boundedColumn = ( new HtmlTransformer() )->transform(
    '<main><div class="column-row" style="display:flex"><article class="bounded-column"><h2>Article</h2><p>Body</p></article><aside><p>Aside</p></aside></div></main>',
    array('static_css' => ':root{--measure:42rem}.bounded-column{max-width:var(--measure);padding:1rem}')
)->toArray();
$boundedColumnBlock = $boundedColumn['blocks'][0]['innerBlocks'][0] ?? array();
$boundedColumnAttrs = $boundedColumnBlock['attrs'] ?? array();
$boundedColumnMarkup = (string) ($boundedColumn['serialized_blocks'] ?? '');
$boundedColumnCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $boundedColumn['assets'] ?? array()));
$assert('core/group' === ($boundedColumnBlock['blockName'] ?? '') && str_contains((string) ($boundedColumnAttrs['className'] ?? ''), 'bounded-column') && 'article' === ($boundedColumnAttrs['tagName'] ?? ''), 'CSS-owned flex rows retain semantic article children through core/group');
$assert(! isset($boundedColumnAttrs['style']['dimensions']['maxWidth']) && ! str_contains($boundedColumnMarkup, 'max-width:var(--measure)'), 'column omits max-width unsupported by its canonical Gutenberg save wrapper');
$assert(str_contains($boundedColumnCss, '.bounded-column{max-width:var(--measure);padding:1rem}'), 'generated stylesheet retains the exact class-owned column max-width geometry');
$assert('pass' === ($boundedColumn['source_reports']['wp_block_validity']['status'] ?? ''), 'bounded column serialization passes canonical Gutenberg wrapper validity');

$customStateFindings = ( new CanonicalSaveShapeValidator() )->findings(array(array(
    'blockName'    => 'core/group',
    'attrs'        => array(),
    'innerBlocks'  => array(),
    'innerHTML'    => '<div class="wp-block-group is-custom-state"></div>',
    'innerContent' => array('<div class="wp-block-group is-custom-state"></div>'),
)));
$assert('unexpected_wrapper_class' === ($customStateFindings[0]['details']['reason'] ?? ''), 'validator rejects arbitrary is-* wrapper classes that are not sourced from className');

$customStateClassNameFindings = ( new CanonicalSaveShapeValidator() )->findings(array(array(
    'blockName'    => 'core/group',
    'attrs'        => array( 'className' => 'is-custom-state' ),
    'innerBlocks'  => array(),
    'innerHTML'    => '<div class="wp-block-group is-custom-state"></div>',
    'innerContent' => array('<div class="wp-block-group is-custom-state"></div>'),
)));
$assert(array() === $customStateClassNameFindings, 'validator accepts arbitrary is-* wrapper classes only when reproduced from className');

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

$buttonResult = ( new HtmlTransformer() )->transform(
    '<main><a class="primary-button" href="#" style="padding:10px 16px;background:#135e96"><h3>Reserve now</h3><span aria-hidden="true"></span></a><button><strong>Call us</strong></button></main>'
)->toArray();
$buttonBlocks = $buttonResult['blocks'][0]['innerBlocks'] ?? array();
$assert('core/buttons' === ($buttonBlocks[0]['blockName'] ?? ''), 'anchor-owned painted single-label control remains native buttons');
$assert('core/button' === ($buttonBlocks[0]['innerBlocks'][0]['blockName'] ?? ''), 'heading used solely as a control label lowers to a button');
$assert(str_contains($buttonBlocks[0]['innerBlocks'][0]['attrs']['className'] ?? '', 'primary-button'), 'painted label retains its source button class');
$assert(str_contains((string) ($buttonBlocks[1]['innerBlocks'][0]['attrs']['text'] ?? ''), 'Call us'), 'button text preserves visible label');
$assert(! str_contains((string) $buttonResult['serialized_blocks'], '\\u003c'), 'button serialization avoids escaped nested HTML attrs');
$assert(! str_contains((string) $buttonResult['serialized_blocks'], '<h3') && str_contains((string) $buttonResult['serialized_blocks'], 'Reserve now'), 'native button flattens its single heading label');
$assert('pass' === ($buttonResult['source_reports']['wp_block_validity']['status'] ?? ''), 'HTML transform exposes passing WordPress block validity report for generated buttons');

$buttonCustomFontSizeResult = ( new HtmlTransformer() )->transform(
    '<main><a class="artist-button" href="/music" style="padding:10px 16px;font-size:1rem;color:#fdf0d5;border:1px solid #fdf0d5">Listen now</a></main>'
)->toArray();
$buttonCustomFontSizeMarkup = (string) ($buttonCustomFontSizeResult['serialized_blocks'] ?? '');
$buttonCustomFontSizeCss = implode("\n", array_column($buttonCustomFontSizeResult['assets'] ?? array(), 'content'));
$assert(str_contains($buttonCustomFontSizeMarkup, 'has-custom-font-size'), 'button custom font-size emits the WordPress support class core/button save() puts on its link');
$assert(str_contains($buttonCustomFontSizeMarkup, 'font-size:1rem'), 'button custom font-size serializes inline on the link, where unlayered Global Styles cannot outrank it');
$assert(! str_contains($buttonCustomFontSizeCss, 'font-size:1rem !important'), 'button custom font-size is not duplicated on the wrapper carrier');
$assert('pass' === ($buttonCustomFontSizeResult['source_reports']['wp_block_validity']['status'] ?? ''), 'button custom font-size serialization passes generated WordPress block validity checks');

$rubyResult = ( new HtmlTransformer() )->transform(
    '<main><blockquote><ruby>翻訳<rt>ほんやく</rt></ruby> keeps pronunciation visible.</blockquote></main>'
)->toArray();
$rubyQuote = $rubyResult['blocks'][0] ?? array();
$assert(array() === ($rubyResult['fallbacks'] ?? array()), 'ruby phrasing content does not create unsupported fallbacks');
$assert('core/quote' === ($rubyQuote['blockName'] ?? ''), 'ruby phrasing content remains inside quote block');
$assert(str_contains((string) ($rubyResult['serialized_blocks'] ?? ''), '<ruby>翻訳<rt>ほんやく</rt></ruby>'), 'ruby markup is preserved in quote content');

$quoteMarginResult = ( new HtmlTransformer() )->transform(
    '<blockquote>Direct quote.</blockquote><blockquote><p style="margin-top:12px;margin-bottom:8px">Source paragraph.</p></blockquote>'
)->toArray();
$directQuote = $quoteMarginResult['blocks'][0] ?? array();
$sourceParagraphQuote = $quoteMarginResult['blocks'][1] ?? array();
$quoteMarginMarkup = (string) ($quoteMarginResult['serialized_blocks'] ?? '');
$quoteMarginCss = implode("\n", array_column(array_filter($quoteMarginResult['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert('core/quote' === ($directQuote['blockName'] ?? '') && 'blocks-engine-synthetic-paragraph' === ($directQuote['innerBlocks'][0]['attrs']['className'] ?? '') && str_contains($quoteMarginMarkup, '<blockquote class="wp-block-quote"><!-- wp:paragraph {"className":"blocks-engine-synthetic-paragraph"} --><p class="blocks-engine-synthetic-paragraph">Direct quote.</p>'), 'direct-text quotes use native core/quote with a scoped synthetic paragraph save shape');
$inlineQuote = ( new HtmlTransformer() )->transform('<blockquote><span>Inline quote.</span></blockquote>')->toArray();
$assert('blocks-engine-synthetic-paragraph' === ($inlineQuote['blocks'][0]['innerBlocks'][0]['attrs']['className'] ?? ''), 'inline-wrapped quote content keeps the synthesized paragraph margin-neutral');
$assert(str_contains($quoteMarginCss, ':root :where(.blocks-engine-synthetic-paragraph){margin-top:0;margin-bottom:0}') && ! str_contains($quoteMarginCss, 'blockquote p{margin-top:0') && ! str_contains($quoteMarginCss, 'blockquote p{margin:0'), 'direct-text quote margin neutralization is scoped to synthesized paragraphs without a broad quote override');
$assert('core/quote' === ($sourceParagraphQuote['blockName'] ?? '') && ! isset($sourceParagraphQuote['innerBlocks'][0]['attrs']['className']) && str_contains($quoteMarginMarkup, '<p style="margin-top:12px;margin-bottom:8px">Source paragraph.</p>'), 'source quote paragraphs preserve authored margins without the synthetic reset');
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($quoteMarginResult['blocks'] ?? array()) && 'pass' === ($quoteMarginResult['source_reports']['wp_block_validity']['status'] ?? ''), 'direct-text and source-paragraph quote variants retain canonical editor-valid save shapes');

$plaintextResult = ( new HtmlTransformer() )->transform(
    '<p>Before</p><PLAINTEXT>Plain legacy text with &lt;b&gt;literal tags&lt;/b&gt;</PLAINTEXT><p>After</p>'
)->toArray();
$plaintextBlocks = $plaintextResult['blocks'] ?? array();
$plaintextBlock = $plaintextBlocks[1] ?? array();
$plaintextInnerHtml = (string) ($plaintextBlock['innerHTML'] ?? '');
$assert(array() === ($plaintextResult['fallbacks'] ?? array()), 'plaintext content does not create unsupported fallbacks');
$assert('core/paragraph' === ($plaintextBlocks[0]['blockName'] ?? ''), 'plaintext preserves preceding sibling content');
$assert('core/preformatted' === ($plaintextBlock['blockName'] ?? ''), 'case-insensitive plaintext content converts to a preformatted block');
$assert('core/paragraph' === ($plaintextBlocks[2]['blockName'] ?? ''), 'plaintext preserves following sibling content');
$assert(str_contains($plaintextInnerHtml, '&lt;b&gt;literal tags&lt;/b&gt;'), 'plaintext literal tags are escaped once in preformatted content');
$assert(! str_contains($plaintextInnerHtml, '&amp;lt;b'), 'plaintext entity content is not double-escaped');
$assert(! str_contains($plaintextInnerHtml, '</body>') && ! str_contains($plaintextInnerHtml, '</main>'), 'plaintext content excludes synthetic parser wrappers');

$preAndCodeResult = ( new HtmlTransformer() )->transform(
    '<p>&lt;b&gt;ordinary text&lt;/b&gt;</p><pre>ordinary pre</pre><pre><code>ordinary code</code></pre>'
)->toArray();
$preAndCodeBlocks = $preAndCodeResult['blocks'] ?? array();
$assert('core/paragraph' === ($preAndCodeBlocks[0]['blockName'] ?? '') && str_contains((string) ($preAndCodeBlocks[0]['innerHTML'] ?? ''), '&lt;b&gt;ordinary text&lt;/b&gt;'), 'documents without plaintext preserve ordinary encoded content');
$assert('core/preformatted' === ($preAndCodeBlocks[1]['blockName'] ?? ''), 'ordinary pre content remains preformatted');
$assert('core/code' === ($preAndCodeBlocks[2]['blockName'] ?? ''), 'ordinary pre/code content remains code');

$syntaxCodeResult = ( new HtmlTransformer() )->transform(
    '<style>code{font-family:ui-monospace,monospace}.token.comment{color:#8ea0c8}.token.function{color:#7dd3fc}</style><pre><code><span class="token comment"># npm</span> <span class="token function">install</span></code></pre>'
)->toArray();
$syntaxCodeMarkup = (string) ($syntaxCodeResult['serialized_blocks'] ?? '');
$syntaxCodeCss = implode("\n", array_column($syntaxCodeResult['assets'] ?? array(), 'content'));
$assert(str_contains($syntaxCodeMarkup, '<span class="token comment"># npm</span>') && str_contains($syntaxCodeMarkup, '<span class="token function">install</span>'), 'core code preserves sanitized syntax-token markup');
$assert(str_contains($syntaxCodeCss, '.token.comment{color:#8ea0c8}') && str_contains($syntaxCodeCss, '.token.function{color:#7dd3fc}'), 'syntax-token selectors remain targeted at their preserved core code descendants');
$assert(1 === preg_match('/code:not\(\.be-c-[^)]+\)\{/', $syntaxCodeCss) && str_contains($syntaxCodeCss, ':where(.blocks-engine-source-code)>code{display:inline;overflow-wrap:normal;text-align:inherit;white-space:inherit;direction:inherit}'), 'native code keeps source inline preformatted geometry and authored code typography precedence');
$assert('pass' === ($syntaxCodeResult['source_reports']['wp_block_validity']['status'] ?? ''), 'syntax-token core code remains editor-valid');

$linkedLogoResult = ( new HtmlTransformer() )->transform(
    '<main><a class="site-logo" href="/">Mara Vale</a></main>'
)->toArray();
$linkedLogoBlock = $linkedLogoResult['blocks'][0] ?? array();
$linkedLogoSerialized = (string) ($linkedLogoResult['serialized_blocks'] ?? '');
$assert('core/paragraph' === ($linkedLogoBlock['blockName'] ?? ''), 'linked logo text converts to a paragraph block');
$assert(! array_key_exists('content', is_array($linkedLogoBlock['attrs'] ?? null) ? $linkedLogoBlock['attrs'] : array()), 'paragraph source content is not serialized as a block comment attribute');
$assert(str_contains($linkedLogoSerialized, '<p class="blocks-engine-synthetic-paragraph"><a class="site-logo" href="/">Mara Vale</a></p>'), 'linked logo paragraph keeps the link styling hooks on the saved link inside its marginless synthetic wrapper');
$assert(! str_contains($linkedLogoSerialized, '\\u003ca'), 'linked logo paragraph avoids raw anchor HTML in delimiter JSON');
$assert('pass' === ($linkedLogoResult['source_reports']['wp_block_validity']['status'] ?? ''), 'linked logo paragraph passes generated block validity checks');

$syntheticInlineParagraphs = ( new HtmlTransformer() )->transform(
    '<style>p{margin:0}.site-header{display:flex;align-items:center;padding:20px 32px}.brand{font-size:18px;font-weight:700}</style><header class="site-header"><a class="brand" href="/">Verified Artifact</a></header><footer><span>Portable input.</span></footer><p>Source paragraph.</p>'
)->toArray();
$syntheticInlineMarkup = (string) ($syntheticInlineParagraphs['serialized_blocks'] ?? '');
$syntheticInlineCss = implode("\n", array_column(array_filter($syntheticInlineParagraphs['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(2 <= substr_count($syntheticInlineMarkup, 'blocks-engine-synthetic-paragraph') && str_contains($syntheticInlineMarkup, 'Verified Artifact') && str_contains($syntheticInlineMarkup, '<p class="blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph"><span>Portable input.</span></p>') && ! str_contains($syntheticInlineMarkup, 'wp-block-blocks-engine-author-layout'), 'native anchors and standalone spans retain valid synthetic paragraph wrappers');
$lowerableClock = ( new HtmlTransformer() )->transform('<style>.footer{display:flex;flex-direction:column}</style><div class="footer"><div id="clock"><span>09</span>:<span>41</span> <span>AM</span></div><div>DATE</div></div>')->toArray();
$lowerableClockMarkup = (string) ($lowerableClock['serialized_blocks'] ?? '');
$assert(! preg_match('/<p[^>]*class="[^"]*blocks-engine-synthetic-paragraph(?![^"]*blocks-engine-source-box-paragraph)[^"]*"[^>]*id="clock"/', $lowerableClockMarkup) && ! preg_match('/<p id="clock" class="(?![^"]*blocks-engine-source-box-paragraph)[^"]*blocks-engine-synthetic-paragraph/', $lowerableClockMarkup), 'a block-level wrapper lowered to a paragraph keeps its own box instead of releasing its inline children into a flex parent');
$assert(str_contains($syntheticInlineCss, ':root :where(.blocks-engine-synthetic-paragraph){margin-top:0;margin-bottom:0}') && strpos($syntheticInlineCss, ':root :where(.blocks-engine-synthetic-paragraph)') < strpos($syntheticInlineCss, ':where(.blocks-engine-source-p-'), 'synthetic paragraph reset precedes projected author CSS so explicit source margins retain cascade precedence');
$assert(preg_match('/<p class="blocks-engine-source-p-[^"]+">Source paragraph\.<\/p>/', $syntheticInlineMarkup) === 1 && ! str_contains($syntheticInlineMarkup, 'blocks-engine-synthetic-paragraph blocks-engine-source-p-') && 'pass' === ($syntheticInlineParagraphs['source_reports']['wp_block_validity']['status'] ?? ''), 'source paragraphs retain source-p selector provenance without the synthetic inline wrapper reset');

$richTextMediaAnchor = ( new HtmlTransformer() )->transform(
    '<style>.row{display:flex}.logo > svg{width:24px;height:18px}</style><div class="row"><a class="logo" href="/"><svg viewBox="0 0 10 10" aria-hidden="true"><circle cx="5" cy="5" r="4"/></svg><span>Logo</span></a></div>'
)->toArray();
$richTextMediaMarkup = (string) ($richTextMediaAnchor['serialized_blocks'] ?? '');
$richTextMediaAssetCount = count(array_filter($richTextMediaAnchor['assets'] ?? array(), static fn (array $asset): bool => 'inline-svg' === ($asset['source'] ?? '')));
$assert(str_contains($richTextMediaMarkup, '<img src="assets/materialized-svg/') && ! str_contains($richTextMediaMarkup, '<svg') && ! str_contains($richTextMediaMarkup, 'wp-block-blocks-engine-author-layout') && 1 === $richTextMediaAssetCount, 'Passive SVG anchors retain resolved image sizing and a materialized asset without a companion block.');
$assert(array() === ($richTextMediaAnchor['source_reports']['conversion_report']['gutenberg_incompatibilities']['author_layout_topology'] ?? array()), 'SVG-to-image anchor materialization does not report an intentional media-tag normalization as a topology change.');
$structuredMediaAnchor = ( new HtmlTransformer() )->transform('<style>.row{display:flex}</style><div class="row"><a class="card" href="/"><span>Copy</span><div>Structured</div></a></div>')->toArray();
$assert(! str_contains((string) ($structuredMediaAnchor['serialized_blocks'] ?? ''), 'wp-block-blocks-engine-author-layout'), 'Block-structured anchors retain native blocks without a companion save shape.');

$responsiveDivParagraph = ( new HtmlTransformer() )->transform(
    '<style>div.paragraph{padding-bottom:20px}@media(max-width:600px){div.paragraph{padding-bottom:8px}}</style><main><div class="paragraph"><span>Responsive copy.</span></div></main>'
)->toArray();
$responsiveDivParagraphMarkup = (string) ($responsiveDivParagraph['serialized_blocks'] ?? '');
$responsiveDivParagraphCss = implode("\n", array_column(array_filter($responsiveDivParagraph['assets'] ?? array(), static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(preg_match('/<p class="paragraph blocks-engine-synthetic-paragraph blocks-engine-source-box-paragraph (blocks-engine-source-div-[^"]+)"><span>Responsive copy\.<\/span><\/p>/', $responsiveDivParagraphMarkup, $responsiveDivParagraphMarker) === 1, 'div-backed native paragraphs retain source-div selector provenance');
$assert(str_contains($responsiveDivParagraphCss, ':where(.' . ($responsiveDivParagraphMarker[1] ?? '') . ')') && str_contains($responsiveDivParagraphCss, 'padding-bottom:20px') && str_contains($responsiveDivParagraphCss, 'padding-bottom:8px'), 'source div selectors preserve responsive paragraph spacing after the native tag changes');
$assert('pass' === ($responsiveDivParagraph['source_reports']['wp_block_validity']['status'] ?? ''), 'source-div paragraph selector projection preserves valid block markup');

$canonicalWrapperAttrsResult = ( new HtmlTransformer() )->transform(
    '<main><section class="menu-grid" style="display:grid;gap:2rem"><h2 class="section-title" style="color:red">Menu</h2><p class="card-desc" style="margin-bottom:1rem">Fresh daily.</p></section></main>'
)->toArray();
$canonicalWrapperAttrsSerialized = (string) ($canonicalWrapperAttrsResult['serialized_blocks'] ?? '');
$assert(str_contains($canonicalWrapperAttrsSerialized, '<section class="wp-block-group') && str_contains($canonicalWrapperAttrsSerialized, 'menu-grid') && str_contains($canonicalWrapperAttrsSerialized, 'blocks-engine-css-owned-layout'), 'CSS-owned wrappers preserve semantic tags and source classes through core/group');
$assert(! str_contains($canonicalWrapperAttrsSerialized, 'style="display:grid'), 'CSS-owned groups leave grid authority in the source stylesheet');
$assert(str_contains($canonicalWrapperAttrsSerialized, '<h2 class="wp-block-heading has-text-color section-title" style="color:red">Menu</h2>'), 'heading wrappers include canonical and support classes with supported color style');
$assert(str_contains($canonicalWrapperAttrsSerialized, '<p class="card-desc" style="margin-bottom:1rem">Fresh daily.</p>'), 'paragraph wrappers preserve runtime-addressable classes and supported margin style');

$paragraphGeneratedClassLeakResult = ( new HtmlTransformer() )->transform(
    '<main><p class="has-text-color has-text-color hero-tagline" style="color:red">Slow roasted daily.</p></main>'
)->toArray();
$paragraphGeneratedClassLeakBlock = $paragraphGeneratedClassLeakResult['blocks'][0] ?? array();
$paragraphGeneratedClassLeakSerialized = (string) ($paragraphGeneratedClassLeakResult['serialized_blocks'] ?? '');
$assert('hero-tagline' === ($paragraphGeneratedClassLeakBlock['attrs']['className'] ?? ''), 'paragraph className strips duplicate generated color classes while preserving custom classes');
$assert(str_contains($paragraphGeneratedClassLeakSerialized, '<p class="has-text-color hero-tagline" style="color:red">Slow roasted daily.</p>'), 'paragraph serialization emits generated has-text-color once before custom classes');
$assert(1 === substr_count($paragraphGeneratedClassLeakSerialized, 'has-text-color'), 'paragraph serialization emits has-text-color exactly once');
$assert('pass' === ($paragraphGeneratedClassLeakResult['source_reports']['wp_block_validity']['status'] ?? ''), 'paragraph with stripped generated className passes generated block validity checks');

$paragraphFactoryGeneratedClassLeakBlock = ( new BlockFactory() )->create('core/paragraph', array(
    'content'   => 'Slow roasted daily.',
    'className' => 'has-text-color has-text-color hero-tagline',
    'style'     => array('color' => array('text' => 'red')),
));
$assert('hero-tagline' === ($paragraphFactoryGeneratedClassLeakBlock['attrs']['className'] ?? ''), 'BlockFactory strips generated classes from direct paragraph className attrs');
$assert(str_contains((string) ($paragraphFactoryGeneratedClassLeakBlock['innerHTML'] ?? ''), '<p class="has-text-color hero-tagline" style="color:red">Slow roasted daily.</p>'), 'BlockFactory paragraph innerHTML emits a single generated color class');

$fixtureParagraphByContent = static function (array $blocks, string $content) use (&$fixtureParagraphByContent): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( 'core/paragraph' === ($block['blockName'] ?? '') && str_contains((string) ($block['attrs']['content'] ?? ''), $content) ) {
            return $block;
        }
        $match = $fixtureParagraphByContent(is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array(), $content);
        if ( null !== $match ) {
            return $match;
        }
    }

    return null;
};

$fixtureRoot = dirname(__DIR__, 3) . '/fixtures/websites';
foreach ( array(
    array( '10-nonprofit', 'css/style.css', 'Harbor Steps prepares coastal communities' ),
    array( '13-realistic-small-business', 'styles.css', 'Houseplants, handmade pots' ),
    array( '74-lumen-coffee', 'css/styles.css', 'We source single-origin lots' ),
) as [ $fixtureName, $stylesheetPath, $paragraphContent ] ) {
    $fixturePath = $fixtureRoot . '/' . $fixtureName;
    $fixtureResult = ( new HtmlTransformer() )->transform(
        (string) file_get_contents($fixturePath . '/index.html'),
        array( 'static_css' => (string) file_get_contents($fixturePath . '/' . $stylesheetPath) )
    )->toArray();
    $fixtureParagraph = $fixtureParagraphByContent($fixtureResult['blocks'] ?? array(), $paragraphContent);
    $fixtureMarkup = (string) ($fixtureParagraph['innerHTML'] ?? '');

    $assert(null !== $fixtureParagraph, $fixtureName . ' fixture serializes its hero paragraph through core/paragraph');
    $assert(! str_contains((string) ($fixtureParagraph['attrs']['className'] ?? ''), 'has-text-color'), $fixtureName . ' fixture keeps generated text color classes out of paragraph className');
    $assert(1 === substr_count($fixtureMarkup, 'has-text-color'), $fixtureName . ' fixture emits has-text-color exactly once in paragraph markup', $fixtureMarkup);
    $assert('pass' === ($fixtureResult['source_reports']['wp_block_validity']['status'] ?? ''), $fixtureName . ' fixture paragraph passes the serialized block validity path');
}

$smallBusinessPath = $fixtureRoot . '/13-realistic-small-business';
$smallBusinessResult = ( new HtmlTransformer() )->transform(
    (string) file_get_contents($smallBusinessPath . '/index.html'),
    array( 'static_css' => (string) file_get_contents($smallBusinessPath . '/styles.css') )
)->toArray();
$smallBusinessInlineGeometryParagraph = $fixtureParagraphByContent($smallBusinessResult['blocks'] ?? array(), 'Birthdays, team outings');
$smallBusinessInlineGeometryAttrs = is_array($smallBusinessInlineGeometryParagraph['attrs'] ?? null) ? $smallBusinessInlineGeometryParagraph['attrs'] : array();
$smallBusinessInlineGeometryMarkup = (string) ($smallBusinessInlineGeometryParagraph['innerHTML'] ?? '');
$smallBusinessGeometryClass = (string) ($smallBusinessInlineGeometryAttrs['className'] ?? '');
$smallBusinessAssets = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $smallBusinessResult['assets'] ?? array()));

$assert(null !== $smallBusinessInlineGeometryParagraph, '13-realistic-small-business fixture keeps the inline-width CTA copy as a paragraph');
$assert(str_contains($smallBusinessGeometryClass, 'be-inline-geometry-'), '13-realistic-small-business fixture preserves inline max-width with a generated geometry class', $smallBusinessGeometryClass);
$assert(! isset($smallBusinessInlineGeometryAttrs['style']['dimensions']['maxWidth']), 'paragraph comment attrs omit maxWidth that core save does not reproduce', json_encode($smallBusinessInlineGeometryAttrs));
$assert(str_contains($smallBusinessInlineGeometryMarkup, 'style="margin-top:1rem"'), 'paragraph markup retains native margin-top support', $smallBusinessInlineGeometryMarkup);
$assert(! str_contains($smallBusinessInlineGeometryMarkup, 'max-width:380px'), 'paragraph markup omits max-width that core save does not reproduce', $smallBusinessInlineGeometryMarkup);
$assert(str_contains($smallBusinessAssets, '.' . preg_replace('/^.*\b(be-inline-geometry-[^\s]+).*$/', '$1', $smallBusinessGeometryClass) . '{max-width:380px !important}'), 'generated geometry stylesheet preserves paragraph max-width deterministically', $smallBusinessAssets);

$paragraphSvgResult = ( new HtmlTransformer() )->transform(
    '<main><p class="social-link"><a class="social-link" href="#" aria-label="Follow"><svg viewBox="0 0 10 10" aria-hidden="true"><path d="M0 0h10v10H0z"></path></svg></a></p></main>'
)->toArray();
$paragraphSvgBlock = $paragraphSvgResult['blocks'][0] ?? array();
$paragraphSvgSerialized = (string) ($paragraphSvgResult['serialized_blocks'] ?? '');
$assert('core/paragraph' === ($paragraphSvgBlock['blockName'] ?? ''), 'paragraph content with a safe inline SVG remains a native RichText paragraph');
$assert(str_contains($paragraphSvgSerialized, '<!-- wp:paragraph'), 'paragraph inline SVG serializes as a native paragraph block');
$assert(str_contains($paragraphSvgSerialized, '<a class="social-link" href="#" aria-label="Follow"><img src="assets/materialized-svg/'), 'paragraph inline SVG materializes as a linked RichText image object with its source link identity');
$assert(! str_contains($paragraphSvgSerialized, '<svg'), 'paragraph inline SVG is not stored as unsupported SVG RichText markup');

$inlineFlexSvgResult = ( new HtmlTransformer() )->transform(
    '<style>.track{display:flex}.token{display:inline-flex;align-items:center;gap:8px}.token svg{width:18px;height:18px}</style><main><div class="track"><span class="token">Open Source <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="5"/></svg></span></div></main>'
)->toArray();
$inlineFlexSvgMarkup = (string) ($inlineFlexSvgResult['serialized_blocks'] ?? '');
$assert(! str_contains($inlineFlexSvgMarkup, 'wp-block-blocks-engine-author-layout') && str_contains($inlineFlexSvgMarkup, '<!-- wp:paragraph'), 'inline flex text and SVG retain valid native paragraph blocks');
$assert(str_contains($inlineFlexSvgMarkup, 'token') && str_contains($inlineFlexSvgMarkup, '<img src="assets/materialized-svg/'), 'inline flex text and its native SVG image retain source styling and materialized media');
$inlineFlexSvgCss = implode("\n", array_column($inlineFlexSvgResult['assets'] ?? array(), 'content'));
$assert(! str_contains($inlineFlexSvgMarkup, 'style="width:18px;height:18px"') && str_contains($inlineFlexSvgCss, 'width:18px;height:18px'), 'CSS-owned inline SVG geometry is carried by stylesheet rather than frozen inline');

$nestedControlSvg = ( new HtmlTransformer() )->transform('<style>.nested-control{display:flex;align-items:center;gap:14px;height:72px;border:6px solid #65625d;border-top-left-radius:36px;border-top-right-radius:36px;border-bottom-right-radius:36px;border-bottom-left-radius:36px}.nested-control>.nested-icon{width:36px;height:36px}.nested-control>.nested-icon>*{width:100%;height:100%}.nested-icon-source{width:77px;height:77px}</style><button class="nested-control"><span>WhatsApp</span><div class="nested-icon" data-source-visual-width="77" data-source-visual-height="77"><div class="nested-icon-source" data-source-visual-width="77" data-source-visual-height="77"><svg width="100%" height="100%" viewBox="0 0 77 77" aria-hidden="true"><path d="M0 0h77v77H0z"/></svg></div></div></button>')->toArray();
$nestedControlSvgMarkup = (string) ($nestedControlSvg['serialized_blocks'] ?? '');
$nestedControlSvgCss = implode("\n", array_column($nestedControlSvg['assets'] ?? array(), 'content'));
$assert(str_contains($nestedControlSvgMarkup, '<button type="button" class="wp-block-button__link') && str_contains($nestedControlSvgMarkup, '<img src="assets/materialized-svg/'), 'nested button artwork remains native button RichText media');
$assert(str_contains($nestedControlSvgMarkup, 'style="width:36px;height:36px"'), 'nested button artwork resolves percentage geometry through flattened wrappers');
$assert(str_contains($nestedControlSvgCss, '.wp-block-button{height:100%}') && str_contains($nestedControlSvgCss, 'height:100%!important'), 'fixed-height native button fills its projected intermediate wrapper');
$assert(str_contains($nestedControlSvgCss, 'border-top-left-radius:36px!important') && str_contains($nestedControlSvgCss, 'border-bottom-right-radius:36px!important'), 'native outline button preserves authored individual corner radii');
$assert('pass' === ($inlineFlexSvgResult['source_reports']['wp_block_validity']['status'] ?? ''), 'inline flex SVG paragraph remains editor-valid');

$coffeeHtml = (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/websites/2-onepager-coffee/index.html');
$coffeeResult = ( new HtmlTransformer() )->transform($coffeeHtml, array())->toArray();
$coffeeSerialized = (string) ($coffeeResult['serialized_blocks'] ?? '');
$coffeeStylesheets = array_values(array_filter($coffeeResult['assets'] ?? array(), static fn (array $asset): bool => 'stylesheet' === ($asset['role'] ?? '') && 'text/css' === ($asset['mime_type'] ?? '')));
$coffeeStylesheetCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $coffeeStylesheets));
$coffeeRiskCount = 0;
if ( preg_match_all('/<!-- wp:(paragraph|heading|list-item)(?: (\{.*?\}))? -->(.*?)<!-- \/wp:\\1 -->/s', $coffeeSerialized, $coffeeBlocks, PREG_SET_ORDER) ) {
    foreach ( $coffeeBlocks as $coffeeBlock ) {
        $coffeeAttrs = json_decode($coffeeBlock[2] ?? '', true);
        if ( str_contains((string) ($coffeeAttrs['className'] ?? ''), 'blocks-engine-inline-layout-carrier') ) {
            continue;
        }
        if ( preg_match('/<span\b[^>]*(?:class|style)=|<a\b[^>]*style=|<svg\b/i', $coffeeBlock[3]) ) {
            ++$coffeeRiskCount;
        }
    }
}
$assert(0 === $coffeeRiskCount, '2-onepager-coffee emits no unsupported styled RichText nodes or SVG', (string) $coffeeRiskCount);
$assert('pass' === ($coffeeResult['source_reports']['wp_block_validity']['status'] ?? ''), '2-onepager-coffee generated block serialization remains valid after stylesheet materialization');
$assert(str_contains($coffeeStylesheetCss, '.about-section'), '2-onepager-coffee materializes source About-section CSS as class-owned theme CSS');
$assert(str_contains($coffeeStylesheetCss, '.about-title'), '2-onepager-coffee materializes Born from Fog & Flame heading paint/spacing CSS without group style attrs');
$assert(! preg_match('/<!-- wp:group [^>]*"blockGap"/s', $coffeeSerialized), '2-onepager-coffee keeps group spacing out of saved attrs that core/group does not serialize here');

$invalidButtonBlocks = array(
    array(
        'blockName'    => 'core/button',
        'attrs'        => array('text' => 'Book now', 'url' => '/book'),
        'innerBlocks'  => array(),
        'innerHTML'    => '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact">Contact us</a></div>',
        'innerContent' => array('<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/contact">Contact us</a></div>'),
    ),
);
$invalidButtonReport = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->validateBlockSerialization($invalidButtonBlocks);
$invalidButtonCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $invalidButtonReport['findings'] ?? array());
$assert('blocks-engine/php-transformer/wp-block-validity-report/v1' === ($invalidButtonReport['schema'] ?? ''), 'runtime exposes WordPress block validity report schema');
$assert('warning' === ($invalidButtonReport['status'] ?? ''), 'runtime warns on button attribute/markup mismatches');
$assert(in_array('button_text_markup_mismatch', $invalidButtonCodes, true), 'runtime reports invalid button text serialization');
$assert(in_array('button_url_markup_mismatch', $invalidButtonCodes, true), 'runtime reports invalid button URL serialization');

$invalidBlockLevelButtonBlocks = array(
    array(
        'blockName'    => 'core/button',
        'attrs'        => array('text' => 'Book now', 'url' => '/book'),
        'innerBlocks'  => array(),
        'innerHTML'    => '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/book"><h3>Book now</h3></a></div>',
        'innerContent' => array('<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/book"><h3>Book now</h3></a></div>'),
    ),
);
$invalidBlockLevelButtonReport = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->validateBlockSerialization($invalidBlockLevelButtonBlocks);
$invalidBlockLevelButtonCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $invalidBlockLevelButtonReport['findings'] ?? array());
$assert(in_array('button_block_level_link_markup', $invalidBlockLevelButtonCodes, true), 'runtime reports invalid block-level button link markup');

// A doubled structural class token on the inner element (the historic core/button
// leak that merged wp-element-button on top of a source className already carrying
// it) makes the stored markup diverge from save(). The canonical save()-shape
// validator must flag it as duplicate_class_token in the pure-PHP loop so the
// regression is caught off the editor gate, even though the duplicate sits on a
// structural child the wrapper shape assertions never inspect.
$duplicateClassTokenButtonBlocks = array(
    array(
        'blockName'    => 'core/button',
        'attrs'        => array('text' => 'Book now', 'url' => '/book'),
        'innerBlocks'  => array(),
        'innerHTML'    => '<div class="wp-block-button"><a class="wp-element-button wp-block-button__link has-text-color has-background wp-element-button" href="/book">Book now</a></div>',
        'innerContent' => array('<div class="wp-block-button"><a class="wp-element-button wp-block-button__link has-text-color has-background wp-element-button" href="/book">Book now</a></div>'),
    ),
);
$duplicateClassTokenReport = ( new \Automattic\BlocksEngine\PhpTransformer\WordPress\Runtime() )->validateBlockSerialization($duplicateClassTokenButtonBlocks);
$duplicateClassTokenCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $duplicateClassTokenReport['findings'] ?? array());
$assert('warning' === ($duplicateClassTokenReport['status'] ?? ''), 'runtime warns on a button carrying a doubled class token');
$assert(in_array('duplicate_class_token', $duplicateClassTokenCodes, true), 'canonical save()-shape validator flags a duplicate class token on the inner button element');
$duplicateClassTokenFinding = null;
foreach ( $duplicateClassTokenReport['findings'] ?? array() as $finding ) {
    if ( 'duplicate_class_token' === ($finding['code'] ?? '') ) {
        $duplicateClassTokenFinding = $finding;
        break;
    }
}
$assert(is_array($duplicateClassTokenFinding) && in_array('wp-element-button', $duplicateClassTokenFinding['details']['duplicate_tokens'] ?? array(), true), 'duplicate_class_token finding names the doubled wp-element-button token');

// A canonical button (each class emitted once) must not be false-flagged.
$canonicalButtonValidity = (array) ($buttonResult['source_reports']['wp_block_validity'] ?? array());
$canonicalButtonCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $canonicalButtonValidity['findings'] ?? array());
$assert(! in_array('duplicate_class_token', $canonicalButtonCodes, true), 'canonical generated buttons are not flagged for duplicate class tokens');

$inlineSvgVisualWrapper = ( new HtmlTransformer() )->transform(
    '<main><section class="visual-region"><div class="map-layer"><div class="map-image" style="background-image:url(assets/map.png)"><svg><path d="M0 0h1v1z"></path></svg></div></div></section></main>'
)->toArray();
$serializedInlineSvgVisualWrapper = (string) ($inlineSvgVisualWrapper['serialized_blocks'] ?? '');
$assert(str_contains($serializedInlineSvgVisualWrapper, 'visual-region'), 'HTML transform preserves CSS-addressable visual wrapper classes');
$assert(str_contains($serializedInlineSvgVisualWrapper, 'map-layer'), 'HTML transform preserves nested visual wrapper classes');
$assert(str_contains($serializedInlineSvgVisualWrapper, 'map-image'), 'HTML transform preserves background-image visual leaf classes when inline SVG children are present');

$backgroundContainer = ( new HtmlTransformer() )->transform(
    '<main><section class="hero" style="height:640px;background-image:url(assets/hero.jpg)"><div class="content"><h1>Hero</h1><p>Body</p></div></section></main>'
)->toArray();
$serializedBackgroundContainer = (string) ($backgroundContainer['serialized_blocks'] ?? '');
$backgroundContainerCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $backgroundContainer['assets'] ?? array()));
$assert(! str_contains($serializedBackgroundContainer, 'blocks-engine-background-image'), 'background images on content containers do not become in-flow image children');
$assert(str_contains($serializedBackgroundContainer, 'class="wp-block-cover hero') && str_contains($serializedBackgroundContainer, 'class="wp-block-group content'), 'gated background heroes emit core/cover while retaining their CSS-addressable content wrapper');
$assert(! str_contains($backgroundContainerCss, 'background-image:url(assets/hero.jpg)'), 'cover-consumed background paint is not duplicated in the generated author stylesheet');

$emptyBackgroundVisual = ( new HtmlTransformer() )->transform(
    '<main><div class="map-image" style="width:640px;height:320px;background-image:url(assets/map.png)" aria-label="Service area"></div></main>'
)->toArray();
$serializedEmptyBackgroundVisual = (string) ($emptyBackgroundVisual['serialized_blocks'] ?? '');
$assert(str_contains($serializedEmptyBackgroundVisual, 'blocks-engine-background-image'), 'empty background visual elements remain editable image blocks');

// Slice 4 case 1: a gated hero serializes to the exact canonical core/cover
// shape and passes the pure-PHP save-shape validator.
$coverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background-image:url(https://example.com/hero.jpg);background-size:cover;min-height:480px"><h1>Build</h1><p>Ship faster with blocks.</p></section>'
)->toArray();
$coverHeroSerialized = (string) ($coverHero['serialized_blocks'] ?? '');
$expectedCoverHeroSerialized = '<!-- wp:cover {"className":"hero","url":"https://example.com/hero.jpg","alt":"","dimRatio":0,"minHeight":480,"tagName":"section","metadata":{"name":"Build"}} --><section class="wp-block-cover hero" style="min-height:480px"><img class="wp-block-cover__image-background" alt="" src="https://example.com/hero.jpg" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-background-dim-0 has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Build</h1><!-- /wp:heading --><!-- wp:paragraph --><p>Ship faster with blocks.</p><!-- /wp:paragraph --></div></section><!-- /wp:cover -->';
$assert($expectedCoverHeroSerialized === $coverHeroSerialized, 'gated hero serializes to the exact canonical core/cover golden', $coverHeroSerialized);
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($coverHero['blocks'] ?? array()), 'canonical hero cover passes save-shape validation');

// Slice 4 case 2: a uniform dim overlay moves to cover attributes and the
// overlay span without retaining a second background paint on the hero.
$dimCoverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background:linear-gradient(rgba(0,0,0,0.5),rgba(0,0,0,0.5)),url(https://example.com/hero.jpg) center/cover;min-height:480px"><h1>Build</h1><p>Ship faster with blocks.</p></section>'
)->toArray();
$dimCoverBlock = $dimCoverHero['blocks'][0] ?? array();
$dimCoverAttrs = is_array($dimCoverBlock['attrs'] ?? null) ? $dimCoverBlock['attrs'] : array();
$dimCoverCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $dimCoverHero['assets'] ?? array()));
$assert(50 === ($dimCoverAttrs['dimRatio'] ?? null), 'dim overlay cover records dimRatio 50', json_encode($dimCoverAttrs));
$assert('#000000' === ($dimCoverAttrs['customOverlayColor'] ?? null), 'dim overlay cover records the uniform custom overlay color', json_encode($dimCoverAttrs));
$assert(str_contains((string) ($dimCoverBlock['innerHTML'] ?? ''), '<span aria-hidden="true" class="wp-block-cover__background has-background-dim" style="background-color:#000000"></span>'), 'dim overlay cover paints the overlay span with the custom color');
$assert(! isset($dimCoverAttrs['style']['color']['gradient']) && ! isset($dimCoverAttrs['style']['color']['background']), 'dim overlay cover attrs do not retain hero background paint', json_encode($dimCoverAttrs));
$assert(! str_contains($dimCoverCss, 'background') && ! str_contains($dimCoverCss, 'gradient') && ! str_contains($dimCoverCss, 'hero.jpg'), 'dim overlay cover generated author CSS does not double-paint the hero', $dimCoverCss);

// Slice 4 case 3: a repeating texture remains byte-identical to trunk's
// core/group serialization and never enters the cover path.
$repeatingTexture = ( new HtmlTransformer() )->transform(
    '<div style="background-image:url(https://example.com/texture.png);background-repeat:repeat"><h2>Pricing</h2><p>Plans</p></div>'
)->toArray();
$repeatingTextureSerialized = (string) ($repeatingTexture['serialized_blocks'] ?? '');
$expectedRepeatingTextureSerialized = '<!-- wp:group {"className":"be-inline-geometry-1863c29b68a4c6e8"} --><div class="wp-block-group be-inline-geometry-1863c29b68a4c6e8"><!-- wp:heading {"level":2} --><h2 class="wp-block-heading">Pricing</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Plans</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
$assert($expectedRepeatingTextureSerialized === $repeatingTextureSerialized, 'repeating texture preserves byte-identical trunk core/group serialization', $repeatingTextureSerialized);
$assert('core/group' === ($repeatingTexture['blocks'][0]['blockName'] ?? null) && ! str_contains($repeatingTextureSerialized, '<!-- wp:cover'), 'repeating texture is rejected from core/cover');

// Slice 4 case 4: a cover may wrap a recognized two-column content split while
// both wrappers retain canonical save() shapes.
$columnsCoverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background-image:url(https://example.com/hero.jpg);background-size:cover;min-height:480px"><div class="hero-columns" style="display:flex;gap:24px"><div><h2>Build</h2><p>Plan</p></div><div><h2>Ship</h2><p>Launch</p></div></div></section>'
)->toArray();
$columnsCoverBlock = $columnsCoverHero['blocks'][0] ?? array();
$assert('core/cover' === ($columnsCoverBlock['blockName'] ?? null) && 'core/group' === ($columnsCoverBlock['innerBlocks'][0]['blockName'] ?? null), 'core/cover wraps the CSS-owned core group', json_encode($columnsCoverBlock));
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($columnsCoverHero['blocks'] ?? array()), 'cover with nested columns passes save-shape validation');

// Slice 4 case 5: an empty background container keeps the tagged core/image
// projection and never enters the text-bearing cover path.
$emptyCoverCandidate = ( new HtmlTransformer() )->transform(
    '<div style="background-image:url(https://example.com/decor.png);background-size:cover;min-height:400px"></div>'
)->toArray();
$emptyCoverCandidateSerialized = (string) ($emptyCoverCandidate['serialized_blocks'] ?? '');
$expectedEmptyCoverCandidateSerialized = '<!-- wp:group {"className":"be-inline-geometry-b82468ff211c3240 be-inline-geometry-49ee7bd51de1ad4f blocks-engine-background-image-host","style":{"dimensions":{"minHeight":"400px"}}} --><div class="wp-block-group be-inline-geometry-b82468ff211c3240 be-inline-geometry-49ee7bd51de1ad4f blocks-engine-background-image-host" style="min-height:400px"><!-- wp:image {"className":"blocks-engine-background-image blocks-engine-background-image-cover be-inline-geometry-42df0e077e6dc8cd blocks-engine-synthetic-image-figure","scale":"cover"} --><figure class="wp-block-image blocks-engine-background-image blocks-engine-background-image-cover be-inline-geometry-42df0e077e6dc8cd blocks-engine-synthetic-image-figure blocks-engine-image"><img src="https://example.com/decor.png" alt="" style="object-fit:cover"/></figure><!-- /wp:image --></div><!-- /wp:group -->';
$assert($expectedEmptyCoverCandidateSerialized === $emptyCoverCandidateSerialized, 'empty background container preserves exact tagged core/image serialization', $emptyCoverCandidateSerialized);
$assert('core/image' === ($emptyCoverCandidate['blocks'][0]['innerBlocks'][0]['blockName'] ?? null) && 'blocks-engine-background-image blocks-engine-background-image-cover be-inline-geometry-42df0e077e6dc8cd blocks-engine-synthetic-image-figure' === ($emptyCoverCandidate['blocks'][0]['innerBlocks'][0]['attrs']['className'] ?? null) && ! str_contains($emptyCoverCandidateSerialized, '<!-- wp:cover'), 'empty background container retains the tagged core/image path without core/cover');

// A capture sentinel is not a drawable image. Keep the authored carrier box,
// but do not turn its unavailable decorative paint into a broken core/image.
$neutralBackground = ( new HtmlTransformer() )->transform(
    '<main><div class="hero" style="position:relative;height:400px;background-image:url(about:blank);background-size:cover"></div></main>'
)->toArray();
$neutralBackgroundSerialized = (string) ($neutralBackground['serialized_blocks'] ?? '');
$neutralBackgroundCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $neutralBackground['assets'] ?? array()));
$assert(str_contains($neutralBackgroundSerialized, 'blocks-engine-empty-visual-group') && ! str_contains($neutralBackgroundSerialized, '<!-- wp:image') && ! str_contains($neutralBackgroundSerialized, 'about:blank'), 'about:blank decorative backgrounds retain their carrier without materializing a broken image');
$assert(str_contains($neutralBackgroundCss, 'height:400px') && str_contains($neutralBackgroundCss, 'position:relative'), 'about:blank decorative backgrounds retain the carrier geometry');
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($neutralBackground['blocks'] ?? array()), 'about:blank decorative background carrier passes save-shape validation');
$neutralLayeredBackground = ( new HtmlTransformer() )->transform(
    '<main><div style="height:400px;background:linear-gradient(#fff,#000),url(about:blank)"></div></main>'
)->toArray();
$neutralLayeredSerialized = (string) ($neutralLayeredBackground['serialized_blocks'] ?? '');
$assert(str_contains($neutralLayeredSerialized, 'linear-gradient(#fff,#000),url(about:blank)') && ! str_contains($neutralLayeredSerialized, '<!-- wp:image'), 'neutralized image layers do not discard an accompanying gradient paint');

// Slice 4 L6: support-derived color and spacing declarations retain canonical
// wrapper attribute order before the cover-owned min-height declaration.
$styledCoverHero = ( new HtmlTransformer() )->transform(
    '<section class="hero" style="background-image:url(https://example.com/hero.jpg);background-size:cover;min-height:480px;padding:24px;background-color:#123456"><h1>Build</h1></section>'
)->toArray();
$styledCoverBlock = $styledCoverHero['blocks'][0] ?? array();
$styledCoverOpeningContent = (string) ($styledCoverBlock['innerContent'][0] ?? '');
$styledCoverOpeningEnd = strpos($styledCoverOpeningContent, '>');
$styledCoverWrapperOpening = false === $styledCoverOpeningEnd ? '' : substr($styledCoverOpeningContent, 0, $styledCoverOpeningEnd + 1);
$styledCoverCss = implode("\n", array_column($styledCoverHero['assets'] ?? array(), 'content'));
$assert(str_contains($styledCoverWrapperOpening, 'class="wp-block-cover hero be-inline-geometry-') && str_contains($styledCoverWrapperOpening, 'padding-top:24px;padding-right:24px;padding-bottom:24px;padding-left:24px;min-height:480px') && str_contains($styledCoverCss, 'background-color:#123456 !important'), 'styled cover carries metadata-rejected background while retaining spacing and min-height order', $styledCoverWrapperOpening);
$assert(array() === ( new CanonicalSaveShapeValidator() )->findings($styledCoverHero['blocks'] ?? array()), 'styled cover passes save-shape validation');

$flexIconRow = ( new HtmlTransformer() )->transform(
    '<main><div class="notice-row" style="display: flex; gap: 1rem;"><svg aria-hidden="true" viewBox="0 0 10 10"><circle cx="5" cy="5" r="5"></circle><path d="M2 5h6"></path></svg><div><strong>Venue address</strong><br>Asheville, NC</div></div></main>'
)->toArray();
$serializedFlexIconRow = (string) ($flexIconRow['serialized_blocks'] ?? '');
$assert(array() === ($flexIconRow['fallbacks'] ?? array()), 'decorative SVG flex rows and standalone line breaks do not emit unsupported fallback diagnostics');
$assert(str_contains($serializedFlexIconRow, 'notice-row'), 'decorative SVG flex rows preserve the CSS-addressable wrapper');
$assert(str_contains($serializedFlexIconRow, 'Venue address'), 'decorative SVG flex rows preserve adjacent text content');
$assert(str_contains($serializedFlexIconRow, 'Asheville, NC'), 'standalone line break siblings preserve following text content');
$assert(! str_contains($serializedFlexIconRow, '<!-- wp:columns'), 'decorative SVG flex rows are not misclassified as columns');

$safeInlineSvg = ( new HtmlTransformer() )->transform(
    '<main><section class="icon-row"><span class="icon"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M0 0h16v16H0z"></path></svg></span></section></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$safeInlineSvgSerialized = (string) ($safeInlineSvg['serialized_blocks'] ?? '');
$assert('success' === ($safeInlineSvg['status'] ?? ''), 'safe inline SVG does not trip strict fallback gates', (string) ($safeInlineSvg['status'] ?? ''));
$assert(array() === ($safeInlineSvg['fallbacks'] ?? array()), 'safe decorative inline SVG is consumed instead of recorded as fallback metadata');
$assert(str_ends_with((string) ($safeInlineSvg['blocks'][0]['blockName'] ?? ''), '/layout-shell') && array('section', 'div') === array_column($safeInlineSvg['blocks'][0]['attrs']['wrappers'] ?? array(), 'tagName'), 'decorative inline SVG preserves its CSS-addressable semantic wrapper chain in one editor shell');
$assert('core/image' === ($safeInlineSvg['blocks'][0]['innerBlocks'][0]['blockName'] ?? ''), 'icon-context decorative SVG is represented as native core/image, not dynamic core/icon');
$assert(str_contains($safeInlineSvgSerialized, '<!-- wp:image'), 'icon-context inline SVG is serialized through core/image');
$assert(str_contains($safeInlineSvgSerialized, 'assets/materialized-svg/'), 'decorative inline SVG uses a materialized SVG asset source');
$assert(! str_contains($safeInlineSvgSerialized, 'style="width:16px;height:16px"'), 'unsized decorative SVG does not turn its viewBox into used pixel dimensions');

$safeInlineSvgAsset = ( new HtmlTransformer() )->transform(
    '<svg role="img" aria-label="Status badge" viewBox="0 0 10 10"><title>Status badge</title><circle cx="5" cy="5" r="4"></circle></svg>'
)->toArray();
$safeInlineSvgAssetUrl = (string) ($safeInlineSvgAsset['blocks'][0]['attrs']['url'] ?? '');
$assert('core/image' === ($safeInlineSvgAsset['blocks'][0]['blockName'] ?? ''), 'simple accessible inline SVG is represented as native core/image, not dynamic core/icon');
$assert('Status badge' === ($safeInlineSvgAsset['blocks'][0]['attrs']['alt'] ?? ''), 'safe accessible inline SVG maps its accessible label to image alt text');
$assert(str_contains($safeInlineSvgAssetUrl, 'assets/materialized-svg/'), 'safe accessible inline SVG serializes a materialized SVG asset URL');
$assert(str_contains((string) ($safeInlineSvgAsset['assets'][0]['content'] ?? ''), 'viewBox="0 0 10 10"'), 'safe accessible inline SVG preserves its correct-case viewBox in the materialized SVG source');
$assert(1 === count(array_filter($safeInlineSvgAsset['assets'] ?? array(), static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? ''))), 'safe accessible inline SVG icon generates one image asset');

$exportedSvgMetadata = ( new HtmlTransformer() )->transform('<svg preserveAspectRatio="none" data-bbox="0 0 200 200" data-type="color" viewBox="0 0 200 200" role="presentation" aria-hidden="true"><g><path data-color="1" d="M200 100c0 55-45 100-100 100S0 155 0 100 45 0 100 0s100 45 100 100z"></path></g></svg>')->toArray();
$assert('core/image' === ($exportedSvgMetadata['blocks'][0]['blockName'] ?? '') && array() === ($exportedSvgMetadata['fallbacks'] ?? array()), 'passive exported SVG metadata and stretched artwork remain native image compatible');

$exportedSvgFilter = ( new HtmlTransformer() )->transform('<svg viewBox="0 0 40 40" focusable="false"><defs><filter id="shadow"><feGaussianBlur stdDeviation="2" result="blur"></feGaussianBlur><feOffset in="blur" x="1" y="1" result="offset"></feOffset><feColorMatrix in="offset" values="1 0 0 0 0 0 1 0 0 0 0 0 1 0 0 0 0 .5 0"></feColorMatrix></filter></defs><rect data-testid="shape" width="40" height="40" filter="url(#shadow)"></rect></svg>')->toArray();
$assert('core/image' === ($exportedSvgFilter['blocks'][0]['blockName'] ?? '') && array() === ($exportedSvgFilter['fallbacks'] ?? array()), 'passive exported SVG filter primitives materialize without raw HTML fallback');

$exportedSvgBoxVariables = ( new HtmlTransformer() )->transform('<div><svg viewBox="0 0 24 24" width="24" height="24" style="height:1em;min-height:calc(var(--nav-icon-width)*1px);min-width:calc(var(--nav-icon-width)*1px);width:1em"><path fill-rule="evenodd" d="M15 5 L16 6 L9 12 L16 18 L15 19 L8 12 Z"></path></svg></div>')->toArray();
$assert('core/image' === ($exportedSvgBoxVariables['blocks'][0]['blockName'] ?? '') && array() === ($exportedSvgBoxVariables['fallbacks'] ?? array()), 'passive SVG root box variables transfer to native image geometry without raw HTML fallback');

$unhyphenatedSvgPresentation = ( new HtmlTransformer() )->transform('<div class="variant-select-icon"><svg xmlns="http://www.w3.org/2000/svg" width="18" height="12" style="display:block"><path fillrule="evenodd" cliprule="evenodd" d="M0.439453 1.49825L1.56057 0.501709L9.00001 8.87108L16.4395 0.501709L17.5606 1.49825L9.00001 11.1289L0.439453 1.49825Z"></path></svg></div>')->toArray();
$unhyphenatedSvgHtmlCount = 0;
$walkUnhyphenatedSvg = static function (array $blocks) use (&$walkUnhyphenatedSvg, &$unhyphenatedSvgHtmlCount): void {
    foreach ( $blocks as $block ) {
        if ( 'core/html' === ($block['blockName'] ?? null) ) {
            $unhyphenatedSvgHtmlCount++;
        }
        $walkUnhyphenatedSvg($block['innerBlocks'] ?? array());
    }
};
$walkUnhyphenatedSvg($unhyphenatedSvgPresentation['blocks'] ?? array());
$assert(0 === $unhyphenatedSvgHtmlCount, 'HTML-serialized SVG fillrule/cliprule stay native instead of core/html');
$assert(array() === ($unhyphenatedSvgPresentation['fallbacks'] ?? array()), 'HTML-serialized SVG fillrule/cliprule emit no fallback diagnostic');

$exportedSvgPaintVariable = ( new HtmlTransformer() )->transform('<div><svg viewBox="0 0 24 24" style="fill:var(--icon-color)"><path d="M0 0h24v24H0z"></path></svg></div>')->toArray();
$assert('core/html' === ($exportedSvgPaintVariable['blocks'][0]['blockName'] ?? ''), 'SVG paint variables remain inline because an image document cannot inherit the source custom property');

$complexSvgAsset = ( new HtmlTransformer() )->transform(
    '<svg role="img" aria-label="Site illustration" viewBox="0 0 400 200"><title>Site illustration</title><path d="M0 0h400v200H0z"></path></svg>'
)->toArray();
$complexSvgContent = (string) ($complexSvgAsset['assets'][0]['content'] ?? '');
$assert('core/image' === ($complexSvgAsset['blocks'][0]['blockName'] ?? ''), 'large passive illustrative inline SVG is represented as native core/image');
$assert(1 === count(array_filter($complexSvgAsset['assets'] ?? array(), static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? ''))), 'inline illustrative SVG is externalized to one generated .svg image asset');
$assert(str_contains($complexSvgContent, '<svg') && str_contains($complexSvgContent, 'viewBox="0 0 400 200"'), 'inline illustrative SVG preserves its viewBox casing so it scales correctly');
$assert(str_contains($complexSvgContent, 'role="img"') && str_contains($complexSvgContent, 'aria-label="Site illustration"'), 'inline illustrative SVG preserves accessibility attributes');

$mathMlResult = ( new HtmlTransformer() )->transform('<main><math><mi>x</mi><mo>=</mo><mn>2</mn></math></main>')->toArray();
$mathMlBlock = $mathMlResult['blocks'][0] ?? array();
$assert('core/math' === ($mathMlBlock['blockName'] ?? ''), 'MathML converts to a core math block');
$assert(str_contains((string) ($mathMlBlock['attrs']['content'] ?? ''), '<math>'), 'MathML core math block preserves the expression markup');

$texClassResult = ( new HtmlTransformer() )->transform('<main><span class="katex">E = mc^2</span><p>\(a^2 + b^2 = c^2\)</p></main>')->toArray();
$texClassBlocks = $texClassResult['blocks'][0]['innerBlocks'] ?? array();
$assert('core/math' === ($texClassBlocks[0]['blockName'] ?? ''), 'math-like class wrapper converts to a core math block');
$assert('E = mc^2' === ($texClassBlocks[0]['attrs']['content'] ?? ''), 'math-like class wrapper preserves expression text');
$assert('core/math' === ($texClassBlocks[1]['blockName'] ?? ''), 'TeX-delimited text wrapper converts to a core math block');
$assert(str_contains((string) ($texClassBlocks[1]['attrs']['content'] ?? ''), 'a^2 + b^2 = c^2'), 'TeX-delimited math preserves expression content');

$unsafeInlineSvg = ( new HtmlTransformer() )->transform('<main><svg onload="alert(1)"><path d="M0 0h1v1z"></path></svg></main>')->toArray();
$unsafeInlineSvgContent = (string) ($unsafeInlineSvg['blocks'][0]['attrs']['content'] ?? '');
$assert('core/html' === ($unsafeInlineSvg['blocks'][0]['blockName'] ?? ''), 'unsafe inline SVG is sanitized and preserved as a core/html block instead of being dropped');
$assert(array() === ($unsafeInlineSvg['fallbacks'] ?? array()), 'inline SVG with stripped unsafe parts keeps its artwork and emits no fallback diagnostic');
$assert(str_contains($unsafeInlineSvgContent, '<svg') && str_contains($unsafeInlineSvgContent, '<path'), 'sanitized inline SVG keeps its shape markup');
$assert(! str_contains($unsafeInlineSvgContent, 'onload'), 'sanitized inline SVG strips event-handler attributes while keeping the shapes');

$asideContainer = ( new HtmlTransformer() )->transform(
    '<main><aside class="sidebar"><h2>Docs</h2><nav><a href="/start">Start</a><a href="/api">API</a></nav></aside><section><h1>Content</h1></section></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$asideSerialized = (string) ($asideContainer['serialized_blocks'] ?? '');
$assert('success' === ($asideContainer['status'] ?? ''), 'semantic aside containers convert without strict fallback failures', (string) ($asideContainer['status'] ?? ''));
$assert(array() === ($asideContainer['fallbacks'] ?? array()), 'semantic aside containers are treated as layout wrappers, not unsupported fallbacks');
$assert(str_contains($asideSerialized, 'sidebar'), 'semantic aside container preserves CSS-addressable sidebar class');
$assert(str_contains($asideSerialized, '<!-- wp:navigation'), 'semantic aside container preserves nested navigation patterns');

$sidebarFormLayout = ( new HtmlTransformer() )->transform(
    '<main><div class="contact-content"><!-- left rail --><aside class="contact-sidebar"><h2>Booking</h2><p>Email us.</p></aside><!-- form pane --><div class="contact-form-wrap"><h2>Contact</h2><form><label>Name<input name="name"></label><button type="submit">Send</button></form></div></div></main>',
    array(
        'strict'          => true,
        'allow_fallbacks' => true,
    )
)->toArray();
$sidebarFormSerialized = (string) ($sidebarFormLayout['serialized_blocks'] ?? '');
$assert(str_contains($sidebarFormSerialized, '<!-- wp:columns'), 'sidebar plus form layouts convert to native columns instead of one raw HTML island');
$assert(str_contains($sidebarFormSerialized, 'contact-sidebar'), 'sidebar plus form layout preserves sidebar class on the column wrapper');
$assert(str_contains($sidebarFormSerialized, 'contact-form-wrap'), 'sidebar plus form layout preserves form-side class on the column wrapper');

$nonprofitNavigation = ( new HtmlTransformer() )->transform(
    '<header><nav aria-label="Main navigation"><ul><li><a href="/">Home</a></li><li><a href="/the-measure/">The Measure</a></li><li><a href="/supporters/">Supporters</a></li><li><a href="/volunteer/">Volunteer</a></li><li><a href="/donate/">Donate</a></li><li><a href="/faq/">FAQ</a></li><li><a href="/vote-yes/">Vote YES</a></li></ul></nav></header><main><h1>Campaign</h1></main><footer>Paid for by neighbors.</footer>',
    array(
        'strict'          => true,
        'allow_fallbacks' => false,
    )
)->toArray();
$nonprofitSemanticParity = $nonprofitNavigation['source_reports']['semantic_parity'] ?? array();
$nonprofitConversionSemanticParity = $nonprofitNavigation['source_reports']['conversion_report']['semantic_parity'] ?? array();
$nonprofitBlockMenu = $nonprofitSemanticParity['navigation_menus']['blocks'][0] ?? array();
$assert('success' === ($nonprofitNavigation['status'] ?? ''), 'nonprofit-style navigation converts without strict fallback failures', (string) ($nonprofitNavigation['status'] ?? ''));
$assert('pass' === ($nonprofitSemanticParity['status'] ?? ''), 'semantic parity passes for nonprofit-style source navigation');
$assert('pass' === ($nonprofitConversionSemanticParity['status'] ?? ''), 'conversion report projects semantic parity status');
$assert(1 === ($nonprofitSemanticParity['landmarks']['source']['nav'] ?? null), 'semantic parity counts source nav landmarks');
$assert(1 === ($nonprofitSemanticParity['landmarks']['blocks']['nav'] ?? null), 'semantic parity counts generated core navigation landmarks');
$assert(7 === ($nonprofitBlockMenu['item_count'] ?? null), 'semantic parity counts generated core navigation menu items');
$assert(true === ($nonprofitBlockMenu['represented_as_core_navigation'] ?? null), 'semantic parity reports menus represented as core/navigation');
$assert('The Measure' === ($nonprofitBlockMenu['items'][1]['label'] ?? ''), 'semantic parity preserves navigation item labels');
$assert('/vote-yes/' === ($nonprofitBlockMenu['items'][6]['url'] ?? ''), 'semantic parity preserves navigation item URLs');

$navigationLabelResult = ( new HtmlTransformer() )->transform(
    '<header><nav><a href="/docs"><h3>Docs</h3><span aria-hidden="true"></span></a><ul><li><a href="/guides"><div>Guides</div></a><ul><li><a href="/api"><p>API</p></a></li></ul></li></ul></nav></header>'
)->toArray();
$navigationLabelBlocks = $navigationLabelResult['blocks'][0]['innerBlocks'] ?? array();
$assert('Docs' === ($navigationLabelBlocks[0]['attrs']['label'] ?? ''), 'direct navigation link label unwraps block-level markup for valid inline RichText');
$assert('Guides' === ($navigationLabelBlocks[1]['attrs']['label'] ?? ''), 'navigation submenu label unwraps block-level markup for valid inline RichText');
$assert('API' === ($navigationLabelBlocks[1]['innerBlocks'][0]['attrs']['label'] ?? ''), 'nested navigation link label unwraps block-level markup for valid inline RichText');
$assert(! str_contains((string) ($navigationLabelResult['serialized_blocks'] ?? ''), '<h3>Docs</h3>'), 'navigation serialization avoids heading markup inside link text');
$assert(! str_contains((string) ($navigationLabelResult['serialized_blocks'] ?? ''), '<div>Guides</div>'), 'navigation serialization avoids div markup inside submenu link text');
$assert('pass' === ($navigationLabelResult['source_reports']['wp_block_validity']['status'] ?? ''), 'navigation labels with block-level source markup pass WordPress block validity');

$listGapNavigation = ( new HtmlTransformer() )->transform(
    '<nav><ul style="gap:0"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></nav>'
)->toArray();
$listGapNavigationBlock = $listGapNavigation['blocks'][0] ?? array();
$listGapNavigationSerialized = (string) ($listGapNavigation['serialized_blocks'] ?? '');
$assert('0' === ($listGapNavigationBlock['attrs']['style']['spacing']['blockGap'] ?? ''), 'direct navigation list gap projects onto core/navigation');
$assert('pass' === ($listGapNavigation['source_reports']['semantic_parity']['status'] ?? ''), 'direct navigation list gap preserves semantic parity');
$assert('pass' === ($listGapNavigation['source_reports']['wp_block_validity']['status'] ?? ''), 'direct navigation list gap serializes to a valid WordPress block');
$assert(str_contains($listGapNavigationSerialized, '<!-- wp:navigation ') && str_contains($listGapNavigationSerialized, '"blockGap":"0"'), 'direct navigation list gap uses canonical dynamic navigation serialization');

$wrappedListGapNavigation = ( new HtmlTransformer() )->transform(
    '<style>.wsite-menu-default{display:flex;gap:20px}</style><nav aria-label="Primary"><div class="nav-wrap"><ul class="wsite-menu-default"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></div></nav>'
)->toArray();
$wrappedListGapNavigationAttrs = $wrappedListGapNavigation['blocks'][0]['attrs'] ?? array();
$wrappedListGapNavigationSerialized = (string) ($wrappedListGapNavigation['serialized_blocks'] ?? '');
$assert('20px' === ($wrappedListGapNavigationAttrs['style']['spacing']['blockGap'] ?? ''), '#748 wrapper-originated navigation preserves the authored list gap');
$assert(str_contains((string) ($wrappedListGapNavigationAttrs['className'] ?? ''), 'wsite-menu-default'), '#748 wrapper-originated navigation keeps the logical source-list class');
$assert(str_contains($wrappedListGapNavigationSerialized, '"blockGap":"20px"'), '#748 wrapper-originated navigation serializes native block spacing');
$assert('pass' === ($wrappedListGapNavigation['source_reports']['semantic_parity']['status'] ?? ''), '#748 wrapper-originated navigation preserves semantic parity');
$assert('pass' === ($wrappedListGapNavigation['source_reports']['wp_block_validity']['status'] ?? ''), '#748 wrapper-originated navigation stays editor-valid');
$wrappedListGapNavigationCss = implode("\n", array_column($wrappedListGapNavigation['assets'] ?? array(), 'content'));
$assert(str_contains($wrappedListGapNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation{align-items:normal}'), 'list-navigation restores the source flex alignment default');
$assert(str_contains($wrappedListGapNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation:not(.blocks-engine-native-responsive-navigation)>.wp-block-navigation__container{display:contents!important}') && str_contains($wrappedListGapNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation .wp-block-navigation__container{display:flex;flex-direction:inherit;align-items:inherit;flex-wrap:var(--navigation-layout-wrap,wrap);list-style:none}'), 'the non-overlay list transport is transparent while responsive navigation keeps its native layout');

$outerGapNavigation = ( new HtmlTransformer() )->transform(
    '<nav style="gap:1rem"><ul style="gap:0"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul></nav>'
)->toArray();
$assert('1rem' === ($outerGapNavigation['blocks'][0]['attrs']['style']['spacing']['blockGap'] ?? ''), 'outer navigation gap takes precedence over direct list gap');

$brandedListNavigation = ( new HtmlTransformer() )->transform(
    '<style>nav{display:flex}.links{display:flex}</style><nav><a class="brand" href="/">Brand</a><ul class="links"><li><a href="/one">One</a></li><li><a href="/two">Two</a></li></ul><a class="cta" href="/start">Start</a></nav>'
)->toArray();
$assert('pass' === ($brandedListNavigation['source_reports']['semantic_parity']['status'] ?? ''), 'navigation parity counts a direct list menu without counting brand and CTA siblings');
$assert(2 === ($brandedListNavigation['source_reports']['semantic_parity']['navigation_menus']['source'][0]['item_count'] ?? null), 'source navigation menu uses the direct list item count when sibling controls are present');

$footerNavigationSections = ( new HtmlTransformer() )->transform(
    '<footer><div class="footer-grid"><nav aria-label="Product"><h3>Product</h3><ul><li><a class="footer-link" href="/features">Features</a></li><li><a class="footer-link" href="/pricing">Pricing</a></li></ul></nav><nav aria-label="Company"><p class="nav-title">Company</p><a class="footer-link" href="/about">About</a><a class="footer-link" href="/contact">Contact</a></nav><nav class="social-links" aria-label="Social"><a class="social-link" href="https://example.com/mastodon" aria-label="Mastodon"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a><a class="social-link" href="https://example.com/github" title="GitHub"><span aria-hidden="true"></span></a></nav></div></footer>'
)->toArray();
$footerNavigationParity = $footerNavigationSections['source_reports']['semantic_parity'] ?? array();
$footerNavigationMenus = $footerNavigationParity['navigation_menus']['blocks'] ?? array();
$footerNavigationSerialized = (string) ($footerNavigationSections['serialized_blocks'] ?? '');
$assert('pass' === ($footerNavigationParity['status'] ?? ''), 'footer navigation sections with headings and social labels pass semantic parity');
$assert(3 === count($footerNavigationMenus), 'footer navigation sections emit one core/navigation block per source nav landmark');
$assert(2 === ($footerNavigationMenus[0]['item_count'] ?? null), 'footer heading nav preserves list link count');
$assert('Mastodon' === ($footerNavigationMenus[2]['items'][0]['label'] ?? ''), 'icon-only social links use aria-label as navigation label');
$assert('GitHub' === ($footerNavigationMenus[2]['items'][1]['label'] ?? ''), 'icon-only social links use title as navigation label');
$assert(str_contains($footerNavigationSerialized, 'footer-link'), 'footer navigation preserves link classes for styling and script targets');
$assert(str_contains($footerNavigationSerialized, 'social-link'), 'social navigation preserves social link classes for styling and script targets');
$assert(str_contains($footerNavigationSerialized, '<!-- wp:heading {"level":3}') && str_contains($footerNavigationSerialized, '>Product</h3>'), 'labeled footer navigation preserves its heading as native content');
$assert(str_contains($footerNavigationSerialized, '<!-- wp:paragraph {"className":"nav-title"}') && str_contains($footerNavigationSerialized, '>Company</p>'), 'paragraph-labeled footer navigation preserves its descriptive title');
$assert(2 === substr_count($footerNavigationSerialized, '"orientation":"vertical"'), 'labeled footer navigation retains vertical column flow without changing unlabeled social navigation');

$complexHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<header class="site-header"><div class="header-inner"><button class="menu-toggle" aria-expanded="false" aria-controls="menu">Menu</button><nav class="primary-nav" aria-label="Primary"><div id="menu" class="nav-list"><a href="/">Home</a><a class="nav-divider" role="separator" href="#">/</a><span class="separator">|</span><button class="dropdown-toggle" aria-expanded="false">More</button><a href="/shop"><span>Shop</span><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a><ul><li><a href="/services">Services</a><ul><li><a href="/consulting">Consulting</a></li></ul></li></ul><a class="icon-button" href="/cart" aria-label="Cart"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a></div></nav><div class="mobile-nav overlay"><div class="drawer-panel"><nav class="drawer-nav" aria-label="Mobile"><a href="/">Home</a><a href="/shop">Shop</a><ul><li><a href="/services">Services</a><ul><li><a href="/consulting">Consulting</a></li></ul></li></ul><a class="icon-button" href="/cart" aria-label="Cart"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a></nav></div></div></div></header>'
)->toArray();
$complexHeaderParity = $complexHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$complexHeaderBlockMenus = $complexHeaderParity['navigation_menus']['blocks'] ?? array();
$complexHeaderSourceMenus = $complexHeaderParity['navigation_menus']['source'] ?? array();
$assert('pass' === ($complexHeaderParity['status'] ?? ''), 'complex header navigation chrome preserves semantic parity');
$assert(1 === count($complexHeaderSourceMenus), 'source semantic parity dedupes duplicated mobile drawer navigation');
$assert(1 === count($complexHeaderBlockMenus), 'generated navigation dedupes duplicated mobile drawer navigation');
$assert(5 === ($complexHeaderBlockMenus[0]['item_count'] ?? null), 'complex header navigation skips chrome and preserves real item count');
$assert('Cart' === ($complexHeaderBlockMenus[0]['items'][4]['label'] ?? ''), 'icon-only header navigation links use accessible labels');
$assert(! str_contains((string) ($complexHeaderNavigation['serialized_blocks'] ?? ''), 'drawer-nav'), 'complex header navigation removes duplicate mobile drawer core/navigation children');

$visibleVariantNavigation = ( new HtmlTransformer() )->transform(
    '<header><nav class="placeholder" style="display:none"><a href="/">Home</a><a href="/about">About</a></nav><nav class="primary"><a href="/">Home</a><a href="/about">About</a></nav><label><span><div></div><div></div><div></div></span><span>menu</span><span>close</span></label></header><nav class="collapsed-nav" style="display:none"><a href="/">Home</a><a href="/about">About</a></nav>'
)->toArray();
$visibleVariantSerialized = (string) ($visibleVariantNavigation['serialized_blocks'] ?? '');
$assert(1 === substr_count($visibleVariantSerialized, '<!-- wp:navigation {'), 'equivalent sibling navigation variants retain only the visible source variant');
$assert(str_contains($visibleVariantSerialized, 'primary') && ! str_contains($visibleVariantSerialized, 'placeholder') && ! str_contains($visibleVariantSerialized, 'collapsed-nav'), 'navigation deduplication prefers the visible source variant over hidden placeholder and collapsed variants');
$assert(! str_contains($visibleVariantSerialized, '>menu<') && ! str_contains($visibleVariantSerialized, '>close<'), 'input-free label hamburger chrome is superseded by native navigation controls');

$splitResponsiveSubmenu = ( new HtmlTransformer() )->transform(
    '<header><div class="desktop"><ul class="menu"><li id="home"><a href="/">Home</a></li><li id="portfolio"><a>Portfolio</a></li><li id="about"><a href="/about">About</a></li></ul></div>'
    . '<div class="mobile" style="display:none"><ul class="menu"><li id="home"><a href="/">Home</a></li><li id="portfolio" class="has-submenu"><a>Portfolio</a><div class="menu-wrap"><ul><li><a href="/portraits">Portraits</a></li><li><a href="/families">Families</a></li></ul></div></li><li id="about"><a href="/about">About</a></li></ul></div></header>'
)->toArray();
$splitResponsiveSubmenuSerialized = (string) ($splitResponsiveSubmenu['serialized_blocks'] ?? '');
$splitResponsiveSubmenuMenus = $splitResponsiveSubmenu['source_reports']['semantic_parity']['navigation_menus']['blocks'] ?? array();
$assert(1 === substr_count($splitResponsiveSubmenuSerialized, '<!-- wp:navigation {'), 'split responsive menu variants reconcile into one canonical navigation block');
$assert(1 === substr_count($splitResponsiveSubmenuSerialized, '<!-- wp:navigation-submenu '), 'visible shallow navigation item adopts the duplicate responsive submenu');
$assert(str_contains($splitResponsiveSubmenuSerialized, '"label":"Portfolio"') && str_contains($splitResponsiveSubmenuSerialized, '"label":"Portraits","url":"/portraits"') && str_contains($splitResponsiveSubmenuSerialized, '"label":"Families","url":"/families"'), 'reconciled submenu preserves the parent label and ordered child destinations');
$assert(5 === ($splitResponsiveSubmenuMenus[0]['item_count'] ?? null), 'reconciled responsive navigation reports every parent and submenu item');
$assert('pass' === ($splitResponsiveSubmenu['source_reports']['wp_block_validity']['status'] ?? ''), 'reconciled responsive submenu remains WordPress block-valid');

$bodyStateProjection = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="fixed-shell no-header-page"><div class="wrapper"><div class="main-wrap"><p>Content</p></div></div></body></html>',
    array( 'static_css' => '.no-header-page .main-wrap{padding-top:80px}body.fixed-shell .main-wrap{background:#fff}' )
)->toArray();
$bodyStateSerialized = (string) ($bodyStateProjection['serialized_blocks'] ?? '');
$bodyStateCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $bodyStateProjection['assets'] ?? array()));
$assert(str_contains($bodyStateSerialized, 'wrapper') && !str_contains($bodyStateSerialized, 'fixed-shell') && !str_contains($bodyStateSerialized, 'no-header-page'), 'document body state stays separate from converted root blocks');
$assert(str_contains($bodyStateCss, '.no-header-page .main-wrap{padding-top:80px}'), 'body-state descendant selectors continue matching beneath the projected root block state');
$assert(str_contains($bodyStateCss, 'body.fixed-shell .main-wrap{background:#fff}'), 'explicit body-state selectors retain their ancestor and specificity');

// Webflow-style `<body class="body">` with `.body{background}`: body paint
// propagates to the canvas behind negative z-index layers, so it must stay on
// the rendered body rather than painting every projected root block.
$bodySubjectProjection = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body"><div class="main-wrapper"><section class="hero"><figure class="hero-bg" style="position:absolute;inset:0;z-index:-2"><img src="hero.jpg" alt=""></figure><div class="gradient-bg" style="position:absolute;inset:0;z-index:-1"></div><h1>Hero</h1></section></div></body></html>',
    array( 'static_css' => '.body{background-color:#f0f0f0;color:#333}body.body{font-size:16px}.body .hero{position:relative}' )
)->toArray();
$bodySubjectSerialized = (string) ($bodySubjectProjection['serialized_blocks'] ?? '');
$bodySubjectCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $bodySubjectProjection['assets'] ?? array()));
$assert(str_contains($bodySubjectSerialized, 'main-wrapper') && !str_contains($bodySubjectSerialized, 'main-wrapper body'), 'body classes are not copied onto unrelated subjects');
$assert(str_contains($bodySubjectCss, '.body .hero{position:relative}'), 'body-class descendant selectors keep matching beneath the projected root block');
$assert(str_contains($bodySubjectCss, '.body{background-color:#f0f0f0;color:#333}'), 'body-subject class rules retain their state and class specificity');
$assert(str_contains($bodySubjectCss, 'body.body{font-size:16px}'), 'type-qualified body-subject rules retain their type specificity');

$sharedBodyClassProjection = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body"><div class="card"><div class="body">Card body</div></div></body></html>',
    array( 'static_css' => '.body{padding:4px}' )
)->toArray();
$sharedBodyClassCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $sharedBodyClassProjection['assets'] ?? array()));
$assert(str_contains($sharedBodyClassCss, '.body{padding:4px}'), 'body classes shared with content elements keep their class subject');

// A capture that records responsive document variants copies the source body's
// classes onto each variant root so body-scoped rules keep applying inside that
// branch. Those roots stand in for the body rather than sharing its class with
// content, so body-subject rules must still reach the rendered body instead of
// painting the projected root blocks over the negative z-index hero layers.
$variantBodySubject = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body">'
    . '<div class="data-blocks-engine-capture-desktop-document body"><div class="main-wrapper"><section class="hero"><figure class="hero-bg" style="position:absolute;inset:0;z-index:-2"><img src="hero.jpg" alt=""></figure><div class="gradient-bg" style="position:absolute;inset:0;z-index:-1"></div><h1>Hero</h1></section></div></div>'
    . '<div class="data-blocks-engine-capture-mobile-document body"><div class="main-wrapper"><section class="hero"><h1>Hero</h1></section></div></div>'
    . '</body></html>',
    array( 'static_css' => '.body{background-color:#f0f0f0;flex-flow:column;font-family:Georgia,serif}.body .hero{position:relative}@media (max-width:479px){.body{display:flex}}' )
)->toArray();
$variantBodySubjectSerialized = (string) ($variantBodySubject['serialized_blocks'] ?? '');
$variantBodySubjectCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $variantBodySubject['assets'] ?? array()));
$assert(str_contains($variantBodySubjectSerialized, 'data-blocks-engine-capture-desktop-document body'), 'captured document variant roots keep the projected body class for descendant matching');
$assert(str_contains($variantBodySubjectCss, ':where(body).body{background-color:#f0f0f0;flex-flow:column;font-family:Georgia,serif}'), 'synthetic document variant classes target the real body without losing state or class specificity');
$assert(str_contains($variantBodySubjectCss, '@media (max-width:479px){:where(body).body{display:flex}}'), 'conditional variant body-subject rules retain their state');
$assert(str_contains($variantBodySubjectCss, '.body .hero{position:relative}'), 'body-class descendant selectors keep matching inside a captured document variant');

$escapedVariantBodySubject = (new HtmlTransformer())->transform(
    '<body class="paint:canvas"><div class="data-blocks-engine-capture-desktop-document paint:canvas"><p>Content</p></div></body>',
    array('static_css' => '.paint\\:canvas{background-color:#f0f0f0}')
)->toArray();
$escapedVariantBodyCss = implode("\n", array_column($escapedVariantBodySubject['assets'] ?? array(), 'content'));
$assert(str_contains($escapedVariantBodyCss, ':where(body).paint\\:canvas{background-color:#f0f0f0}'), 'escaped body class subjects keep canvas ownership when copied onto synthetic document variants');

$variantSharedBodyClass = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><body class="body"><div class="data-blocks-engine-capture-desktop-document body"><div class="card"><div class="body">Card body</div></div></div></body></html>',
    array( 'static_css' => '.body{padding:4px;background-color:#f0f0f0}' )
)->toArray();
$variantSharedBodyClassCss = implode("\n", array_map(static fn (array $asset): string => (string) ($asset['content'] ?? ''), $variantSharedBodyClass['assets'] ?? array()));
$assert(str_contains($variantSharedBodyClassCss, '.body{padding:4px;background-color:#f0f0f0}'), 'a body class genuinely shared with content keeps its subject even beneath a document variant root');
$assert(!str_contains($variantSharedBodyClassCss, 'body:not('), 'a genuine shared class paints both source subjects without duplicated canvas compensation');

$styledLogo = ( new HtmlTransformer() )->transform(
    '<style>#wordmark{font-family:Fjalla One,sans-serif;font-size:36px}</style><a class="logo" href="/"><span id="wordmark">Brand Name</span></a>'
)->toArray();
$styledLogoSerialized = (string) ($styledLogo['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<mark (?:class="[^"]*" )?style="/', $styledLogoSerialized) && str_contains($styledLogoSerialized, 'Brand Name</mark>'), 'selector-addressed logo labels retain a valid RichText semantic marker instead of flattening to plain text');
$assert('pass' === ($styledLogo['source_reports']['wp_block_validity']['status'] ?? ''), 'selector-addressed logo label markers remain editor-valid');

$nestedStyledLogo = ( new HtmlTransformer() )->transform(
    '<style>.header #wordmark{font-family:Fjalla One,sans-serif;font-size:36px}</style><div class="header"><div class="logo"><span><a href="/"><span id="wordmark">Nested Brand</span></a></span></div></div>'
)->toArray();
$nestedStyledLogoSerialized = (string) ($nestedStyledLogo['serialized_blocks'] ?? '');
$assert(1 === preg_match('/<a href="\/"><mark (?:class="[^"]*" )?style="/', $nestedStyledLogoSerialized) && str_contains($nestedStyledLogoSerialized, 'Nested Brand</mark></a>'), 'nested logo chrome unwraps presentational containers while preserving the styled semantic label and link');
$assert(str_contains($nestedStyledLogoSerialized, '"margin":{"top":"0","right":"0","bottom":"0","left":"0"}'), 'div-based logos neutralize core paragraph margins that the source element did not have');
$explicitLogoMargin = ( new HtmlTransformer() )->transform('<div class="logo" style="margin-bottom:4px"><a href="/">Brand</a></div>')->toArray();
$explicitLogoMarginSerialized = (string) ($explicitLogoMargin['serialized_blocks'] ?? '');
$assert(str_contains($explicitLogoMarginSerialized, '"margin":{"top":"0","right":"0","bottom":"4px","left":"0"}'), 'div-based logo margin defaults preserve explicitly authored source sides');

$brandedHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<header><div class="container"><nav class="nav-inner" aria-label="Main navigation"><a href="/" class="nav-logo" aria-label="Acme home"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg><span>Acme</span></a><ul class="nav-links"><li><a href="/work">Work</a></li><li><a href="/pricing">Pricing</a></li><li><a href="/about">About</a></li></ul><div class="nav-actions"><a href="/start" class="button">Get Started</a><button class="nav-toggle" aria-label="Open menu" aria-expanded="false"><span></span><span></span></button></div></nav></div></header>'
)->toArray();
$brandedHeaderParity = $brandedHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$brandedHeaderBlockMenu = $brandedHeaderParity['navigation_menus']['blocks'][0] ?? array();
$assert('pass' === ($brandedHeaderParity['status'] ?? ''), 'branded header nav with mobile toggle preserves semantic parity');
$assert(3 === ($brandedHeaderBlockMenu['item_count'] ?? null), 'branded header nav counts signaled menu links while preserving surrounding chrome separately');
$assert('Work' === ($brandedHeaderBlockMenu['items'][0]['label'] ?? ''), 'branded header nav preserves first menu link label');
$assert(3 === ($brandedHeaderParity['navigation_menus']['source'][0]['item_count'] ?? null), 'branded header source parity counts the same signaled menu subset as generated navigation');

$dropdownHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<style>.dropdown{background:#181818;color:#f2f2f2}</style><header><nav class="main-nav" aria-label="Main navigation"><div class="nav-item"><a href="/shop" class="nav-link">Shop All</a></div><div class="nav-item"><a href="/outing" class="nav-link">By Outing <svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg></a><div class="dropdown"><a href="/outing#day" class="dropdown__link">Day Hike</a><a href="/outing#camp" class="dropdown__link">Weekend Camp</a></div></div><div class="nav-item"><a href="/bundles" class="nav-link">Bundles</a></div></nav></header>'
)->toArray();
$dropdownHeaderSerialized = (string) ($dropdownHeaderNavigation['serialized_blocks'] ?? '');
$dropdownHeaderCss = implode("\n", array_column($dropdownHeaderNavigation['assets'] ?? array(), 'content'));
$dropdownHeaderParity = $dropdownHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$dropdownHeaderBlockMenu = $dropdownHeaderParity['navigation_menus']['blocks'][0] ?? array();
$assert('pass' === ($dropdownHeaderParity['status'] ?? ''), 'dropdown header nav wrappers preserve semantic parity');
$assert(5 === ($dropdownHeaderBlockMenu['item_count'] ?? null), 'dropdown header nav counts parent and submenu items consistently');
$assert('Day Hike' === ($dropdownHeaderBlockMenu['items'][2]['label'] ?? ''), 'dropdown header nav preserves submenu item labels');
$assert(! str_contains($dropdownHeaderSerialized, '"color":{"background":"#181818"}') && str_contains($dropdownHeaderCss, '.dropdown{background:#181818;color:#f2f2f2}'), 'dropdown header navigation retains authored submenu background in its projected stylesheet');

$nestedNavMenu = ( new HtmlTransformer() )->transform(
    '<nav aria-label="Main"><ul><li><a href="/coffee">Coffee</a><nav id="nav-links" class="wp-block-navigation nav-links" style="display:none;align-items:flex-start;gap:1.4rem;background:var(--cream);flex-direction:column;padding:1.8rem var(--gutter) 2rem;box-shadow:0 10px 20px rgba(0,0,0,.2)"><a href="#espresso">Espresso</a><a href="#latte">Latte</a></nav></li><li><a href="/visit">Visit</a></li></ul></nav>'
)->toArray();
$nestedNavMenuSerialized = (string) ($nestedNavMenu['serialized_blocks'] ?? '');
$nestedNavMenuParity = $nestedNavMenu['source_reports']['semantic_parity'] ?? array();
$nestedNavMenuBlock = $nestedNavMenuParity['navigation_menus']['blocks'][0] ?? array();
$nestedNavMenuSubmenuSource = array_values(array_filter(
    $nestedNavMenu['source_reports']['html']['source_provenance'] ?? array(),
    static fn (array $entry): bool => str_contains((string) ($entry['navigation_source_ownership']['submenu']['class_name'] ?? ''), 'nav-links')
));
$assert('pass' === ($nestedNavMenu['source_reports']['wp_block_validity']['status'] ?? ''), 'nested nav/menu serializes to valid WordPress navigation blocks');
$assert(str_contains($nestedNavMenuSerialized, '<!-- wp:navigation-submenu'), 'nested nav/menu emits a canonical navigation-submenu block');
$assert(! str_contains($nestedNavMenuSerialized, '<nav id="nav-links"'), 'nested nav/menu does not embed a raw nav wrapper inside core/navigation content');
$assert(! str_contains($nestedNavMenuSerialized, 'style="display:none'), 'nested nav/menu does not freeze hidden raw inline nav styles into serialized block markup');
$assert(! str_contains($nestedNavMenuSerialized, 'wp-block-navigation nav-links'), 'nested nav/menu strips core wrapper classes while preserving custom nav classes');
$assert(str_contains((string) ($nestedNavMenuSubmenuSource[0]['navigation_source_ownership']['submenu']['class_name'] ?? ''), 'nav-links'), 'nested nav/menu preserves custom submenu ownership in the stable source report');
$assert(! str_contains($nestedNavMenuSerialized, 'anchorClassName') && ! str_contains($nestedNavMenuSerialized, 'submenuClassName'), 'nested nav/menu serializes no unregistered navigation source attributes');
$assert(4 === ($nestedNavMenuBlock['item_count'] ?? null), 'nested nav/menu preserves parent, submenu, and sibling link items');
$assert('Latte' === ($nestedNavMenuBlock['items'][2]['label'] ?? ''), 'nested nav/menu preserves submenu item labels');

// Regression: a <nav> that sits as a SIBLING of a brand/logo and a menu-toggle
// inside header/footer "chrome" container divs (direct-anchor menus, no <ul>)
// must still be represented as core/navigation. This locks in the diagnostic
// findings html_semantic_parity_landmark_count_mismatch (header nav) and
// html_semantic_parity_navigation_menu_missing (footer nav) reported against an
// earlier deployed transformer for shared-chrome static sites. Markup is generic
// (structural signals only — no fixture-specific class names).
$chromeHeaderNavigation = ( new HtmlTransformer() )->transform(
    '<header class="masthead" role="banner"><div class="bar inner"><a class="logo" href="/" aria-label="Brand home"><svg viewBox="0 0 10 10" aria-hidden="true"><path d="M0 0h1v1z"></path></svg><span>Brand</span></a><nav class="primary" aria-label="Primary navigation"><a href="/">Home</a><a href="/about">About</a><a href="/teams">Teams</a><a href="/contact">Contact</a></nav><button class="burger" aria-label="Open navigation menu" aria-expanded="false" aria-controls="drawer"><span></span><span></span><span></span></button></div></header><nav class="drawer" id="drawer" aria-label="Mobile navigation"><a href="/">Home</a><a href="/about">About</a><a href="/teams">Teams</a><a href="/contact">Contact</a></nav>'
)->toArray();
$chromeHeaderParity = $chromeHeaderNavigation['source_reports']['semantic_parity'] ?? array();
$chromeHeaderBlockMenu = $chromeHeaderParity['navigation_menus']['blocks'][0] ?? array();
$chromeHeaderFindingCodes = array_map(static fn ($f): string => (string) ($f['code'] ?? ''), $chromeHeaderParity['findings'] ?? array());
$assert('pass' === ($chromeHeaderParity['status'] ?? ''), 'header chrome sibling nav (brand + nav + toggle) preserves semantic parity');
$assert(! in_array('landmark_count_mismatch', $chromeHeaderFindingCodes, true), 'header chrome sibling nav avoids landmark_count_mismatch loss');
$assert(($chromeHeaderParity['landmarks']['source']['nav'] ?? -1) === ($chromeHeaderParity['landmarks']['blocks']['nav'] ?? -2), 'header chrome sibling nav generates one core navigation landmark per source nav landmark');
$assert(1 === count($chromeHeaderParity['navigation_menus']['blocks'] ?? array()), 'header chrome sibling nav dedupes the mobile drawer duplicate menu');
$assert(true === ($chromeHeaderBlockMenu['represented_as_core_navigation'] ?? null), 'header chrome sibling nav is represented as core/navigation');
$assert(4 === ($chromeHeaderBlockMenu['item_count'] ?? null), 'header chrome sibling nav preserves all direct-anchor menu items');
$assert('Home' === ($chromeHeaderBlockMenu['items'][0]['label'] ?? ''), 'header chrome sibling nav preserves menu item labels');

$chromeFooterNavigation = ( new HtmlTransformer() )->transform(
    '<footer class="colophon"><div class="wrap"><div class="cols"><div class="about"><span>Brand Org</span></div><nav class="secondary" aria-label="Footer navigation"><a href="/">Home</a><a href="/about">About</a><a href="/teams">Teams</a><a href="/contact">Contact</a></nav></div><div class="legal">(c) 2026 Brand.</div></div></footer>'
)->toArray();
$chromeFooterParity = $chromeFooterNavigation['source_reports']['semantic_parity'] ?? array();
$chromeFooterBlockMenu = $chromeFooterParity['navigation_menus']['blocks'][0] ?? array();
$chromeFooterFindingCodes = array_map(static fn ($f): string => (string) ($f['code'] ?? ''), $chromeFooterParity['findings'] ?? array());
$assert('pass' === ($chromeFooterParity['status'] ?? ''), 'footer chrome nested-div sibling nav preserves semantic parity');
$assert(! in_array('navigation_menu_missing', $chromeFooterFindingCodes, true), 'footer chrome nested-div sibling nav avoids navigation_menu_missing loss');
$assert(true === ($chromeFooterBlockMenu['represented_as_core_navigation'] ?? null), 'footer chrome nested-div nav is represented as core/navigation');
$assert(4 === ($chromeFooterBlockMenu['item_count'] ?? null), 'footer chrome nested-div nav preserves all direct-anchor menu items');
$assert('Contact' === ($chromeFooterBlockMenu['items'][3]['label'] ?? ''), 'footer chrome nested-div nav preserves last menu item label');

// Regression: a JS-only hamburger menu-toggle that opens a nav which converts to
// core/navigation is redundant chrome (core/navigation ships its own responsive
// overlay) and must be dropped instead of emitted as a dead core/button. The
// toggle is detected by generic structural signals (aria-controls/aria-expanded
// plus empty decorative bars), never by a fixture-specific class string.
$redundantToggleHeader = ( new HtmlTransformer() )->transform(
    '<header><div class="header-inner"><a class="brand" href="/">Logo</a><nav class="nav-links"><a href="/">Home</a><a href="/about">About</a><a href="/contact">Contact</a></nav><button class="nav-toggle" aria-label="Open navigation menu" aria-controls="mobile-nav" aria-expanded="false"><span></span><span></span><span></span></button></div></header><nav class="mobile-nav" id="mobile-nav"><a href="/">Home</a><a href="/about">About</a><a href="/contact">Contact</a></nav>'
)->toArray();
$redundantToggleSerialized = (string) ($redundantToggleHeader['serialized_blocks'] ?? '');
$assert(str_contains($redundantToggleSerialized, '<!-- wp:navigation'), 'redundant menu-toggle header still converts the nav to core/navigation');
$assert(! str_contains($redundantToggleSerialized, '<!-- wp:button'), 'redundant JS hamburger menu-toggle is dropped instead of emitted as a dead core/button');
$assert(! str_contains($redundantToggleSerialized, 'nav-toggle'), 'redundant menu-toggle chrome class is not emitted into block output');

// Negative: a real labeled button, and a toggle-looking control with no associated
// navigation, must still convert to core/button — only redundant chrome is dropped.
$labeledButtons = ( new HtmlTransformer() )->transform(
    '<div class="cta"><button type="submit">Sign Up</button></div><header><button aria-controls="missing" aria-expanded="false"><span></span></button></header>'
)->toArray();
$labeledButtonsSerialized = (string) ($labeledButtons['serialized_blocks'] ?? '');
$assert(str_contains($labeledButtonsSerialized, '<!-- wp:button'), 'labeled/standalone buttons still convert to core/button');
$assert(str_contains($labeledButtonsSerialized, 'Sign Up'), 'labeled button text is preserved as core/button');
$assert(! str_contains($labeledButtonsSerialized, 'aria-controls="missing"'), 'a toggle-looking control with no associated nav omits unsupported ARIA from native core/button markup');

// Recursively counts blocks by name across the block tree (the serialized string
// renders nested navigation/buttons without block-comment delimiters, so structural
// counts are the reliable signal).
$countBlockName = static function (array $blocks, string $name) use (&$countBlockName): int {
    $count = 0;
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( $name === ( $block['blockName'] ?? '' ) ) {
            $count++;
        }
        if ( ! empty($block['innerBlocks']) && is_array($block['innerBlocks']) ) {
            $count += $countBlockName($block['innerBlocks'], $name);
        }
    }
    return $count;
};

// Regression (#232): the common "navbar" header — a brand/logo anchor + a list of
// nav links + a hamburger toggle inside ONE <nav> — must convert the link list to
// core/navigation, lift the brand out separately (not as a menu item), and drop the
// dead hamburger. Generic structural markup only (no fixture-specific class names).
$navbarHeader = ( new HtmlTransformer() )->transform(
    '<nav class="masthead" role="navigation" aria-label="Main navigation"><a href="/" class="brand">Studio <em>Vale</em></a><ul class="primary-menu"><li><a href="/">Home</a></li><li><a href="/music">Music</a></li><li><a href="/tour">Tour</a></li></ul><button class="burger" aria-label="Toggle menu" aria-expanded="false"><span></span><span></span><span></span></button></nav>'
)->toArray();
$navbarBlocks = $navbarHeader['blocks'] ?? array();
$navbarSerialized = (string) ($navbarHeader['serialized_blocks'] ?? '');
$navbarParity = $navbarHeader['source_reports']['semantic_parity'] ?? array();
$navbarBlockMenu = $navbarParity['navigation_menus']['blocks'][0] ?? array();
$assert('pass' === ($navbarParity['status'] ?? ''), 'navbar (brand + ul links + toggle) preserves semantic parity');
$assert(true === ($navbarBlockMenu['represented_as_core_navigation'] ?? null), 'navbar link list is represented as core/navigation');
$assert(1 === $countBlockName($navbarBlocks, 'core/navigation'), 'navbar emits exactly one core/navigation block for the link list');
$assert(3 === ($navbarBlockMenu['item_count'] ?? null), 'navbar core/navigation carries the link list while the brand is lifted out separately');
$assert(str_contains($navbarSerialized, 'Studio'), 'navbar brand/logo is preserved (lifted out of the menu) rather than dropped');
$assert(0 === $countBlockName($navbarBlocks, 'core/button'), 'navbar hamburger toggle is dropped instead of emitted as a dead core/button');
$assert(! str_contains($navbarSerialized, 'burger'), 'navbar hamburger toggle chrome class is not emitted into block output');

// Regression (#232): broaden #221 — a hamburger toggle associated with a nav that
// does NOT convert to core/navigation (e.g. its list has a non-link item) must STILL
// be dropped, never emitted as an always-visible dead core/button the source hid
// behind responsive CSS/JS the importer cannot carry ("added UI" defect).
$nonConvertingNavbar = ( new HtmlTransformer() )->transform(
    '<header><a class="brand" href="/">Studio</a><nav class="primary" aria-label="Primary"><ul class="primary-menu"><li>Plain announcement copy</li><li><a href="/music">Music</a></li></ul></nav><button class="burger" aria-label="Toggle menu" aria-controls="primary-menu" aria-expanded="false"><span></span><span></span></button></header>'
)->toArray();
$nonConvertingBlocks = $nonConvertingNavbar['blocks'] ?? array();
$nonConvertingSerialized = (string) ($nonConvertingNavbar['serialized_blocks'] ?? '');
$assert(0 === $countBlockName($nonConvertingBlocks, 'core/button'), 'hamburger toggle for a non-converting nav is dropped rather than emitted as a dead core/button');
$assert(! str_contains($nonConvertingSerialized, 'burger'), 'non-converting navbar hamburger toggle chrome class is not emitted into block output');
$assert(str_contains($nonConvertingSerialized, 'Studio'), 'non-converting navbar preserves the brand/logo content');

// Negative (#232): a labelless toggle-shaped control with no associated navigation in
// scope must NOT be over-suppressed by the broadened rule — it still converts to
// core/button (only navigation-associated dead hamburgers are dropped).
$standaloneToggle = ( new HtmlTransformer() )->transform(
    '<section class="widget"><button aria-controls="panel" aria-expanded="false"><span></span><span></span></button></section>'
)->toArray();
$standaloneToggleBlocks = $standaloneToggle['blocks'] ?? array();
$assert(1 === $countBlockName($standaloneToggleBlocks, 'core/button'), 'a toggle-shaped control with no navigation in scope still converts to core/button');

$runtimeTargetNavigation = ( new HtmlTransformer() )->transform(
    '<nav aria-label="Docs"><ul><li><a class="nav-link" href="/guide">Guide</a></li></ul></nav>',
    array('runtime_dom_selectors' => array('.nav-link'))
)->toArray();
$runtimeTargetNavigationSerialized = (string) ($runtimeTargetNavigation['serialized_blocks'] ?? '');
$runtimeTargetNavigationItemAttrs = $runtimeTargetNavigation['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$assert('nav-link' === ($runtimeTargetNavigationItemAttrs['className'] ?? ''), 'runtime-target navigation link classes are preserved on navigation item attrs');
// core/navigation-link is dynamic (save() returns null): the canonical stored
// block carries no static <li> markup, so the runtime-target class rides in the
// block comment className attribute, which core's className support renders onto
// the navigation item at runtime. Emitting a static <li> here would make
// wp.blocks.validateBlock flag the block invalid in the editor.
$assert(str_contains($runtimeTargetNavigationSerialized, '"className":"nav-link"'), 'runtime-target navigation link classes are preserved in the canonical navigation-link block comment');
$assert(! str_contains($runtimeTargetNavigationSerialized, '<li class="wp-block-navigation-item'), 'canonical navigation-link emits no static <li> markup that the editor would reject');

$activeNavigation = ( new HtmlTransformer() )->transform(
    '<nav aria-label="Primary"><ul class="nav-links"><li><a href="/" class="active">Home</a></li><li><a href="/music">Music</a></li></ul></nav>'
)->toArray();
$activeNavigationLinks = $activeNavigation['blocks'][0]['innerBlocks'] ?? array();
$assert('0px' === ($activeNavigation['blocks'][0]['attrs']['style']['spacing']['blockGap'] ?? ''), 'list navigation neutralizes the core default gap when the source has no authored gap');
$assert(str_contains((string) ($activeNavigationLinks[0]['attrs']['className'] ?? ''), 'blocks-engine-current-navigation-item'), 'active navigation link carries a frontend current-item styling marker');
$assert(! isset($activeNavigationLinks[0]['attrs']['style']['typography']['textDecoration']), 'current navigation signals do not invent an underline absent source styling');
$assert(! isset($activeNavigationLinks[1]['attrs']['style']['typography']['textDecoration']), 'inactive navigation link does not get active underline styling');
$assert(! str_contains((string) ($activeNavigation['serialized_blocks'] ?? ''), '"textDecoration":"underline"'), 'unstyled current navigation remains visually faithful in serialized block attrs');

$activeNavigationColor = ( new HtmlTransformer() )->transform(
    '<style>.nav-links a{color:var(--bone);font-family:monospace;font-size:12px;line-height:1.65;letter-spacing:.05em}.nav-links a.active{color:var(--bone);text-decoration:underline}.nav-links a.active::after{content:"";display:block;background:var(--ember);height:2px;width:100%}</style><nav aria-label="Primary"><ul class="nav-links"><li><a href="/" class="active">Home</a></li><li><a href="/music">Music</a></li></ul></nav>'
)->toArray();
$activeNavigationColorLinks = $activeNavigationColor['blocks'][0]['innerBlocks'] ?? array();
$activeNavigationColorAttrs = $activeNavigationColor['blocks'][0]['attrs'] ?? array();
$activeNavigationColorSerialized = (string) ($activeNavigationColor['serialized_blocks'] ?? '');
$activeNavigationColorCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $activeNavigationColor['assets'] ?? array()));
$assert(! isset($activeNavigationColorLinks[0]['attrs']['style']['color']['text']) && str_contains($activeNavigationColorCss, 'color:var(--bone)'), 'navigation link retains source anchor text color in projected CSS instead of an unsupported native attribute');
$assert(str_contains((string) ($activeNavigationColorLinks[0]['attrs']['className'] ?? ''), 'blocks-engine-current-navigation-underline'), 'source-authored active underline carries an explicit frontend compatibility marker');
$assert(! isset($activeNavigationColorLinks[0]['attrs']['style']['typography']['fontFamily']) && str_contains($activeNavigationColorCss, 'font-family:monospace'), 'list navigation leaves anchor typography in mapped author CSS instead of applying it to the core list item');
// The anchors carry their own typography. Projecting it onto the navigation
// container also re-struts the list, because the li line box is governed by the
// container font-size/line-height rather than by the inline anchor. Keeping the
// container typography separate preserves the source line box exactly.
$assert(! isset($activeNavigationColorAttrs['customTextColor']) && ! isset($activeNavigationColorAttrs['style']['typography']) && str_contains((string) ($activeNavigationColorAttrs['className'] ?? ''), 'blocks-engine-list-navigation') && str_contains($activeNavigationColorCss, 'color:var(--bone)'), 'list navigation keeps source container typography separate while retaining shared color through projected CSS');
$assert(! str_contains($activeNavigationColorCss, '.wp-block-navigation__container{gap:') && str_contains($activeNavigationColorCss, '.wp-block-navigation:where(.blocks-engine-list-navigation) .wp-block-navigation-item{display:list-item;align-items:normal}') && str_contains($activeNavigationColorCss, ':where(.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation-item.wp-block-navigation-link){font:inherit}') && str_contains($activeNavigationColorCss, '.wp-block-navigation-item__content{display:inline}'), 'list navigation uses native block gap while preserving source list-item and inline-anchor formatting semantics');
$assert('var(--ember)' === ($activeNavigationColorLinks[0]['attrs']['style']['typography']['textDecorationColor'] ?? ''), 'active navigation underline color carries source pseudo underline paint');
$assert(! isset($activeNavigationColorLinks[1]['attrs']['style']['typography']['textDecorationColor']), 'inactive navigation link does not get underline color styling');
$assert(str_contains($activeNavigationColorSerialized, '<!-- wp:navigation-link'), 'active navigation color case keeps canonical navigation-link serialization');
$assert(str_contains($activeNavigationColorSerialized, '"textDecorationColor":"var(--ember)"'), 'active navigation underline color is serialized into the dynamic navigation-link block attrs');
$assert(! str_contains($activeNavigationColorSerialized, '<li class="wp-block-navigation-item'), 'active navigation color serialization emits no invalid static navigation item markup');

$authoredNavigationGap = ( new HtmlTransformer() )->transform(
    '<style>.nav-links{display:flex;gap:2px}</style><nav aria-label="Primary"><ul class="nav-links"><li><a href="/">Product</a></li><li><a href="/features">Features</a></li></ul></nav>'
)->toArray();
$authoredNavigationGapAttrs = $authoredNavigationGap['blocks'][0]['attrs'] ?? array();
$authoredNavigationGapCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $authoredNavigationGap['assets'] ?? array()));
$assert('2px' === ($authoredNavigationGapAttrs['style']['spacing']['blockGap'] ?? ''), 'list navigation preserves an authored gap as native block spacing');
$assert(! str_contains($authoredNavigationGapCss, '.wp-block-navigation__container{gap:'), 'list navigation does not override an authored gap with generated runtime CSS');

$leadingStyleRules = implode('', array_map(static fn (int $index): string => '.rule-' . $index . '{color:#111}', range(1, 201)));
$lateNavigationStyle = ( new HtmlTransformer() )->transform(
    '<style>' . $leadingStyleRules . '.footer-links a{color:#637188;font-family:monospace;font-size:11px;letter-spacing:.05em}</style><footer><nav class="footer-links"><a href="#privacy">Privacy</a></nav></footer>'
)->toArray();
$lateNavigationLinkAttrs = $lateNavigationStyle['blocks'][0]['innerBlocks'][0]['attrs'] ?? array();
$lateNavigationAttrs = $lateNavigationStyle['blocks'][0]['attrs'] ?? array();
$lateNavigationCss = implode("\n", array_column($lateNavigationStyle['assets'] ?? array(), 'content'));
$assert(! isset($lateNavigationLinkAttrs['style']['color']['text']) && str_contains($lateNavigationCss, '.footer-links a{color:#637188'), 'stylesheet rules after the first 200 preserve navigation text color through projected CSS');
$assert('monospace' === ($lateNavigationLinkAttrs['style']['typography']['fontFamily'] ?? ''), 'stylesheet rules after the first 200 preserve navigation typography');
$assert(! isset($lateNavigationAttrs['customTextColor']) && str_contains($lateNavigationCss, '.footer-links a{color:#637188'), 'late shared link color remains in navigation CSS when metadata rejects the context attr');

$headerCluster = ( new HtmlTransformer() )->transform(
    '<header class="site-header"><a class="site-logo" href="/">Acme Lab</a><nav class="primary-nav" aria-label="Primary"><a class="nav-link" href="/work">Work</a><a class="nav-link" href="/docs"><span>Docs</span></a></nav><form class="site-search" role="search" action="/search"><label for="q">Search</label><input id="q" type="search" name="q" placeholder="Search docs"><button type="submit">Search</button></form><div class="header-actions"><a class="cta" href="/start" style="padding:10px 16px;background:#135e96">Get started</a></div></header>'
)->toArray();
$headerClusterSerialized = (string) ($headerCluster['serialized_blocks'] ?? '');
$headerClusterParity = $headerCluster['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($headerClusterParity['status'] ?? ''), 'header logo/nav/search/CTA clusters preserve source navigation semantic parity');
$assert(str_contains($headerClusterSerialized, 'site-logo'), 'header cluster preserves logo link wrapper');
$assert(str_contains($headerClusterSerialized, 'nav-link'), 'header cluster preserves nav link class target');
$assert(str_contains($headerClusterSerialized, '<!-- wp:search'), 'header cluster converts a constrained GET search form to native core/search');
$assert(1 === preg_match('/"className":"site-search[ "]/', $headerClusterSerialized), 'header search conversion preserves the source form class');
$assert(str_contains($headerClusterSerialized, '"label":"Search"') && str_contains($headerClusterSerialized, '"showLabel":true'), 'header search conversion preserves its visible label');
$assert(str_contains($headerClusterSerialized, '"placeholder":"Search docs"') && str_contains($headerClusterSerialized, '"buttonText":"Search"'), 'header search conversion preserves placeholder and submit text');
$assert(! str_contains($headerClusterSerialized, '<form class="site-search"'), 'native search conversion emits no invalid static form payload');
$assert(str_contains($headerClusterSerialized, '<!-- wp:buttons'), 'header cluster converts CTA action to buttons');

$expandableHeaderSearch = ( new HtmlTransformer() )->transform(
    '<style>.search-icon{display:none;height:80px}.search-icon.visible{display:block}</style><script>document.querySelector(".search-icon").classList.add("visible")</script><header><div class="site-utils"><span class="provider-search"><form id="provider-search" action="/apps/search" method="get"><input type="text" name="q" placeholder="Search"></form></span><button class="search-icon"><svg width="12px" height="13px" viewBox="0 0 12 13"><path d="M1 1"></path></svg></button><button class="search-close">close</button></div></header>'
)->toArray();
$expandableHeaderSearchSerialized = (string) ($expandableHeaderSearch['serialized_blocks'] ?? '');
$expandableHeaderSearchCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $expandableHeaderSearch['assets'] ?? array()));
$assert(str_contains($expandableHeaderSearchSerialized, '<!-- wp:search'), 'provider search cluster migrates to native WordPress search');
$assert(str_contains($expandableHeaderSearchSerialized, '"buttonPosition":"button-only"') && str_contains($expandableHeaderSearchSerialized, '"buttonUseIcon":true'), 'adjacent icon trigger maps to expandable icon-only core/search');
$assert(! str_contains($expandableHeaderSearchSerialized, '"text":"#000000"') && str_contains($expandableHeaderSearchCss, 'color:#000!important') && str_contains($expandableHeaderSearchCss, 'background:none!important') && str_contains($expandableHeaderSearchCss, 'border:0!important'), 'expandable native search preserves borderless black icon treatment through the carrier');
$assert(str_contains($expandableHeaderSearchSerialized, '"showLabel":false') && str_contains($expandableHeaderSearchSerialized, '"placeholder":"Search"'), 'provider search cluster uses an accessible hidden label and preserves placeholder text');
$assert(! str_contains($expandableHeaderSearchSerialized, '/apps/search') && ! str_contains($expandableHeaderSearchSerialized, 'name="q"'), 'native search migration removes provider-specific endpoint semantics');
$assert(str_contains($expandableHeaderSearchSerialized, 'search-icon blocks-engine-source-search-icon-') && ! str_contains($expandableHeaderSearchSerialized, 'search-close'), 'native search cluster carries the trigger presentation onto core search');
$assert(str_contains($expandableHeaderSearchCss, 'flex:0 0 24px!important;width:24px!important;height:80px!important') && str_contains($expandableHeaderSearchCss, 'width:12px;height:13px') && str_contains($expandableHeaderSearchCss, 'data:image/svg+xml,'), 'native icon search replays the source trigger flex geometry and exact SVG artwork');
$assert(str_contains($expandableHeaderSearchCss, 'viewBox%3D') && ! str_contains($expandableHeaderSearchCss, 'viewbox%3D'), 'native search icon data preserves case-sensitive SVG attribute names');

$viewBoxOnlyHeaderSearch = ( new HtmlTransformer() )->transform(
    '<header><form role="search"><input name="s" type="search"></form><button class="search-trigger"><svg viewBox="0 0 12 13"><path d="M1 1"></path></svg></button></header>'
)->toArray();
$viewBoxOnlyHeaderSearchCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $viewBoxOnlyHeaderSearch['assets'] ?? array()));
$assert(str_contains($viewBoxOnlyHeaderSearchCss, 'width:12px;height:13px'), 'native icon search derives intrinsic dimensions from an HTML-normalized lowercase viewBox attribute');

$cssSizedHeaderSearch = ( new HtmlTransformer() )->transform(
    '<style>.search-trigger{width:48px;height:32px}.search-trigger svg{width:20px;height:21px}</style><header><form role="search"><input name="s" type="search"></form><button class="search-trigger"><svg viewBox="0 0 12 13"><path d="M1 1"></path></svg></button></header>'
)->toArray();
$cssSizedHeaderSearchCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $cssSizedHeaderSearch['assets'] ?? array()));
$assert(str_contains($cssSizedHeaderSearchCss, 'width:48px!important;height:32px!important') && str_contains($cssSizedHeaderSearchCss, 'width:20px;height:21px'), 'native icon search honors authored trigger and SVG dimensions before intrinsic dimensions');

$emptyFlexUtility = ( new HtmlTransformer() )->transform(
    '<style>.utils{display:flex}.placeholder{visibility:hidden;height:80px}</style><div class="utils"><span>Action</span><div class="placeholder"></div></div>'
)->toArray();
$emptyFlexUtilitySerialized = (string) ($emptyFlexUtility['serialized_blocks'] ?? '');
$emptyFlexUtilityCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $emptyFlexUtility['assets'] ?? array()));
$assert(str_contains($emptyFlexUtilitySerialized, 'placeholder blocks-engine-empty-flex-item'), 'preserved empty flex children carry a zero-intrinsic-size compatibility marker');
$assert(str_contains($emptyFlexUtilityCss, 'flex:0 0 0!important;width:0!important;min-width:0!important;margin-left:0!important;margin-right:0!important'), 'empty flex compatibility CSS prevents core group chrome and margins from adding a source-absent footprint');

$boundedHeaderSearch = ( new HtmlTransformer() )->transform(
    '<header><div class="site-utils"><div class="search-shell">Search our catalog<form role="search"><input type="search" name="s"></form></div><button class="search-help" aria-label="Search help"><svg viewBox="0 0 10 10"><path d="M1 1"></path></svg></button></div></header>'
)->toArray();
$boundedHeaderSearchSerialized = (string) ($boundedHeaderSearch['serialized_blocks'] ?? '');
$assert(str_contains($boundedHeaderSearchSerialized, 'Search our catalog'), 'search conversion preserves meaningful wrapper text');
$assert(str_contains($boundedHeaderSearchSerialized, 'search-shell'), 'search conversion preserves a non-cluster wrapper presentation hook');
$assert(str_contains($boundedHeaderSearchSerialized, 'search-help'), 'search conversion preserves unrelated adjacent icon-only search utility controls');

$arbitrarySearchForm = ( new HtmlTransformer() )->transform(
    '<form class="catalog-filter" role="search" action="/products" method="post" data-endpoint="catalog"><input type="hidden" name="token" value="abc"><label for="term">Find</label><input id="term" type="search" name="term" value="chairs"><select name="category"><option>All</option></select><button type="submit" data-track="filter">Go</button></form>'
)->toArray();
$arbitrarySearchFormSerialized = (string) ($arbitrarySearchForm['serialized_blocks'] ?? '');
$assert(str_contains($arbitrarySearchFormSerialized, '<!-- wp:html'), 'arbitrary imported search forms are preserved as raw HTML');
$assert(str_contains($arbitrarySearchFormSerialized, 'method="post"'), 'arbitrary imported search form method is preserved');
$assert(str_contains($arbitrarySearchFormSerialized, 'data-endpoint="catalog"'), 'arbitrary imported search form data attributes are preserved');
$assert(str_contains($arbitrarySearchFormSerialized, '<select name="category">'), 'arbitrary imported search form controls are preserved');
$assert(! str_contains($arbitrarySearchFormSerialized, '<!-- wp:search'), 'arbitrary imported search forms never convert to static core/search');

$unmappedNavigation = ( new HtmlTransformer() )->transform(
    '<main><nav aria-label="Main navigation"><ul><li><a href="/">Home</a></li></ul><p>Unexpected helper copy</p></nav></main>'
)->toArray();
$unmappedSemanticParity = $unmappedNavigation['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($unmappedSemanticParity['status'] ?? ''), 'semantic parity accepts a native list retained inside a nav-tagged Group');
$assert(1 === ($unmappedSemanticParity['landmarks']['blocks']['nav'] ?? null), 'semantic parity recognizes a native nav-tagged Group landmark');
$assert(true === ($unmappedSemanticParity['navigation_menus']['blocks'][0]['represented_as_native_list_navigation'] ?? false), 'semantic parity identifies the native list navigation representation');
$assert(array('label' => 'Home', 'url' => '/') === (($unmappedSemanticParity['navigation_menus']['blocks'][0]['items'] ?? array())[0] ?? array()), 'semantic parity extracts native list navigation items');

$breadcrumbNavigation = ( new HtmlTransformer() )->transform(
    '<main><nav class="breadcrumbs" style="display:flex"><a href="/">Docs</a><span>/</span><a href="#guide">Guide</a><span>/</span><span>Current</span></nav><nav class="pagination"><a href="/">Previous</a><a href="#next">Next</a></nav></main>'
)->toArray();
$breadcrumbSemanticParity = $breadcrumbNavigation['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($breadcrumbSemanticParity['status'] ?? ''), 'semantic parity pairs a native breadcrumb nav Group independently from adjacent core navigation');
$assert(2 === count($breadcrumbSemanticParity['navigation_menus']['blocks'] ?? array()), 'semantic parity inventories both breadcrumb and pagination navigation representations');
$assert(true === ($breadcrumbSemanticParity['navigation_menus']['blocks'][0]['represented_as_native_group_navigation'] ?? false), 'semantic parity identifies a direct-anchor nav Group representation');
$assert(array('label' => 'Guide', 'url' => '#guide') === (($breadcrumbSemanticParity['navigation_menus']['blocks'][0]['items'] ?? array())[1] ?? array()), 'semantic parity extracts direct-anchor nav Group items in document order');

$figureQuoteTextSeams = ( new HtmlTransformer() )->transform(
    '<main><figure><blockquote>“<!-- -->Quote text.<!-- -->”</blockquote><figcaption>Pat Q.</figcaption></figure></main>'
)->toArray();
$figureQuoteTextSeamsSerialized = (string) ($figureQuoteTextSeams['serialized_blocks'] ?? '');
$assert(1 === substr_count($figureQuoteTextSeamsSerialized, '"className":"blocks-engine-synthetic-paragraph"') && str_contains($figureQuoteTextSeamsSerialized, '<p class="blocks-engine-synthetic-paragraph">“<mark style="background-color:transparent;color:inherit" role="none">Quote text.</mark>”</p>'), 'figure blockquote comment-separated text runs remain a single synthetic paragraph');

$quoteCitationFooter = ( new HtmlTransformer() )->transform(
    '<main><section><blockquote><p>Lovely dinner.</p><footer>Local Guide</footer></blockquote></section></main><footer>Restaurant footer</footer>'
)->toArray();
$quoteCitationParity = $quoteCitationFooter['source_reports']['semantic_parity'] ?? array();
$assert('pass' === ($quoteCitationParity['status'] ?? ''), 'blockquote citation footer is not counted as a page footer landmark');
$assert(1 === ($quoteCitationParity['landmarks']['source']['footer'] ?? null), 'semantic parity counts only the actual page footer landmark');

$decoratedFigureQuote = ( new HtmlTransformer() )->transform(
    '<style>.quote-card .mark{font-size:3rem}.quote-who{display:flex;gap:.8rem}.quote-avatar{width:44px;height:44px}</style><figure class="quote-card"><div class="mark" aria-hidden="true">&ldquo;</div><blockquote>Open publishing matters.</blockquote><figcaption class="quote-who"><span class="quote-avatar" aria-hidden="true">RM</span><span><b>Rosa Medina</b><span>Writer</span></span></figcaption></figure>'
)->toArray();
$decoratedFigureQuoteSerialized = (string) ($decoratedFigureQuote['serialized_blocks'] ?? '');
$assert(str_contains($decoratedFigureQuoteSerialized, '<p class="mark">“</p>'), 'figure quote preserves a styled decorative lead mark as native content');
$assert(str_contains($decoratedFigureQuoteSerialized, '<cite><span class="quote-who">'), 'figure quote preserves the figcaption layout class around native citation content');
$assert('pass' === ($decoratedFigureQuote['source_reports']['wp_block_validity']['status'] ?? ''), 'decorated figure quote remains block-valid');

$assertNoInnerContentChildCountMismatch = static function (array $result, string $message) use ($assert): void {
    $findingCodes = array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $result['source_reports']['wp_block_validity']['findings'] ?? array());
    $assert(! in_array('inner_content_child_count_mismatch', $findingCodes, true), $message, implode(', ', $findingCodes));
};
$assertPlaceholderCountsMatchChildren = static function (array $blocks, string $path = 'blocks') use (&$assertPlaceholderCountsMatchChildren, $assert): void {
    foreach ( $blocks as $index => $block ) {
        if ( ! is_array($block) ) {
            continue;
        }

        $blockPath = $path . '.' . $index;
        $innerBlocks = is_array($block['innerBlocks'] ?? null) ? array_values($block['innerBlocks']) : array();
        $innerContent = is_array($block['innerContent'] ?? null) ? $block['innerContent'] : array();
        $placeholderCount = count(array_filter($innerContent, static fn ($part): bool => null === $part));
        $assert(count($innerBlocks) === $placeholderCount, 'innerContent placeholder count matches innerBlocks count at ' . $blockPath, 'children=' . count($innerBlocks) . ' placeholders=' . $placeholderCount);
        $assertPlaceholderCountsMatchChildren($innerBlocks, $blockPath . '.innerBlocks');
    }
};

$deduplicatedMobileNavigation = ( new HtmlTransformer() )->transform(
    '<header class="site-header"><nav class="primary-nav"><a href="/">Home</a><a href="/shop">Shop</a><a href="/contact">Contact</a></nav><div class="mobile-nav overlay"><div class="mobile-nav-panel"><nav class="drawer-nav"><a href="/">Home</a><a href="/shop">Shop</a><a href="/contact">Contact</a></nav></div></div></header>'
)->toArray();
$assert('pass' === ($deduplicatedMobileNavigation['source_reports']['wp_block_validity']['status'] ?? ''), 'deduplicated desktop/mobile navigation passes WordPress block validity');
$assertNoInnerContentChildCountMismatch($deduplicatedMobileNavigation, 'deduplicated desktop/mobile navigation does not report innerContent child-count mismatch');
$assertPlaceholderCountsMatchChildren($deduplicatedMobileNavigation['blocks'] ?? array());
$assert(2 === count($deduplicatedMobileNavigation['blocks'][0]['innerBlocks'] ?? array()), 'deduplicated desktop/mobile navigation preserves drawer target wrapper');
$assert(str_contains((string) ($deduplicatedMobileNavigation['serialized_blocks'] ?? ''), 'mobile-nav'), 'deduplicated desktop/mobile navigation preserves mobile navigation target class');
$assert(! str_contains((string) ($deduplicatedMobileNavigation['serialized_blocks'] ?? ''), 'drawer-nav'), 'deduplicated desktop/mobile navigation removes duplicate drawer navigation children');

$decoratedImageLink = ( new HtmlTransformer() )->transform(
    '<a href="/photo.jpg" class="lightbox"><img src="/photo.jpg" alt="Photo"><div class="overlay"></div><div class="overlay-inner"></div></a>'
)->toArray();
$assert('core/image' === ($decoratedImageLink['blocks'][0]['blockName'] ?? null) && true === ($decoratedImageLink['blocks'][0]['attrs']['lightbox']['enabled'] ?? false) && str_contains((string) ($decoratedImageLink['serialized_blocks'] ?? ''), 'photo.jpg'), 'an image-only lightbox with decorative overlay siblings lowers to native core/image lightbox');

$centeredSocialLinks = ( new HtmlTransformer() )->transform(
    '<div style="text-align:center"><span class="social-links"><a href="https://facebook.com/example" aria-label="Facebook"><span></span></a><a href="https://instagram.com/example" aria-label="Instagram"><span></span></a></span></div>'
)->toArray();
$assert(str_contains((string) ($centeredSocialLinks['serialized_blocks'] ?? ''), '"justifyContent":"center"'), 'social links inherit explicit alignment from their source wrapper');
$assert(str_contains((string) ($centeredSocialLinks['serialized_blocks'] ?? ''), 'is-content-justification-center'), 'social link justification is present in rendered save markup');
$centeredSocialLinksCss = implode("\n", array_column($centeredSocialLinks['assets'] ?? array(), 'content'));
$assert(str_contains($centeredSocialLinksCss, '.wp-block-social-links:where(.blocks-engine-social-source-cluster).is-content-justification-center{justify-content:center}'), 'social link justification renders without depending on theme block CSS');

$deduplicatedNestedNavigation = ( new HtmlTransformer() )->transform(
    '<main><section class="shell"><div class="desktop-wrap"><nav><a href="/">Home</a><a href="/services">Services</a></nav></div><div class="mobile-nav drawer"><div class="drawer-panel"><nav><a href="/">Home</a><a href="/services">Services</a></nav></div></div><article><h2>Services</h2><p>Copy</p></article></section></main>'
)->toArray();
$assert('pass' === ($deduplicatedNestedNavigation['source_reports']['wp_block_validity']['status'] ?? ''), 'nested wrapper navigation dedupe passes WordPress block validity');
$assertNoInnerContentChildCountMismatch($deduplicatedNestedNavigation, 'nested wrapper navigation dedupe does not report innerContent child-count mismatch');
$assertPlaceholderCountsMatchChildren($deduplicatedNestedNavigation['blocks'] ?? array());
$assert(str_contains((string) ($deduplicatedNestedNavigation['serialized_blocks'] ?? ''), '<!-- wp:heading'), 'nested wrapper navigation dedupe preserves non-navigation siblings');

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

$emptySvgPlaceholder = ( new HtmlTransformer() )->transform(
    '<main><div role="button" aria-label="Open gallery image"><svg class="zoom-mask" viewBox="0 0 10000 10000"></svg><img src="portrait.jpg" alt="Portrait"></div></main>'
)->toArray();
$assert(array() === ($emptySvgPlaceholder['fallbacks'] ?? array()), 'a structurally empty SVG placeholder does not emit fallback metadata');
$assert(str_contains((string) ($emptySvgPlaceholder['serialized_blocks'] ?? ''), 'portrait.jpg'), 'discarding an empty SVG placeholder preserves its independent image sibling');
$unsafeEmptySvg = ( new HtmlTransformer() )->transform('<main><svg onload="alert(1)"></svg></main>')->toArray();
$assert('html_unsafe_inline_svg' === ($unsafeEmptySvg['fallbacks'][0]['diagnostic_code'] ?? ''), 'an unsafe empty SVG retains its fallback diagnostic');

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

$safeProviderIframe = ( new HtmlTransformer() )->transform(
    '<main><iframe title="Demo" src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315"></iframe></main>'
)->toArray();
$safeProviderBlock = $safeProviderIframe['blocks'][0] ?? array();
$assert('core/embed' === ($safeProviderBlock['blockName'] ?? ''), 'safe provider iframe converts to core/embed');
$assert('https://www.youtube.com/watch?v=dQw4w9WgXcQ' === ($safeProviderBlock['attrs']['url'] ?? ''), 'safe provider iframe canonicalizes embed URL');
$assert('youtube' === ($safeProviderBlock['attrs']['providerNameSlug'] ?? ''), 'safe provider iframe records provider slug');
$assert(array() === ($safeProviderIframe['fallbacks'] ?? array()), 'safe provider iframe does not emit fallback metadata');

$facebookProviderIframe = ( new HtmlTransformer() )->transform(
    '<main><iframe title="Facebook video" src="https://www.facebook.com/plugins/video.php?href=https%3A%2F%2Fwww.facebook.com%2Fexample%2Fvideos%2F123&amp;autoplay=true" width="637" height="358"></iframe></main>'
)->toArray();
$facebookProviderBlock = $facebookProviderIframe['blocks'][0] ?? array();
$assert('core/embed' === ($facebookProviderBlock['blockName'] ?? ''), 'Facebook plugin iframe converts to core/embed');
$assert('https://www.facebook.com/example/videos/123' === ($facebookProviderBlock['attrs']['url'] ?? ''), 'Facebook plugin iframe extracts its canonical video URL');
$assert('facebook' === ($facebookProviderBlock['attrs']['providerNameSlug'] ?? ''), 'Facebook plugin iframe records provider slug');
$assert(array() === ($facebookProviderIframe['fallbacks'] ?? array()), 'Facebook plugin iframe does not emit fallback metadata');

$unknownIframe = ( new HtmlTransformer() )->transform(
    '<main><section><h2>Playground</h2><p>Before embed.</p><iframe title="Interactive demo" src="https://example.test/playground" width="640" height="360" allow="fullscreen" loading="lazy" sandbox="allow-scripts" referrerpolicy="no-referrer"></iframe><p>After embed.</p></section></main>'
)->toArray();
$unknownDiagnostics = $unknownIframe['source_reports']['conversion_report']['fallback_diagnostics'] ?? array();
$unknownIframeDiagnostics = array_values(array_filter($unknownDiagnostics, static fn (array $diagnostic): bool => 'html_iframe_embed_fallback' === ($diagnostic['diagnostic_code'] ?? '')));
$assert(array() === $unknownIframeDiagnostics, 'bounded visual iframe does not emit a fallback diagnostic');
$assert(array() === ($unknownIframe['fallbacks'] ?? array()), 'bounded visual iframe does not increase fallback count');
$unknownIframeIslands = array_values(array_filter($unknownIframe['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'iframe' === ($island['kind'] ?? '')));
$assert(1 === count($unknownIframeIslands), 'unknown iframe projects as a runtime island');
$assert('iframe_requires_embed_runtime' === ($unknownIframeIslands[0]['preservation_reason'] ?? ''), 'unknown iframe runtime island exposes preservation reason');
$unknownVisualIframeBlock = array_values(array_filter($unknownIframe['blocks'][0]['innerBlocks'] ?? array(), static fn (array $block): bool => null !== \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($block)))[0] ?? array();
$unknownSerialized = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($unknownIframe['serialized_blocks'] ?? ''));
$assert(! str_contains((string) ($unknownIframe['serialized_blocks'] ?? ''), '"providerNameSlug"'), 'unknown iframe does not become a provider embed block');
$assert('core/embed' === ($unknownVisualIframeBlock['blockName'] ?? ''), 'bounded visible unknown iframe is materialized as a core embed frame');
$assert(! str_contains($unknownSerialized, '<!-- wp:html') && array() === ($unknownIframe['source_reports']['generated_blocks'] ?? array()), 'bounded visual iframe does not use a core HTML fallback or a generated block');
$assert(str_contains($unknownSerialized, '<iframe') && str_contains($unknownSerialized, 'width="640"') && str_contains($unknownSerialized, 'height="360"'), 'bounded iframe source dimensions survive the rendered frame');
$assert(str_contains($unknownSerialized, 'title="Interactive demo"') && str_contains($unknownSerialized, 'loading="lazy"') && str_contains($unknownSerialized, 'sandbox="allow-scripts"') && str_contains($unknownSerialized, 'referrerpolicy="no-referrer"'), 'bounded iframe accessibility and safe runtime attributes survive the rendered frame');
$assert(str_contains($unknownSerialized, 'Playground'), 'ancestor content around unknown iframe still converts heading content');
$assert(str_contains($unknownSerialized, 'Before embed.'), 'ancestor content before unknown iframe still converts');
$assert(str_contains($unknownSerialized, 'After embed.'), 'ancestor content after unknown iframe still converts');
$assert('pass' === ($unknownIframe['source_reports']['wp_block_validity']['status'] ?? ''), 'bounded iframe companion save shape is Gutenberg-valid');

$responsiveIframeWrapper = ( new HtmlTransformer() )->transform(
    '<main><wix-iframe data-src=""><div class="map-container"><iframe title="Map" src="https://example.test/map" width="1280" height="350"></iframe></div></wix-iframe><wix-iframe data-src=""><div class="map-container"></div></wix-iframe></main>'
)->toArray();
$assert(array() === ($responsiveIframeWrapper['fallbacks'] ?? array()), 'an inactive custom media placeholder does not emit an unsupported-element fallback');
$assert(1 === substr_count(\Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($responsiveIframeWrapper['serialized_blocks'] ?? '')), '<iframe'), 'the active custom media variant still lowers through bounded iframe conversion');

$customIframeMap = ( new HtmlTransformer() )->transform(
    '<main><vendor-iframe data-src="https://example.test/map" title="Studio map" width="1280" height="350"><div class="map-container"></div></vendor-iframe></main>'
)->toArray();
$customIframeMapMarkup = (string) ($customIframeMap['serialized_blocks'] ?? '');
$customIframeMapBlock = array_values(array_filter($customIframeMap['blocks'][0]['innerBlocks'] ?? array(), static fn (array $block): bool => null !== \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($block)))[0] ?? ($customIframeMap['blocks'][0] ?? array());
$assert(null !== \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($customIframeMapBlock), 'portable custom iframe map materializes as a core embed frame');
$assert('https://example.test/map' === ($customIframeMapBlock['attrs']['url'] ?? '') && '1280' === (\Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::frame($customIframeMapBlock)['width'] ?? ''), 'portable custom iframe map retains destination and geometry');
$assert(array() === ($customIframeMap['fallbacks'] ?? array()) && ! str_contains($customIframeMapMarkup, '<!-- wp:html') && ! str_contains($customIframeMapMarkup, 'html_unsupported_element'), 'portable custom iframe map does not emit raw HTML or unsupported-element fallbacks');
$assert('pass' === ($customIframeMap['source_reports']['wp_block_validity']['status'] ?? ''), 'portable custom iframe map save shape is Gutenberg-valid');
$customIframeMapIslands = array_values(array_filter($customIframeMap['source_reports']['runtime_islands'] ?? array(), static fn (array $island): bool => 'iframe' === ($island['kind'] ?? '')));
$assert(1 === count($customIframeMapIslands) && 'typed_visual_iframe_companion' === ($customIframeMapIslands[0]['preservation_strategy'] ?? ''), 'portable custom iframe map keeps runtime-dependency parity as a typed island');

$customIframeGaps = ( new HtmlTransformer() )->transform(
    '<main><vendor-iframe src="https://example.test/one" data-src="https://example.test/two" width="640" height="360"></vendor-iframe><vendor-iframe data-widget-id="comp-runtime" width="640" height="360"></vendor-iframe></main>'
)->toArray();
$customIframeGapRows = array_values(array_filter($customIframeGaps['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_iframe_surface_capability_gap' === ($fallback['diagnostic_code'] ?? '')));
$assert(2 === count($customIframeGapRows), 'ambiguous and source-runtime-only custom iframes emit capability-gap diagnostics');
$assert(array( 'ambiguous_iframe_destination', 'source_runtime_only_iframe' ) === array_values(array_map(static fn (array $fallback): string => (string) ($fallback['reason'] ?? ''), $customIframeGapRows)), 'custom iframe capability gaps keep explicit rejection reasons');
$assert(array() === array_values(array_filter($customIframeGaps['fallbacks'] ?? array(), static fn (array $fallback): bool => 'html_unsupported_element' === ($fallback['diagnostic_code'] ?? ''))), 'classified custom iframe rejections do not use html_unsupported_element');
$assert(! str_contains((string) ($customIframeGaps['serialized_blocks'] ?? ''), '<!-- wp:html'), 'rejected custom iframe surfaces do not emit core/html fallbacks');

$visualIframeGeometry = ( new HtmlTransformer() )->transform(
    '<main><div style="width:1280px;height:350px;margin:0 80px 10px"><iframe title="Map surface" src="https://example.test/map" width="100%" height="100%"></iframe></div><p>Following content</p></main>'
)->toArray();
$visualIframeGeometryMarkup = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($visualIframeGeometry['serialized_blocks'] ?? ''));
$visualIframeGeometryCss = (string) ($visualIframeGeometry['css'] ?? '');
$assert(str_contains($visualIframeGeometryMarkup, 'width="100%"') && str_contains($visualIframeGeometryMarkup, 'height="100%"') && str_contains($visualIframeGeometryMarkup, 'title="Map surface"'), 'bounded iframe retains source sizing and title within its geometry-owning wrapper');
$assert((str_contains($visualIframeGeometryMarkup, 'margin-bottom:10px') || str_contains($visualIframeGeometryCss, 'margin-bottom:10px')) && str_contains($visualIframeGeometryMarkup, 'Following content'), 'iframe wrapper margins and following content layout remain serialized');

$suppressedIframe = ( new HtmlTransformer() )->transform(
    '<main><iframe src="https://example.test/tag-manager" width="0" height="0" style="display:none"></iframe><iframe src="javascript:alert(1)" width="640" height="360" srcdoc="<p>unsafe</p>"></iframe><iframe src="https://example.test/unbounded"></iframe></main>'
)->toArray();
$suppressedIframeMarkup = \Automattic\BlocksEngine\PhpTransformer\Tests\Support\IframeEmbedRendererFixture::render((string) ($suppressedIframe['serialized_blocks'] ?? ''));
$assert(! str_contains($suppressedIframeMarkup, '<iframe'), 'zero-size, unsafe, and unbounded iframes remain suppressed');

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

$emptyRuntimeControl = ( new HtmlTransformer() )->transform(
    '<main><button class="nav-toggle" aria-label="Open navigation" aria-expanded="false"><span></span><span></span><span></span></button></main>'
)->toArray();
$assert(str_contains((string) ($emptyRuntimeControl['serialized_blocks'] ?? ''), 'nav-toggle'), 'empty runtime control button class is preserved for scripts');
$assert(str_contains((string) ($emptyRuntimeControl['serialized_blocks'] ?? ''), 'aria-expanded="false"'), 'empty icon control retains ARIA state on its native button');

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

$assetMetadataOptions = array(
    'context' => array(
        'asset_metadata' => array(
            'assets/hero.jpg' => array(
                'id'  => 42,
                'url' => 'https://example.test/wp-content/uploads/hero.jpg',
            ),
            'media/root-hero.jpg' => array(
                'id'  => 43,
                'url' => 'https://example.test/wp-content/uploads/root-hero.jpg',
            ),
            'media/root-background.jpg' => array(
                'url' => 'https://example.test/wp-content/uploads/root-background.jpg',
            ),
        ),
    ),
);
$resolvedImage = ( new HtmlTransformer() )->transform('<main><img src="assets/hero.jpg" alt="Hero alt"></main>', $assetMetadataOptions)->toArray();
$resolvedImageAttrs = $resolvedImage['blocks'][0]['attrs'] ?? array();
$assert(42 === ($resolvedImageAttrs['id'] ?? null), 'HTML image transform applies resolved asset id from context metadata');
$assert('https://example.test/wp-content/uploads/hero.jpg' === ($resolvedImageAttrs['url'] ?? ''), 'HTML image transform applies resolved asset URL from context metadata');
$assert('Hero alt' === ($resolvedImageAttrs['alt'] ?? ''), 'HTML image transform preserves original alt text while resolving asset metadata');
$assert(str_contains((string) ($resolvedImage['serialized_blocks'] ?? ''), 'src="https://example.test/wp-content/uploads/hero.jpg"'), 'HTML image transform serializes resolved asset URL');
$assert(str_contains((string) ($resolvedImage['serialized_blocks'] ?? ''), 'class="wp-image-42"'), 'HTML image transform serializes resolved image id class');

$resolvedRootImage = ( new HtmlTransformer() )->transform('<main><img src="/media/root-hero.jpg?size=large#hero" srcset="/media/root-hero.jpg?size=small 480w, /media/root-hero.jpg?size=large 960w" alt="Root hero"></main>', $assetMetadataOptions)->toArray();
$resolvedRootImageAttrs = $resolvedRootImage['blocks'][0]['attrs'] ?? array();
$assert('custom/responsive-media' === ($resolvedRootImage['blocks'][0]['blockName'] ?? null), 'fallback metadata does not collapse an authored source family into core/image');
$assert(str_contains($resolvedRootImageAttrs['content'] ?? '', 'src="/media/root-hero.jpg?size=large#hero"'), 'responsive boundary preserves source identity and suffixes for asset reference binding');
$assert(str_contains($resolvedRootImageAttrs['content'] ?? '', 'srcset="/media/root-hero.jpg?size=small 480w, /media/root-hero.jpg?size=large 960w"'), 'responsive boundary preserves every source descriptor independently of fallback metadata');

$resolvedRootBackground = ( new HtmlTransformer() )->transform('<main><div style="width:640px;height:320px;background-image:url(/media/root-background.jpg?crop=wide#panel)"></div></main>', $assetMetadataOptions)->toArray();
$resolvedRootBackgroundMarkup = (string) ($resolvedRootBackground['serialized_blocks'] ?? '');
$assert(str_contains($resolvedRootBackgroundMarkup, 'src="https://example.test/wp-content/uploads/root-background.jpg?crop=wide#panel"'), 'metadata-backed extracted root-relative background preserves its authored query and fragment suffix');
$assert(str_contains($resolvedRootBackgroundMarkup, 'blocks-engine-background-image'), 'metadata-backed root-relative background remains an extracted editable image reference');

$linkedRuntimeImage = ( new HtmlTransformer() )->transform(
    '<main><a id="productHero" class="product-detail__main-image" href="/product"><img src="assets/product.jpg" alt="Product"></a></main>',
    array('runtime_dom_selectors' => array('#productHero', '.product-detail__main-image'))
)->toArray();
$linkedRuntimeImageSerialized = (string) ($linkedRuntimeImage['serialized_blocks'] ?? '');
$linkedRuntimeImageContent = (string) ($linkedRuntimeImage['blocks'][0]['attrs']['content'] ?? '');
$assert(str_contains($linkedRuntimeImageContent, 'id="productHero"'), 'linked image conversion preserves linked media anchor IDs for runtime selectors');
$assert(str_contains($linkedRuntimeImageContent, 'class="product-detail__main-image"'), 'linked image conversion preserves linked media classes for runtime selectors');

$bridgeImageBlocks = ( new FormatBridge() )->toBlocks('<main><img src="assets/hero.jpg" alt="Hero alt"></main>', 'html', $assetMetadataOptions);
$bridgeImageAttrs = $bridgeImageBlocks[0]['attrs'] ?? array();
$assert(42 === ($bridgeImageAttrs['id'] ?? null), 'FormatBridge HTML adapter applies resolved asset id from context metadata');
$assert('https://example.test/wp-content/uploads/hero.jpg' === ($bridgeImageAttrs['url'] ?? ''), 'FormatBridge HTML adapter applies resolved asset URL from context metadata');
$assert('Hero alt' === ($bridgeImageAttrs['alt'] ?? ''), 'FormatBridge HTML adapter preserves original alt text while resolving asset metadata');

$compiler = new ArtifactCompiler();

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
$assert(array('schema', 'metrics', 'block_types', 'documents', 'signals', 'signal_totals', 'design_system') === array_keys($simplePlanView['editability_report'] ?? array()) && EditabilityReport::SCHEMA === ($simplePlanView['editability_report']['schema'] ?? null), 'WordPress site plan view exposes the current versioned editability report shape');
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
$assert(is_float($simple['metrics']['transform_duration_ms'] ?? null), 'artifact metrics expose transform duration');
$assert(!isset($simple['source_reports']['materialization_plan']), 'artifact omits the superseded materialization plan projection');
$assert('index.html' === ($simple['source_reports']['wordpress_site_plan']['source']['entry_path'] ?? ''), 'canonical plan exposes entry path');

$artifactNavAnchorCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><header class="site-header"><nav class="subnav"><a href="#one">One</a></nav></header></body></html>',
            'styles.css' => '.site-header .subnav a{color:#31251c;text-decoration:none;border-color:#31251c}.site-header .subnav a:hover{color:#8f5031;border-color:#8f5031}',
        ),
    )
)->toArray();
$artifactNavAnchorStaticCss = (string) ($artifactNavAnchorCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav.wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav .wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ' { color:#31251c;text-decoration:none;border-color:#31251c }'), 'artifact static CSS replays nested nav anchor color through specificity-neutral direct and descendant wrappers');
$assert(str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav.wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ':where(.site-header .subnav .wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorStaticCss, ':hover { color:#8f5031;border-color:#8f5031 }'), 'artifact static CSS replays nested nav anchor hover color through specificity-neutral wrappers');
$assert(! str_contains($artifactNavAnchorStaticCss, '.site-header.wp-block-navigation .subnav'), 'artifact static CSS does not attach core/navigation to the wrong ancestor selector');
$artifactNavAnchorRepairCss = (string) ($artifactNavAnchorCss['source_reports']['compiled_site']['visual_repair']['css'] ?? '');
$assert(str_contains($artifactNavAnchorRepairCss, ':where(.site-header .subnav.wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorRepairCss, ':where(.site-header .subnav .wp-block-navigation .wp-block-navigation-item__content)') && str_contains($artifactNavAnchorRepairCss, ' { color:#31251c;text-decoration:none;border-color:#31251c }'), 'artifact visual repair CSS carries neutral nav anchor replay for downstream theme materializers');

$artifactNavStructureCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body class="menu-ready"><header><nav class="desktop-nav"><ul class="site-menu"><li><a href="#one">One</a></li></ul></nav></header></body></html>',
            'styles.css' => '.desktop-nav li{float:left}@media(max-width:700px){.site-menu{display:none!important}}@media screen and (min-width:1025px){body.menu-ready .desktop-nav ul.site-menu{visibility:hidden;opacity:0}body.menu-ready .desktop-nav ul.site-menu.visible{visibility:visible;opacity:1}body.menu-ready .desktop-nav/* menu, desktop */ ul.site-menu>li{display:flex;align-items:center;margin-right:30px}body.menu-ready .desktop-nav ul.site-menu>li a{font-family:Montserrat,sans-serif;font-size:16px;color:#000;text-transform:lowercase;padding-bottom:7px}.nav\\,alternate ul.site-menu>li{gap:4px}.desktop-nav ul.site-menu:has([data-kind="/* promoted */"])>li{order:2}}',
        ),
    )
)->toArray();
$artifactNavStructureMarkup = (string) ($artifactNavStructureCss['serialized_blocks'] ?? '');
$artifactNavStructureStaticCss = (string) ($artifactNavStructureCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(str_contains($artifactNavStructureMarkup, 'desktop-nav') && str_contains($artifactNavStructureMarkup, 'site-menu') && str_contains($artifactNavStructureMarkup, 'blocks-engine-list-navigation'), 'list navigation promotes source list classes onto the core navigation wrapper');
$assert(str_contains($artifactNavStructureStaticCss, '@media screen and (min-width:1025px)'), 'artifact navigation projection preserves its authored responsive condition');
preg_match('/blocks-engine-navigation-item-[a-f0-9]{12}-\d+/', $artifactNavStructureMarkup, $artifactNavItemSubject);
preg_match('/blocks-engine-navigation-anchor-[a-f0-9]{12}-\d+/', $artifactNavStructureMarkup, $artifactNavAnchorSubject);
// The item geometry rule's subject is the source list item, so the author
// projection carries it onto core's rendered item inside the authored stylesheet;
// the route-owned compat replay reads that projected stylesheet.
$artifactNavStructureAssetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactNavStructureCss['assets'] ?? array()));
$artifactNavStructureCompatOffset = strpos($artifactNavStructureStaticCss, 'wp-compat: replay source nav anchor selectors');
$artifactNavStructureCompatCss = false === $artifactNavStructureCompatOffset ? '' : substr($artifactNavStructureStaticCss, $artifactNavStructureCompatOffset);
$assert(str_contains($artifactNavStructureAssetCss, '.site-menu :where(.wp-block-navigation__container)>.wp-block-navigation-item:not(be-t-0)') && str_contains($artifactNavStructureAssetCss, 'display:flex;align-items:center') && str_contains($artifactNavStructureAssetCss, 'margin-right:30px') && ! str_contains($artifactNavStructureCompatCss, 'margin-right:30px'), 'artifact CSS projects source navigation item geometry without a second compatibility replay', $artifactNavStructureAssetCss);
$assert(isset($artifactNavAnchorSubject[0]) && 1 === preg_match('/blocks-engine-navigation-instance-[a-f0-9]{12}-\d+ \.wp-block-navigation__container>\.wp-block-navigation-item:nth-child\(\d+\) :where\(\.wp-block-navigation-item__content\)/', $artifactNavStructureAssetCss) && str_contains($artifactNavStructureAssetCss, '{font-family:Montserrat,sans-serif;font-size:16px;color:#000;text-transform:lowercase;padding-bottom:7px}'), 'artifact CSS projects source list anchor typography onto its distinct native anchor subject');
$assert(!str_contains($artifactNavStructureStaticCss, '.nav\\,alternate.site-menu.wp-block-navigation .wp-block-navigation__container>'), 'artifact navigation replay omits an escaped class absent from compiled markup');
$quotedNavigationCss = (new \Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\WordPressCompatCss())->css('.desktop-nav[data-kind="/* promoted */"] a{order:2}', array(), array());
$assert(str_contains($quotedNavigationCss, '[data-kind="/* promoted */"]') && str_contains($quotedNavigationCss, 'order:2'), 'navigation projection preserves comment-like text inside quoted selector values before semantic attribute projection');
$artifactNavStructureCompatOffset = strpos($artifactNavStructureStaticCss, 'wp-compat: replay source nav anchor selectors');
$artifactNavStructureCompatCss = false === $artifactNavStructureCompatOffset ? '' : substr($artifactNavStructureStaticCss, $artifactNavStructureCompatOffset);
$assert(str_contains($artifactNavStructureStaticCss, '.wp-block-navigation__container:has(') && ! str_contains($artifactNavStructureCompatCss, 'blocks-engine-source-li-'), 'artifact navigation projection replaces non-serialized source list markers with core navigation item selectors');
// A rule whose subject is the source list item itself is projected by the author
// stylesheet projector onto core's rendered item (the source-type marker never
// reaches it), so the compat layer no longer has a marker to map for it.
$assert(1 === preg_match('/\.desktop-nav \.wp-block-navigation-item:not\(be-t-0\)[^{]*\{float:left\}/', $artifactNavStructureAssetCss), 'artifact navigation projection moves a list-item subject onto the rendered core navigation item', $artifactNavStructureAssetCss);
$assert(! str_contains($artifactNavStructureCompatCss, '.wp-block-navigation-item { float:left }'), 'the compat layer does not restate the list-item rule the author projection already addresses', $artifactNavStructureCompatCss);
$assert(str_contains($artifactNavStructureMarkup, '"overlayMenu":"never"') && ! str_contains($artifactNavStructureAssetCss, 'blocks-engine-native-responsive-navigation{display:flex!important}'), 'list navigation without an authored responsive control preserves its mobile visibility contract', $artifactNavStructureAssetCss);
$assert(! str_contains($artifactNavStructureCompatCss, '.wp-block-navigation__container { visibility:hidden }'), 'artifact navigation projection leaves script-driven list container visibility to core navigation');
$assert(str_contains($artifactNavStructureCompatCss, '.menu-ready .desktop-nav.site-menu.wp-block-navigation .wp-block-navigation__container)') && str_contains($artifactNavStructureCompatCss, ' { visibility:visible;opacity:1 }'), 'artifact navigation projection materializes the source list stable visible state for core navigation', $artifactNavStructureCompatCss);

$artifactResponsiveRoot = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html'  => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body class="responsive"><main id="site-root">Content</main></body></html>',
            'styles.css' => ':root{--site-width:980px}body:not(.responsive) #site-root{width:100%;min-width:var(--site-width)}@media (min-width: 800px){body:not(.responsive) .desktop-root{min-width:980px}}@scope (body){@supports (display:grid){body:not(.responsive) .scoped-root{min-width:980px}}}body.responsive #site-root{width:100%}',
        ),
    )
)->toArray();
$artifactResponsiveRootCss = (string) ($artifactResponsiveRoot['source_reports']['compiled_site']['theme']['static_css'] ?? '');
$assert(!str_contains($artifactResponsiveRootCss, 'min-width:0!important') && !str_contains($artifactResponsiveRootCss, 'WordPress body does not retain'), 'route-owned body state makes responsive minimum-width compensation unnecessary', $artifactResponsiveRootCss);

$artifactMobileNavOverlay = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><nav class="desktop-nav"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><div class="mobile-nav"><nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></div></body></html>',
            'styles.css' => '.desktop-nav a{color:#fff}@media(max-width:700px){.desktop-nav{display:none}.mobile-nav{background:rgba(0,0,0,.9)}}',
        ),
    )
)->toArray();
$artifactMobileNavOverlayAssetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactMobileNavOverlay['assets'] ?? array()));
$assert(str_contains($artifactMobileNavOverlayAssetCss, '.wp-block-navigation.blocks-engine-list-navigation .wp-block-navigation__responsive-container.is-menu-open{background:rgba(0,0,0,.9)!important}'), 'deduplicated mobile navigation projects its authored background authoritatively over the core overlay default', $artifactMobileNavOverlayAssetCss);
$assert(str_contains((string) ($artifactMobileNavOverlay['serialized_blocks'] ?? ''), 'blocks-engine-native-responsive-navigation') && str_contains((string) ($artifactMobileNavOverlay['serialized_blocks'] ?? ''), '"overlayMenu":"mobile"'), 'equivalent authored desktop/mobile navigations retain one native responsive overlay');

$artifactToggleNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<header><button aria-controls="menu" aria-expanded="false"><span></span><span></span></button><nav id="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav></header>',
        ),
    )
)->toArray();
$artifactToggleNavigationMarkup = (string) ($artifactToggleNavigation['serialized_blocks'] ?? '');
$artifactToggleNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactToggleNavigation['assets'] ?? array()));
$assert(str_contains($artifactToggleNavigationMarkup, '"overlayMenu":"mobile"') && str_contains($artifactToggleNavigationMarkup, 'blocks-engine-native-responsive-navigation'), 'an authored hamburger control promotes its associated menu to native responsive navigation');
$assert(str_contains($artifactToggleNavigationCss, '.wp-block-navigation.blocks-engine-list-navigation.blocks-engine-native-responsive-navigation{display:flex!important}'), 'only authored responsive navigation receives the after-author visible-host bridge');

foreach (array('blur' => true, '' => false) as $headerClass => $expectsOverlayReset) {
    $overlayAncestorArtifact = $compiler->compile(array(
        'entry' => 'index.html',
        'files' => array('index.html' => '<style>@layer utilities{.blur{backdrop-filter:blur(8px)}.hidden{display:none}@media(min-width:768px){.md\\:flex{display:flex}.md\\:hidden{display:none}}}</style><header class="' . $headerClass . '"><a href="/">Brand</a><nav class="hidden md:flex"><a href="/a">A</a><a href="/b">B</a></nav><button class="md:hidden" aria-label="Open menu"></button></header><main><p>x</p></main>'),
    ))->toArray();
    $overlayAncestorMarkup = (string) ($overlayAncestorArtifact['serialized_blocks'] ?? '');
    $overlayAncestorCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $overlayAncestorArtifact['assets'] ?? array()));
    $hasOverlayReset = 1 === preg_match('/:root \\.([a-zA-Z0-9_-]+):has\\(\\.wp-block-navigation__responsive-container\\.is-menu-open\\)\\{backdrop-filter:none\\}/', $overlayAncestorCss, $overlayAncestorMatch);
    $headerHasMarker = $hasOverlayReset && 1 === preg_match('/<header\\b[^>]*class="[^"]*\\b' . preg_quote($overlayAncestorMatch[1], '/') . '\\b/', $overlayAncestorMarkup);
    // At the rule's start, no @layer block (or other grouping rule) may still be open.
    $rulePrefix = $hasOverlayReset ? substr($overlayAncestorCss, 0, (int) strpos($overlayAncestorCss, $overlayAncestorMatch[0])) : '';
    $unlayered = substr_count($rulePrefix, '{') === substr_count($rulePrefix, '}');
    $assert(str_contains($overlayAncestorMarkup, 'blocks-engine-native-responsive-navigation') && ($expectsOverlayReset ? $hasOverlayReset && $headerHasMarker && $unlayered : !str_contains($overlayAncestorCss, ':has(.wp-block-navigation__responsive-container.is-menu-open)')), 'native responsive overlays release only authored containing-block ancestors while open (' . ($headerClass ?: 'plain') . ')', $overlayAncestorCss);
}

$artifactSummaryToggleNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<header><nav class="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><nav><details><summary aria-label="Menu" style="box-sizing:border-box;width:40px;height:40px;padding:5px"><svg aria-hidden="true"></svg></summary></details></nav></header>',
        ),
    )
)->toArray();
$artifactSummaryToggleNavigationMarkup = (string) ($artifactSummaryToggleNavigation['serialized_blocks'] ?? '');
$artifactSummaryToggleNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactSummaryToggleNavigation['assets'] ?? array()));
$assert(str_contains($artifactSummaryToggleNavigationMarkup, '"overlayMenu":"mobile"') && str_contains($artifactSummaryToggleNavigationMarkup, 'blocks-engine-native-responsive-navigation'), 'a semantic details summary menu control promotes its associated menu to native responsive navigation');
$assert(! str_contains($artifactSummaryToggleNavigationMarkup, '<!-- wp:details') && ! str_contains($artifactSummaryToggleNavigationMarkup, '<summary'), 'native responsive navigation supersedes empty details summary menu chrome', $artifactSummaryToggleNavigationMarkup);
$assert(str_contains($artifactSummaryToggleNavigationMarkup, 'blocks-engine-native-navigation-toggle-') && str_contains($artifactSummaryToggleNavigationCss, '>.wp-block-navigation__responsive-container-open{') && str_contains($artifactSummaryToggleNavigationCss, 'width:40px!important') && str_contains($artifactSummaryToggleNavigationCss, 'padding:5px!important'), 'native responsive navigation projects source toggle geometry onto the core open control', $artifactSummaryToggleNavigationCss);

$artifactCheckboxLabelNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><input type="checkbox" id="menu-toggle"><div id="header-wrapper"><div class="actions"><div class="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></div><label class="hamburger" for="menu-toggle"></label></div></div></body></html>',
            'styles.css' => '#menu-toggle{position:absolute;opacity:0}.actions{text-align:right}.menu{display:inline-block}.menu a{color:#fff}@media(max-width:700px){.menu{display:none!important}}',
        ),
    )
)->toArray();
$artifactCheckboxLabelNavigationMarkup = (string) ($artifactCheckboxLabelNavigation['serialized_blocks'] ?? '');
$artifactCheckboxLabelNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactCheckboxLabelNavigation['assets'] ?? array()));
$assert(str_contains($artifactCheckboxLabelNavigationMarkup, '"overlayMenu":"mobile"') && str_contains($artifactCheckboxLabelNavigationMarkup, 'blocks-engine-native-responsive-navigation') && str_contains($artifactCheckboxLabelNavigationMarkup, 'blocks-engine-inline-navigation'), 'a checkbox-bound empty label associated with an inline menu promotes native responsive navigation while retaining inline layout');
$assert(! str_contains($artifactCheckboxLabelNavigationMarkup, 'menu-toggle') && str_contains($artifactCheckboxLabelNavigationCss, '.wp-block-navigation.blocks-engine-native-responsive-navigation.blocks-engine-inline-navigation{display:inline-flex!important}') && str_contains($artifactCheckboxLabelNavigationCss, '>.wp-block-navigation__responsive-container-open') && str_contains($artifactCheckboxLabelNavigationCss, '{color:#fff}'), 'native responsive navigation supersedes checkbox-label chrome and restores inline-level host alignment and toggle contrast after author CSS');

$artifactFormCheckboxLabel = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><form><input type="checkbox" id="terms"><label for="terms"></label></form>',
        ),
    )
)->toArray();
$assert(! str_contains((string) ($artifactFormCheckboxLabel['serialized_blocks'] ?? ''), 'blocks-engine-native-responsive-navigation'), 'an empty checkbox label inside a form does not promote unrelated navigation to a responsive overlay');

$artifactVisibleCheckboxLabel = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><input type="checkbox" id="setting"><label for="setting"></label>',
        ),
    )
)->toArray();
$artifactVisibleCheckboxLabelMarkup = (string) ($artifactVisibleCheckboxLabel['serialized_blocks'] ?? '');
$assert(str_contains($artifactVisibleCheckboxLabelMarkup, 'setting') && ! str_contains($artifactVisibleCheckboxLabelMarkup, 'blocks-engine-native-responsive-navigation'), 'a visible non-form checkbox and empty label remain content and do not promote unrelated navigation');

$artifactHiddenCheckboxLabel = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<style>#theme-toggle{position:absolute;opacity:0}</style><header><nav><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav><input type="checkbox" id="theme-toggle"><label for="theme-toggle"></label></header>',
        ),
    )
)->toArray();
$artifactHiddenCheckboxLabelMarkup = (string) ($artifactHiddenCheckboxLabel['serialized_blocks'] ?? '');
$assert(str_contains($artifactHiddenCheckboxLabelMarkup, 'theme-toggle') && ! str_contains($artifactHiddenCheckboxLabelMarkup, 'blocks-engine-native-responsive-navigation'), 'an accessible-hidden theme toggle beside header navigation remains content and does not promote unrelated navigation');

$artifactNonResponsiveInlineNavigation = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<style>.menu{display:inline-block}@media(max-width:700px){.menu{display:none}}</style><nav class="menu"><ul><li><a href="/">Home</a></li><li><a href="/about">About</a></li></ul></nav>',
        ),
    )
)->toArray();
$artifactNonResponsiveInlineNavigationMarkup = (string) ($artifactNonResponsiveInlineNavigation['serialized_blocks'] ?? '');
$artifactNonResponsiveInlineNavigationCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactNonResponsiveInlineNavigation['assets'] ?? array()));
$assert(! str_contains($artifactNonResponsiveInlineNavigationMarkup, 'blocks-engine-inline-navigation') && ! str_contains($artifactNonResponsiveInlineNavigationCss, 'display:inline-flex!important'), 'a non-responsive inline menu retains its authored mobile display cascade without a native visibility override');

$artifactHeaderRuntimeCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"></head><body><header><nav><ul><li id=selected><a href="/">Home</a></li></ul></nav><div class="site-utils"><span class="wsite-search"><form action="/apps/search" method="get"><input name="q" type="text"></form></span><button class="search-icon"><svg></svg></button></div></header></body></html>',
            'styles.css' => '@media (min-width:1px){.site-utils .search-icon{display:none;height:80px}}',
        ),
    )
)->toArray();
$artifactHeaderRuntimeStaticCss = (string) ($artifactHeaderRuntimeCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(!str_contains($artifactHeaderRuntimeStaticCss, '.blocks-engine-current-navigation-underline'), 'artifact CSS omits current-navigation underline support when no compiled subject carries it');
$assert(str_contains($artifactHeaderRuntimeStaticCss, '.wp-block-search__button.has-icon>.search-icon { display:block!important;height:1.25em!important }'), 'artifact CSS protects the core search SVG from colliding source search-icon hidden states');

$artifactNavContainerCss = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="styles.css"><script src="startup.js"></script></head><body><header class="site-header"><nav class="desktop-nav"><a href="#one">One</a></nav><div class="collapsed-nav"><ul><li><a href="#one">One</a></li></ul></div></header></body></html>',
            'styles.css' => '.collapsed-nav,.drawer-panel{display:none;position:absolute}.collapsed-nav.visible{display:block!important}.desktop-nav{display:block}body.fade-in-nav .site-header{opacity:1!important}.collapsed-nav>ul{padding:2rem}@media(max-width:600px){.desktop-nav{display:none!important}}',
            'startup.js' => '$("body").addClass("fade-in-nav");',
        ),
    )
)->toArray();
$artifactNavContainerStaticCss = (string) ($artifactNavContainerCss['source_reports']['compiled_site']['visual_repair']['compat_css'] ?? '');
$assert(!str_contains($artifactNavContainerStaticCss, ':where(.collapsed-nav.wp-block-navigation)'), 'artifact static CSS omits replay for a removed duplicate navigation container');
$assert(!str_contains($artifactNavContainerStaticCss, ':where(.collapsed-nav.visible.wp-block-navigation)'), 'artifact static CSS omits visible-state replay for a removed duplicate navigation container');
$assert(! str_contains($artifactNavContainerStaticCss, '.desktop-nav.wp-block-navigation'), 'artifact static CSS leaves desktop navigation display rules under their authored responsive cascade');
$assert(! str_contains($artifactNavContainerStaticCss, '.drawer-panel.wp-block-navigation'), 'artifact navigation container replay does not rewrite unrelated drawer selectors');
$assert(! str_contains($artifactNavContainerStaticCss, '.collapsed-nav.wp-block-navigation>ul'), 'artifact navigation container replay does not rewrite descendant targets as containers');
$assert(str_contains($artifactNavContainerStaticCss, 'body .site-header { opacity:1!important }'), 'artifact static CSS materializes a stable root class added by source startup code');
$artifactNavContainerRepair = $artifactNavContainerCss['source_reports']['compiled_site']['visual_repair'] ?? array();
$artifactNavContainerRepairCss = (string) ($artifactNavContainerRepair['css'] ?? '');
$assert(!str_contains($artifactNavContainerRepairCss, ':where(.collapsed-nav.wp-block-navigation)') && str_contains($artifactNavContainerRepairCss, 'body .site-header { opacity:1!important }'), 'artifact visual repair carries neutral navigation cascade and stable startup state projections');
$assert(!str_contains((string) ($artifactNavContainerRepair['compat_css'] ?? ''), ':where(.collapsed-nav.wp-block-navigation)') && str_contains((string) ($artifactNavContainerRepair['compat_css'] ?? ''), 'body .site-header { opacity:1!important }'), 'artifact visual repair exposes self-contained WordPress compatibility CSS separately from legacy repair aggregation');
$artifactNavContainerCompatAssets = array_values(array_filter($artifactNavContainerCss['source_reports']['compiled_site']['assets'] ?? array(), static fn (array $asset): bool => 'wordpress-compat' === ($asset['source'] ?? '')));
$assert(1 === count($artifactNavContainerCompatAssets) && !str_contains((string) ($artifactNavContainerCompatAssets[0]['content'] ?? ''), ':where(.collapsed-nav.wp-block-navigation)') && str_contains((string) ($artifactNavContainerCompatAssets[0]['content'] ?? ''), 'body .site-header { opacity:1!important }'), 'artifact compiler emits self-contained WordPress compatibility CSS as an enqueued stylesheet asset');

$artifactGeometry = $compiler->compile(
    array(
        'schema'         => ArtifactCompiler::INPUT_SCHEMA,
        'generated_html' => '<main><section class="feature" style="width:75%;max-width:72rem;aspect-ratio:16 / 9"><p>Geometry</p></section></main>',
    )
)->toArray();
$artifactGeometryAssets = is_array($artifactGeometry['assets'] ?? null) ? $artifactGeometry['assets'] : array();
$artifactGeometryCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactGeometryAssets));
$artifactGeometryMarkup = (string) ($artifactGeometry['serialized_blocks'] ?? '');
$assert(str_contains($artifactGeometryMarkup, 'be-inline-geometry-'), 'artifact compiler serializes geometry carrier classes into primary block output', $artifactGeometryMarkup);
$assert(str_contains($artifactGeometryCss, 'width:75%') && str_contains($artifactGeometryCss, 'max-width:72rem') && str_contains($artifactGeometryCss, 'aspect-ratio:16 / 9'), 'artifact compiler exposes carrier CSS in primary assets', $artifactGeometryCss);
$artifactPlanCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $artifactGeometry['source_reports']['wordpress_site_plan']['assets'] ?? array()));
$assert(str_contains($artifactPlanCss, 'width:75%') && str_contains($artifactPlanCss, 'max-width:72rem'), 'canonical plan carries the primary geometry asset');

$artifactGeometryCascade = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<!doctype html><html><head><link rel="stylesheet" href="site.css"></head><body><main><p id="target" style="width:30rem">Cascade</p></main></body></html>',
            'site.css' => '#target{width:12rem}.authored-important{width:8rem!important}',
        ),
    )
)->toArray();
$geometryAssetIndex = null;
$authorAssetIndex = null;
foreach (($artifactGeometryCascade['assets'] ?? array()) as $index => $asset) {
    if (str_contains((string) ($asset['content'] ?? ''), '.be-inline-geometry-')) {
        $geometryAssetIndex = $index;
    }
    if ('site.css' === ($asset['path'] ?? '')) {
        $authorAssetIndex = $index;
    }
}
$assert(is_int($geometryAssetIndex) && is_int($authorAssetIndex) && $geometryAssetIndex < $authorAssetIndex, 'artifact compiler orders geometry carriers before authored CSS to preserve !important cascade');

$artifactInlineSvg = $compiler->compile(
    array(
        'schema'         => ArtifactCompiler::INPUT_SCHEMA,
        'generated_html' => '<svg role="img" aria-label="Inline logo" viewBox="0 0 12 12"><title>Inline logo</title><path d="M0 0h12v12H0z"></path></svg>',
    )
)->toArray();
$artifactInlineSvgAssets = $artifactInlineSvg['source_reports']['wordpress_site_plan']['assets'] ?? array();
$artifactInlineSvgImageAssets = array_values(array_filter($artifactInlineSvgAssets, static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? '')));
$assert('core/image' === ($artifactInlineSvg['blocks'][0]['blockName'] ?? ''), 'artifact safe passive inline SVG is represented as native core/image');
$assert(1 === count($artifactInlineSvgImageAssets), 'artifact safe inline SVG is externalized to one generated .svg image asset');
$assert(str_contains((string) ($artifactInlineSvgImageAssets[0]['content'] ?? ''), 'aria-label="Inline logo"'), 'artifact inline SVG asset preserves sanitized SVG content');
$assert('importer_owned' === ($artifactInlineSvgImageAssets[0]['source_role'] ?? '') && true === ($artifactInlineSvgImageAssets[0]['pipeline_sanitized'] ?? null), 'artifact materialization plan preserves generated SVG ownership and sanitization provenance');
$assert(str_contains((string) ($artifactInlineSvg['serialized_blocks'] ?? ''), 'assets/materialized-svg/'), 'artifact safe inline SVG serializes a materialized image URL');

$artifactNonEntryInlineSvg = $compiler->compile(
    array(
        'entry' => 'index.html',
        'files' => array(
            'index.html' => '<main><h1>Home</h1></main>',
            'about.html' => '<main><svg role="img" aria-label="About icon" viewBox="0 0 8 8"><title>About icon</title><circle cx="4" cy="4" r="3"></circle></svg></main>',
        ),
    )
)->toArray();
$artifactNonEntryInlineSvgPage = $artifactNonEntryInlineSvg['source_reports']['wordpress_site_plan']['pages'][1] ?? array();
$artifactNonEntryInlineSvgAssets = $artifactNonEntryInlineSvg['source_reports']['wordpress_site_plan']['assets'] ?? array();
$artifactNonEntryInlineSvgImageAssets = array_values(array_filter($artifactNonEntryInlineSvgAssets, static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? '')));
$assert(str_contains((string) ($artifactNonEntryInlineSvgPage['canonical_block_markup'] ?? ''), '<!-- wp:image'), 'non-entry artifact simple icon SVG is represented as native core/image, not a dynamic core/icon');
$assert(str_contains((string) ($artifactNonEntryInlineSvgImageAssets[0]['content'] ?? ''), 'aria-label="About icon"') && str_contains((string) ($artifactNonEntryInlineSvgImageAssets[0]['content'] ?? ''), 'viewBox="0 0 8 8"'), 'non-entry artifact faithful SVG preserves its accessible label and correct-case viewBox in the generated asset');
$assert(1 === count(array_filter($artifactNonEntryInlineSvgAssets, static fn (array $asset): bool => 'svg' === ($asset['kind'] ?? ''))), 'non-entry artifact simple icon SVG materializes one generated image asset');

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

$assert(1 === count($simple['source_reports']['wordpress_site_plan']['pages'] ?? array()), 'canonical plan counts pages');
$assert('home' === ($simple['source_reports']['wordpress_site_plan']['pages'][0]['slug'] ?? ''), 'canonical plan exposes the front page slug as home, not the filename index');
$assert(str_contains((string) ($simple['source_reports']['wordpress_site_plan']['pages'][0]['canonical_block_markup'] ?? ''), '<!-- wp:'), 'canonical plan exposes converted block markup');

$formatResult = ( new FormatBridge() )->convertResult('# Format report', 'markdown', 'blocks')->toArray();
TransformerResult::assertCanonicalEnvelope($formatResult);
$assert('blocks-engine/php-transformer/conversion-report/v1' === ($formatResult['source_reports']['conversion_report']['schema'] ?? ''), 'format bridge exposes canonical conversion report');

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

$legacyFrontPageSite = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html'    => '<main><h1>Home</h1></main>',
            'about-us.html' => '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd"><HTML><HEAD><META HTTP-EQUIV="Content-Type" CONTENT="text/html; charset=windows-1252"><TITLE>About Us</TITLE></HEAD><BODY BGCOLOR="#FFFFFF" TEXT="#003366"><CENTER><TABLE BORDER="0" WIDTH="600"><TR><TD><CENTER><FONT FACE="Times New Roman" SIZE="6"><B>About Hank\'s Tool Rental</B></FONT></CENTER><FONT FACE="Arial" SIZE="2">Family owned since 1987.<BR>We answer the phone.</FONT></TD></TR></TABLE></CENTER></BODY></HTML>',
        ),
    )
)->toArray();
$legacyPlanPage = null;
foreach ( $legacyFrontPageSite['source_reports']['wordpress_site_plan']['pages'] ?? array() as $planPage ) {
    if ( 'about-us.html' === ($planPage['source_path'] ?? '') ) {
        $legacyPlanPage = $planPage;
    }
}
$legacyBlockMarkup = (string) ($legacyPlanPage['canonical_block_markup'] ?? '');
$assert('' !== trim($legacyBlockMarkup), 'legacy HTML 4 FrontPage-era documents produce non-empty materialization block markup');
$assert(str_contains($legacyBlockMarkup, 'About Hank&#039;s Tool Rental'), 'legacy HTML 4 FrontPage-era table/font/center content is preserved');
$assert(str_contains($legacyBlockMarkup, '"contentSize":"600px","justifyContent":"center"') && str_contains($legacyBlockMarkup, '"padding":{"top":"3px","right":"3px","bottom":"3px","left":"3px"}') && ! str_contains($legacyBlockMarkup, '<!-- wp:table') && ! str_contains($legacyBlockMarkup, '<!-- wp:html'), 'legacy HTML 4 centered layout tables lower to a centered constrained group sized to the table box, with cell spacing and padding inset on the inner box');

$legacyInline = ( new HtmlTransformer() )->transform('<CENTER><FONT FACE="Arial" SIZE="2">Visible legacy inline copy</FONT></CENTER>')->toArray();
$assert(str_contains((string) ($legacyInline['serialized_blocks'] ?? ''), 'Visible legacy inline copy'), 'center/font-only legacy fragments preserve visible text');
$assert(str_contains((string) ($legacyInline['serialized_blocks'] ?? ''), '<!-- wp:paragraph'), 'center/font-only legacy fragments convert to semantic paragraph blocks');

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

$cssReferences = $compiler->compile(
    array(
        'entrypoint' => 'index.html',
        'files'      => array(
            'index.html' => '<main><link rel="stylesheet" href="theme/site.css"><h1>Fonts</h1></main>',
            'theme/site.css' => '@import "fonts/fonts.css"; body{background:url("../assets/paper.png")}',
            'theme/fonts/fonts.css' => '@font-face{font-family:"Fixture Sans";src:url("FixtureSans.woff2") format("woff2");font-weight:400}',
            'theme/fonts/FixtureSans.woff2' => array(
                'content_base64' => base64_encode('fixture-font'),
                'mime_type'      => 'font/woff2',
            ),
            'assets/paper.png' => array(
                'content_base64' => base64_encode("\x89PNG\r\n\x1a\n"),
                'mime_type'      => 'image/png',
            ),
        ),
    )
)->toArray();
$cssAssetReferences = $cssReferences['source_reports']['artifact']['asset_references'] ?? array();
$assert(4 === count($cssAssetReferences), 'CSS asset analysis reports linked stylesheet, @import, url(), and @font-face url references');
$assert('css-import' === ($cssAssetReferences[1]['context'] ?? ''), 'CSS @import references expose a neutral context');
$assert('theme/fonts/fonts.css' === ($cssAssetReferences[1]['asset_path'] ?? ''), 'CSS @import references resolve relative to the source stylesheet');
$assert('css:@import(1)' === ($cssAssetReferences[1]['selector'] ?? ''), 'CSS @import references expose a stable selector');
$assert('css-url' === ($cssAssetReferences[2]['context'] ?? ''), 'CSS url() references expose a neutral context');
$assert('assets/paper.png' === ($cssAssetReferences[2]['asset_path'] ?? ''), 'CSS url() references continue resolving asset paths');
$assert('css-font-face' === ($cssAssetReferences[3]['context'] ?? ''), 'CSS @font-face url references expose a neutral context');
$assert('theme/fonts/FixtureSans.woff2' === ($cssAssetReferences[3]['asset_path'] ?? ''), 'CSS @font-face url references resolve local font assets');
$fontCompiledAsset = null;
$fontPlanAsset = null;
foreach ( $cssReferences['source_reports']['compiled_site']['assets'] ?? array() as $asset ) {
    if ( 'theme/fonts/FixtureSans.woff2' === ($asset['path'] ?? '') ) {
        $fontCompiledAsset = $asset;
    }
}
foreach ( $cssReferences['source_reports']['wordpress_site_plan']['assets'] ?? array() as $asset ) {
    if ( 'theme/fonts/FixtureSans.woff2' === ($asset['source_path'] ?? '') ) {
        $fontPlanAsset = $asset;
    }
}
$assert('font/woff2' === ($fontCompiledAsset['media_type'] ?? ''), 'compiled site assets preserve local font media type');
$assert('css-font-face' === ($fontCompiledAsset['references'][0]['context'] ?? ''), 'compiled site assets expose structured reference metadata');
$assert('css-font-face' === ($fontPlanAsset['references'][0]['context'] ?? ''), 'materialization plan assets preserve structured reference metadata');

$imageReferenceSite = $compiler->compile(
    array(
        'entrypoint' => 'pages/index.html',
        'files'      => array(
            'pages/index.html' => '<main><picture><source srcset="../assets/hero-small.png 480w, ../assets/hero-large.png 960w"><img src="../assets/logo.png" alt="Logo"></picture><section style="background-image:url(../assets/panel.png)"></section><svg><image href="../assets/vector.png"></image></svg></main>',
            'assets/hero-small.png' => array('content_base64' => base64_encode('small'), 'mime_type' => 'image/png'),
            'assets/hero-large.png' => array('content_base64' => base64_encode('large'), 'mime_type' => 'image/png'),
            'assets/logo.png' => array('content_base64' => base64_encode('logo'), 'mime_type' => 'image/png'),
            'assets/panel.png' => array('content_base64' => base64_encode('panel'), 'mime_type' => 'image/png'),
            'assets/vector.png' => array('content_base64' => base64_encode('vector'), 'mime_type' => 'image/png'),
        ),
    )
)->toArray();
$imageReferencePlanAssets = array();
foreach ( $imageReferenceSite['source_reports']['wordpress_site_plan']['assets'] ?? array() as $asset ) {
    $imageReferencePlanAssets[$asset['source_path'] ?? ''] = $asset;
}
$assert('source' === ($imageReferencePlanAssets['assets/hero-small.png']['references'][0]['element'] ?? ''), 'materialization plan image rows preserve picture source references');
$assert('inline-style' === ($imageReferencePlanAssets['assets/panel.png']['references'][0]['context'] ?? ''), 'materialization plan image rows preserve inline background references');
$assert('image' === ($imageReferencePlanAssets['assets/vector.png']['references'][0]['element'] ?? ''), 'materialization plan image rows preserve SVG image href references');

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

$fontMaterializationPlan = ( new FontMaterializationPlanBuilder() )->googleFonts(array(
    array('family' => 'Open Sans', 'weights' => array(400, 700)),
    array('family' => 'Poppins', 'weights' => array(500)),
    array('family' => 'Arial', 'weights' => array(400)),
    array('family' => 'inherit', 'weights' => array(400)),
    array('family' => 'INITIAL', 'weights' => array(400)),
    array('family' => 'unset', 'weights' => array(400)),
    array('family' => 'revert', 'weights' => array(400)),
    array('family' => 'revert-layer', 'weights' => array(400)),
));
$assert('blocks-engine/php-transformer/font-materialization-plan/v1' === ($fontMaterializationPlan['schema'] ?? null), 'font materialization exposes schema');
$assert('@import url("https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&family=Poppins:wght@500&display=swap");' === ($fontMaterializationPlan['css'] ?? null), 'font materialization builds deterministic google fonts css');
$assert(array('Open Sans', 'Poppins') === array_column($fontMaterializationPlan['fonts'] ?? array(), 'family'), 'font materialization excludes web-safe and CSS-wide family keywords');
$assert('assets/css/fonts.css' === ($fontMaterializationPlan['stylesheets'][0]['path'] ?? null), 'font materialization emits stylesheet asset plan');
$largeFontRoles = ( new FontMaterializationPlanBuilder() )->fontRolesFromCss(str_repeat('.utility{color:red}', 65536) . 'body{font-family:"Open Sans",sans-serif}h1{font-family:Poppins,sans-serif}');
$assert(array('heading' => 'Poppins', 'body' => 'Open Sans') === $largeFontRoles, 'font role discovery scans large stylesheets without materializing every rule');

$fontAwarePlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array(
    'theme' => array(
        'font_usage' => array(
            array('family' => 'Open Sans', 'weights' => array(400, 700)),
            array('family' => 'Poppins', 'weights' => array(500)),
        ),
    ),
));
$assert(array(array('family' => 'Open Sans', 'weights' => array(400, 700)), array('family' => 'Poppins', 'weights' => array(500))) === ($fontAwarePlan['theme']['font_usage'] ?? null), 'materialization plan preserves theme font usage');
$assert('blocks-engine/php-transformer/font-materialization-plan/v1' === ($fontAwarePlan['theme']['font_materialization']['schema'] ?? null), 'materialization plan builds font materialization plan');
$assert('@import url("https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&family=Poppins:wght@500&display=swap");' === ($fontAwarePlan['theme']['font_materialization']['css'] ?? null), 'materialization plan builds google font css from usage');

// Web-font detection from linked Google Fonts stylesheets + font-family declarations.
$webFontHtml = '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Oswald:wght@400;500;600;700&amp;family=Inter:wght@400;500;600&amp;display=swap"></head>';
$webFontCss = 'h1,h2,h3 { font-family: "Oswald", "Inter", system-ui, sans-serif; } body { font-family: "Inter", system-ui, sans-serif; }';
$webFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources($webFontHtml, $webFontCss);
$webFontFamilies = array_map(static fn (array $font): string => (string) $font['family'], $webFontPlan['fonts'] ?? array());
$assert(array('Inter', 'Oswald') === $webFontFamilies, 'web-font detection captures both linked css2 families');
$assert(array(400, 500, 600, 700) === ($webFontPlan['fonts'][1]['weights'] ?? null), 'web-font detection parses :wght@ axis weights');
$assert('Oswald' === ($webFontPlan['roles']['heading'] ?? null), 'web-font detection maps heading typeface from font-family declaration');
$assert('Inter' === ($webFontPlan['roles']['body'] ?? null), 'web-font detection maps body typeface from font-family declaration');
$assert('@import url("https://fonts.googleapis.com/css2?family=Oswald:wght@400;500;600;700&family=Inter:wght@400;500;600&display=swap");' === ($webFontPlan['css'] ?? null), 'web-font detection preserves the linked provider request');
$importantWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins&family=Quicksand&family=Muli">', 'body{font-family:"Poppins",sans-serif}h2{font-family:"Quicksand" !important}.menu{font-family:"Muli" !IMPORTANT}');
$assert(array('Muli', 'Poppins', 'Quicksand') === array_column($importantWebFontPlan['fonts'] ?? array(), 'family'), 'web-font detection strips CSS important priority from family names');
$assert(array('heading' => 'Quicksand', 'body' => 'Poppins') === ($importantWebFontPlan['roles'] ?? null), 'web-font role discovery strips CSS important priority from family names');

$mixedFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap">',
    'body{font-family:system-ui,sans-serif}h1{font-family:Inter,sans-serif}.custom{font-family:"Acme Custom",serif}.invalid{font-family:var(--missing),inherit}'
);
$assert(array(array('family' => 'Inter', 'weights' => array(400, 700))) === ($mixedFontPlan['fonts'] ?? null), 'Google font materialization remains provider-backed across mixed Google, system, custom, and invalid CSS families');
$assert('@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");' === ($mixedFontPlan['css'] ?? null), 'mixed CSS family usage cannot add unbacked families to the Google Fonts request');
$assert(array('heading' => 'Inter') === ($mixedFontPlan['roles'] ?? null), 'mixed CSS family roles retain the provider-backed Google family and omit system, custom, and invalid families');

$importedWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '',
    '@import url(\'https://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400;1,600&family=Noto+Sans+JP:wght@400;500;700&display=swap\'); body{font-family:"Noto Sans JP",sans-serif}h1{font-family:"EB Garamond",serif}'
);
$assert(array('EB Garamond', 'Noto Sans JP') === array_column($importedWebFontPlan['fonts'] ?? array(), 'family'), 'web-font detection captures families declared only by a CSS import');
$assert(array(400, 500, 600, 700) === ($importedWebFontPlan['fonts'][0]['weights'] ?? null), 'CSS-imported web-font detection preserves italic axis tuple weights');
$assert(array(400, 500, 700) === ($importedWebFontPlan['fonts'][1]['weights'] ?? null), 'CSS-imported web-font detection preserves repeated family weights');
$assert(str_contains((string) ($importedWebFontPlan['css'] ?? ''), 'family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400;1,600'), 'CSS-imported web-font materialization retains declared italic face tuples');

$webFontProofPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '',
    '@import url("https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,100..900;1,100..900&display=swap");@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");',
    array(array('path' => 'styles/fonts.css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,100..900;1,100..900&display=swap");@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");', 'source_hash' => str_repeat('a', 64)))
);
$assert(2 === count($webFontProofPlan['imports'] ?? array()), 'web-font imports retain one deterministic provenance record per source import');
$assert('styles/fonts.css' === ($webFontProofPlan['imports'][0]['provenance']['source_path'] ?? null), 'web-font import proof retains the source stylesheet path');
$assert(str_repeat('a', 64) === ($webFontProofPlan['imports'][0]['provenance']['source_hash'] ?? null), 'web-font import proof retains the source stylesheet hash');
$assert(4 === count($webFontProofPlan['face_records'] ?? array()), 'web-font imports resolve static and variable declared faces without Cartesian style expansion');
$assert(2 === count(array_filter($webFontProofPlan['face_records'] ?? array(), static fn (array $face): bool => array('kind' => 'range', 'min' => 100, 'max' => 900) === ($face['weight'] ?? null))), 'variable web-font faces retain typed weight ranges');
$assert(4 === count($webFontProofPlan['receipts'] ?? array()) && 4 === count($webFontProofPlan['browser_readiness']['receipt_refs'] ?? array()), 'web-font proof retains durable face receipt references for browser readiness');
$assert(hash('sha256', (string) ($webFontProofPlan['stylesheets'][0]['content'] ?? '')) === ($webFontProofPlan['stylesheets'][0]['expected_content_hash'] ?? null), 'web-font stylesheet carries an expected content hash');
$assert('blocks-engine/webfont-materialization/v1' === ($webFontProofPlan['webfont_contract']['schema'] ?? null), 'web-font materialization emits the shared versioned consumer contract');
$firstWebFontSource = $webFontProofPlan['webfont_contract']['imports'][0]['source'] ?? array();
$assert('css' === ($firstWebFontSource['format'] ?? null) && array_key_exists('expected_digest', $firstWebFontSource) && null === $firstWebFontSource['expected_digest'] && array_key_exists('observed_digest', $firstWebFontSource) && null === $firstWebFontSource['observed_digest'], 'web-font import contract declares downloadable CSS sources with consumer-owned observed digests');
$assert(4 === count($webFontProofPlan['webfont_contract']['faces'] ?? array()) && 4 === count($webFontProofPlan['webfont_contract']['browser_readiness']['required_receipt_ids'] ?? array()), 'web-font contract binds typed faces and browser readiness to durable receipt IDs');
$contractImportsById = array_column($webFontProofPlan['webfont_contract']['imports'] ?? array(), null, 'id');
$assert(($webFontProofPlan['webfont_contract']['faces'][0]['import_id'] ?? null) === ($webFontProofPlan['face_records'][0]['import_ref'] ?? null) && ($webFontProofPlan['webfont_contract']['faces'][0]['sources'][0]['url'] ?? null) === ($contractImportsById[$webFontProofPlan['webfont_contract']['faces'][0]['import_id'] ?? '']['source']['url'] ?? null), 'legacy face records are an explicit contract projection with downloadable face sources');
$assert(($webFontProofPlan['webfont_contract']['receipts'][0]['id'] ?? null) === ($webFontProofPlan['receipts'][0]['id'] ?? null) && ($webFontProofPlan['webfont_contract']['browser_readiness']['required_receipt_ids'] ?? null) === ($webFontProofPlan['browser_readiness']['receipt_refs'] ?? null), 'legacy receipts and readiness are equivalent compatibility projections of the shared contract');
$svgConsumerPlan = (new FontMaterializationPlanBuilder())->withSvgConsumers($webFontProofPlan, array(array('source' => 'inline-svg', 'path' => 'assets/materialized-svg/fixture-37.svg', 'target_path' => 'assets/website/materialized-svg/fixture-37.svg', 'mime_type' => 'image/svg+xml', 'content' => '<svg><text font-family="Inter, sans-serif">Fixture 37</text></svg>'), array('source' => 'inline-svg', 'path' => 'assets/materialized-svg/icon.svg', 'target_path' => 'assets/website/materialized-svg/icon.svg', 'mime_type' => 'image/svg+xml', 'content' => '<svg><path d="M0 0"/></svg>')));
$svgConsumers = $svgConsumerPlan['webfont_contract']['svg_consumers'] ?? array();
$receiptFaces = array_column($svgConsumerPlan['webfont_contract']['receipts'] ?? array(), 'face_id', 'id');
$assert(1 === count($svgConsumers) && 'assets/materialized-svg/fixture-37.svg' === ($svgConsumers[0]['source_path'] ?? null) && 'assets/website/materialized-svg/fixture-37.svg' === ($svgConsumers[0]['write_path'] ?? null) && true === ($svgConsumers[0]['required'] ?? null) && array() !== ($svgConsumers[0]['face_ids'] ?? array()) && ($svgConsumers[0]['face_ids'] ?? array()) === array_values(array_unique($svgConsumers[0]['face_ids'] ?? array())), 'fixture 37 Inter SVG emits one canonical typed webfont consumer while non-text SVGs emit none');
$assert(($svgConsumers[0]['face_ids'] ?? array()) === array_values(array_map(static fn(string $receiptId): string => (string) ($receiptFaces[$receiptId] ?? ''), $svgConsumers[0]['receipt_ids'] ?? array())), 'fixture 37 multi-face SVG consumer preserves every face-to-receipt pair index-for-index.');
$projectedSvgConsumerPlan = (new FontMaterializationPlanBuilder())->withSvgConsumers($webFontProofPlan, array(array('source' => 'inline-svg', 'path' => 'assets/materialized-svg/fixture-37.svg', 'target_path' => 'wp-content/themes/example/assets/fixture-37.svg', 'mime_type' => 'image/svg+xml', 'content' => '<svg><text font-family="Inter, sans-serif">Fixture 37</text></svg>')));
$projectedSvgConsumer = $projectedSvgConsumerPlan['webfont_contract']['svg_consumers'][0] ?? array();
$assert(($svgConsumers[0]['source_path'] ?? null) === ($projectedSvgConsumer['source_path'] ?? null) && ($svgConsumers[0]['pre_transform_payload_hash'] ?? null) === ($projectedSvgConsumer['pre_transform_payload_hash'] ?? null) && ($svgConsumers[0]['write_path'] ?? null) !== ($projectedSvgConsumer['write_path'] ?? null), 'SVG consumer write intent may be projected downstream without changing source identity or payload hash.');
$assertRejectsSvgConsumer = static function (array $contract, string $message) use ($assert): void { try { FontMaterializationPlanBuilder::assertWebFontContract($contract, array(array('path' => 'assets/materialized-svg/fixture-37.svg', 'target_path' => 'assets/website/materialized-svg/fixture-37.svg', 'content' => '<svg><text font-family="Inter, sans-serif">Fixture 37</text></svg>'))); } catch (\InvalidArgumentException) { return; } $assert(false, $message); };
$invalidSvgConsumer = $svgConsumerPlan['webfont_contract']; $invalidSvgConsumer['svg_consumers'][0]['face_ids'][] = 'unknown-face'; $assertRejectsSvgConsumer($invalidSvgConsumer, 'webfont contract rejects unknown SVG consumer faces');
$staleSvgConsumer = $svgConsumerPlan['webfont_contract']; $staleSvgConsumer['svg_consumers'][0]['pre_transform_payload_hash'] = str_repeat('0', 64); $assertRejectsSvgConsumer($staleSvgConsumer, 'webfont contract rejects stale SVG consumer payload hashes');
$duplicateSvgConsumer = $svgConsumerPlan['webfont_contract']; $duplicateSvgConsumer['svg_consumers'][] = $duplicateSvgConsumer['svg_consumers'][0]; $assertRejectsSvgConsumer($duplicateSvgConsumer, 'webfont contract rejects duplicate or noncanonical SVG consumer arrays');
$noncanonicalSvgConsumer = $svgConsumerPlan['webfont_contract']; $noncanonicalSvgConsumer['svg_consumers'][0]['face_ids'] = array_reverse($noncanonicalSvgConsumer['svg_consumers'][0]['face_ids']); $assertRejectsSvgConsumer($noncanonicalSvgConsumer, 'webfont contract rejects noncanonical SVG consumer reference arrays');
$deduplicatedWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', '', array(
    array('path' => 'styles/a.css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");', 'source_hash' => str_repeat('b', 64)),
    array('path' => 'styles/b.css', 'content' => '@import url("https://fonts.googleapis.com/css2?family=Inter:wght@400;700&display=swap");', 'source_hash' => str_repeat('b', 64)),
));
$assert(1 === count($deduplicatedWebFontPlan['webfont_contract']['imports'] ?? array()) && 2 === count($deduplicatedWebFontPlan['webfont_contract']['faces'] ?? array()), 'repeated stylesheet references with the same source hash and href produce one deduplicated Inter import and face set');
$unsupportedWebFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', '@import url("https://fonts.example.test/brand.css");');
$assert('webfont_import_unsupported_provider' === ($unsupportedWebFontPlan['diagnostics'][0]['code'] ?? null), 'unsupported web-font imports retain a reason-coded diagnostic');
$assert('unsupported' === ($unsupportedWebFontPlan['webfont_contract']['imports'][0]['state'] ?? null) && 'webfont_import_unsupported_provider' === ($unsupportedWebFontPlan['webfont_contract']['imports'][0]['diagnostics'][0]['code'] ?? null) && array() === ($unsupportedWebFontPlan['webfont_contract']['faces'] ?? null), 'zero-face web-font contracts retain required import diagnostics');

$directFaceCss = '@font-face{font-family:"Festival Display";font-style:italic;font-weight:700;src:url("https://cdn.example.test/fonts/festival-display.woff2") format("woff2")}h1{font-family:"Festival Display",serif}body{font-family:"Unproven Sans",sans-serif}';
$directFacePlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', $directFaceCss, array(array('path' => 'styles/typography.css', 'content' => $directFaceCss, 'source_hash' => str_repeat('d', 64))));
$assert(array(array('family' => 'Festival Display', 'weights' => array(700))) === ($directFacePlan['fonts'] ?? null) && 'Festival Display' === ($directFacePlan['roles']['heading'] ?? null) && ! isset($directFacePlan['roles']['body']), 'source-proven direct font faces materialize their family and matching role without CSS-only families');
$assert('@font-face{font-family:"Festival Display";font-style:italic;font-weight:700;src:url("https://cdn.example.test/fonts/festival-display.woff2");}' === ($directFacePlan['css'] ?? null), 'direct font materialization emits only the typed font-face declaration');
$directContract = $directFacePlan['webfont_contract'] ?? array();
$assert('direct' === ($directContract['imports'][0]['provider'] ?? null) && 'font' === ($directContract['imports'][0]['source']['format'] ?? null) && 'https://cdn.example.test/fonts/festival-display.woff2' === ($directContract['faces'][0]['sources'][0]['url'] ?? null) && 'styles/typography.css' === ($directContract['imports'][0]['provenance']['source_path'] ?? null) && 'css:@font-face(1)' === ($directContract['imports'][0]['provenance']['selector'] ?? null), 'direct font faces retain typed source URL and source provenance in the materialization contract');
$directMaterializationPlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array('theme' => array('static_css' => $directFaceCss, 'font_css_sources' => array(array('path' => 'styles/typography.css', 'content' => $directFaceCss, 'source_hash' => str_repeat('d', 64))))));
$assert('@font-face{font-family:"Festival Display";font-style:italic;font-weight:700;src:url("https://cdn.example.test/fonts/festival-display.woff2");}' . "\n" === ($directMaterializationPlan['theme']['font_materialization']['stylesheets'][0]['content'] ?? null), 'materialization plan carries the direct font declaration as its standalone stylesheet asset');
$eligibleDirectFaceCss = '@font-face{font-family:Eligible Woff;src:url("https://cdn.example.test/fonts/eligible.woff?download=1")}@font-face{font-family:Eligible Woff2;src:url("https://cdn.example.test:443/fonts/eligible.WOFF2#face")}';
$eligibleDirectFacePlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', $eligibleDirectFaceCss);
$eligibleDirectFaceUrls = array_column(array_map(static fn (array $import): array => $import['source'] ?? array(), $eligibleDirectFacePlan['webfont_contract']['imports'] ?? array()), 'url');
$expectedEligibleDirectFaceUrls = array('https://cdn.example.test/fonts/eligible.woff?download=1', 'https://cdn.example.test:443/fonts/eligible.WOFF2#face');
sort($eligibleDirectFaceUrls, SORT_STRING); sort($expectedEligibleDirectFaceUrls, SORT_STRING);
$assert($expectedEligibleDirectFaceUrls === $eligibleDirectFaceUrls && 2 === count($eligibleDirectFacePlan['webfont_contract']['faces'] ?? array()), 'HTTPS WOFF and WOFF2 direct faces with implicit or explicit port 443 retain the typed materialization contract');
foreach (array(
    'http://cdn.example.test/fonts/insecure.woff2',
    'https://user:password@cdn.example.test/fonts/credentials.woff2',
    'https://cdn.example.test:8443/fonts/nonstandard-port.woff2',
    'https://cdn.example.test/fonts/not-a-font.ttf',
    'https://',
) as $ineligibleDirectFaceUrl) {
    $ineligibleDirectFaceCss = '@font-face{font-family:Ineligible;src:url("' . $ineligibleDirectFaceUrl . '")}';
    $ineligibleDirectFacePlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources('', $ineligibleDirectFaceCss);
    $assert(array() === ($ineligibleDirectFacePlan['webfont_contract']['imports'] ?? null) && array() === ($ineligibleDirectFacePlan['webfont_contract']['faces'] ?? null), 'direct face eligibility rejects ' . $ineligibleDirectFaceUrl);
}

$rangeFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Crimson+Pro:ital,wght@0,300..900;1,300..900&amp;family=JetBrains+Mono:wght@400&amp;display=swap"></head>',
    'body { font-family: "Crimson Pro", Georgia, serif; } .mono { font-family: "JetBrains Mono", monospace; }'
);
$assert(array(300, 400, 500, 600, 700, 800, 900) === ($rangeFontPlan['fonts'][0]['weights'] ?? null), 'web-font detection expands css2 font-weight ranges');
$assert(str_contains((string) ($rangeFontPlan['css'] ?? ''), 'family=Crimson+Pro:ital,wght@0,300..900;1,300..900'), 'web-font detection preserves linked italic and ranged axes');
$assert(1 === count(array_filter($rangeFontPlan['face_records'] ?? array(), static fn (array $face): bool => 'italic' === ($face['style'] ?? null))), 'linked web-font contracts retain declared italic faces');

// Legacy css (v1) link syntax with `|`-separated families and comma weight lists.
$legacyFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Roboto:400,700|Lora">',
    ''
);
$assert(array('Lora', 'Roboto') === array_map(static fn (array $font): string => (string) $font['family'], $legacyFontPlan['fonts'] ?? array()), 'web-font detection handles legacy css family pipes');
$assert(array(400, 700) === ($legacyFontPlan['fonts'][1]['weights'] ?? null), 'web-font detection parses legacy comma weight lists');
$malformedLegacyFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Raleway:300|400">',
    ''
);
$assert(array(array('family' => 'Raleway', 'weights' => array(300))) === ($malformedLegacyFontPlan['fonts'] ?? null), 'web-font detection rejects numeric legacy pipe tokens as font families');

// Web-font sources flow through the full materialization plan theme contract.
$webFontMaterializationPlan = ( new MaterializationPlanBuilder() )->fromCompiledSite(array(
    'theme' => array(
        'font_link_html' => $webFontHtml,
        'static_css'     => $webFontCss,
    ),
));
$assert('Oswald' === ($webFontMaterializationPlan['theme']['font_materialization']['roles']['heading'] ?? null), 'materialization plan materializes heading font from web-font sources');

// CSS custom-property (var()) font-families resolve to their concrete typeface.
// Sources frequently apply fonts through `var(--font-body)` defined in :root.
// An unresolved `var(--font-body)` token must never reach the Google Fonts
// request: it is not a real family and corrupts the css2 endpoint (HTTP 400),
// which drops every linked font and renders the system fallback. The resolver
// must expand the variable to its real family and assign roles accordingly.
$varFontHtml = '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;700&amp;family=Lora:wght@400;500&amp;display=swap"></head>';
$varFontCss  = ":root{--font-disp:'Playfair Display',Georgia,serif;--font-body:'Lora',Georgia,serif;}body{font-family:var(--font-body);}h1,h2,h3{font-family:var(--font-disp);}";
$varFontPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources($varFontHtml, $varFontCss);
$varFontFamilies = array_map(static fn (array $font): string => (string) $font['family'], $varFontPlan['fonts'] ?? array());
$assert(array('Lora', 'Playfair Display') === $varFontFamilies, 'var() font-family resolves to concrete families and emits no var token family');
$assert('Lora' === ($varFontPlan['roles']['body'] ?? null), 'var() body font-family resolves to its defined typeface');
$assert('Playfair Display' === ($varFontPlan['roles']['heading'] ?? null), 'var() heading font-family resolves to its defined typeface');
$assert(! str_contains((string) ($varFontPlan['css'] ?? ''), 'var('), 'materialized google fonts css carries no unresolved var() token');
$assert(! str_contains((string) ($varFontPlan['css'] ?? ''), '%28'), 'materialized google fonts css carries no encoded parenthesis family');

// An unresolvable var() (no :root definition, no fallback) must be dropped, not
// emitted as a bogus family that would break the linked Google Fonts request.
$unresolvedVarPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Lora:wght@400&display=swap"></head>',
    'body{font-family:var(--font-undefined);}'
);
$assert(array('Lora') === array_map(static fn (array $font): string => (string) $font['family'], $unresolvedVarPlan['fonts'] ?? array()), 'unresolvable var() font-family is dropped from materialized fonts');
$assert(! str_contains((string) ($unresolvedVarPlan['css'] ?? ''), 'var('), 'unresolvable var() never reaches the materialized google fonts css');

// Typography/web-font parity diagnostic (semantic-parity finding family).
$semanticFindings = static function (array $result): array {
    return $result['source_reports']['semantic_parity']['findings'] ?? array();
};
$findingsByCode = static function (array $findings, string $code): array {
    return array_values(array_filter($findings, static fn (array $finding): bool => ($finding['code'] ?? '') === $code));
};

// Negative: a heading family declared in CSS registers as theme.json typography,
// so it is represented and must not surface typography_font_family_dropped.
$droppedHeadingFontResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>h1,h2{font-family:"Display Custom",sans-serif}</style></head><body><main><h1>Heading</h1><p>Copy</p></main></body></html>',
    array()
)->toArray();
$droppedHeadingFindings = $findingsByCode($semanticFindings($droppedHeadingFontResult), 'typography_font_family_dropped');
$assert(array() === $droppedHeadingFindings, 'CSS-declared heading family that registers as theme.json typography emits no typography_font_family_dropped finding');

// Positive: a web-font family linked from a non-materializing provider surfaces web_font_not_materialized.
$nonMaterializedLinkResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><link rel="stylesheet" href="https://use.typekit.net/css?family=Brand+Face:wght@400;700"></head><body><main><h1>Heading</h1></main></body></html>',
    array()
)->toArray();
$nonMaterializedFindings = $findingsByCode($semanticFindings($nonMaterializedLinkResult), 'web_font_not_materialized');
$assert(array() !== $nonMaterializedFindings, 'non-materializing linked web-font emits web_font_not_materialized finding');
$assert('Brand Face' === ($nonMaterializedFindings[0]['font_family'] ?? null), 'web_font_not_materialized finding records the linked family generically');
$assert(str_contains((string) ($nonMaterializedFindings[0]['source_snippet'] ?? ''), '<link'), 'web_font_not_materialized finding carries the source link snippet');

// Negative: a font that materializes (Google Fonts link + matching css) must NOT produce any typography finding.
$materializedFontResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Display+Custom:wght@400;700&display=swap"></head><body><main><h1>Heading</h1></main></body></html>',
    array('static_css' => 'h1,h2,h3{font-family:"Display Custom",sans-serif}')
)->toArray();
$materializedTypographyFindings = array_filter(
    $semanticFindings($materializedFontResult),
    static fn (array $finding): bool => in_array($finding['code'] ?? '', array('typography_font_family_dropped', 'web_font_not_materialized'), true)
);
$assert(array() === $materializedTypographyFindings, 'materialized web-font produces no typography parity finding');

// Negative: a base/body family without a provider source still registers as a
// theme.json family from the CSS declaration, so it is not a typography drop.
// Materialization remains provider-backed and must not invent a Google font.
$inlineBodyFontResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>body{font-family:"Brand Sans",sans-serif}</style></head><body><main><h1>Heading</h1><p>Copy</p></main></body></html>',
    array()
)->toArray();
$inlineBodyDropped = $findingsByCode($semanticFindings($inlineBodyFontResult), 'typography_font_family_dropped');
$assert(array() === $inlineBodyDropped, 'inline <style> base/body font-family that registers as theme.json typography is not reported dropped');
$inlineBodyPlan = ( new FontMaterializationPlanBuilder() )->fromWebFontSources(
    '<head><style>body{font-family:"Brand Sans",sans-serif}</style></head>',
    ''
);
$assert(! array_key_exists('fonts', $inlineBodyPlan), 'inline <style> base/body font-family is not materialized without a provider source');
$assert(! array_key_exists('roles', $inlineBodyPlan), 'unbacked inline body family is omitted from materialized roles');

// Negative: a heading-only font in an inline <style> block registers as a
// theme.json family from that declaration, so it is represented.
$inlineHeadingOnlyResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head><style>h1,h2{font-family:"Display Custom",sans-serif}</style></head><body><main><h1>Heading</h1></main></body></html>',
    array()
)->toArray();
$inlineHeadingOnlyDropped = $findingsByCode($semanticFindings($inlineHeadingOnlyResult), 'typography_font_family_dropped');
$assert(array() === $inlineHeadingOnlyDropped, 'inline <style> heading-only font that registers as theme.json typography is not reported dropped');

// Positive: an inline heading style attribute is not a CSS rule, so it does not
// register as a theme.json family and remains a reported drop when unmaterialized.
$inlineHeadingStyleResult = ( new HtmlTransformer() )->transform(
    '<!doctype html><html><head></head><body><main><h1 style="font-family:&quot;Display Custom&quot;,sans-serif">Heading</h1></main></body></html>',
    array()
)->toArray();
$inlineHeadingStyleDropped = $findingsByCode($semanticFindings($inlineHeadingStyleResult), 'typography_font_family_dropped');
$assert(array() !== $inlineHeadingStyleDropped, 'inline heading style font-family without a CSS rule or provider is reported dropped');
$assert('Display Custom' === ($inlineHeadingStyleDropped[0]['font_family'] ?? null), 'inline heading style drop records the font family generically');
$assert('heading' === ($inlineHeadingStyleDropped[0]['font_role'] ?? null), 'inline heading style drop carries the heading role');
$assert('typography_font_family_dropped' === ($inlineHeadingStyleDropped[0]['reason_code'] ?? null), 'typography finding carries stable reason_code');
$assert('none' === ($inlineHeadingStyleDropped[0]['observed_block'] ?? null), 'dropped typography finding records explicit none observed_block');

// Enrichment: every semantic-parity finding (landmark/navigation) carries source_snippet, observed_block, and reason_code.
$underSpecifiedResult = ( new HtmlTransformer() )->transform(
    '<body><header><nav><span>Menu</span></nav></header><main><p>Copy</p></main></body>',
    array()
)->toArray();
$semanticParityFindings = $semanticFindings($underSpecifiedResult);
$assert(array() !== $semanticParityFindings, 'navigation/landmark drop produces semantic-parity findings');
foreach ( $semanticParityFindings as $finding ) {
    $assert(isset($finding['reason_code']) && '' !== (string) $finding['reason_code'], 'semantic-parity finding carries reason_code');
    $assert(isset($finding['source_snippet']) && '' !== (string) $finding['source_snippet'], 'semantic-parity finding carries source_snippet');
    $assert(isset($finding['observed_block']), 'semantic-parity finding carries observed_block');
}
$navMissingFindings = $findingsByCode($semanticParityFindings, 'navigation_menu_missing');
$assert(array() !== $navMissingFindings, 'navigation_menu_missing finding is emitted for unrepresented nav');
$assert(str_contains((string) ($navMissingFindings[0]['source_snippet'] ?? ''), '<nav'), 'navigation_menu_missing finding source_snippet contains the source nav markup');

$fragment = $compiler->compileFragment('<main><h2>Fragment</h2><p>Copy</p></main>', 'fixture:fragment')->toArray();
$assert('success' === $fragment['status'], 'fragment compiles successfully', (string) $fragment['status']);
$assert('fixture:fragment' === ($fragment['provenance'][0]['source'] ?? ''), 'fragment compile exposes source provenance');
$assert('artifact-fragment' === ($fragment['provenance'][0]['scope'] ?? ''), 'fragment compile exposes source scope');
$assert(str_contains((string) $fragment['serialized_blocks'], '<!-- wp:heading'), 'fragment compile serializes heading block');

$missing = $compiler->compile(array('files' => array()))->toArray();
$assert('failed' === $missing['status'], 'missing HTML fails explicitly', (string) $missing['status']);
$assert('missing_entry_html' === ($missing['diagnostics'][0]['code'] ?? ''), 'missing entry diagnostic is exposed');

$unsafe = $compiler->compile(
    array(
        'entrypoints' => array('../unsafe.html'),
        'files'       => array(
            '../secret.html'          => '<main>Nope</main>',
            '/absolute.html'          => '<main>Nope</main>',
            'safe.html'              => '<main>Safe</main>',
            'assets//nested/style.css' => '.safe{}',
        ),
    )
)->toArray();
$assert('success_with_warnings' === $unsafe['status'], 'unsafe paths produce warning status', (string) $unsafe['status']);
$assert(2 === ($unsafe['source_reports']['artifact']['rejected_count'] ?? null), 'unsafe paths are rejected');
$assert('unsafe_entrypoint_path' === ($unsafe['diagnostics'][0]['code'] ?? ''), 'unsafe entrypoints are diagnosed');
$assert(! empty(array_filter($unsafe['assets'], static fn (array $asset): bool => 'assets/nested/style.css' === ($asset['path'] ?? ''))), 'safe artifact paths collapse duplicate separators');

$binary = $compiler->compile(
    array(
        'entrypoint' => 'pages/home.html',
        'files'      => array(
            array(
                'path'           => 'pages/home.html',
                'content_base64' => base64_encode('<main><h1>Encoded</h1></main>'),
                'mime_type'      => 'text/html',
                'role'           => 'entry',
            ),
            array(
                'path'           => 'assets/logo.png',
                'content_base64' => base64_encode("\x89PNG\r\n\x1a\n"),
                'mime_type'      => 'image/png',
                'role'           => 'brand-asset',
            ),
            array(
                'path'           => 'assets/bad.bin',
                'content_base64' => 'not-valid-base64',
            ),
        ),
    )
)->toArray();
$assert('success_with_warnings' === $binary['status'], 'invalid base64 is a non-blocking warning', (string) $binary['status']);
$assert('pages/home.html' === ($binary['source_reports']['artifact']['entry_path'] ?? ''), 'base64 HTML entry is decoded and selected');
$assert(1 === ($binary['source_reports']['artifact']['files_by_mime']['image/png'] ?? 0), 'MIME counts include binary assets');
$assert(1 === ($binary['source_reports']['artifact']['files_by_role']['brand-asset'] ?? 0), 'role counts include binary assets');
$assert(1 === ($binary['source_reports']['artifact']['rejected_count'] ?? null), 'invalid base64 file is rejected');
$assert('assets/logo.png' === ($binary['assets'][0]['path'] ?? ''), 'binary asset appears in manifest');
$assert(true === ($binary['assets'][0]['binary'] ?? null), 'binary asset is marked binary');
$assert(! empty($binary['assets'][0]['content_base64'] ?? ''), 'binary asset keeps base64 payload');

$blocks = $compiler->compile(
    array(
        'files' => array(
            'index.html'                    => '<main><section class="hero"><h1>Block type</h1></section><article class="card product-card" data-component="Product Card">A</article><article class="card product-card">B</article></main>',
            'blocks/hero/block.json'        => json_encode(
                array(
                    'apiVersion'   => 3,
                    'name'         => 'acme/hero',
                    'title'        => 'Hero',
                    'category'     => 'design',
                    'editorScript' => 'file:./index.js',
                    'viewScript'   => array('file:./view.js', 'wp-interactivity'),
                    'style'        => 'file:./style.css',
                    'editorStyle'  => 'file:./editor.css',
                    'render'       => 'file:./render.php',
                    'attributes'   => array(
                        'headline' => array('type' => 'string'),
                    ),
                    'supports'     => array('align' => true),
                ),
                JSON_UNESCAPED_SLASHES
            ),
            'blocks/hero/index.js'          => 'import metadata from "./block.json";',
            'blocks/hero/index.asset.php'   => '<?php return array("dependencies" => array("wp-blocks"), "version" => "1");',
            'blocks/hero/view.js'           => 'console.log("front");',
            'blocks/hero/style.css'         => '.wp-block-acme-hero{padding:2rem}',
            'blocks/hero/editor.css'        => '.wp-block-acme-hero{outline:1px solid}',
            'blocks/hero/render.php'        => '<?php echo $content;',
            'components/Hero.jsx'           => 'export default function Hero() { return <section />; }',
            'components/ProductGrid.tsx'    => 'export const ProductGrid = () => <div />;',
        ),
    )
)->toArray();
$assert(1 === count($blocks['block_types']), 'block.json roots are promoted into block type artifacts');
$heroBlock = $blocks['block_types'][0] ?? array();
$assert('chubes4/wordpress-block-type-artifact/v1' === ($heroBlock['schema'] ?? ''), 'block type exposes contract schema');
$assert('acme/hero' === ($heroBlock['name'] ?? ''), 'block type name is preserved');
$assert('hero' === ($heroBlock['slug'] ?? ''), 'block type slug is normalized');
$assert('blocks/hero' === ($heroBlock['directory'] ?? ''), 'block type exposes source directory');
$assert('blocks/hero/block.json' === ($heroBlock['block_json_path'] ?? ''), 'block type exposes block.json path');
$assert(3 === ($heroBlock['metadata']['apiVersion'] ?? null), 'block metadata preserves apiVersion');
$assert(array('align' => true) === ($heroBlock['metadata']['supports'] ?? null), 'block metadata preserves supports');
$assert('blocks/hero/index.js' === ($heroBlock['assets']['editor_script'][0]['path'] ?? ''), 'editor script file reference resolves to generated file');
$assert('wp-interactivity' === ($heroBlock['assets']['view_script'][1]['reference'] ?? ''), 'script handles are preserved as references');
$assert('blocks/hero/render.php' === ($heroBlock['assets']['render'][0]['path'] ?? ''), 'render file reference resolves to generated file');
$assert('blocks/hero/index.asset.php' === ($heroBlock['dependencies']['asset_files'][0]['path'] ?? ''), 'asset php dependency manifests are recorded');
$assert(array('wp-blocks') === ($heroBlock['dependencies']['asset_files'][0]['manifest']['dependencies'] ?? null), 'asset php dependencies are parsed when simple manifests are present');
$assert('1' === ($heroBlock['dependencies']['asset_files'][0]['manifest']['version'] ?? ''), 'asset php versions are parsed when simple manifests are present');
$assert(in_array('blocks/hero/style.css', $heroBlock['provenance']['files'] ?? array(), true), 'block provenance lists source files');
$assert(! empty($heroBlock['provenance']['source_hash'] ?? ''), 'block type exposes provenance hash');
$assert(! empty(array_filter($blocks['components'], static fn (array $component): bool => 'ProductGrid' === ($component['name'] ?? '') && 'jsx-component-file' === ($component['signal'] ?? ''))), 'TSX component declarations produce component candidates');
$assert(! empty(array_filter($blocks['components'], static fn (array $component): bool => 'product-card' === ($component['name'] ?? '') && 'class-token' === ($component['signal'] ?? ''))), 'repeated semantic classes produce component candidates');
$assert(! empty(array_filter($blocks['components'], static fn (array $component): bool => 'product-card' === ($component['name'] ?? '') && 'data-component' === ($component['signal'] ?? ''))), 'data-component markers produce component candidates');

$unnamedBlock = $compiler->compile(
    array(
        'files' => array(
            'index.html' => '<main>Fallback block</main>',
            'blocks/fallback/block.json' => '{"title":"Fallback"}',
        ),
    )
)->toArray();
$assert('generated/fallback' === ($unnamedBlock['block_types'][0]['name'] ?? ''), 'unnamed block.json receives stable generated name');
$assert(in_array('block_json_missing_name', array_column($unnamedBlock['diagnostics'], 'code'), true), 'unnamed block.json emits a diagnostic');

// Companion-plugin payload producer (issue #491 slice 2): generated blocks are
// packaged into a payload whose shape matches the SSI #492 scaffold() consumer.
$companion = $compiler->compile(
    array(
        'site'  => array( 'name' => 'Acme Co', 'slug' => 'acme' ),
        'files' => array(
            'index.html'             => '<main><section class="hero"><h1>Hi</h1></section></main>',
            'blocks/hero/block.json' => json_encode(
                array(
                    'apiVersion'   => 3,
                    'name'         => 'acme/hero',
                    'title'        => 'Hero',
                    'category'     => 'design',
                    'render'       => 'file:./render.php',
                    'viewScript'   => 'file:./view.js',
                    'style'        => 'file:./style.css',
                    'editorScript' => 'file:./index.js',
                ),
                JSON_UNESCAPED_SLASHES
            ),
            'blocks/hero/render.php' => '<?php echo "<div>hero</div>";',
            'blocks/hero/view.js'    => 'console.log("hero island");',
            'blocks/hero/style.css'  => '.wp-block-acme-hero{padding:2rem}',
            'blocks/hero/index.js'   => 'import metadata from "./block.json";',
        ),
    )
)->toArray();
$companionPayload = $companion['source_reports']['companion_plugin_payload'] ?? null;
$assert(is_array($companionPayload), 'companion_plugin_payload is emitted when a generated block is present');
$assert('blocks-engine/wordpress-companion-plugin/v1' === ($companionPayload['schema'] ?? ''), 'companion payload stamps the producer-owned WordPress contract');
$assert('acme' === ($companionPayload['site_slug'] ?? ''), 'companion payload derives site_slug from the artifact');
$assert('Acme Co' === ($companionPayload['site_name'] ?? ''), 'companion payload derives site_name from the artifact');
$assert(array() === ($companionPayload['preserved_js'] ?? null), 'companion payload exposes an empty preserved_js slot');
$assert(1 === count($companionPayload['blocks'] ?? array()), 'companion payload carries one block');
$companionBlock = $companionPayload['blocks'][0] ?? array();
$assert('hero' === ($companionBlock['name'] ?? ''), 'companion block name is the local slug for SSI namespacing');
$assert('acme/hero' === ($companionBlock['block_json']['name'] ?? ''), 'companion block carries the decoded block.json');
$assert(str_contains((string) ($companionBlock['render'] ?? ''), '<div>hero</div>'), 'companion block carries render content');
$assert(str_contains((string) ($companionBlock['view_js'] ?? ''), 'hero island'), 'companion block carries view JS content');
$assert(str_contains((string) ($companionBlock['assets']['style.css'] ?? ''), 'padding'), 'companion block carries non-render/view assets');
$assert(isset($companionBlock['assets']['index.js']), 'companion block carries editor script asset');
$assert(! isset($companionBlock['assets']['render.php']), 'render is not duplicated into the assets map');
$assert(! isset($companionBlock['assets']['view.js']), 'view JS is not duplicated into the assets map');
$assert(! isset($companionBlock['assets']['block.json']), 'block.json is not duplicated into the assets map');

$authoredControlsCompanion = $compiler->compile(
    array(
        'files' => array(
            'index.html' => '<link rel="stylesheet" href="controls.css"><main><select class="authored-select"><option>One</option></select><input class="authored-input" type="text"></main>',
            'controls.css' => '.authored-select{appearance:none;border:1px solid}.authored-input{border:1px solid;padding:1rem}',
        ),
    )
)->toArray();
$authoredControlsPayload = $authoredControlsCompanion['source_reports']['companion_plugin_payload'] ?? array();
$authoredControlBlocks = $authoredControlsPayload['blocks'] ?? array();
$assert(array( 'authored-select', 'authored-input' ) === array_column($authoredControlBlocks, 'name'), 'styled authored controls compile into companion entries using only their canonical short slugs');
$authoredSelectCompanion = $authoredControlBlocks[0] ?? array();
$authoredInputCompanion = $authoredControlBlocks[1] ?? array();
$assert('custom/authored-select' === ($authoredSelectCompanion['block_json']['name'] ?? null), 'authored-select companion metadata uses its canonical block name');
$assert(array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-rich-text' ) ) === ($authoredSelectCompanion['script_dependencies'] ?? null), 'authored-select companion dependency metadata survives payload compilation');
preg_match_all("/registerBlockType\\(\\s*'([^']+)'/", (string) ($authoredSelectCompanion['assets']['index.js'] ?? ''), $authoredSelectRegistrations);
$assert(array( 'custom/authored-select' ) === ($authoredSelectRegistrations[1] ?? array()), 'authored-select companion editor script registers only its canonical block name');
$assert('custom/authored-input' === ($authoredInputCompanion['block_json']['name'] ?? null), 'authored-input companion metadata uses its canonical block name');
$assert(array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-element', 'wp-rich-text' ) ) === ($authoredInputCompanion['script_dependencies'] ?? null), 'authored-input companion dependency metadata survives payload compilation');
preg_match_all("/registerBlockType\\(\\s*'([^']+)'/", (string) ($authoredInputCompanion['assets']['index.js'] ?? ''), $authoredInputRegistrations);
$assert(array( 'custom/authored-input' ) === ($authoredInputRegistrations[1] ?? array()), 'authored-input companion editor script registers only its canonical block name');

$scriptCompanion = $compiler->compile(
    array(
        'site' => array( 'name' => 'Runtime Site', 'slug' => 'runtime-site' ),
        'files' => array(
            'index.html' => '<main><p class="status">Ready</p></main><script>document.querySelector(".status").dataset.ready="true";</script>',
        ),
    )
)->toArray();
$scriptPayload = $scriptCompanion['source_reports']['companion_plugin_payload'] ?? array();
$assert(array() === ($scriptPayload['blocks'] ?? array()), 'script-only companion payload does not invent a custom block');
$scriptOnlyPlan = $scriptCompanion['source_reports']['wordpress_site_plan'] ?? array();
$scriptOnlyThemeScripts = array_merge(...array_map(static fn (array $page): array => $page['document_metadata']['scripts'] ?? array(), $scriptOnlyPlan['pages'] ?? array()));
$assert(array() === ($scriptPayload['preserved_js'] ?? array()) && 1 === count($scriptOnlyThemeScripts), 'theme-declared inline script stays once in the theme and is not duplicated in the companion payload');

$rootedScriptCompanion = $compiler->compile(
    array(
        'site' => array( 'name' => 'Rooted Runtime Site', 'slug' => 'rooted-runtime-site' ),
        'root' => 'website',
        'entrypoint' => 'website/index.html',
        'files' => array(
            array( 'path' => 'website/index.html', 'content' => '<main><canvas id="canvas"></canvas></main><script src="/script.js"></script><script src="/.netlify/scripts/rum.js"></script>' ),
            array( 'path' => 'website/script.js', 'content' => 'const canvas = document.getElementById("canvas"); canvas.getContext("2d"); let totalAmplitude = 0; // Scale particles based on amplitude.' ),
            array( 'path' => 'website/.netlify/scripts/rum.js', 'content' => 'window.netlifyRum=true;' ),
        ),
    )
)->toArray();
$rootedScriptPayload = $rootedScriptCompanion['source_reports']['companion_plugin_payload'] ?? array();
$rootedPreservedJs = $rootedScriptPayload['preserved_js'] ?? array();
$assert(array() === $rootedPreservedJs, 'theme-declared root-relative first-party script is not duplicated in the companion payload');
$rootedPlan = $rootedScriptCompanion['source_reports']['wordpress_site_plan'] ?? array();
$rootedPageMarkup = (string) ($rootedPlan['pages'][0]['canonical_block_markup'] ?? '');
$assert(str_contains($rootedPageMarkup, '<canvas id="canvas"></canvas>'), 'root-relative first-party canvas runtime preserves its script-addressable markup');
$rootedPlanWriteSources = array_column($rootedPlan['writes'] ?? array(), 'source_path');
$assert(in_array('website/script.js', $rootedPlanWriteSources, true), 'theme-owned root-relative first-party script remains in the theme plan');
$assert(!in_array('website/.netlify/scripts/rum.js', $rootedPlanWriteSources, true), 'dropped telemetry script is not written into the theme plan');
$rootedPlanScripts = array_merge(...array_map(static fn(array $page): array => $page['document_metadata']['scripts'] ?? array(), $rootedPlan['pages'] ?? array()));
$assert(1 === count($rootedPlanScripts) && isset($rootedPlanScripts[0]['asset_reference']), 'theme loading retains the first-party declaration and removes dropped telemetry');

$companionNoSite = $compiler->compile(
    array(
        'files' => array(
            'index.html'             => '<main><p>Card</p></main>',
            'blocks/card/block.json' => json_encode(array( 'apiVersion' => 3, 'name' => 'x/card', 'render' => 'file:./render.php' )),
            'blocks/card/render.php' => '<?php echo "card";',
        ),
    )
)->toArray();
$companionNoSitePayload = $companionNoSite['source_reports']['companion_plugin_payload'] ?? null;
$assert(is_array($companionNoSitePayload), 'companion payload is emitted even without site identity');
$assert(! isset($companionNoSitePayload['site_slug']), 'companion payload omits site_slug when the artifact carries none (SSI fills it)');

$companionAbsent = $compiler->compile(
    array( 'files' => array( 'index.html' => '<main><h1>Plain</h1><p>No blocks</p></main>' ) )
)->toArray();
$assert(! array_key_exists('companion_plugin_payload', $companionAbsent['source_reports']), 'companion_plugin_payload is absent when no generated blocks exist');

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
                        'html' => '<div role="dialog" aria-label="Contact"><form action="https://provider.example/forms"><label>Name<input name="name"></label><script>window.provider=true</script></form></div>',
                        'htmlBytes' => strlen('<div role="dialog" aria-label="Contact"><form action="https://provider.example/forms"><label>Name<input name="name"></label><script>window.provider=true</script></form></div>'),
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
$assert(1 === preg_match('/<div class="wp-block-tab-list step-row"/', $triggerRowMarkup), 'the projected tab-list carries the source trigger row class');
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
$assert(1 === preg_match('/(?:^|;)background(?:-color)?:#fff(?:;|$)/', $classMarkedButtons) && 1 === preg_match('/(?:^|;)color:#111(?:;|$)/', $classMarkedButtons) && str_contains($classMarkedButtons, '#ddd') && ! str_contains($classMarkedButtons, '#123'), 'class-marked inactive tabs paint the unselected source look (#fff, #111, #ddd)', $classMarkedCss);
// #3066: the source triggers keep their labels on one line and refuse to
// shrink inside the scrolling row; the tab buttons must too.
$assert(1 === preg_match('/(?:^|;)white-space:nowrap(?:;|$)/', $classMarkedButtons) && 1 === preg_match('/(?:^|;)flex-shrink:0(?:;|$)/', $classMarkedButtons), 'tab buttons carry the source trigger white-space:nowrap and flex-shrink:0', $classMarkedCss);
$classMarkedActive = preg_match('/\.wp-block-tab-list\.blocks-engine-tab-list-[a-f0-9]+ button\[aria-selected="true"\]\{([^}]*)\}/', $classMarkedCss, $classMarkedActiveMatch) ? $classMarkedActiveMatch[1] : '';
$assert(1 === preg_match('/(?:^|;)background(?:-color)?:#123(?:;|$)/', $classMarkedActive) && 1 === preg_match('/(?:^|;)color:#fff(?:;|$)/', $classMarkedActive) && 1 === preg_match('/(?:^|;)border-color:#123(?:;|$)/', $classMarkedActive), 'the trigger visible at rest paints the selected source look (#123)', $classMarkedCss);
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
$assert(1 === preg_match('/<div class="wp-block-tab-list step-row"/', $regionLayoutMarkup), 'the tab-list still carries the source trigger row class');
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

$normalized = $compiler->compile(
    array(
        'entry'   => 'public/index.html',
        'files'   => array(
            array(
                'name' => 'public/index.html',
                'body' => '<link rel="stylesheet" href="../style.css"><main><h1>Aliases</h1></main>',
            ),
            'public/index.html' => '<main><h1>Duplicate path</h1></main>',
            'data/settings.json' => '{"ok":true}',
            'docs/readme.mdx' => '# Hello',
        ),
        'styles'  => 'body { color: rebeccapurple; }',
        'script'  => 'console.log("artifact");',
        'outputs' => array(
            array(
                'name' => 'assets/icon.svg',
                'content' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            ),
        ),
    )
)->toArray();
$assert('public/index.html' === ($normalized['source_reports']['artifact']['entry_path'] ?? ''), 'entry alias selects public index HTML');
$assetPaths = array_column($normalized['assets'], 'path');
$pagePaths = array_column($normalized['source_reports']['compiled_site']['pages'] ?? array(), 'source_path');
$assert(in_array('public/index-2.html', $pagePaths, true), 'duplicate document paths are deduped deterministically');
$assert(in_array('style.css', $assetPaths, true), 'styles shorthand becomes a CSS file');
$assert(in_array('site.js', $assetPaths, true), 'script shorthand becomes a JS file');
$assert(1 === ($normalized['source_reports']['artifact']['files_by_mime']['text/mdx'] ?? 0), 'MDX MIME is inferred');
$assert(1 === ($normalized['source_reports']['artifact']['files_by_role']['stylesheet'] ?? 0), 'CSS role is inferred');
$assert(1 === ($normalized['source_reports']['artifact']['files_by_intent']['behavior'] ?? 0), 'JS intent is inferred');
$assert(1 === ($normalized['source_reports']['artifact']['files_by_source']['styles'] ?? 0), 'source counts include top-level shorthand source');
$assert(! empty($normalized['source_reports']['artifact']['source_hash'] ?? ''), 'stable source hash is exposed in source reports');
$scriptAsset = null;
foreach ( $normalized['assets'] as $asset ) {
    if ( 'site.js' === ($asset['path'] ?? '') ) {
        $scriptAsset = $asset;
        break;
    }
}
$assert('script' === ($scriptAsset['role'] ?? ''), 'JS asset role is exposed in manifest');
$assert('behavior' === ($scriptAsset['intent'] ?? ''), 'JS asset intent is exposed in manifest');

$documents = $compiler->compile(
    array(
        'files' => array(
            'content/about.md' => "---\ntitle: About Us\nslug: about\npost_type: page\nexcerpt: Short summary\ndate: 2026-06-19\ntemplate: page-wide\ncategories: [News, Updates]\ntags: launch, artifact\n---\n# About\n\nMarkdown body.",
        ),
    )
)->toArray();
$assert('success' === $documents['status'], 'document-only Markdown compiles through canonical Markdown adapter', (string) $documents['status']);
$assert(1 === count($documents['documents']), 'Markdown source document is exposed');
$assert('content/about.md' === ($documents['documents'][0]['source_path'] ?? ''), 'document source path is preserved');
$assert('markdown' === ($documents['documents'][0]['body_format'] ?? ''), 'Markdown body format is exposed');
$assert('About Us' === ($documents['documents'][0]['title'] ?? ''), 'frontmatter title is parsed');
$assert('about' === ($documents['documents'][0]['slug'] ?? ''), 'frontmatter slug is parsed');
$assert('page' === ($documents['documents'][0]['post_type'] ?? ''), 'frontmatter post type is parsed');
$assert('Short summary' === ($documents['documents'][0]['excerpt'] ?? ''), 'frontmatter excerpt is parsed');
$assert('2026-06-19' === ($documents['documents'][0]['date'] ?? ''), 'frontmatter date is parsed');
$assert('page-wide' === ($documents['documents'][0]['template'] ?? ''), 'frontmatter template is parsed');
$assert(array( 'News', 'Updates' ) === ($documents['documents'][0]['taxonomies']['categories'] ?? null), 'frontmatter category list is parsed');
$assert('launch, artifact' === ($documents['documents'][0]['taxonomies']['tags'] ?? ''), 'frontmatter taxonomy scalar hints are preserved');
$assert(str_contains((string) ($documents['documents'][0]['block_markup'] ?? ''), '<!-- wp:heading'), 'Markdown heading block markup is exposed');
$assert(str_contains((string) $documents['serialized_blocks'], 'Markdown body.'), 'document fallback supplies serialized blocks when HTML is absent');
$assert(array() === ($documents['documents'][0]['diagnostics'] ?? null), 'Markdown document conversion does not depend on ambient wrapper diagnostics');

$mdx = $compiler->compile(
    array(
        'files' => array(
            'docs/page.mdx' => "---\ntitle: MDX Page\n---\nimport Hero from '../components/Hero';\nimport { Card as FeatureCard } from './FeatureCard';\n# MDX\n\n<Hero />\n<FeatureCard />\n<MissingThing />",
            'components/Hero.jsx' => 'export default function Hero() { return <section />; }',
        ),
    )
)->toArray();
$assert('success_with_warnings' === $mdx['status'], 'MDX documents compile with partial-support warnings', (string) $mdx['status']);
$assert('mdx' === ($mdx['documents'][0]['kind'] ?? ''), 'MDX source document is classified');
$assert('mdx' === ($mdx['documents'][0]['body_format'] ?? ''), 'MDX body format is exposed');
$assert(! empty(array_filter($mdx['components'], static fn (array $component): bool => 'Hero' === ($component['name'] ?? '') && 'mdx-jsx' === ($component['signal'] ?? ''))), 'MDX component candidate is exposed');
$assert(! empty(array_filter($mdx['components'], static fn (array $component): bool => 'Hero' === ($component['name'] ?? '') && 'components/Hero.jsx' === ($component['resolved_path'] ?? ''))), 'relative MDX imports resolve to artifact files');
$mdxDiagnosticCodes = array_column($mdx['diagnostics'], 'code');
$assert(in_array('mdx_source_document_detected', $mdxDiagnosticCodes, true), 'MDX detection diagnostic is emitted');
$assert(in_array('mdx_import_unresolved', $mdxDiagnosticCodes, true), 'unresolved relative MDX imports are diagnosed');
$assert(in_array('mdx_component_unresolved', $mdxDiagnosticCodes, true), 'unimported MDX component references are diagnosed');

$tooLarge = $compiler->compile(
    array(
		'files' => array(
			'index.html' => '<main>OK</main>',
			'huge.txt' => str_repeat('x', ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES + 1),
		),
	)
)->toArray();
$assert('success_with_warnings' === $tooLarge['status'], 'oversized files are rejected with a warning status');
$assert(1 === ($tooLarge['source_reports']['artifact']['rejected_count'] ?? null), 'oversized file increments rejected count');
$tooLargeAggregate = current(array_filter($tooLarge['diagnostics'], static fn(array $diagnostic): bool => 'artifact_inputs_rejected' === ($diagnostic['code'] ?? null)));
$assert(1 === ($tooLargeAggregate['context']['rejected_count'] ?? null) && 1 === ($tooLargeAggregate['context']['rejected_by_code']['artifact_file_too_large'] ?? null), 'oversized file rejection is exposed through the bounded aggregate diagnostic');
$assert(!in_array('artifact_file_too_large', array_column($tooLarge['diagnostics'], 'code'), true), 'final diagnostics omit detailed per-rejected file warnings');

$negotiatedLimits = (new ArtifactNormalizer())->normalize(array(
    'compiler_limits' => array(
        'max_files' => PHP_INT_MAX,
        'max_media_files' => PHP_INT_MAX,
        'max_file_bytes' => ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES + 1,
        'max_total_bytes' => PHP_INT_MAX,
        'max_media_file_bytes' => PHP_INT_MAX,
        'max_media_total_bytes' => PHP_INT_MAX,
        'max_report_file_bytes' => PHP_INT_MAX,
        'max_report_total_bytes' => PHP_INT_MAX,
    ),
    'files' => array(
        'index.html' => '<main>OK</main>',
        'large.txt' => str_repeat('x', ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES + 1),
    ),
));
$assert(2 === count($negotiatedLimits['files']), 'artifact compiler accepts files within explicitly negotiated limits');
$assert(array(
    'max_files' => ArtifactNormalizer::MAX_FILES,
    'max_file_bytes' => ArtifactNormalizer::DEFAULT_MAX_FILE_BYTES + 1,
    'max_total_bytes' => ArtifactNormalizer::MAX_TOTAL_BYTES,
    'max_media_files' => ArtifactNormalizer::MAX_MEDIA_FILES,
    'max_media_file_bytes' => ArtifactNormalizer::MAX_MEDIA_FILE_BYTES,
    'max_media_total_bytes' => ArtifactNormalizer::MAX_MEDIA_TOTAL_BYTES,
    'max_report_file_bytes' => ArtifactNormalizer::MAX_REPORT_FILE_BYTES,
    'max_report_total_bytes' => ArtifactNormalizer::MAX_REPORT_TOTAL_BYTES,
) === ($negotiatedLimits['limits'] ?? null), 'artifact compiler clamps negotiated limits to hard resource ceilings');

assertSame('core/group', $result['blocks'][0]['blockName'], 'main wrapper should preserve multiple supported child blocks in a group.');
assertSame('core/heading', $result['blocks'][0]['innerBlocks'][0]['blockName'], 'h1 should convert to a heading block.');
assertSame(1, $result['blocks'][0]['innerBlocks'][0]['attrs']['level'], 'h1 level should be preserved.');
assertSame('core/paragraph', $result['blocks'][0]['innerBlocks'][1]['blockName'], 'p should convert to a paragraph block.');
assertSame('core/list', $result['blocks'][1]['blockName'], 'ul should convert to a list block.');
assertSame('core/list-item', $result['blocks'][1]['innerBlocks'][0]['blockName'], 'li should convert to list-item blocks.');
assertSame(array(), $runtimeCanvasResult['fallbacks'], 'runtime-targeted canvas elements should be preserved without fallback diagnostics.');
assertSame('custom/canvas', $runtimeCanvasResult['blocks'][0]['blockName'], 'runtime-targeted canvas elements should be materialized as an editable companion block.');
$assert(str_contains((string) ($runtimeCanvasResult['serialized_blocks'] ?? ''), 'id="fixture-canvas"'), 'runtime-targeted canvas serialized output should preserve the native target.');
assertContains('html_to_blocks_core_slice', array_column($result['diagnostics'], 'code'), 'expanded core-slice conversion diagnostic should be present.');
assertSame('html', $result['provenance'][0]['source_format'], 'source provenance should identify HTML input.');
assertSame(strlen($fixture . "\n<ul><li>One</li><li><strong>Two</strong></li></ul><canvas>Fallback</canvas>"), $result['metrics']['input_bytes'], 'HTML metrics should expose input bytes.');
assertSame(strlen($result['serialized_blocks']), $result['metrics']['output_bytes'], 'HTML metrics should expose output bytes.');
assertSame(7, $result['metrics']['block_count'], 'HTML metrics should count nested blocks and the typed canvas.');
assertSame(0, $result['metrics']['fallback_count'], 'HTML metrics should not count non-runtime canvas as a runtime fallback.');
assertSame(count($result['diagnostics']), $result['metrics']['diagnostic_count'], 'HTML metrics should expose diagnostic count.');
$assert(is_float($result['metrics']['transform_duration_ms'] ?? null), 'HTML metrics expose transform duration');

if ( ! str_contains($result['serialized_blocks'], '<!-- wp:heading {"level":1} -->') ) {
    fwrite(STDERR, "Serialized blocks did not include the expected heading block.\n");
    exit(1);
}

// Canonical block style attributes (#261 / #259): core blocks must carry a
// structured `style` OBJECT (style.typography/color/spacing/border) plus the
// `layout` attribute, never a raw inline `style` STRING. Anything unmappable to
// a block support rides on `className`, and responsive/JS-revealed base hidden
// states (display:none) are never frozen onto content-bearing elements.
$canonicalStyleResult = ( new HtmlTransformer() )->transform(
    '<style>.class-owned-flex{display:flex;flex-direction:column;gap:1rem}.frozen-panel{display:none;visibility:hidden;height:0;overflow:hidden}.frozen-trigger:hover + .frozen-panel{display:block;visibility:visible;height:auto;overflow:visible}</style>'
    . '<main>'
    . '<h2 class="eyebrow" style="font-size:2rem;color:#c0392b;font-weight:700">Styled heading</h2>'
    . '<p class="lede" style="color:#222;line-height:1.6;text-align:center;font-family:var(--font-mono)">Styled paragraph</p>'
    . '<div class="hero" style="display:flex;gap:1rem;padding:2rem;background:#101010;color:#fff;position:fixed;inset:0;overflow:hidden">'
    . '<h3>Hero heading</h3><p>Hero content</p></div>'
    . '<div class="class-owned-flex"><p>Class-owned layout</p></div>'
    . '<nav class="main-nav" style="display:none;gap:1.6rem"><a href="/a">Home</a></nav>'
    . '<div class="frozen-trigger">Reveal panel</div><section id="canonical-frozen-panel" class="frozen-panel"><p>Recovered panel</p></section>'
    . '</main>'
)->toArray();

$collectStyleViolations = static function (array $blocks) use (&$collectStyleViolations): array {
    $violations = array();
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        $style = $block['attrs']['style'] ?? null;
        if ( is_string($style) ) {
            $violations[] = ($block['blockName'] ?? '?') . ' => ' . $style;
        }
        $violations = array_merge($violations, $collectStyleViolations($block['innerBlocks'] ?? array()));
    }
    return $violations;
};

$findBlock = static function (array $blocks, string $name) use (&$findBlock): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        if ( ($block['blockName'] ?? '') === $name ) {
            return $block;
        }
        $found = $findBlock($block['innerBlocks'] ?? array(), $name);
        if ( null !== $found ) {
            return $found;
        }
    }
    return null;
};

$factory = new BlockFactory();

$listBlock = $factory->create(
    'core/list',
    array('style' => array('spacing' => array('blockGap' => '1.25rem'))),
    array($factory->create('core/list-item', array('content' => 'One')))
);
$listSerialized = serialize_blocks(array($listBlock));
$assert(! isset($listBlock['attrs']['style']['spacing']['blockGap']), 'core/list drops unsupported blockGap before serialization');
$assert('<ul class="wp-block-list"></ul>' === $listBlock['innerHTML'], 'core/list innerHTML carries the generated wp-block-list wrapper and no gap style');
$assert(! str_contains($listSerialized, 'blockGap'), 'core/list serialized attrs do not contain unsupported blockGap');
$assert(! str_contains($listSerialized, 'gap:'), 'core/list serialized markup does not contain unsupported gap style');
$assert(str_contains($listSerialized, '<ul class="wp-block-list"><!-- wp:list-item'), 'core/list serialized markup preserves child placeholders inside the generated wrapper');

$sizedListItem = $factory->create('core/list-item', array(
    'content' => 'Sized item',
    'style' => array('dimensions' => array('maxWidth' => '538.299px'), 'spacing' => array('padding' => array('bottom' => '43.646px'))),
));
$assert(! isset($sizedListItem['attrs']['style']['dimensions']['maxWidth']), 'core/list-item drops maxWidth that core save cannot reproduce');
$assert(! str_contains($sizedListItem['innerHTML'], 'max-width:'), 'core/list-item saved markup omits unsupported max-width');
$assert(str_contains($sizedListItem['innerHTML'], 'padding-bottom:43.646px'), 'core/list-item retains supported spacing styles');

$galleryImages = array(
    $factory->create('core/image', array('url' => '/one.jpg', 'alt' => 'One')),
    $factory->create('core/image', array('url' => '/two.jpg', 'alt' => 'Two')),
);
$defaultGallery = $factory->create('core/gallery', array('className' => 'source-gallery'), $galleryImages);
$assert(str_contains($defaultGallery['innerHTML'], 'class="wp-block-gallery has-nested-images columns-default is-cropped source-gallery"'), 'core/gallery emits core default structural classes');

$uncroppedGallery = $factory->create('core/gallery', array('columns' => 3, 'imageCrop' => false), $galleryImages);
$assert(str_contains($uncroppedGallery['innerHTML'], 'columns-3'), 'core/gallery emits its explicit column class');
$assert(! str_contains($uncroppedGallery['innerHTML'], 'is-cropped'), 'core/gallery respects disabled image cropping');

$borderedImage = $factory->create('core/image', array(
    'url' => '/bordered.jpg',
    'alt' => 'Bordered',
    'className' => 'source-image',
    'style' => array('border' => array('color' => '#ffffff', 'style' => 'solid')),
));
$assert(str_contains($borderedImage['innerHTML'], '<figure class="wp-block-image source-image blocks-engine-image"><img'), 'core/image omits metadata-skipped border classes from its canonical markup');
$assert(! str_contains($borderedImage['innerHTML'], 'has-border-color') && ! str_contains($borderedImage['innerHTML'], 'border-color:#ffffff'), 'core/image does not serialize metadata-skipped border styles without a source carrier');

$defaultTable = $factory->create(
    'core/table',
    array('body' => array(array('cells' => array(array('content' => 'A')))))
);
$assert(str_contains($defaultTable['innerHTML'], '<table class="has-fixed-layout">'), 'core/table defaults to has-fixed-layout in saved markup');

$nonFixedTable = $factory->create(
    'core/table',
    array('hasFixedLayout' => false, 'body' => array(array('cells' => array(array('content' => 'A')))))
);
$assert(str_contains($nonFixedTable['innerHTML'], '<table>'), 'core/table supports explicit non-fixed layout markup');
$assert(! str_contains($nonFixedTable['innerHTML'], 'has-fixed-layout'), 'core/table explicit non-fixed layout omits has-fixed-layout');

$separator = $factory->create('core/separator');
$assert('<hr class="wp-block-separator has-alpha-channel-opacity has-css-opacity" />' === $separator['innerHTML'], 'core/separator emits generated base and opacity classes exactly');

$search = $factory->create('core/search', array('label' => 'Find', 'placeholder' => 'Docs'));
$assert('' === $search['innerHTML'], 'core/search factory output is dynamic-save empty and cannot emit static form markup');
$assert(array('') === $search['innerContent'], 'core/search innerContent is empty static content for dynamic-save validity');
$assert('<!-- wp:search {"label":"Find","placeholder":"Docs"} --><!-- /wp:search -->' === serialize_blocks(array($search)), 'core/search serialization carries only block comments and attrs');

// Guard: no emitted core block carries a raw string `style` attribute.
$styleViolations = $collectStyleViolations($canonicalStyleResult['blocks']);
$assert(array() === $styleViolations, 'core blocks must never emit a raw style string', implode('; ', $styleViolations));
$assert(! str_contains($canonicalStyleResult['serialized_blocks'], 'style="display:'), 'serialized blocks must not carry a raw display style', $canonicalStyleResult['serialized_blocks']);

// Positive: a styled heading maps to canonical typography + color.
$heading = $findBlock($canonicalStyleResult['blocks'], 'core/heading');
$assert(is_array($heading), 'styled heading block is emitted');
$assert(is_array($heading['attrs']['style'] ?? null), 'heading style is a canonical object');
assertSame('2rem', $heading['attrs']['style']['typography']['fontSize'] ?? null, 'heading font-size maps to style.typography.fontSize');
assertSame('700', $heading['attrs']['style']['typography']['fontWeight'] ?? null, 'heading font-weight maps to style.typography.fontWeight');
assertSame('#c0392b', $heading['attrs']['style']['color']['text'] ?? null, 'heading color maps to style.color.text');

// Positive: a styled paragraph maps to canonical color.
$paragraph = $findBlock($canonicalStyleResult['blocks'], 'core/paragraph');
$assert(is_array($paragraph), 'styled paragraph block is emitted');
$assert(is_array($paragraph['attrs']['style'] ?? null), 'paragraph style is a canonical object');
assertSame('#222', $paragraph['attrs']['style']['color']['text'] ?? null, 'paragraph color maps to style.color.text');
assertSame('var(--font-mono)', $paragraph['attrs']['style']['typography']['fontFamily'] ?? null, 'paragraph font-family maps to style.typography.fontFamily');
assertSame('center', $paragraph['attrs']['style']['typography']['textAlign'] ?? null, 'paragraph text-align maps to native typography text alignment');
$assert(str_contains((string) ($paragraph['innerHTML'] ?? ''), 'has-text-align-center'), 'paragraph saved markup carries native text alignment class');
$assert(str_contains((string) ($paragraph['innerHTML'] ?? ''), 'font-family:var(--font-mono)'), 'paragraph saved markup carries canonical font-family style');

// Positive + negative: display:flex maps to layout; unmappable props (position,
// inset, overflow) drop to className instead of a raw style string; the mappable
// color/padding still ride canonically.
$findBlockByClass = static function (array $blocks, string $class) use (&$findBlockByClass): ?array {
    foreach ( $blocks as $block ) {
        if ( ! is_array($block) ) {
            continue;
        }
        $classes = preg_split('/\s+/', (string) ($block['attrs']['className'] ?? '')) ?: array();
        if ( in_array($class, $classes, true) ) {
            return $block;
        }
        $found = $findBlockByClass($block['innerBlocks'] ?? array(), $class);
        if ( null !== $found ) {
            return $found;
        }
    }
    return null;
};

$hero = $findBlockByClass($canonicalStyleResult['blocks'], 'hero');
$assert(is_array($hero), 'styled container block is emitted');
$assert('core/group' === ($hero['blockName'] ?? null) && ! isset($hero['attrs']['layout']), 'display:flex routes CSS-owned layout containers to core/group without core layout support');
$assert(str_contains((string) ($hero['attrs']['className'] ?? ''), 'blocks-engine-css-owned-layout'), 'CSS-owned core groups carry the scoped neutralization marker');
$assert(str_contains((string) ($hero['attrs']['className'] ?? ''), 'hero'), 'container className is preserved for unmappable CSS');

$cachedStyleTransformer = new HtmlTransformer();
$cachedStyleFirst = $cachedStyleTransformer->transform(
    '<main><section class="hero"><p>First</p></section></main>',
    array('static_css' => '.hero{color:#111}')
)->toArray();
$cachedStyleSecond = $cachedStyleTransformer->transform(
    '<main><section class="hero"><p>Second</p></section></main>',
    array('static_css' => '.hero{color:#222}')
)->toArray();
$cachedStyleFirstHero = $findBlockByClass($cachedStyleFirst['blocks'], 'hero');
$cachedStyleSecondHero = $findBlockByClass($cachedStyleSecond['blocks'], 'hero');
assertSame('#111', $cachedStyleFirstHero['attrs']['style']['color']['text'] ?? null, 'presentation cache resolves first transform static CSS');
assertSame('#222', $cachedStyleSecondHero['attrs']['style']['color']['text'] ?? null, 'presentation cache resets between transforms');

$responsiveClassResult = (new HtmlTransformer())->transform(
    '<main><section class="responsive-panel"><p>Responsive panel</p></section></main>',
    array('static_css' => '.responsive-panel{display:flex;flex-direction:row;padding:40px 80px;color:#111}@media (max-width:800px){.responsive-panel{flex-direction:column;padding-left:16px;color:#222}}')
)->toArray();
$responsivePanel = $findBlockByClass($responsiveClassResult['blocks'], 'responsive-panel');
$assert(is_array($responsivePanel), 'responsive class-owned container block is emitted');
$assert(! isset($responsivePanel['attrs']['layout']), 'responsive class-owned layout is not frozen into block supports', json_encode($responsivePanel['attrs'] ?? array()));
$assert(! isset($responsivePanel['attrs']['style']['spacing']['padding']), 'responsive class-owned padding is not frozen into block supports', json_encode($responsivePanel['attrs'] ?? array()));
$assert(! isset($responsivePanel['attrs']['style']['color']['text']), 'responsive class-owned color is not frozen into block supports', json_encode($responsivePanel['attrs'] ?? array()));
$assert(! str_contains((string) ($responsivePanel['innerHTML'] ?? ''), 'padding-'), 'responsive class-owned padding remains stylesheet-owned', (string) ($responsivePanel['innerHTML'] ?? ''));

$responsiveInlineResult = (new HtmlTransformer())->transform(
    '<main><section class="responsive-panel" style="padding-left:12px"><p>Inline override</p></section></main>',
    array('static_css' => '.responsive-panel{padding:40px 80px}@media (max-width:800px){.responsive-panel{padding-left:16px}}')
)->toArray();
$responsiveInlinePanel = $findBlockByClass($responsiveInlineResult['blocks'], 'responsive-panel');
assertSame('12px', $responsiveInlinePanel['attrs']['style']['spacing']['padding']['left'] ?? null, 'explicit inline padding retains canonical block support priority');
$assert(! isset($responsiveInlinePanel['attrs']['style']['spacing']['padding']['right']), 'class-owned padding shorthand is not promoted beside an inline responsive override', json_encode($responsiveInlinePanel['attrs'] ?? array()));

$classOwnedFlex = $findBlockByClass($canonicalStyleResult['blocks'], 'class-owned-flex');
$assert(is_array($classOwnedFlex), 'class-owned flex container block is emitted');
$assert(! isset($classOwnedFlex['attrs']['layout']), 'class-owned flex CSS does not synthesize a WordPress layout attribute');

// A base display:none without source reveal evidence remains authored rather than
// being globally repaired into an exposed navigation state.
$nav = $findBlock($canonicalStyleResult['blocks'], 'core/navigation');
$assert(is_array($nav), 'navigation block is emitted');
$assert(! is_string($nav['attrs']['style'] ?? null), 'navigation style is never a raw string');
$navStyle = $nav['attrs']['style'] ?? array();
$assert(! (is_array($navStyle) && isset($navStyle['display'])), 'navigation must not freeze display:none');
$frozen = $canonicalStyleResult['source_reports']['html']['frozen_hidden_state'] ?? array();
$frozenPanel = array_values(array_filter($frozen, static fn (array $finding): bool => '#canonical-frozen-panel' === ($finding['editor_selector'] ?? '') && array('display:none', 'visibility:hidden', 'height:0', 'overflow:hidden') === ($finding['declarations'] ?? array())));
$assert(1 === count($frozenPanel), 'the canonical revealable panel is surfaced once with its complete recovery finding');

$editorStaticStateResult = (new HtmlTransformer())->transform(
    '<main><section id="process"><p class="reveal feature-copy">Revealed copy</p><p class="animated-copy">Animated copy</p></section></main>',
    array('static_css' => '#process{background:#111;padding:4rem}@media(max-width:600px){#process{padding:2rem}}.reveal{opacity:0;transform:translateY(2rem);transition:opacity .5s}.reveal.is-visible{opacity:1;transform:none}.animated-copy{transform:translateY(115%);animation:slide-up .9s forwards}@keyframes slide-up{to{transform:none}}')
)->toArray();
$editorStaticStateAsset = current(array_filter(
    $editorStaticStateResult['assets'] ?? array(),
    static fn (array $asset): bool => 'editor-static-state' === ($asset['source'] ?? '')
));
$assert(is_array($editorStaticStateAsset) && 'editor' === ($editorStaticStateAsset['stylesheet_target'] ?? null), 'editor static-state repair is an explicit editor-only stylesheet asset');
$editorStaticStateCss = (string) ($editorStaticStateAsset['content'] ?? '');
$assert(str_contains($editorStaticStateCss, 'animation-delay:-999999s!important') && str_contains($editorStaticStateCss, ':root .reveal.feature-copy{opacity:1!important;transform:none!important}'), 'editor static-state CSS settles authored animation and restores conversion-proven hidden content', $editorStaticStateCss);
$editorAnchorProcess = ':where\\(\\.blocks-engine-editor-anchor-process\\):not\\(#be-i-\\d+\\):where\\(:not\\(#process\\)\\)';
$assert(str_contains((string) ($editorStaticStateResult['serialized_blocks'] ?? ''), 'blocks-engine-editor-anchor-process') && 1 === preg_match('/' . $editorAnchorProcess . '\\{background:#111;padding:4rem\\}/', $editorStaticStateCss) && 1 === preg_match('/@media\\(max-width:600px\\)\\{' . $editorAnchorProcess . '\\{padding:2rem\\}\\}/', $editorStaticStateCss), 'editor static-state CSS projects authored anchor selectors onto deterministic Gutenberg wrapper classes at authored id specificity', $editorStaticStateCss);

$hiddenRichTextMarker = (new HtmlTransformer())->transform('<style>.scroll-target span{display:none}</style><div class="scroll-target"><span>Bottom of page</span></div>')->toArray();
$hiddenRichTextCss = implode("\n", array_column($hiddenRichTextMarker['assets'] ?? array(), 'content'));
$assert(str_contains((string) ($hiddenRichTextMarker['serialized_blocks'] ?? ''), 'blocks-engine-hidden-richtext-marker') && str_contains($hiddenRichTextCss, ':where(.blocks-engine-hidden-richtext-marker){display:none!important}'), 'hidden RichText selector carriers collapse their synthetic paragraph instead of adding an empty editable line');

$hiddenEmptyResult = (new HtmlTransformer())->transform(
    '<main><div class="caption" style="display:none;font-size:90%"></div>'
    . '<div id="runtime-panel" style="display:none"></div>'
    . '<div id="anchor-panel" style="display:none"></div>'
    . '<div class="responsive-panel" style="display:none"></div></main>',
    array(
        'runtime_dom_selectors' => array('#runtime-panel'),
        'static_css' => '@media (min-width:600px){.responsive-panel{display:block}}',
    )
)->toArray();
$assert(null === $findBlockByClass($hiddenEmptyResult['blocks'], 'caption'), 'inert hidden empty elements are pruned instead of becoming empty groups');
$assert(is_array($findBlockByClass($hiddenEmptyResult['blocks'], 'responsive-panel')), 'responsive-revealed hidden empty elements remain available at their visible breakpoint');
$assert(str_contains($hiddenEmptyResult['serialized_blocks'], 'id="runtime-panel"'), 'runtime-targeted hidden empty elements preserve their identifiers');
$assert(! str_contains($hiddenEmptyResult['serialized_blocks'], 'id="anchor-panel"'), 'an unreferenced hidden empty named container is pruned');

$emptyFeatureShellResult = (new HtmlTransformer())->transform(
    '<header><div class="empty-search-shell"><div class="container"><span></span></div></div>'
    . '<div class="mini-cart"></div><div class="real-search-shell"><input type="search" aria-label="Search"></div>'
    . '<div class="cart-status">2 items</div><div id="runtime-cart" class="cart"></div></header>',
    array('runtime_dom_selectors' => array('#runtime-cart'))
)->toArray();
$emptyFeatureShellSerialized = (string) ($emptyFeatureShellResult['serialized_blocks'] ?? '');
$assert(! str_contains($emptyFeatureShellSerialized, 'empty-search-shell'), 'empty search chrome and its wrapper subtree are pruned');
$assert(! str_contains($emptyFeatureShellSerialized, 'mini-cart'), 'empty cart chrome is pruned instead of becoming an empty group');
$assert(str_contains($emptyFeatureShellSerialized, '<!-- wp:search') && str_contains($emptyFeatureShellSerialized, '"className":"real-search-shell"') && str_contains($emptyFeatureShellSerialized, '"label":"Search"'), 'a bounded real search control converts to native search semantics');
$assert(str_contains($emptyFeatureShellSerialized, '2 items'), 'cart chrome carrying visible state remains authored content');
$assert(str_contains($emptyFeatureShellSerialized, 'runtime-cart'), 'runtime-bound empty cart shells remain available to their behavior owner');

$layoutFeatureShellResult = (new HtmlTransformer())->transform(
    '<header class="toolbar"><div class="empty-search-shell"></div><nav><a href="/">Home</a></nav><div class="mini-cart"></div></header>',
    array('static_css' => '.toolbar{display:flex;justify-content:space-between}.mini-cart{display:inline-block;vertical-align:middle}')
)->toArray();
$layoutFeatureShellSerialized = (string) ($layoutFeatureShellResult['serialized_blocks'] ?? '');
$assert(str_contains($layoutFeatureShellSerialized, 'empty-search-shell'), 'empty feature chrome participating in author-owned layout remains available to preserve sibling placement');
$assert(str_contains($layoutFeatureShellSerialized, 'mini-cart'), 'empty inline feature chrome with explicit vertical alignment remains available to preserve the inline baseline');

$runtimeGeometryResult = (new HtmlTransformer())->transform(
    '<main><div id="runtime-geometry" style="width:290px !important;height:62px !important"></div></main>',
    array('runtime_dom_selectors' => array('#runtime-geometry'))
)->toArray();
$findBlockByAnchor = static function (array $blocks, string $anchor) use (&$findBlockByAnchor): ?array {
    foreach ($blocks as $block) {
        if (! is_array($block)) continue;
        if ($anchor === ($block['attrs']['anchor'] ?? '')) return $block;
        $found = $findBlockByAnchor($block['innerBlocks'] ?? array(), $anchor);
        if (null !== $found) return $found;
    }
    return null;
};
$runtimeGeometryBlock = $findBlockByAnchor($runtimeGeometryResult['blocks'], 'runtime-geometry');
$runtimeGeometryCss = implode("\n", array_column(array_filter($runtimeGeometryResult['assets'], static fn (array $asset): bool => 'css' === ($asset['kind'] ?? '')), 'content'));
$assert(is_array($runtimeGeometryBlock) && 'core/group' === ($runtimeGeometryBlock['blockName'] ?? ''), 'runtime-targeted empty geometry remains represented as a Group');
$assert(! str_contains((string) ($runtimeGeometryBlock['innerHTML'] ?? ''), 'style='), 'runtime Group saved markup does not duplicate arbitrary geometry that core save cannot reproduce');
$assert(str_contains($runtimeGeometryCss, 'width:290px !important') && str_contains($runtimeGeometryCss, 'height:62px !important'), 'runtime Group geometry remains preserved by its generated carrier stylesheet');
$assert(! str_contains($runtimeGeometryCss, '!important !important'), 'runtime Group carrier emits valid priority for source-important geometry');

fwrite(STDOUT, "Canonical block style attributes contract passed.\n");

fwrite(STDOUT, "HTML-to-blocks contract passed.\n");

$bridge = new FormatBridge();

assertSame(array( 'blocks', 'html', 'markdown' ), $bridge->supportedFormats(), 'Default supported formats should be stable for adapter authors.');
assertSame(true, $bridge->supports('html'), 'Format bridge should expose adapter support checks.');
assertSame(false, $bridge->supports('xml'), 'Format bridge support checks should require a registered adapter.');
$markdownNormalizeResult = $bridge->convertResult("# Title\r\n\r\nBody\r\n", 'markdown', 'markdown')->toArray();
assertSame("# Title\n\nBody\n", $markdownNormalizeResult['documents'][0]['content'], 'Markdown line endings should normalize to LF through the result envelope.');
$htmlNormalizeResult = $bridge->convertResult('<main><h1>Hello</h1></main>', 'html', 'html')->toArray();
assertSame('<main><h1>Hello</h1></main>', $htmlNormalizeResult['documents'][0]['content'], 'HTML normalization should preserve valid HTML through the result envelope.');
$blocksNormalizeResult = $bridge->convertResult('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', 'blocks', 'blocks')->toArray();
assertSame('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', $blocksNormalizeResult['documents'][0]['content'], 'Serialized blocks should pass validation through the result envelope.');
$markdownToBlocksResult = $bridge->convertResult("# Title\n\nBody", 'markdown', 'blocks')->toArray();
assertSame('core/heading', $markdownToBlocksResult['blocks'][0]['blockName'], 'Markdown input should convert through the default markdown adapter.');
$blocksToHtmlResult = $bridge->convertResult('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', 'blocks', 'html')->toArray();
assertSame('<p>Hello</p>', $blocksToHtmlResult['documents'][0]['content'], 'Serialized blocks should render to HTML through the default blocks/html adapters.');
$markdownToHtmlResult = $bridge->convertResult("# Title\n\nBody", 'markdown', 'html')->toArray();
assertStringContains('<h1>Title</h1>', $markdownToHtmlResult['documents'][0]['content'], 'Markdown should convert directly to canonical HTML without block save-shape classes.');
assertSame(false, str_contains($markdownToHtmlResult['documents'][0]['content'], 'wp-block-heading'), 'Direct Markdown-to-HTML conversion should not round-trip through blocks.');
$htmlToMarkdownResult = $bridge->convertResult('<article><h2>Direct HTML</h2><p>Body with <strong>weight</strong>.</p></article>', 'html', 'markdown')->toArray();
assertStringContains("## Direct HTML\n\nBody with **weight**.", $htmlToMarkdownResult['documents'][0]['content'], 'HTML should convert directly to Markdown across the canonical HTML boundary.');
$blocksToMarkdownResult = $bridge->convertResult('<!-- wp:heading {"content":"Hello","level":1} --><h1>Hello</h1><!-- /wp:heading -->', 'blocks', 'markdown')->toArray();
assertStringContains('# Hello', $blocksToMarkdownResult['documents'][0]['content'], 'Serialized blocks should convert to markdown through rendered HTML.');
$htmlToBlocksResult = $bridge->convertResult('<h2>Hello</h2>', 'html', 'blocks')->toArray();
assertSame('success', $htmlToBlocksResult['status'], 'Format bridge result conversion should succeed for public default adapters.');
assertSame('blocks-engine/php-transformer/result/v1', $htmlToBlocksResult['schema'], 'Format bridge result conversion should use the shared result envelope.');
assertSame('core/heading', $htmlToBlocksResult['blocks'][0]['blockName'], 'Format bridge result conversion should expose block arrays.');
assertStringContains('<!-- wp:heading {"level":2} -->', $htmlToBlocksResult['serialized_blocks'], 'Format bridge result conversion should expose serialized blocks for block targets.');
assertSame('blocks', $htmlToBlocksResult['documents'][0]['format'], 'Format bridge result conversion should expose target document format.');
$htmlAssetResult = $bridge->convertResult('<style>.logo{display:inline-flex}</style><a class="logo" href="/"><span class="logo-mark"></span><span>Logo</span></a>', 'html', 'blocks')->toArray();
$htmlAssetCss = implode("\n", array_map(static fn (array $asset): string => 'css' === ($asset['kind'] ?? '') ? (string) ($asset['content'] ?? '') : '', $htmlAssetResult['assets'] ?? array()));
assertSame('core/paragraph', $htmlAssetResult['blocks'][0]['blockName'] ?? '', 'HTML format conversion should keep a classed-span text logo on the paragraph path.');
assertStringContains('.logo{display:inline-flex}', $htmlAssetCss, 'HTML format conversion should preserve generated author stylesheet assets.');
$inlineStyleFixture = '<section class="card"><style>.card{color:rebeccapurple}</style><style type="text/css" media="(min-width:40rem)">.card{padding:1rem}</style><h1>Card</h1></section>';
$directInlineStyleResult = (new HtmlTransformer())->transform($inlineStyleFixture)->toArray();
$artifactInlineStyleResult = (new ArtifactCompiler())->compile(array('entrypoint' => 'index.html', 'files' => array('index.html' => $inlineStyleFixture)))->toArray();
$directInlineStyleAssets = array_values(array_filter($directInlineStyleResult['assets'], static fn (array $asset): bool => 'author-css' === ($asset['source'] ?? '') && 'css' === ($asset['kind'] ?? '')));
$directInlineStyleCss = implode("\n", array_column($directInlineStyleAssets, 'content'));
assertSame(array(), array_values(array_filter($directInlineStyleResult['fallbacks'], static fn (array $fallback): bool => 'style' === ($fallback['tag'] ?? ''))), 'Direct HTML conversion collects nested CSS style elements instead of emitting unsupported fallbacks.');
assertSame(array(), array_values(array_filter($artifactInlineStyleResult['fallbacks'], static fn (array $fallback): bool => 'style' === ($fallback['tag'] ?? ''))), 'Artifact compilation keeps collected nested CSS style elements out of fallbacks.');
assertSame(true, str_contains($directInlineStyleCss, '.card{color:rebeccapurple}') && str_contains($directInlineStyleCss, '.card{padding:1rem}') && strpos($directInlineStyleCss, '.card{color:rebeccapurple}') < strpos($directInlineStyleCss, '.card{padding:1rem}'), 'Direct HTML stylesheet assets retain nested style source order.');
assertSame(true, array('both', 'both') === array_column($directInlineStyleAssets, 'stylesheet_target') && array('', '(min-width:40rem)') === array_column($directInlineStyleAssets, 'media') && array('', 'text/css') === array_column($directInlineStyleAssets, 'type'), 'Direct HTML stylesheet assets preserve media/type scope and remain applicable in frontend and editor contexts.');
assertSame(true, str_contains(implode("\n", array_column($artifactInlineStyleResult['assets'], 'content')), '.card{color:rebeccapurple}') && str_contains(implode("\n", array_column($artifactInlineStyleResult['assets'], 'content')), '.card{padding:1rem}'), 'Artifact compilation retains the same nested stylesheet content.');
assertSame('blocks-engine/php-transformer/wp-block-validity-report/v1', $htmlAssetResult['source_reports']['wp_block_validity']['schema'] ?? '', 'HTML format conversion should preserve source transformer reports.');
$strictHtmlResult = $bridge->convertResult(
    '<main><applet code="clock.class"></applet></main>',
    'html',
    'blocks',
    array('context' => array('strict' => true, 'allow_fallbacks' => false))
)->toArray();
assertSame('failed', $strictHtmlResult['status'], 'Strict unsupported HTML conversion should remain failed through the format bridge.');
assertSame(count($strictHtmlResult['diagnostics']), $strictHtmlResult['metrics']['diagnostic_count'], 'HTML bridge diagnostics metric should include the completion diagnostic.');
assertSame($strictHtmlResult['metrics'], $strictHtmlResult['source_reports']['conversion_report']['metrics'], 'HTML bridge conversion-report metrics should match top-level metrics.');
$nestedHtml = '<main><h2>Nested</h2><p>Content</p></main>';
$nestedHtmlTransformerResult = ( new HtmlTransformer() )->transform($nestedHtml)->toArray();
$nestedHtmlBridgeResult = $bridge->convertResult($nestedHtml, 'html', 'blocks')->toArray();
$assert($nestedHtmlBridgeResult['metrics']['block_count'] > count($nestedHtmlBridgeResult['blocks']), 'HTML bridge metrics should recursively count nested blocks.');
assertSame($nestedHtmlTransformerResult['metrics']['block_count'], $nestedHtmlBridgeResult['metrics']['block_count'], 'HTML bridge should preserve the transformer recursive block count.');
$unsupportedSourceResult = $bridge->convertResult('<p>Hello</p>', 'xml', 'html')->toArray();
assertSame('failed', $unsupportedSourceResult['status'], 'Unsupported source formats should fail through diagnostics.');
assertSame('unsupported_source_format', $unsupportedSourceResult['diagnostics'][0]['code'], 'Unsupported source diagnostics should identify the source format.');
$unsupportedTargetResult = $bridge->convertResult('<p>Hello</p>', 'html', 'xml')->toArray();
assertSame('failed', $unsupportedTargetResult['status'], 'Unsupported target formats should fail through diagnostics.');
assertSame('unsupported_target_format', $unsupportedTargetResult['diagnostics'][0]['code'], 'Unsupported target diagnostics should identify the target format.');
assertThrows(static fn () => $bridge->normalize('<!-- wp:paragraph /-->', 'markdown'), 'Declared markdown content contains serialized block comments.');
assertThrows(static fn () => $bridge->normalize("# Title\n<p>Hello</p>", 'html'), 'Declared HTML content contains markdown markers.');
$codeHtml = "<style>\n* { margin: 0; }\n</style><script>\n/* Clock\n * Docs: https://example.com\n */\n</script><!--\n- note\n--><pre>\n# shell\n</pre><p>Hello</p>";
assertSame($codeHtml, $bridge->normalize($codeHtml, 'html'), 'Code inside comments, script, style and pre should not read as HTML markdown markers.');
assertThrows(static fn () => $bridge->normalize('<p>Hello</p>', 'blocks'), 'Declared blocks content does not contain serialized block comments.');
assertThrows(static fn () => $bridge->normalize('<!-- wp:paragraph --><p>Hello</p>', 'blocks'), 'Serialized block markup contains an unclosed block comment.');
assertThrows(static fn () => $bridge->normalize('<!-- wp:paragraph --><p>Hello</p><!-- /wp:heading -->', 'blocks'), 'Mismatched serialized block closing comment.');
assertThrows(static fn () => $bridge->convert('<p>Hello</p>', 'html', 'xml'), 'No format adapter is registered for format "xml".');

$bridge->registerAdapter(new class implements FormatAdapterInterface {
    public function slug(): string
    {
        return 'plain';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function toBlocks(string $content, array $options = array()): array
    {
        return array(
            array(
                'blockName'    => 'core/paragraph',
                'attrs'        => array(),
                'innerBlocks'  => array(),
                'innerHTML'    => '<p>' . $content . '</p>',
                'innerContent' => array( '<p>' . $content . '</p>' ),
            ),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    public function fromBlocks(array $blocks, array $options = array()): string
    {
        return 'plain output';
    }

    public function detect(string $content): bool
    {
        return '' !== trim($content);
    }
});

assertSame(array( 'blocks', 'html', 'markdown', 'plain' ), $bridge->supportedFormats(), 'Registered adapters should extend supported formats.');
$plainResult = $bridge->convertResult('<p>Hello</p>', 'html', 'plain')->toArray();
assertSame('plain output', $plainResult['documents'][0]['content'], 'Conversion stubs should hand block pivot to registered target adapters.');

$optionCalls = array();
$bridge->registerAdapter(new class($optionCalls) implements FormatAdapterInterface {
    /**
     * @param array<int, array<string, mixed>> $calls
     */
    public function __construct(private array &$calls)
    {
    }

    public function slug(): string
    {
        return 'optioned';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function toBlocks(string $content, array $options = array()): array
    {
        $this->calls[] = array('method' => 'toBlocks', 'options' => $options);

        return array(
            'sparse-key' => array(
                'blockName'    => 'core/paragraph',
                'attrs'        => array('content' => $options['marker'] ?? ''),
                'innerBlocks'  => array(),
                'innerHTML'    => '<p>' . $content . '</p>',
                'innerContent' => array('<p>' . $content . '</p>'),
            ),
        );
    }

    /**
     * @param array<int|string, array<string, mixed>> $blocks
     */
    public function fromBlocks(array $blocks, array $options = array()): string
    {
        $this->calls[] = array('method' => 'fromBlocks', 'options' => $options, 'block_keys' => array_keys($blocks));

        return (string) ($options['marker'] ?? '');
    }

    public function detect(string $content): bool
    {
        return '' !== trim($content);
    }
});

$optionedBlocks = $bridge->toBlocks('Optioned', 'optioned', array('marker' => 'forwarded'));
assertSame(array(0), array_keys($optionedBlocks), 'FormatBridge::toBlocks should return list-shaped block arrays.');
$optionedResult = $bridge->convertResult('Optioned', 'optioned', 'plain', array('marker' => 'forwarded'))->toArray();
assertSame('forwarded', $optionedResult['blocks'][0]['attrs']['content'], 'convertResult should forward options to source adapters.');
assertSame(2, count($optionCalls), 'convertResult should not call source adapters more than once after explicit toBlocks use.');
assertSame('toBlocks', $optionCalls[1]['method'], 'convertResult should use the source adapter directly for the block pivot.');
assertSame(array('marker' => 'forwarded'), $optionCalls[1]['options'], 'convertResult should preserve option arrays.');

$contextualBridgeResult = $bridge->convertResult(
    '<h2>Context</h2>',
    'html',
    'blocks',
    array(
        'context' => array(
            'strict'          => true,
            'allow_fallbacks' => false,
        ),
        'provenance' => array(
            'source' => 'fixture:format-bridge',
            'scope'  => 'contract-test',
        ),
    )
)->toArray();
assertSame(array('strict' => true, 'allow_fallbacks' => false), $contextualBridgeResult['context'], 'convertResult should expose normalized context flags.');
assertSame('fixture:format-bridge', $contextualBridgeResult['provenance'][0]['source'], 'convertResult should expose generic provenance source metadata.');
assertSame('contract-test', $contextualBridgeResult['provenance'][0]['scope'], 'convertResult should expose generic provenance scope metadata.');

$descriptionListArtifact = ( new ArtifactCompiler() )->compile(array(
    'site' => array( 'slug' => 'description-lists' ),
    'files' => array(
        'index.html' => '<main><dl><dt>Home</dt><dd>Primary</dd></dl></main>',
        'contact.html' => '<main><dl><dt>Office</dt><dd>North Hall</dd></dl></main>',
        'about.html' => '<main><dl><dt>Office</dt><dd>North Hall</dd></dl></main>',
    ),
))->toArray();
$descriptionListPayload = $descriptionListArtifact['source_reports']['companion_plugin_payload'] ?? array();
$descriptionListBlocks = $descriptionListPayload['blocks'] ?? array();
$assert(1 === count($descriptionListBlocks), 'multi-page description lists project one deduplicated companion definition');
$assert('ssi-description-lists/description-list' === ($descriptionListBlocks[0]['block_json']['name'] ?? null), 'companion payload projects the generated description-list block metadata under the site-derived namespace');
$assert(str_contains((string) ($descriptionListBlocks[0]['assets']['index.js'] ?? ''), 'registerBlockType'), 'companion payload projects the installable editor asset');
$assert(array( 'index.js' => array( 'wp-blocks', 'wp-block-editor', 'wp-element' ) ) === ($descriptionListBlocks[0]['script_dependencies'] ?? null), 'description-list companion dependency metadata survives payload compilation');
$assert('semantic-description-list' === ($descriptionListArtifact['source_reports']['gutenberg_gaps'][0]['id'] ?? null), 'multi-page artifacts aggregate the Gutenberg gap once');
$assert('https://github.com/WordPress/gutenberg/pull/20760' === ($descriptionListArtifact['source_reports']['gutenberg_gaps'][0]['references'][1] ?? null), 'gap diagnostic records the stalled Gutenberg implementation context');

$accessibleLink = ( new HtmlTransformer() )->transform(
    '<main><a class="button whatsapp-link" href="https://wa.me/15551234567" target="_blank" rel="noreferrer" role="button" data-cta data-kind="primary-action" aria-describedby="contact-help" aria-label="Contactar por WhatsApp"><svg aria-hidden="true"><path d="M0 0h1v1z"></path></svg><span>Crème 東京</span></a></main>'
)->toArray();
$accessibleLinkBlock = $accessibleLink['blocks'][0] ?? array();
$accessibleLinkAttrs = $accessibleLinkBlock['attrs'] ?? array();
$accessibleLinkDefinition = $accessibleLink['source_reports']['generated_blocks'][0] ?? array();
$accessibleLinkMarkup = (string) ($accessibleLink['serialized_blocks'] ?? '');
$assert(
    'custom/accessible-link' === ($accessibleLinkBlock['blockName'] ?? '')
    && 'https://wa.me/15551234567' === ($accessibleLinkAttrs['href'] ?? '')
    && 'Contactar por WhatsApp' === ($accessibleLinkAttrs['accessibleLabel'] ?? '')
    && str_starts_with((string) ($accessibleLinkAttrs['content'] ?? ''), '<img')
    && str_contains((string) ($accessibleLinkAttrs['content'] ?? ''), '<span>Crème 東京</span>')
    && 'button' === ($accessibleLinkAttrs['sourceAttributes']['role'] ?? '')
    && '' === ($accessibleLinkAttrs['sourceAttributes']['data-cta'] ?? null)
    && 'primary-action' === ($accessibleLinkAttrs['sourceAttributes']['data-kind'] ?? '')
    && 'contact-help' === ($accessibleLinkAttrs['sourceAttributes']['aria-describedby'] ?? '')
    && str_contains((string) ($accessibleLinkBlock['innerHTML'] ?? ''), 'data-cta=""')
    && 'noreferrer' === ($accessibleLinkAttrs['rel'] ?? '')
    && ! str_contains($accessibleLinkMarkup, '<!-- wp:html')
    && array() === ($accessibleLink['fallbacks'] ?? array())
    && 'custom/accessible-link' === ($accessibleLinkDefinition['block_json']['name'] ?? ''),
    'A stylable link with a distinct accessible name becomes an editable typed companion with separate URL, accessible label, visible content, and materialized icon content instead of an HTML fallback.'
);

fwrite(STDOUT, "Format bridge scaffold passed.\n");

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ( $expected !== $actual ) {
        fwrite(STDERR, $message . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function assertContains(mixed $needle, array $haystack, string $message): void
{
    if ( ! in_array($needle, $haystack, true) ) {
        fwrite(STDERR, $message . "\nNeedle: " . var_export($needle, true) . "\nHaystack: " . var_export($haystack, true) . "\n");
        exit(1);
    }
}

function assertStringContains(string $needle, string $haystack, string $message): void
{
    if ( ! str_contains($haystack, $needle) ) {
        fwrite(STDERR, $message . "\nNeedle: " . var_export($needle, true) . "\nHaystack: " . var_export($haystack, true) . "\n");
        exit(1);
    }
}

function assertThrows(callable $callback, string $expectedMessage): void
{
    try {
        $callback();
    } catch ( \InvalidArgumentException $exception ) {
        if ( $expectedMessage === $exception->getMessage() ) {
            return;
        }

        fwrite(STDERR, "Unexpected exception message.\n");
        fwrite(STDERR, 'Expected: ' . $expectedMessage . "\n");
        fwrite(STDERR, 'Actual: ' . $exception->getMessage() . "\n");
        exit(1);
    }

    fwrite(STDERR, 'Expected exception: ' . $expectedMessage . "\n");
    exit(1);
}
