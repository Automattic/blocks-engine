<?php
/**
 * Runs every PHP test script in the given directories in parallel.
 *
 * Each script runs as if it were its own process and signals failure with a
 * nonzero exit code. Files ending in `-fixture.php` are builders that tests
 * require, not tests, and are skipped, as is the `tests/contract/run.php` entry
 * point. Files ending in `-scaling.php` compare their own
 * timings, so they run one at a time after the parallel batch. The parallel
 * batch starts unmeasured tests first, then the longest measured tests, using
 * timings saved in the system temp directory for this checkout, else those in
 * the committed tests/durations.json manifest.
 *
 * Usage: php tests/run.php [--jobs=N] [--shard=I/N] [--write-durations=PATH] [dir ...]
 * Defaults: tests/contract tests/unit. The job count is `--jobs`, else
 * BLOCKS_ENGINE_TEST_JOBS, else the CPUs this process may run on (affinity
 * mask and cgroup quota, not the host count); see TestJobBudget.
 *
 * `--shard=I/N` runs only shard I of N. Every selected test, `-scaling.php`
 * tests included, belongs to exactly one shard, balanced by the committed
 * tests/durations.json manifest (see TestSchedule::shards).
 * `--write-durations=PATH` records this run's timings in a manifest at PATH,
 * keeping the entries of tests that still exist but did not run; regenerate
 * tests/durations.json with `php tests/run.php --jobs=4 --write-durations=tests/durations.json`.
 *
 * Scripts run in `--jobs` long-lived workers (tests/Support/test-worker.php)
 * that load the autoloader and every `src/` class once, then fork a child per
 * script, so a fatal error, exception or exit in one script fails only that
 * script and cannot hide another's failure. Each script still reports its own
 * result, output and duration. Scripts that need a fresh process (see
 * TestIsolation) run in their own process as before, as does every script
 * when pcntl is unavailable or BLOCKS_ENGINE_TEST_WORKERS=0. Set
 * BLOCKS_ENGINE_TEST_OPCACHE=1 to have processes share an opcache file cache,
 * so the autoloader and source classes compile once per change instead of
 * once per process. It is opt-in because
 * every process also maps its own opcache shared memory, which adds up at high
 * job counts.
 */

declare(strict_types=1);

require_once __DIR__ . '/Support/TestIsolation.php';
require_once __DIR__ . '/Support/TestJobBudget.php';
require_once __DIR__ . '/Support/TestPhpIni.php';
require_once __DIR__ . '/Support/TestSchedule.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\TestIsolation;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\TestJobBudget;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\TestPhpIni;
use Automattic\BlocksEngine\PhpTransformer\Tests\Support\TestSchedule;

TestPhpIni::configure();

$root = dirname(__DIR__);
$jobs = 0;
$dirs = array();
$shard = null;
$writeDurations = null;
foreach ( array_slice($argv, 1) as $arg ) {
    if ( str_starts_with($arg, '--jobs=') ) {
        $jobs = (int) substr($arg, 7);
    } elseif ( str_starts_with($arg, '--shard=') ) {
        if ( 1 !== preg_match('/^([1-9][0-9]*)\/([1-9][0-9]*)$/', substr($arg, 8), $match) || (int) $match[1] > (int) $match[2] ) {
            fwrite(STDERR, "--shard must be I/N with 1 <= I <= N, got " . substr($arg, 8) . "\n");
            exit(2);
        }
        $shard = array((int) $match[1], (int) $match[2]);
    } elseif ( str_starts_with($arg, '--write-durations=') && '' !== substr($arg, 18) ) {
        $writeDurations = substr($arg, 18);
    } elseif ( str_starts_with($arg, '--') ) {
        fwrite(STDERR, "Unknown option {$arg}\n");
        exit(2);
    } else {
        $dirs[] = $arg;
    }
}
$dirs = $dirs ?: array('tests/contract', 'tests/unit');
$jobs = TestJobBudget::resolve($jobs, getenv(TestJobBudget::ENV), $jobs > 0 ? 0 : TestJobBudget::availableCpus());

