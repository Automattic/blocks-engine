<?php
/**
 * Pins tests/run.php worker mode against process-per-file mode: a script that
 * exits non-zero, one that dies, one that throws, one with a fatal error, and
 * scripts that define the same global function, constant, global variable,
 * static property and ini setting each give the same per-script result and
 * failure output in both modes. Also pins which scripts keep their own
 * process (TestIsolation).
 *
 * @blocks-engine-test own-process: the scratch scripts it writes mention
 * memory functions, which would otherwise route it there by pattern.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/Support/TestIsolation.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\TestIsolation;

$check = static function (bool $condition, string $message): void {
    if ( !$condition ) {
        throw new RuntimeException($message);
    }
};

// Which scripts keep their own process.
foreach ( array(
    'plain script' => array('tests/unit/a.php', '<?php echo "x";', null),
    'defines a global function' => array('tests/unit/a.php', '<?php function f() {}', null),
    'scaling timings' => array('tests/unit/a-scaling.php', '<?php', 'compares its own timings'),
    'explicit marker' => array('tests/unit/a.php', "<?php\n// " . TestIsolation::OWN_PROCESS_MARKER, 'marked ' . TestIsolation::OWN_PROCESS_MARKER),
    'memory limit' => array('tests/unit/a.php', "<?php ini_set('memory_limit', '48M');", 'sets or measures memory'),
    'memory reading' => array('tests/unit/a.php', '<?php $m = memory_get_usage();', 'sets or measures memory'),
    'peak reading' => array('tests/unit/a.php', '<?php memory_reset_peak_usage(); memory_get_peak_usage(true);', 'sets or measures memory'),
    'collector off' => array('tests/unit/a.php', '<?php gc_disable();', 'sets or measures memory'),
    'headless browser' => array('tests/unit/a.php', '<?php HeadlessChrome::available();', 'drives headless Chromium'),
) as $name => [$path, $source, $expected] ) {
    $check($expected === TestIsolation::ownProcessReason($path, $source), "Own-process reason: {$name}");
}
foreach ( array(array(false, true), array('', true), array('1', true), array('0', false), array(' 0 ', false)) as [$env, $expected] ) {
    $check((function_exists('pcntl_fork') && $expected) === TestIsolation::workersAvailable($env), 'Worker opt-out: ' . var_export($env, true));
}

if ( !TestIsolation::workersAvailable(false) ) {
    echo "Test runner worker isolation skipped: pcntl unavailable\n";
    exit(0);
}

$dir = sys_get_temp_dir() . '/blocks-engine-runner-workers-' . bin2hex(random_bytes(6));
mkdir($dir);
$scripts = array(
    'a-exit.php' => 'echo "exit marker\n"; exit(3);',
    'b-die.php' => 'die("die marker\n");',
    'c-die-code.php' => 'echo "die code marker\n"; die(4);',
    'd-throws.php' => 'throw new RuntimeException("throw marker");',
    'e-fatal.php' => 'undefined_function_for_worker_test();',
    // The same names in both: a leak from g makes h fail. h declares inside
    // `if` so its own declarations are not hoisted above its checks.
    'g-defines.php' => 'function blocks_engine_worker_shared(): string { return "g"; } const BLOCKS_ENGINE_WORKER_CONST = "g"; define("BLOCKS_ENGINE_WORKER_DEFINED", "g"); class BlocksEngineWorkerShared { public static int $calls = 0; } BlocksEngineWorkerShared::$calls++; $GLOBALS["blocksEngineWorkerGlobal"] = "g"; ini_set("precision", "5"); putenv("BLOCKS_ENGINE_WORKER_ENV=g"); chdir(sys_get_temp_dir()); register_shutdown_function(static function (): void { echo "shutdown marker\n"; }); echo "defined g\n";',
    'h-defines.php' => 'if (function_exists("blocks_engine_worker_shared") || defined("BLOCKS_ENGINE_WORKER_CONST") || defined("BLOCKS_ENGINE_WORKER_DEFINED") || class_exists("BlocksEngineWorkerShared", false) || isset($GLOBALS["blocksEngineWorkerGlobal"]) || "5" === ini_get("precision") || false !== getenv("BLOCKS_ENGINE_WORKER_ENV") || getcwd() === sys_get_temp_dir()) { echo "leaked state\n"; exit(1); } if (true) { function blocks_engine_worker_shared(): string { return "h"; } class BlocksEngineWorkerShared {} } const BLOCKS_ENGINE_WORKER_CONST = "h"; echo "defined h\n";',
    'i-script.php' => 'if (array(__FILE__) !== array_map("realpath", $argv) || 1 !== $argc || $_SERVER["argv"] !== $argv) { echo "wrong script globals\n"; exit(1); } echo "script globals\n";',
    'j-pass.php' => 'echo "after the failures\n";',
);
foreach ( $scripts as $name => $body ) {
    file_put_contents("{$dir}/{$name}", "<?php\n{$body}\n");
}
$run = static function (string $workers) use ($dir): array {
    $process = proc_open(
        array(PHP_BINARY, dirname(__DIR__) . '/run.php', '--jobs=1', $dir),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        null,
        array(TestIsolation::WORKERS_ENV => $workers) + array_diff_key(getenv(), array('BLOCKS_ENGINE_TEST_OPCACHE' => true))
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    preg_match_all('/^ok +[0-9.]+s \S+\/(\S+)$/m', $output, $passed);
    preg_match_all('/^--- FAIL \S+\/(\S+)\n(.*?)(?=\n--- FAIL |\n\n\d+ tests,)/ms', $output, $failed, PREG_SET_ORDER);
    $failures = array();
    foreach ( $failed as [, $name, $tail] ) {
        $failures[$name] = rtrim($tail);
    }
    sort($passed[1]);
    ksort($failures);

    return array('code' => $code, 'passed' => $passed[1], 'failures' => $failures, 'output' => $output);
};

try {
    $workers = $run('1');
    $processes = $run('0');
    $check(str_contains($workers['output'], 'test workers on (0 own-process tests)'), "Worker mode must run the scripts in workers:\n{$workers['output']}");
    $check(str_contains($processes['output'], 'test workers off (9 own-process tests)'), "BLOCKS_ENGINE_TEST_WORKERS=0 must run each script in its own process:\n{$processes['output']}");
    foreach ( array('worker' => $workers, 'process' => $processes) as $mode => $result ) {
        $check(1 === $result['code'] && str_contains($result['output'], '9 tests, 4 failed'), "{$mode} mode must fail the run and count every failure:\n{$result['output']}");
        $check(array('b-die.php', 'g-defines.php', 'h-defines.php', 'i-script.php', 'j-pass.php') === $result['passed'], "{$mode} mode passes: " . implode(', ', $result['passed']) . "\n{$result['output']}");
        $check(array('a-exit.php', 'c-die-code.php', 'd-throws.php', 'e-fatal.php') === array_keys($result['failures']), "{$mode} mode failures: " . implode(', ', array_keys($result['failures'])) . "\n{$result['output']}");
        foreach ( array('a-exit.php' => 'exit marker', 'c-die-code.php' => 'die code marker', 'd-throws.php' => 'throw marker', 'e-fatal.php' => 'undefined_function_for_worker_test') as $name => $marker ) {
            $check(str_contains($result['failures'][$name], $marker) && str_contains($result['output'], "FAIL {$dir}/{$name}"), "{$mode} mode must name {$name} and keep its output:\n{$result['output']}");
        }
    }
    // Output and messages match line for line, apart from the include frame a
    // worker adds to an uncaught exception's stack trace.
    $normalize = static fn (string $tail): string => preg_replace('/^#\d+ .*test-worker\.php\(\d+\): include\(\)\n/m', '', $tail) ?? $tail;
    foreach ( $processes['failures'] as $name => $tail ) {
        $check(preg_replace('/^#\d+ /m', '#N ', $normalize($workers['failures'][$name])) === preg_replace('/^#\d+ /m', '#N ', $tail), "{$name} output differs between modes:\nworker:\n{$workers['failures'][$name]}\nprocess:\n{$tail}");
    }
} finally {
    array_map('unlink', glob("{$dir}/*.php") ?: array());
    rmdir($dir);
}

echo "Test runner worker isolation matches process-per-file mode\n";
