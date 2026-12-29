<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require __DIR__ . '/HeadlessChrome.php';

// Keep PHP alive until Chrome exits so its shutdown handler owns the profile.
$command = HeadlessChrome::command(HeadlessChrome::find(true));
passthru($command . ' ' . implode(' ', array_map('escapeshellarg', array_slice($argv, 1))), $status);
exit($status);
