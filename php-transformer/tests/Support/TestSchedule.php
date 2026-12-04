<?php

declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

final class TestSchedule
{
    /**
     * Queues unmeasured tests first so they get a timing promptly, then known
     * tests from longest to shortest. Breaks ties by path, even on a cold run.
     *
     * @param list<string> $tests
     * @param array<string, float> $durations
     * @return list<string>
     */
    public static function order(array $tests, array $durations): array
    {
        usort($tests, static fn (string $left, string $right): int =>
            (($durations[$right] ?? INF) <=> ($durations[$left] ?? INF)) ?: strcmp($left, $right)
        );

        return $tests;
    }

    /** @return array<string, float> */
    public static function load(string $root): array
    {
        $path = self::cachePath($root);
        $contents = is_file($path) ? @file_get_contents($path) : false;
        $decoded = false === $contents ? null : json_decode($contents, true);
        if ( !is_array($decoded) ) {
            return array();
        }

        $durations = array();
        foreach ( $decoded as $test => $seconds ) {
            if ( is_string($test) && (is_int($seconds) || is_float($seconds)) && is_finite($seconds) && $seconds >= 0 ) {
                $durations[$test] = (float) $seconds;
            }
        }

        return $durations;
    }

    /** @param array<string, float> $durations */
    public static function save(string $root, array $durations): void
    {
        if ( array() === $durations ) {
            return;
        }

        // A run over custom directories should not erase the default suite's timings.
        // Drop entries for files that have disappeared, including scratch suites.
        foreach ( self::load($root) as $test => $seconds ) {
            if ( !isset($durations[$test]) && is_file(str_starts_with($test, '/') ? $test : $root . '/' . $test) ) {
                $durations[$test] = $seconds;
            }
        }
        $json = json_encode($durations, JSON_INVALID_UTF8_SUBSTITUTE);
        if ( false === $json ) {
            return;
        }

        // Cache failures are non-fatal. Rename only a complete write so readers
        // see either the previous cache or the new one during overlapping runs.
        $path = self::cachePath($root);
        $temporary = @tempnam(dirname($path), 'blocks-engine-test-times-');
        if ( false !== $temporary ) {
            if ( @file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $path) ) {
                @unlink($temporary);
            }
        }
    }

    private static function cachePath(string $root): string
    {
        return sys_get_temp_dir() . '/blocks-engine-test-times-' . hash('sha256', $root) . '.json';
    }
}
