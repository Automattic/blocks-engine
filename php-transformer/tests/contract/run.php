<?php
declare(strict_types=1);

// Usage: php tests/contract/run.php [suite]
$suites = array(
    'artifact-inputs',
    'artifact-references',
    'artifact-runtime',
    'buttons-and-links',
    'captured-interactions',
    'companion-blocks',
    'compilation-boundary',
    'disclosures',
    'embeds',
    'format-bridge',
    'forms',
    'html-result',
    'html-runtime',
    'layout-and-style',
    'media',
    'navigation',
    'pattern-registry',
    'rich-text',
    'save-shape',
    'site-plan',
    'tables-and-definition-lists',
    'typography',
    'visual-parity',
);

if ( $argc > 2 || ($argc === 2 && ! in_array($argv[1], $suites, true)) ) {
    fwrite(STDERR, "Usage: php tests/contract/run.php [suite]\nAvailable suites: " . implode(', ', $suites) . PHP_EOL);
    exit(1);
}

require __DIR__ . '/support/Runner.php';

// Keep case variables local to each suite; only the shared setup is in scope.
$runSuite = static function (string $suite) use ($assert, $assertNormalizedFallbackDiagnostic, $compiler): void {
    require __DIR__ . '/suites/' . $suite . '.php';
};

foreach ( $argc === 2 ? array($argv[1]) : $suites as $suite ) {
    $runSuite($suite);
}

if ( $argc === 2 ) {
    fwrite(STDOUT, $argv[1] . " contract passed.\n");
    return;
}

// Keep the existing full-run success messages.
fwrite(STDOUT, "Canonical block style attributes contract passed.\n");
fwrite(STDOUT, "HTML-to-blocks contract passed.\n");
fwrite(STDOUT, "Format bridge scaffold passed.\n");