$tests = array();
foreach ( $dirs as $dir ) {
    $absolute = str_starts_with($dir, '/');
    foreach ( glob(($absolute ? rtrim($dir, '/') : $root . '/' . trim($dir, '/')) . '/*.php') ?: array() as $file ) {
        if ( !str_ends_with($file, '-fixture.php') && 'run.php' !== basename($file) ) {
            $tests[] = str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;
        }
    }
}
sort($tests);
$manifest = TestSchedule::readDurations($root . '/tests/durations.json');
if ( null !== $shard ) {
    $tests = TestSchedule::shards($tests, $manifest, $shard[1])[$shard[0]];
    printf("Shard %d/%d: %d tests\n", $shard[0], $shard[1], count($tests));
}
$php = child_php_command($root);
$scaling = array_values(array_filter($tests, static fn (string $test): bool => str_ends_with($test, '-scaling.php')));
$parallel = TestSchedule::order(array_values(array_diff($tests, $scaling)), TestSchedule::load($root) + $manifest);
$workerMode = TestIsolation::workersAvailable(getenv(TestIsolation::WORKERS_ENV));
$workerTests = $workerMode ? TestIsolation::workerTests($parallel, $root) : array();

/**
 * The PHP command each test runs under: this binary plus a shared opcache file
 * cache when OPcache is available and not disabled.
 *
 * Each child loads compiled scripts from the shared file cache into its own
 * opcache shared memory, as production opcache serves them, instead of
 * compiling the autoloader and every source class again. (File-cache-only
 * mode is avoided: it copies scripts into the request heap and pushes tight
 * memory-limit tests over their limit.) Timestamps are revalidated on every
 * load, so an edited file is recompiled rather than served stale.
 *
 * @return list<string>
 */
function child_php_command(string $root): array
{
    $command = array(PHP_BINARY);
    if ( '1' !== getenv('BLOCKS_ENGINE_TEST_OPCACHE') || !extension_loaded('Zend OPcache') ) {
        return $command;
    }
    $cache = sys_get_temp_dir() . '/blocks-engine-test-opcache-' . md5($root . PHP_VERSION);
    if ( !is_dir($cache) && !@mkdir($cache, 0700, true) && !is_dir($cache) ) {
        return $command;
    }
    foreach ( array(
        'opcache.enable_cli' => '1',
        'opcache.file_cache' => $cache,
        'opcache.validate_timestamps' => '1',
        'opcache.revalidate_freq' => '0',
        'opcache.jit' => 'disable',
    ) as $setting => $value ) {
        array_push($command, '-d', $setting . '=' . $value);
    }

    return $command;
}

/**
 * The PHP command a worker runs under: the child command plus opcache shared
 * memory when OPcache is available.
 *
 * A worker's forked children share its opcache memory, so the `src/` classes
 * it preloads stay out of each child's heap, and a vendor class, support file
 * or test script compiled by one child is reused by the next. Unlike opcache
 * in a process per script, this maps one shared memory segment per job.
 * Timestamps are revalidated on every load, as for the file cache. JIT stays
 * off: CI images enable it by default, and it crashed PHP 8.3 test processes.
 *
 * @param list<string> $php
 * @return list<string>
 */
function worker_php_command(array $php): array
{
    if ( !extension_loaded('Zend OPcache') ) {
        return $php;
    }
    foreach ( array(
        'opcache.enable_cli' => '1',
        'opcache.validate_timestamps' => '1',
        'opcache.revalidate_freq' => '0',
        'opcache.memory_consumption' => '256',
        'opcache.interned_strings_buffer' => '32',
        'opcache.jit' => 'disable',
    ) as $setting => $value ) {
        array_push($php, '-d', $setting . '=' . $value);
    }

    return $php;
}

/**
 * Total CPU seconds (user + system) used by finished child processes.
 */
function children_cpu_seconds(): float
{
    $usage = getrusage(1);
    if ( false === $usage ) {
        return 0.0;
    }

    return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
}

/**
 * Records one finished test: its duration, and its output when it failed.
 *
 * @param array<string, float> $durations
 * @param array<string, string> $failures
 */
