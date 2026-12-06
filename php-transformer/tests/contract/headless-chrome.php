<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require __DIR__ . '/../Support/HeadlessChrome.php';

$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

$dir = sys_get_temp_dir() . '/headless-chrome-' . bin2hex(random_bytes(6));
mkdir($dir);
$override = $dir . "/Chrome's executable";
$pathBrowser = $dir . '/chromium-browser';
try {
    foreach (array($override, $pathBrowser) as $file) {
        file_put_contents($file, "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
        chmod($file, 0700);
    }
    putenv('PATH=' . $dir);
    putenv('CHROME_PATH=' . $override);
    $assert($override === HeadlessChrome::resolve(), 'CHROME_PATH takes precedence over PATH.');
    exec(HeadlessChrome::command($override) . ' --dump-dom', $flags, $status);
    $assert(0 === $status && array('--headless', ...HeadlessChrome::flags(), '--dump-dom') === $flags, 'The shared launch quotes a spaced path and passes headless flags.');
    $assert(in_array('--use-mock-keychain', $flags, true), 'The shared launch does not require access to the macOS login keychain.');

    putenv('CHROME_PATH=' . $dir . '/not-installed');
    $assert($pathBrowser === HeadlessChrome::resolve(), 'An invalid override falls back to a browser on PATH.');

    $configScript = __DIR__ . '/../Support/headless-chrome-config.php';
    $config = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($configScript)), true, 512, JSON_THROW_ON_ERROR);
    $assert($pathBrowser === $config['executablePath'] && HeadlessChrome::flags() === $config['args'], 'Playwright receives the shared executable and flags.');

    unlink($pathBrowser);
    if ('Linux' === PHP_OS_FAMILY) {
        $assert($override === HeadlessChrome::resolve($override), 'Playwright can fall back to its bundled browser.');
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($configScript) . ' 2>&1', $output, $status);
        $assert(1 === $status && array('ERROR: ' . HeadlessChrome::MISSING) === $output, 'Missing Chrome produces one actionable line.');
    }
} finally {
    unlink($override);
    if (is_file($pathBrowser)) {
        unlink($pathBrowser);
    }
    rmdir($dir);
}

echo "Headless Chrome contract passed.\n";
