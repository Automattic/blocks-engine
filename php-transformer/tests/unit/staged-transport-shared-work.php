<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\PayloadReader;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$get = static fn (object $owner, string $name) => (new ReflectionProperty($owner, $name))->getValue($owner);
$glyphInspections = static fn (ArtifactCompiler $compiler): int => $get($get($compiler, 'assets'), 'glyphColorInspectionCount');
$reader = new class implements PayloadReader {
    public array $payloads = array();
    public function read(array $reference): string { return $this->payloads[$reference['id']]; }
};
$artifact = array('entrypoints' => array('page-0.html'), 'files' => array());
$add = static function (string $path, string $bytes) use (&$artifact, $reader): void {
    $reader->payloads[$path] = $bytes;
    $artifact['files'][] = array('path' => $path, 'payload_reference' => array(
        'schema' => 'blocks-engine/payload-reference/v1',
        'id' => $path, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
    ));
};
$add('site.css', ':root{--shared-tone:teal}main{color:#123}');
$add('parts/header.html', '<header><p>Shared header</p></header>');
for ($i = 0; $i < 4; ++$i) {
    $tone = 0 === $i % 2 ? 'var(--shared-tone)' : 'navy';
    $add("page-$i.html", '<!doctype html><html><head><link rel="stylesheet" href="site.css"><style>.page-' . $i . '{padding:1rem;color:' . $tone . '}</style></head><body><!--#include virtual="/parts/header.html" --><main class="page-' . $i . '"><h1>Page ' . $i . '</h1><img src="a.png"></main></body></html>');
}
// A large shared text file (such as a capture report) is referenced, not copied
// into the serialized plan: workers read it through the reader.
$report = json_encode(array('rows' => array_fill(0, 4000, array('class' => 'report-row', 'note' => str_repeat('measured ', 8)))), JSON_THROW_ON_ERROR);
$add('report.json', $report);
// Duplicate raw content must be inspected only once, even under different paths.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWQAAAABJRU5ErkJggg==');
$add('a.png', $png);
$add('b.png', $png);
$compiler = new ArtifactCompiler();
$shared = $compiler->prepareShared($artifact, $reader);
$assert(1 === $glyphInspections($compiler), 'Shared preparation inspects each raw image hash once.');
$assert(1 === count($shared['shared_reduction']['glyph_colors'] ?? array()), 'Portable shared reduction contains one glyph result per hash.');
$assert(in_array(array('file' => 'report.json'), $shared['analysis']['site_selector_evidence'], true), 'The shared report remains available as selector evidence by path.');
$planBytes = strlen(json_encode($shared, JSON_THROW_ON_ERROR));
$assert($planBytes < strlen($report), sprintf('The serialized shared plan names unchanged shared text by reference instead of copying it (%d plan bytes, %d report bytes).', $planBytes, strlen($report)));
$before = $get($compiler, 'stagePartitionCount');
$plans = $compiler->preparePages($artifact, $shared, $reader);
$assert(4 === count($plans), 'Batch preparation returns all four page plans.');
$assert(1 === $get($compiler, 'stagePartitionCount') - $before, 'Reference batch normalizes/projects the whole artifact once, not once per page.');
foreach ($plans as $id => $plan) {
    $single = $compiler->preparePage($artifact, $shared, $id, $reader);
    $assert($plan === $single, 'Batch plan is byte-identical to single-page preparation: ' . $id);
}

