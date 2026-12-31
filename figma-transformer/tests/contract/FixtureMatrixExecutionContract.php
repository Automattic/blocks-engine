<?php

declare(strict_types=1);

require_once __DIR__ . '/SyntheticFigKiwiFixtureBuilder.php';

function blocks_engine_figma_transformer_run_fixture_matrix_execution_contract(callable $assert): void
{
    $figmaRoot = dirname(__DIR__, 2);
    $dir = sys_get_temp_dir() . '/fixture-matrix-execution-' . bin2hex(random_bytes(8));
    mkdir($dir);
    try {
        $payload = SyntheticFigKiwiFixtureBuilder::nodeChangesPayload('Matrix Capture');
        $payload['NODE_CHANGES']['4:1']['node']['width'] = 640;
        $payload['NODE_CHANGES']['4:1']['node']['height'] = 480;
        $fixture = $dir . '/capture.fig';
        rename(SyntheticFigKiwiFixtureBuilder::jsonFigArchive($payload), $fixture);

        // Exercise the real HTTP and provider process boundary without needing Chromium in the PHP suite.
        $provider = $dir . '/provider.php';
        file_put_contents($provider, <<<'PHP'
<?php
$baseUrl = getenv('HOMEBOY_DOM_BOX_BASE_URL');
$paths = json_decode(getenv('HOMEBOY_DOM_BOX_PAGE_PATHS_JSON'), true, 512, JSON_THROW_ON_ERROR);
$targets = json_decode(getenv('HOMEBOY_DOM_BOX_CAPTURE_TARGETS_JSON'), true, 512, JSON_THROW_ON_ERROR);
if ( ! preg_match('~^http://127\.0\.0\.1:\d+$~', $baseUrl)
    || ['/index.html'] !== $paths
    || 640 !== ($targets[0]['viewport']['width'] ?? null)
    || 'data-figma-node-name,data-figma-name' !== getenv('HOMEBOY_DOM_BOX_NODE_NAME_ATTR') ) {
    exit(2);
}
$url = $baseUrl . $paths[0];
$context = stream_context_create(['http' => ['timeout' => 2]]);
$html = file_get_contents($url, false, $context);
$css = file_get_contents($baseUrl . '/style.css', false, $context);
$nodeAttribute = getenv('HOMEBOY_DOM_BOX_NODE_ID_ATTR');
if ( ! $html || ! str_contains($html, 'Matrix Capture First') || ! $css
    || ! preg_match('/' . preg_quote($nodeAttribute, '/') . '="(4:2)"/', $html, $matches) ) {
    exit(3);
}
echo json_encode(['entrypoints' => [[
    'page_path' => $paths[0],
    'page_url' => $url,
    'viewport' => ['width' => 640, 'height' => 900, 'device_scale_factor' => 1],
    'dom_css_loaded' => true,
    'dom_capture_valid' => true,
    'elements' => [['node_id' => $matches[1], 'boundingClientRect' => ['width' => 100]]],
]]], JSON_THROW_ON_ERROR);
PHP);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($figmaRoot . '/scripts/figma-fixture-matrix.php')
            . ' --fixture=' . escapeshellarg($fixture) . ' --frame-ids=4:1 --capture-dom-boxes'
            . ' --output-dir=' . escapeshellarg($dir . '/matrix')
            . ' --dom-box-provider-command=' . escapeshellarg(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($provider));
        exec($command, $output, $exit);
        $summaryPath = $dir . '/matrix/summary.json';
        $summary = is_file($summaryPath) ? json_decode((string) file_get_contents($summaryPath), true) : array();
        $record = $summary['fixtures'][0] ?? array();
        $reportPath = $dir . '/matrix/capture/dom-boxes.json';
        $report = is_file($reportPath) ? json_decode((string) file_get_contents($reportPath), true) : array();
        $assert(0 === $exit && 'completed' === ($record['dom_box_capture']['status'] ?? null), 'fixture-matrix-captures-generated-page-over-http');
        $assert('homeboy/static-artifact-dom-boxes/v1' === ($report['schema'] ?? null), 'fixture-matrix-preserves-dom-box-report-schema');
        $assert('4:2' === ($report['entrypoints'][0]['elements'][0]['node_id'] ?? null), 'fixture-matrix-writes-captured-node');
        $assert('source_layout' === ($report['entrypoints'][0]['comparison_role'] ?? null), 'fixture-matrix-preserves-capture-target-role');
        $assert(0 === ($record['dom_box_rerun_exit_code'] ?? null) && is_file($dir . '/matrix/capture-result-with-dom-boxes.json'), 'fixture-matrix-reruns-with-captured-evidence');
        $url = $report['entrypoints'][0]['page_url'] ?? null;
        $assert(is_string($url) && false === @file_get_contents($url, false, stream_context_create(array('http' => array('timeout' => 1)))), 'fixture-matrix-stops-loopback-server');

        $broken = $dir . '/broken.fig';
        file_put_contents($broken, 'not a Fig archive');
        $benchUri = 'file://' . $figmaRoot . '/bench/figma-fixture-matrix.bench.mjs';
        $args = array('--fixture=' . $broken, '--output-dir=' . $dir . '/failed');
        // Call the default export, just as the Node.js workload runner does.
        $js = 'import run from ' . json_encode($benchUri, JSON_THROW_ON_ERROR) . '; run({args: ' . json_encode($args, JSON_THROW_ON_ERROR) . '});';
        $failed = array();
        exec('node --input-type=module -e ' . escapeshellarg($js) . ' 2>&1', $failed, $benchExit);
        $assert(0 !== $benchExit && str_contains(implode("\n", $failed), '1 failed fixture(s) out of 1, PHP exit 0'), 'fixture-matrix-bench-rejects-failed-fixture-despite-zero-php-exit');

        mkdir($dir . '/empty');
        $empty = array();
        exec('node ' . escapeshellarg($figmaRoot . '/bench/figma-fixture-matrix.bench.mjs')
            . ' --fixture-dir=' . escapeshellarg($dir . '/empty') . ' --only=nonexistent 2>&1', $empty, $emptyExit);
        $assert(0 !== $emptyExit && str_contains(implode("\n", $empty), 'No fixtures selected.'), 'fixture-matrix-bench-rejects-zero-fixtures');
    } finally {
        $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ( $paths as $path ) {
            $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
        }
        rmdir($dir);
    }
}
