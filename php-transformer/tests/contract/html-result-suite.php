<?php
declare(strict_types=1);

// Contract suite: shared setup ($assert, $compiler, assertion helpers) comes from the runner.
require __DIR__ . '/support/Runner.php';

use Automattic\BlocksEngine\PhpTransformer\Contract\TransformerResult;
use Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\HtmlTransformer;

$assertInvalidCanonicalEnvelope = static function (array $result, string $expectedMessage, string $message, bool $requireMaterializationPlan = false) use ($assert): void {
    try {
        TransformerResult::assertCanonicalEnvelope($result, $requireMaterializationPlan);
    } catch ( \InvalidArgumentException $exception ) {
        $assert(str_contains($exception->getMessage(), $expectedMessage), $message, $exception->getMessage());
        return;
    }

    $assert(false, $message, 'Canonical envelope validation unexpectedly passed.');
};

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

assertSame('core/group', $result['blocks'][0]['blockName'], 'main wrapper should preserve multiple supported child blocks in a group.');
assertSame('core/heading', $result['blocks'][0]['innerBlocks'][0]['blockName'], 'h1 should convert to a heading block.');
assertSame(1, $result['blocks'][0]['innerBlocks'][0]['attrs']['level'], 'h1 level should be preserved.');
assertSame('core/paragraph', $result['blocks'][0]['innerBlocks'][1]['blockName'], 'p should convert to a paragraph block.');
assertSame('core/list', $result['blocks'][1]['blockName'], 'ul should convert to a list block.');
assertSame('core/list-item', $result['blocks'][1]['innerBlocks'][0]['blockName'], 'li should convert to list-item blocks.');

assertContains('html_to_blocks_core_slice', array_column($result['diagnostics'], 'code'), 'expanded core-slice conversion diagnostic should be present.');
assertSame('html', $result['provenance'][0]['source_format'], 'source provenance should identify HTML input.');
assertSame(strlen($fixture . "\n<ul><li>One</li><li><strong>Two</strong></li></ul><canvas>Fallback</canvas>"), $result['metrics']['input_bytes'], 'HTML metrics should expose input bytes.');
assertSame(strlen($result['serialized_blocks']), $result['metrics']['output_bytes'], 'HTML metrics should expose output bytes.');
assertSame(7, $result['metrics']['block_count'], 'HTML metrics should count nested blocks and the typed canvas.');
assertSame(0, $result['metrics']['fallback_count'], 'HTML metrics should not count non-runtime canvas as a runtime fallback.');
assertSame(count($result['diagnostics']), $result['metrics']['diagnostic_count'], 'HTML metrics should expose diagnostic count.');
$assert(is_float($result['metrics']['transform_duration_ms'] ?? null), 'HTML metrics expose transform duration', get_debug_type($result['metrics']['transform_duration_ms'] ?? null) . ' ' . var_export($result['metrics']['transform_duration_ms'] ?? null, true));

if ( ! str_contains($result['serialized_blocks'], '<!-- wp:heading {"level":1} -->') ) {
    fwrite(STDERR, "Serialized blocks did not include the expected heading block.\n");
    exit(1);
}

fwrite(STDOUT, "html-result contract passed.\n");
