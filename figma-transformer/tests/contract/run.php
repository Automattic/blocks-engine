<?php

declare(strict_types=1);

$suites = array();
foreach ( glob(__DIR__ . '/suites/*.php') ?: array() as $suitePath ) {
    $suites[basename($suitePath, '.php')] = $suitePath;
}
if ( empty($suites) ) {
    fwrite(STDERR, "No Figma Transformer contract suites found.\n");
    exit(1);
}

$suiteName = $argv[1] ?? null;
if ( $argc > 2 || (null !== $suiteName && ! isset($suites[$suiteName])) ) {
    fwrite(STDERR, "Usage: php tests/contract/run.php [suite]\nAvailable suites: " . implode(', ', array_keys($suites)) . "\n");
    exit(1);
}

require_once __DIR__ . '/ContractHelpers.php';

$failures = array();
foreach ( null === $suiteName ? $suites : array($suites[$suiteName]) as $suitePath ) {
    blocks_engine_figma_transformer_run_contract_suite($suitePath, $failures);
}

if ( ! empty($failures) ) {
    fwrite(STDERR, "Figma Transformer contract failures:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

fwrite(STDOUT, "Figma Transformer contract tests passed.\n");