// A new compiler models a worker that receives only serialized plans.
$shared = json_decode(json_encode($shared, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$worker = new ArtifactCompiler();
$receipts = array();
$sharedPruner = null;
$sharedTrees = null;
foreach ($plans as $id => $plan) {
    $receipts += $worker->compilePreparedPages($shared, array($plan), $reader);
    $css = implode('', array_column($receipts[$id]['compiled_documents'][$id]['author_stylesheet_projections'], 'content'));
    $keepsTone = in_array($id, array('page-0.html', 'page-2.html'), true);
    $assert($keepsTone === str_contains($css, '--shared-tone:teal'), 'Only the current page’s inline property readers affect its projection.');
    $analysis = $get($worker, 'workerAnalysis');
    $pruner = $get($analysis, 'selectorPruner');
    $trees = $get($analysis, 'boxTrees');
    $sharedPruner ??= $pruner;
    $sharedTrees ??= $trees;
    $assert(null !== $pruner && $sharedPruner === $pruner, 'Singleton batches reuse the same site selector analysis.');
    $assert(null !== $trees && $sharedTrees === $trees, 'Singleton batches reuse the same shared sidecar index.');
}
$assert(0 === $glyphInspections($worker), 'Separate worker reuses portable colours across multiple compilePreparedPages calls.');

// An in-process host can compose without a reader after compiling this exact
// plan. Retain only the verified files, not the page analysis.
$sameInstanceOutput = $worker->compose($shared, $receipts)->toArray();
$assert(null === $get($worker, 'workerAnalysis') && null === $get($worker, 'verifiedWorkerPlan'), 'Composition releases worker-scoped page analysis.');
$worker->compilePreparedPages($shared, array($plans['page-0.html']), $reader);
$assert(null !== $get($worker, 'workerAnalysis'), 'A later page batch rebuilds the released memo.');

$tampered = $shared;
$tampered['analysis']['site_selector_evidence'][] = 'forged';
try {
    $worker->compilePreparedPages($tampered, array(), $reader);
    throw new RuntimeException('A warm worker accepted altered evidence under the original digest.');
} catch (InvalidArgumentException) {
    // Plan validation must not use the claimed digest alone as a cache key.
}

// Simulate a pre-extension v1 plan. It remains valid, and its worker must carry
// the in-memory memo across calls. Rebind only transport identity for comparison.
$legacy = $shared;
unset($legacy['shared_reduction']['glyph_colors']);
$invoke = static fn (string $method, array $value) => (new ReflectionMethod(ArtifactCompiler::class, $method))->invoke($compiler, $value);
$legacy['shared_reduction_digest'] = $invoke('planDigest', $legacy['shared_reduction']);
$legacy['digest'] = $invoke('planDigest', $invoke('sharedPlanDigestInput', $legacy));
$invalid = $shared;
$invalid['shared_reduction']['glyph_colors'] = array('not-a-hash' => array('color' => '', 'undecodable' => false));
$invalid['shared_reduction_digest'] = $invoke('planDigest', $invalid['shared_reduction']);
$invalid['digest'] = $invoke('planDigest', $invoke('sharedPlanDigestInput', $invalid));
try {
    (new ArtifactCompiler())->compilePreparedPages($invalid, array(), $reader);
    throw new RuntimeException('Malformed digest-bound glyph cache was accepted.');
} catch (InvalidArgumentException) {
    // The optional v1 extension is validated, not merely digest checked.
}
$legacyWorker = new ArtifactCompiler();
$legacyReceipts = array();
foreach ($plans as $id => $plan) {
    $plan['shared_digest'] = $legacy['digest'];
    $plan['digest'] = $invoke('planDigest', $invoke('pagePlanDigestInput', $plan));
    $receipt = $legacyWorker->compilePreparedPages($legacy, array($plan), $reader)[$id];
    // Reuse the first call (already cold) and compare against fresh workers
    // for the remaining receipts, without a second compile of the first page.
    if (array() === $legacyReceipts) {
        $legacyReceipts[$id] = $receipt;
    } else {
        $coldWorker = new ArtifactCompiler();
        $legacyReceipts[$id] = $coldWorker->compilePreparedPages($legacy, array($plan), $reader)[$id];
        $assert(1 === $glyphInspections($coldWorker), 'Each fresh legacy worker inspects the image again.');
    }
    $expected = $receipts[$id];
    foreach (array('digest', 'shared_digest', 'shared_reduction_digest') as $key) {
        unset($receipt[$key], $expected[$key]);
    }
    unset($receipt['work']['compile_duration_ms'], $expected['work']['compile_duration_ms'], $receipt['work']['step_timings'], $expected['work']['step_timings']);
    $assert($receipt === $expected, 'Glyph cache does not change receipt content: ' . $id);
}
$assert(1 === $glyphInspections($legacyWorker), 'Legacy-plan worker memo survives separate batch calls.');
$beforeOutput = (new ArtifactCompiler())->compose($legacy, $legacyReceipts, $reader)->toArray();
$afterOutput = (new ArtifactCompiler())->compose($shared, $receipts, $reader)->toArray();
$assert($sameInstanceOutput['source_reports']['wordpress_site_plan'] === $afterOutput['source_reports']['wordpress_site_plan'], 'Same-instance composition without a reader matches fresh composition with a reader.');
$assert($beforeOutput['source_reports']['wordpress_site_plan'] === $afterOutput['source_reports']['wordpress_site_plan'], 'Composed site plans are byte-identical.');
echo "Shared work regression passed.\n";