function record_result(string $test, bool $passed, float $seconds, string $output, array &$durations, array &$failures): void
{
    $durations[$test] = $seconds;
    if ( !$passed ) {
        $failures[$test] = $output;
        fwrite(STDERR, "FAIL {$test}\n");
    } else {
        // One line per finished test keeps long parallel runs observable.
        printf("ok %6.1fs %s\n", $seconds, $test);
    }
}

/**
 * Starts a worker that runs the tests sent to it, writing their output to a
 * log file of its own.
 *
 * @param list<string> $workerPhp Command prefix for the worker.
 * @return array{process: resource, commands: resource, results: resource, log: string, buffer: string, ready: bool, test: ?string, start: float}|null
 */
function start_worker(string $root, array $workerPhp): ?array
{
    $log = tempnam(sys_get_temp_dir(), 'blocks-engine-test-worker-');
    if ( false === $log ) {
        return null;
    }
    $process = proc_open(
        array_merge($workerPhp, array(__DIR__ . '/Support/test-worker.php')),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('file', $log, 'a'), 2 => array('file', $log, 'a'), 3 => array('pipe', 'r'), 4 => array('pipe', 'w')),
        $pipes,
        $root
    );
    if ( !is_resource($process) ) {
        @unlink($log);

        return null;
    }
    stream_set_blocking($pipes[4], false);

    return array('process' => $process, 'commands' => $pipes[3], 'results' => $pipes[4], 'log' => $log, 'buffer' => '', 'ready' => false, 'test' => null, 'start' => 0.0);
}

/**
 * Sends a ready worker its assigned test and empties its log, so the log
 * holds exactly that test's output when the worker reports it done.
 *
 * @param array{commands: resource, log: string, ready: bool, test: ?string, start: float} $worker
 */
function dispatch_test(array &$worker): void
{
    file_put_contents($worker['log'], '');
    $worker['start'] = microtime(true);
    fwrite($worker['commands'], $worker['test'] . "\n");
    fflush($worker['commands']);
}

/** @param array{process: resource, commands: resource, results: resource, log: string} $worker */
function stop_worker(array $worker): void
{
    fclose($worker['commands']);
    fclose($worker['results']);
    proc_close($worker['process']);
    @unlink($worker['log']);
}

/** @param array<int, array{test: ?string}> $workers */
function busy_workers(array $workers): int
{
    return count(array_filter($workers, static fn (array $worker): bool => null !== $worker['test']));
}

/**
 * Runs the tests with at most $jobs at once. Tests in $workerTests run in
 * reusable workers; the rest each get their own process.
 *
 * @param list<string> $tests
 * @param list<string> $php Command prefix for each own-process test.
 * @param list<string> $workerPhp Command prefix for each worker.
 * @param array<string, true> $workerTests
 * @return array{0: array<string, float>, 1: array<string, string>} Durations and failure output, keyed by test.
 */
