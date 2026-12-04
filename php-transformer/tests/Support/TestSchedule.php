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

    /**
     * Assigns known tests longest first to the least-loaded shard, then
     * spreads unknown tests by path round-robin. Shard IDs are one-based.
     *
     * @param list<string> $tests
     * @param array<string, float> $durations
     * @param positive-int $count
     * @return array<int, list<string>>
     */
    public static function shards(array $tests, array $durations, int $count): array
    {
        $shards = array_fill(1, $count, array());
        $costs = array_fill(1, $count, 0.0);
        $nextUnknown = 1;
        foreach ( self::order($tests, $durations) as $test ) {
            if ( !isset($durations[$test]) ) {
                $shards[$nextUnknown][] = $test;
                $nextUnknown = $nextUnknown % $count + 1;
                continue;
            }

            $lightest = 1;
            for ( $id = 2; $id <= $count; ++$id ) {
                if ( $costs[$id] < $costs[$lightest] || ($costs[$id] === $costs[$lightest] && count($shards[$id]) < count($shards[$lightest])) ) {
                    $lightest = $id;
                }
            }
            $shards[$lightest][] = $test;
            $costs[$lightest] += $durations[$test];
        }

        return $shards;
    }

    /** @return array<string, float> */
    public static function load(string $root): array
    {
        return self::readDurations(self::cachePath($root));
    }

    /** @return array<string, float> */
    public static function readDurations(string $path): array
    {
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

        // Cache failures are non-fatal.
        $json = json_encode(self::merge(self::cachePath($root), $root, $durations), JSON_INVALID_UTF8_SUBSTITUTE);
        if ( false !== $json ) {
            self::replace(self::cachePath($root), $json);
        }
    }

    /**
     * Records measured durations in a committed manifest: sorted, rounded to
     * hundredths of a second, and merged with the entries already at $path.
     * Tests outside the checkout are machine-specific and left out.
     *
     * @param array<string, float> $durations
     */
    public static function writeManifest(string $path, string $root, array $durations): bool
    {
        $merged = array();
        foreach ( self::merge($path, $root, $durations) as $test => $seconds ) {
            if ( !str_starts_with($test, '/') ) {
                $merged[$test] = round($seconds, 2);
            }
        }
        ksort($merged, SORT_STRING);
        $json = json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

        return false !== $json && self::replace($path, $json . "\n");
    }

    /**
     * A run over custom directories or one shard should not erase other
     * timings. Drops entries for files that have disappeared, including
     * scratch suites.
     *
     * @param array<string, float> $durations
     * @return array<string, float>
     */
    private static function merge(string $path, string $root, array $durations): array
    {
        foreach ( self::readDurations($path) as $test => $seconds ) {
            if ( !isset($durations[$test]) && is_file(str_starts_with($test, '/') ? $test : $root . '/' . $test) ) {
                $durations[$test] = $seconds;
            }
        }

        return $durations;
    }

    /**
     * Renames only a complete write so readers see either the previous file or
     * the new one during overlapping runs.
     */
    private static function replace(string $path, string $contents): bool
    {
        $temporary = @tempnam(dirname($path), 'blocks-engine-test-times-');
        if ( false === $temporary ) {
            return false;
        }
        if ( @file_put_contents($temporary, $contents) !== strlen($contents) || !@chmod($temporary, 0644) || !@rename($temporary, $path) ) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    private static function cachePath(string $root): string
    {
        return sys_get_temp_dir() . '/blocks-engine-test-times-' . hash('sha256', $root) . '.json';
    }
}
