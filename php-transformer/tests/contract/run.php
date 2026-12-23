<?php
/**
 * Runs the contract tests: `php tests/run.php tests/contract`, with any options passed through.
 */

declare(strict_types=1);

$argv[] = 'tests/contract';
require dirname(__DIR__) . '/run.php';
