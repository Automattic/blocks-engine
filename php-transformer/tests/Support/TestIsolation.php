<?php
/**
 * Decides which test scripts tests/run.php may run inside a reusable worker
 * and which keep their own fresh PHP process.
 *
 * A worker forks one child per script after loading the autoloader and every
 * `src/` class, so each script still gets its own copy of globals, functions,
 * constants, static state and ini settings, and its exit code, uncaught
 * exception or fatal error ends only that child. What a forked child cannot
 * reproduce is a fresh heap: it starts with the worker's compiled classes
 * already allocated. Scripts whose assertions depend on the heap or on the
 * process they run in therefore keep a process of their own:
 *
 * - `-scaling.php` scripts compare their own timings and run serially.
 * - Scripts that set `memory_limit` or read absolute memory figures
 *   (`memory_get_usage`, `memory_get_peak_usage`, `memory_reset_peak_usage`,
 *   `gc_disable`), so their budgets mean what they say.
 * - Scripts that drive headless Chromium through HeadlessChrome.
 * - Scripts that declare a class in a `src/` namespace (a test double for a
 *   production class), require a `src/` file by path, or register their own
 *   autoloader: the worker has already loaded every `src/` class.
 * - Any script containing the OWN_PROCESS_MARKER comment.
 */

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

final class TestIsolation
{
    /** Put this text in a comment to keep a script in its own process. */
    public const OWN_PROCESS_MARKER = '@blocks-engine-test own-process';

    /** Set to 0 to run every script in its own process. */
    public const WORKERS_ENV = 'BLOCKS_ENGINE_TEST_WORKERS';

    private const SOURCE_PATTERNS = array(
        'sets or measures memory' => '/\bmemory_limit\b|\bmemory_(?:get_(?:peak_)?usage|reset_peak_usage)\s*\(|\bgc_disable\s*\(/',
        'drives headless Chromium' => '/\bHeadlessChrome\b/',
        // A worker has already loaded every src/ class, so a script cannot
        // replace one with a double, load one by path, or hide one from its
        // own autoloader.
        'replaces or loads src classes itself' => '/^\s*namespace\s+Automattic\\\\BlocksEngine\\\\PhpTransformer\\\\(?!Tests\b)|\b(?:require|include)(?:_once)?\b[^;]*[\'"]\/src\/|\bspl_autoload_register\s*\(/m',
    );

    /**
     * Whether this PHP can run scripts in forking workers, and the environment
     * has not opted out.
     */
    public static function workersAvailable(string|false $env): bool
    {
        return '0' !== (false === $env ? '' : trim($env))
            && function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid');
    }

    /**
     * Why the script must run in its own process, or null when a worker may
     * run it.
     */
    public static function ownProcessReason(string $path, string $source): ?string
    {
        if ( str_ends_with($path, '-scaling.php') ) {
            return 'compares its own timings';
        }
        if ( str_contains($source, self::OWN_PROCESS_MARKER) ) {
            return 'marked ' . self::OWN_PROCESS_MARKER;
        }
        foreach ( self::SOURCE_PATTERNS as $reason => $pattern ) {
            if ( 1 === preg_match($pattern, $source) ) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Tests a worker may run, keyed by path.
     *
     * @param list<string> $tests Paths relative to $root, or absolute.
     * @return array<string, true>
     */
    public static function workerTests(array $tests, string $root): array
    {
        $workerTests = array();
        foreach ( $tests as $test ) {
            $source = @file_get_contents(str_starts_with($test, '/') ? $test : $root . '/' . $test);
            if ( false !== $source && null === self::ownProcessReason($test, $source) ) {
                $workerTests[$test] = true;
            }
        }

        return $workerTests;
    }
}