function run_tests(array $tests, int $jobs, string $root, array $php, array $workerPhp, array $workerTests): array
{
    $running = array();
    $workers = array();
    $failures = array();
    $durations = array();
    $total = count($tests);
    $started = microtime(true);
    $lastProgress = $started;
    while ( array() !== $tests || array() !== $running || busy_workers($workers) > 0 ) {
        while ( count($running) + busy_workers($workers) < $jobs && array() !== $tests ) {
            $test = array_shift($tests);
            if ( isset($workerTests[$test]) ) {
                $id = array_key_first(array_filter($workers, static fn (array $worker): bool => null === $worker['test']));
                if ( null === $id ) {
                    $worker = start_worker($root, $workerPhp);
                    if ( null !== $worker ) {
                        $workers[] = $worker;
                        $id = array_key_last($workers);
                    }
                }
                if ( null !== $id ) {
                    $workers[$id]['test'] = $test;
                    if ( $workers[$id]['ready'] ) {
                        dispatch_test($workers[$id]);
                    }
                    continue;
                }
            }
            $log = tmpfile();
            $process = proc_open(array_merge($php, array($test)), array(0 => array('file', '/dev/null', 'r'), 1 => $log, 2 => $log), $pipes, $root);
            $running[] = array('test' => $test, 'process' => $process, 'log' => $log, 'start' => microtime(true));
        }

        $read = array();
        foreach ( $workers as $worker ) {
            if ( null !== $worker['test'] ) {
                $read[] = $worker['results'];
            }
        }
        $write = null;
        $except = null;
        if ( array() === $read || false === @stream_select($read, $write, $except, 0, 20000) ) {
            usleep(20000);
            $read = array();
        }
        foreach ( $workers as $id => &$worker ) {
            if ( !in_array($worker['results'], $read, true) ) {
                continue;
            }
            $worker['buffer'] .= (string) fread($worker['results'], 8192);
            while ( false !== ($newline = strpos($worker['buffer'], "\n")) ) {
                $line = substr($worker['buffer'], 0, $newline);
                $worker['buffer'] = substr($worker['buffer'], $newline + 1);
                if ( 'ready' === $line ) {
                    $worker['ready'] = true;
                    if ( null !== $worker['test'] ) {
                        dispatch_test($worker);
                    }
                } elseif ( null !== $worker['test'] && 1 === preg_match('/^done (\d+)$/', $line, $match) ) {
                    record_result($worker['test'], '0' === $match[1], microtime(true) - $worker['start'], (string) file_get_contents($worker['log']), $durations, $failures);
                    $worker['test'] = null;
                }
            }
            if ( feof($worker['results']) ) {
                // The worker itself died: fail its test and let a new worker take the rest.
                if ( null !== $worker['test'] ) {
                    record_result($worker['test'], false, microtime(true) - $worker['start'], file_get_contents($worker['log']) . "\nThe test worker exited before reporting this test.\n", $durations, $failures);
                }
                stop_worker($worker);
                unset($workers[$id]);
            }
        }
        unset($worker);

        foreach ( $running as $index => $job ) {
            $status = proc_get_status($job['process']);
            if ( $status['running'] ) {
                continue;
            }
            proc_close($job['process']);
            rewind($job['log']);
            record_result($job['test'], 0 === $status['exitcode'], microtime(true) - $job['start'], (string) stream_get_contents($job['log']), $durations, $failures);
            fclose($job['log']);
            unset($running[$index]);
        }
        $now = microtime(true);
        if ( $now - $lastProgress >= 30 ) {
            printf("%d/%d done, %.1fs\n", count($durations), $total, $now - $started);
            fflush(STDOUT);
            $lastProgress = $now;
        }
    }
    array_map('stop_worker', $workers);

    return array($durations, $failures);
}

$started = microtime(true);
[$durations, $failures] = run_tests($parallel, $jobs, $root, $php, worker_php_command($php), $workerTests);
[$scalingDurations, $scalingFailures] = run_tests($scaling, 1, $root, $php, $php, array());
$durations += $scalingDurations;
$failures += $scalingFailures;
TestSchedule::save($root, $durations);
$manifestWritten = null === $writeDurations
    || TestSchedule::writeManifest(str_starts_with($writeDurations, '/') ? $writeDurations : getcwd() . '/' . $writeDurations, $root, $durations);

arsort($durations);
echo "Slowest:\n";
foreach ( array_slice($durations, 0, 5, true) as $test => $seconds ) {
    printf("  %6.1fs %s\n", $seconds, $test);
}
foreach ( $failures as $test => $output ) {
    $tail = implode("\n", array_slice(explode("\n", rtrim($output)), -15));
    echo "\n--- FAIL {$test}\n{$tail}\n";
}
printf(
    "\n%d tests, %d failed, %.1fs wall, %.1fs cpu, %d jobs, opcache file cache %s, test workers %s (%d own-process tests)\n",
    count($tests),
    count($failures),
    microtime(true) - $started,
    children_cpu_seconds(),
    $jobs,
    count($php) > 1 ? 'on' : 'off',
    $workerMode ? 'on' : 'off',
    count($tests) - count($workerTests)
);
if ( !$manifestWritten ) {
    fwrite(STDERR, "Could not write durations to {$writeDurations}\n");
}
exit(array() === $failures && $manifestWritten ? 0 : 1);
