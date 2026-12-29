<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require __DIR__ . '/HeadlessChrome.php';

// Playwright supplies its bundled browser as the last fallback on CI hosts
// and creates its own explicit temporary profile when it launches Chromium.
echo json_encode(array(
    'executablePath' => HeadlessChrome::find(true, $argv[1] ?? ''),
    'args' => HeadlessChrome::flags(),
    'tmpdir' => HeadlessChrome::tempDirectory(),
), JSON_THROW_ON_ERROR);
