<?php

declare(strict_types=1);

require dirname(__DIR__) . '/Support/TestSchedule.php';

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\TestSchedule;

$tests = array('new-z.php', 'long-b.php', 'quick.php', 'long-a.php', 'new-a.php', 'medium.php');
foreach ( array(
    'warm: unknowns first, then longest first, with alphabetical ties' => array(
        array('long-b.php' => 9.5, 'long-a.php' => 9.5, 'quick.php' => 0.0, 'medium.php' => 3.5, 'removed.php' => 99.0),
        array('new-a.php', 'new-z.php', 'long-a.php', 'long-b.php', 'medium.php', 'quick.php'),
    ),
    'cold: alphabetical even with unsorted discovery' => array(
        array(),
        array('long-a.php', 'long-b.php', 'medium.php', 'new-a.php', 'new-z.php', 'quick.php'),
    ),
) as $case => [$durations, $expected] ) {
    $actual = TestSchedule::order($tests, $durations);
    if ( $expected !== $actual ) {
        throw new RuntimeException($case . ': expected ' . implode(', ', $expected) . '; got ' . implode(', ', $actual));
    }
}

// Sharding: each test lands in exactly one shard, known tests by longest
// processing time onto the least-loaded shard, unknown tests round-robin.
$sharding = array('u-c.php', 'g.php', 'a-scaling.php', 'c.php', 'u-a.php', 'f.php', 'b.php', 'u-b.php', 'e.php', 'd.php');
$costs = array('a-scaling.php' => 8.0, 'b.php' => 7.0, 'c.php' => 6.0, 'd.php' => 5.0, 'e.php' => 4.0, 'f.php' => 3.0, 'g.php' => 3.0, 'gone.php' => 50.0);
foreach ( array(
    'one shard keeps the whole selection' => array(
        1,
        array(1 => array('u-a.php', 'u-b.php', 'u-c.php', 'a-scaling.php', 'b.php', 'c.php', 'd.php', 'e.php', 'f.php', 'g.php')),
        array(1 => 36.0),
    ),
    'two shards alternate unknowns and split known cost' => array(
        2,
        array(1 => array('u-a.php', 'u-c.php', 'b.php', 'c.php', 'f.php', 'g.php'), 2 => array('u-b.php', 'a-scaling.php', 'd.php', 'e.php')),
        array(1 => 19.0, 2 => 17.0),
    ),
    'three shards stay within the shortest known test of each other' => array(
        3,
        array(1 => array('u-a.php', 'a-scaling.php', 'f.php', 'g.php'), 2 => array('u-b.php', 'b.php', 'e.php'), 3 => array('u-c.php', 'c.php', 'd.php')),
        array(1 => 14.0, 2 => 11.0, 3 => 11.0),
    ),
    'more shards than tests puts one test per shard' => array(
        12,
        array(1 => array('u-a.php'), 2 => array('u-b.php'), 3 => array('u-c.php'), 4 => array('a-scaling.php'), 5 => array('b.php'), 6 => array('c.php'), 7 => array('d.php'), 8 => array('e.php'), 9 => array('f.php'), 10 => array('g.php'), 11 => array(), 12 => array()),
        null,
    ),
) as $case => [$count, $expected, $expectedCosts] ) {
    $actual = TestSchedule::shards($sharding, $costs, $count);
    $assigned = array_merge(...array_values($actual));
    sort($assigned);
    $selection = $sharding;
    sort($selection);
    if ( $selection !== $assigned ) {
        throw new RuntimeException($case . ': shards must cover every test exactly once; got ' . implode(', ', $assigned));
    }
    if ( $expected !== $actual || TestSchedule::shards(array_reverse($sharding), $costs, $count) !== $actual ) {
        throw new RuntimeException($case . ': unexpected or order-dependent shards ' . json_encode($actual));
    }
    $shardCosts = array_map(static fn (array $shard): float => array_sum(array_map(static fn (string $test): float => $costs[$test] ?? 0.0, $shard)), $actual);
    if ( null !== $expectedCosts && $expectedCosts !== $shardCosts ) {
        throw new RuntimeException($case . ': unexpected shard costs ' . json_encode($shardCosts));
    }
    // Longest-processing-time bound: no shard exceeds another by more than its own last known test.
    if ( max($shardCosts) - min($shardCosts) > 3.0 && $count <= count($costs) ) {
        throw new RuntimeException($case . ': unbalanced shard costs ' . json_encode($shardCosts));
    }
}

// The committed manifest: sorted, rounded, merged with entries for tests that
// still exist, without vanished or machine-specific absolute paths.
$root = sys_get_temp_dir() . '/blocks-engine-durations-' . bin2hex(random_bytes(6));
mkdir($root . '/tests', 0777, true);
try {
    touch($root . '/tests/kept.php');
    touch($root . '/tests/b.php');
    file_put_contents($root . '/durations.json', json_encode(array('tests/kept.php' => 2.5, 'tests/b.php' => 9.0, 'tests/vanished.php' => 1.0)));
    $written = TestSchedule::writeManifest($root . '/durations.json', $root, array('tests/b.php' => 1.23456, 'tests/a.php' => 0.004, '/elsewhere/c.php' => 3.0));
    $expected = "{\n    \"tests/a.php\": 0.0,\n    \"tests/b.php\": 1.23,\n    \"tests/kept.php\": 2.5\n}\n";
    $actual = (string) file_get_contents($root . '/durations.json');
    if ( !$written || $expected !== $actual ) {
        throw new RuntimeException("Duration manifest: expected {$expected}; got {$actual}");
    }
    if ( array('tests/a.php' => 0.0, 'tests/b.php' => 1.23, 'tests/kept.php' => 2.5) !== TestSchedule::readDurations($root . '/durations.json') ) {
        throw new RuntimeException('Duration manifest must read back as written');
    }
} finally {
    array_map('unlink', array_merge(glob($root . '/tests/*') ?: array(), glob($root . '/*.json') ?: array()));
    rmdir($root . '/tests');
    rmdir($root);
}

echo "Test scheduling order passed\n";
