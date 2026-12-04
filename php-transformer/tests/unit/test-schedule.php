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

echo "Test scheduling order passed\n";
