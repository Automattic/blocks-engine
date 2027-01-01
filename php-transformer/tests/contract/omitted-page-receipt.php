<?php
declare(strict_types=1);

/**
 * A non-entrypoint page that fails with a representability (non-integrity)
 * error is dropped and named in the plan; the rest of the site compiles. The
 * entrypoint, integrity errors and identity failures keep failing closed, and
 * whole and staged compilation agree.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\ArtifactCompiler;
use Automattic\BlocksEngine\PhpTransformer\ArtifactCompiler\FileOwnership;
use Automattic\BlocksEngine\PhpTransformer\Path\ArtifactPath;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\DocumentIdentityException;
use Automattic\BlocksEngine\PhpTransformer\WordPressSitePlan\WordPressSitePlan;

$assert = static function (bool $condition, string $message): void {
    if ( ! $condition ) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};
$throws = static function (callable $run, string $class): bool {
    try {
        $run();
    } catch ( Throwable $error ) {
        return $error instanceof $class;
    }
    return false;
};
$failing = static fn (string $path, Throwable $error): Closure => static function (string $sourcePath, string $scope) use ($path, $error): void {
    if ( $sourcePath === $path && 'artifact-shared-shell' !== $scope ) {
        throw $error;
    }
};
$omittedOf = static fn (array $plan): array => array_values(array_filter($plan['diagnostics'] ?? array(), static fn (array $diagnostic): bool => 'page_compile_omitted' === ($diagnostic['code'] ?? null)));
$stagedCompile = static function (ArtifactCompiler $compiler, array $artifact): array {
    $shared = $compiler->prepareShared($artifact);
    $receipts = $compiler->compilePreparedPages($shared, $compiler->preparePages($artifact, $shared));
    return array($compiler->compose($shared, $receipts)->toArray(), $receipts, $shared);
};

$artifact = array(
    'entrypoint' => 'index.html',
    'files' => array(
        'index.html' => '<!doctype html><html><head><title>Home</title></head><body><main><h1>Home</h1><p><a href="about.html">About</a> <a href="pricing.html">Pricing</a></p></main></body></html>',
        'about.html' => '<!doctype html><html><head><title>About</title></head><body><main><h1>About</h1><p><a href="index.html">Home</a> <a href="pricing.html">Pricing</a></p></main></body></html>',
        'pricing.html' => '<!doctype html><html><head><title>Pricing</title></head><body><main><h1>Pricing</h1><p><a href="index.html">Home</a></p></main></body></html>',
    ),
);
$withSource = $artifact + array('provenance' => array('source_url' => 'https://example.test/site/'));
$representability = new InvalidArgumentException('Form layout graph exceeds its node limit.');

// The control: no failure, no omission.
$whole = (new ArtifactCompiler())->compile($artifact)->toArray();
$assert(array() === $omittedOf($whole['source_reports']['wordpress_site_plan']) && 3 === count($whole['source_reports']['wordpress_site_plan']['pages']), 'Without a failure all three pages compile and none is omitted.');

// 1. One non-entry page fails: success_with_warnings with exactly that page omitted.
$result = (new ArtifactCompiler(beforeDocumentTransform: $failing('pricing.html', $representability)))->compile($withSource)->toArray();
$plan = $result['source_reports']['wordpress_site_plan'] ?? null;
$assert(is_array($plan) && 'success_with_warnings' === $result['status'] && 'success_with_warnings' === $plan['quality']['status'], 'A page-scoped representability failure compiles to success_with_warnings: ' . json_encode($result['status']));
$planned = array_column($plan['pages'], 'source_path');
sort($planned);
$assert(array('about.html', 'index.html') === $planned, 'Only the two healthy pages stay in the plan: ' . json_encode($planned));
$omitted = $omittedOf($plan);
$assert(1 === count($omitted), 'The plan names exactly one omitted page.');
$row = $omitted[0];
$assert('warning' === $row['severity'] && 'page' === $row['unit'] && 'pricing.html' === $row['source_path'] && 'page_compile_representability_limit' === $row['reason_code'] && 'Form layout graph exceeds its node limit.' === $row['message'], 'The omitted page record carries source_path, reason_code and message: ' . json_encode($row));
$assert(array() === array_filter($result['diagnostics'], static fn (array $diagnostic): bool => 'error' === ($diagnostic['severity'] ?? '')), 'The omission adds no error diagnostic.');
$assert(!isset($result['source_reports']['wordpress_site_plan_diagnostics']), 'The omission is not a plan failure.');

// 2. Links to the omitted page are handled like any other unresolved local link.
$markup = array_column($plan['pages'], 'canonical_block_markup', 'source_path');
$assert(!str_contains($markup['index.html'], 'href="/pricing"') && !str_contains($markup['about.html'], 'href="/pricing"'), 'No page keeps a local route to the omitted page.');
$assert(str_contains($markup['index.html'], 'href="https://example.test/site/pricing.html"'), 'A link to the omitted page resolves against the recorded source site.');
$links = array_values(array_filter($plan['diagnostics'], static fn (array $diagnostic): bool => 'wordpress_site_plan_unresolved_navigation_link' === ($diagnostic['code'] ?? null) && 'pricing.html' === ($diagnostic['value'] ?? null)));
$assert(2 === count($links) && 'warning' === $links[0]['severity'], 'Each page linking to the omitted page records an unresolved-link finding: ' . json_encode($links));
$assert(array() === array_filter($plan['routes'] ?? array(), static fn (array $route): bool => 'pricing.html' === ($route['source_path'] ?? null)), 'The omitted page owns no route.');
WordPressSitePlan::assertValid($plan);

// 3. Staged compilation records the same omission, in the receipt and in the plan.
// (Staged transport does not carry the source URL, so compare like with like.)
$plan = (new ArtifactCompiler(beforeDocumentTransform: $failing('pricing.html', $representability)))->compile($artifact)->toArray()['source_reports']['wordpress_site_plan'];
[$staged, $receipts, $shared] = $stagedCompile(new ArtifactCompiler(beforeDocumentTransform: $failing('pricing.html', $representability)), $artifact);
$assert('success_with_warnings' === $staged['status'], 'Staged compilation of the same site is success_with_warnings: ' . json_encode($staged['status']));
$assert($plan === $staged['source_reports']['wordpress_site_plan'], 'Whole and staged compilation produce the same plan with the same omitted set.');
$receiptOmitted = array();
foreach ( $receipts as $receipt ) {
    foreach ( $receipt['terminal_reduction']['omitted_pages'] ?? array() as $page ) {
        $receiptOmitted[] = $page;
        $assert(array() === $receipt['compiled_documents'] && array() === $receipt['owned_document_paths'], 'A receipt that omitted its page owns no compiled document.');
    }
}
$assert(array(array('source_path' => 'pricing.html', 'reason_code' => 'page_compile_representability_limit', 'message' => 'Form layout graph exceeds its node limit.')) === $receiptOmitted, 'Exactly one receipt names the omitted page: ' . json_encode($receiptOmitted));
$assert(3 === count($receipts), 'Every page keeps one receipt, so a consumer still holds one per frozen page.');
// Without a recorded source URL the links to the omitted page are neutralized, still as findings.
$stagedPlan = $staged['source_reports']['wordpress_site_plan'];
$stagedMarkup = array_column($stagedPlan['pages'], 'canonical_block_markup', 'source_path');
$neutralized = array_values(array_filter($stagedPlan['diagnostics'], static fn (array $diagnostic): bool => 'wordpress_site_plan_unresolved_navigation_link' === ($diagnostic['code'] ?? null) && 'pricing.html' === ($diagnostic['value'] ?? null) && 'neutralized' === ($diagnostic['resolution'] ?? null)));
$assert(2 === count($neutralized) && !str_contains($stagedMarkup['index.html'], 'pricing') && !str_contains($stagedMarkup['about.html'], 'pricing'), 'Without a source URL every link to the omitted page is neutralized and reported: ' . json_encode($neutralized));

// 3b. The importer's shape: one fresh worker per page, receipts serialized
// between processes, composition by a compiler that never saw a failure.
$hook = $failing('pricing.html', $representability);
$workerShared = (new ArtifactCompiler())->prepareShared($artifact);
$workerReceipts = array();
foreach ( (new ArtifactCompiler())->preparePages($artifact, $workerShared) as $pageId => $pagePlan ) {
    $batch = (new ArtifactCompiler(beforeDocumentTransform: $hook))->compilePreparedPages(json_decode(json_encode($workerShared), true), array(json_decode(json_encode($pagePlan), true)));
    $assert(array($pageId) === array_keys($batch), "A worker returns exactly the receipt it was asked for ({$pageId}).");
    $workerReceipts[$pageId] = json_decode(json_encode($batch[$pageId]), true);
}
$workerResult = (new ArtifactCompiler())->compose($workerShared, array_values($workerReceipts));
$assert('success_with_warnings' === $workerResult->status && $plan === $workerResult->toArray()['source_reports']['wordpress_site_plan'], 'Per-page workers with serialized receipts compose the same plan as whole compilation.');
$compact = $workerResult->toCompactWordPressSitePlanView();
$assert(array(array('pricing.html', 'page_compile_representability_limit')) === array_map(static fn (array $row): array => array($row['source_path'], $row['reason_code']), $omittedOf($compact['wordpress_site_plan'])), 'The compact site plan view an importer persists carries the omitted set.');

// 4. A receipt cannot omit the entrypoint, a page another receipt compiled,
// or a page another receipt already omitted.
$compiler = new ArtifactCompiler();
// Re-seal each forged receipt so only the omission itself is under test.
$digestInput = new ReflectionMethod(ArtifactCompiler::class, 'pagePlanDigestInput');
$digest = new ReflectionMethod(ArtifactCompiler::class, 'planDigest');
$forge = static function (array $receipts, string $pageId, string $omittedPath) use ($compiler, $digestInput, $digest): array {
    $receipts[$pageId]['terminal_reduction']['omitted_pages'] = array(array('source_path' => $omittedPath, 'reason_code' => 'x', 'message' => 'x'));
    $receipts[$pageId]['digest'] = $digest->invoke($compiler, $digestInput->invoke($compiler, $receipts[$pageId]));
    return $receipts;
};
foreach ( array(
    'the entrypoint' => array($forge($receipts, 'index.html', 'index.html'), 'cannot omit the entrypoint'),
    'a page another receipt compiled' => array($forge($receipts, 'index.html', 'about.html'), 'undeclared or still compiled'),
    'a page that is not in the artifact' => array($forge($receipts, 'index.html', 'missing.html'), 'undeclared or still compiled'),
    'a page already omitted' => array($forge($receipts, 'index.html', 'pricing.html'), 'more than one omission'),
) as $case => [$forged, $reason] ) {
    try {
        $compiler->compose($shared, $forged);
        $assert(false, "A forged receipt that omits {$case} is rejected.");
    } catch ( InvalidArgumentException $error ) {
        $assert(str_contains($error->getMessage(), $reason), "A forged receipt that omits {$case} is rejected for that reason: " . $error->getMessage());
    }
}

// 5. The same failure on the entrypoint still fails, whole and staged.
$entryFailure = $failing('index.html', $representability);
$assert($throws(static fn () => (new ArtifactCompiler(beforeDocumentTransform: $entryFailure))->compile($artifact), InvalidArgumentException::class), 'A representability failure on the entrypoint fails the whole compile.');
$assert($throws(static fn () => $stagedCompile(new ArtifactCompiler(beforeDocumentTransform: $entryFailure), $artifact), InvalidArgumentException::class), 'A representability failure on the entrypoint fails the staged compile.');

// 6. Integrity errors on a non-entry page still fail.
$integrity = array(
    'logic' => new LogicException('HTML compilation must provide BlockCompilationOutput.'),
    'identity' => new DocumentIdentityException(array()),
    'runtime' => new RuntimeException('Bundled core block metadata snapshot is unavailable.'),
);
foreach ( $integrity as $name => $error ) {
    $hook = $failing('pricing.html', $error);
    $assert($throws(static fn () => (new ArtifactCompiler(beforeDocumentTransform: $hook))->compile($artifact), get_class($error)), "A {$name} error on a non-entry page still fails the whole compile.");
    $assert($throws(static fn () => $stagedCompile(new ArtifactCompiler(beforeDocumentTransform: $hook), $artifact), get_class($error)), "A {$name} error on a non-entry page still fails the staged compile.");
}

// 7. Empty conversion output is only omittable for a non-entry page
// whose source body is not proven empty.
$emptyBody = '<!doctype html><html><head><title>Empty</title></head><body></body></html>';
foreach (array(
    'omitted' => array('pricing.html', '<!doctype html><html><head><title>Pricing</title><style>.gone{display:none}</style></head><body><noscript><span class="gone">Café</span><span hidden>Sale</span>Shop</noscript></body></html>'),
    'failed' => array('index.html', $emptyBody),
    'kept' => array('pricing.html', $emptyBody),
) as $expected => [$path, $html]) {
    $case = $artifact;
    $case['files'][$path] = $html;
    $whole = (new ArtifactCompiler())->compile($case)->toArray();
    [$staged, $receipts] = $stagedCompile(new ArtifactCompiler(), $case);
    $plan = $whole['source_reports']['wordpress_site_plan'] ?? null;
    $assert($whole['status'] === $staged['status'] && $plan === ($staged['source_reports']['wordpress_site_plan'] ?? null), "Whole and staged compilation agree when an empty conversion is {$expected}.");
    if ('failed' === $expected) {
        $diagnostics = $whole['source_reports']['wordpress_site_plan_diagnostics'] ?? array();
        $assert('failed' === $whole['status'] && null === $plan && array($path) === array_column($diagnostics, 'source_path') && 'empty_block_markup' === ($diagnostics[0]['reason'] ?? null), 'The empty entry page still fails identity validation.');
        $assert($diagnostics === ($staged['source_reports']['wordpress_site_plan_diagnostics'] ?? null), 'The staged entry page fails with the same identity diagnostic.');
        continue;
    }
    WordPressSitePlan::assertValid($plan);
    $pages = array_column($plan['pages'], null, 'source_path');
    $omitted = $omittedOf($plan);
    $receipt = $receipts[$path];
    if ('omitted' === $expected) {
        $assert('success_with_warnings' === $whole['status'] && 2 === count($pages) && isset($pages['index.html'], $pages['about.html']), 'The healthy pages are planned when another page compiles to nothing.');
        $row = $omitted[0] ?? array();
        $assert(1 === count($omitted) && $path === ($row['source_path'] ?? null) && 'page_compile_empty_block_markup' === ($row['reason_code'] ?? null) && str_contains($row['message'], '12 characters; 8 hidden'), 'The omission names the page and counts its source text and hidden text.');
        $expectedReceiptOmission = array('source_path' => $path, 'reason_code' => $row['reason_code'], 'message' => $row['message']);
        $assert(array($expectedReceiptOmission) === ($receipt['terminal_reduction']['omitted_pages'] ?? null) && array() === $receipt['owned_document_paths'], 'The staged receipt records the omission and owns no compiled document.');
    } else {
        $assert(3 === count($pages) && array() === $omitted && true === ($pages[$path]['empty_source_body'] ?? null) && '' === ($pages[$path]['canonical_block_markup'] ?? null), 'A page with a proven empty source body is still kept with empty content.');
    }
}

// The directory names fit individually, but both complete paths exceed 255
// bytes and have the same first 255 bytes. Page ids must retain the suffix.
$prefix = implode('/', array_map('rawurlencode', array(str_repeat('日本語', 5), str_repeat('こんにちは', 3), str_repeat('世界', 5))));
$first = $prefix . '/first.html';
$second = $prefix . '/second.html';
$overLimit = str_repeat($prefix . '/', intdiv(ArtifactPath::MAX_PATH_BYTES, strlen($prefix) + 1) + 1) . 'too-long.html';
$page = static fn (string $name): string => '<!doctype html><html><head><title>' . $name . '</title><style>.' . $name . ':hover{color:teal}</style></head><body><p class="' . $name . '">Page ' . $name . '</p><script>document.querySelector(".' . $name . '").dataset.ready="yes";</script></body></html>';
$home = array('index.html' => '<main><p>Home</p></main>');
foreach (array(
    'long entry with inline files' => array($first, array($first => $page('first')), array($first), null, null),
    'distinct long pages' => array('index.html', $home + array($first => $page('first'), $second => $page('second')), array('index.html', $first, $second), null, null),
    'unsafe path produces a blank derived id before rejection' => array('index.html', $home + array('../bad.html' => $page('bad')), array('index.html'), '../bad.html', null),
    'path over the shared bound' => array('index.html', $home + array($overLimit => $page('bad')), array('index.html'), $overLimit, null),
    'entry over the shared bound' => array($overLimit, $home + array($overLimit => $page('bad')), array(), null, 'usable artifact path'),
    'source-less inline file stays shared' => array('index.html', $home + array('extra.js' => array('kind' => 'js', 'source' => 'inline-script', 'content' => 'window.extra = true;')), array('index.html'), null, null),
    'external blank owner id' => array('index.html', $home, array(), null, 'compilation ownership', array('scope' => 'page', 'id' => '')),
    'external unsafe owner id' => array('index.html', $home, array(), null, 'compilation ownership', array('scope' => 'page', 'id' => '../index.html')),
    'external owner id over the shared bound' => array('index.html', $home, array(), null, 'compilation ownership', array('scope' => 'page', 'id' => $overLimit)),
    'external non-object ownership' => array('index.html', $home, array(), null, 'compilation ownership', 'page'),
) as $label => $case) {
    [$entry, $files, $sources, $omittedPath, $failure] = $case;
    if (isset($case[5])) {
        $files['extra.js'] = array('content' => 'window.extra = true;', 'metadata' => array('compilation' => $case[5]));
    }
    $input = array('entrypoint' => $entry, 'files' => $files);
    if (null !== $failure) {
        foreach (array(
            static fn () => (new ArtifactCompiler())->compile($input),
            static fn () => $stagedCompile(new ArtifactCompiler(), $input),
        ) as $compile) {
            try {
                $compile();
                $assert(false, "$label must be refused.");
            } catch (InvalidArgumentException $error) {
                $assert(str_contains($error->getMessage(), $failure), "$label is refused for the expected reason.");
            }
        }
        continue;
    }
    $compiler = new ArtifactCompiler();
    $whole = $compiler->compile($input)->toArray();
    [$staged, $receipts, $shared] = $stagedCompile($compiler, $input);
    $plan = $whole['source_reports']['wordpress_site_plan'] ?? array();
    $assert(array() !== $plan && $plan === ($staged['source_reports']['wordpress_site_plan'] ?? null), "$label produces the same plan whole and staged.");
    $actual = array_column(array_filter($plan['pages'], static fn (array $row): bool => empty($row['synthetic'])), 'source_path');
    sort($actual, SORT_STRING);
    sort($sources, SORT_STRING);
    $assert($sources === $actual, "$label keeps the full source identities of exactly the expected pages.");
    $omissions = $omittedOf($plan);
    $expectedOmissions = null === $omittedPath ? array() : array(mb_strcut($omittedPath, 0, ArtifactPath::MAX_PATH_BYTES, 'UTF-8'));
    $assert($expectedOmissions === array_column($omissions, 'source_path'), "$label reports exactly the rejected page paths.");
    if (null !== $omittedPath) {
        $assert('page_compile_invalid_path' === $omissions[0]['reason_code'], "$label explains why the page was omitted.");
        $assert(array() === array_intersect(array('inline-style', 'inline-script'), array_column($staged['assets'], 'source')), "$label does not publish the rejected page's inline files.");
    }
    foreach (array_intersect($sources, array($first, $second)) as $path) {
        $owned = array_filter($receipts[$path]['artifact']['files'], static fn (array $file): bool => in_array($file['source'], array('inline-style', 'inline-script'), true));
        $assert(2 === count($owned), "$label carries both inline files in its receipt.");
        foreach ($owned as $file) {
            $assert(array('scope' => 'page', 'id' => $path) === FileOwnership::of($file), "$label keeps the original owner of each inline file.");
            $assert(in_array($file['path'], array_column($staged['assets'], 'path'), true), "$label publishes each inline file.");
        }
    }
    if (isset($files['extra.js'])) {
        $assert(in_array('inline-script', array_column($shared['artifact']['files'], 'source'), true), 'An inline script with no source path does not invent a page id.');
    }
}

echo "omitted-page-receipt contract passed\n";
