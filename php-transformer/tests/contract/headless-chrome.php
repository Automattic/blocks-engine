<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome;

require __DIR__ . '/../Support/HeadlessChrome.php';

$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

// Keep literal launch flags in the helpers, including for non-PHP tests.
$tests = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS));
foreach ($tests as $test) {
    if (!$test->isFile() || !in_array($test->getExtension(), array('php', 'mjs', 'cjs', 'js', 'ts', 'sh', 'py'), true)) {
        continue;
    }
    $path = $test->getPathname();
    if (in_array($path, array(__FILE__, dirname(__DIR__) . '/Support/HeadlessChrome.php'), true)) {
        continue;
    }
    $assert(!preg_match('/--(?:headless|user-data-dir)\b/', (string) file_get_contents($path)), 'Use HeadlessChrome to start Chrome in ' . $path);
}

$dir = sys_get_temp_dir() . '/headless-chrome-' . bin2hex(random_bytes(6));
mkdir($dir);
$override = $dir . "/Chrome's executable";
$pathBrowser = $dir . '/chromium-browser';
try {
    foreach (array($override, $pathBrowser) as $file) {
        file_put_contents($file, <<<'SH'
#!/bin/sh
set -e
for arg do
    case "$arg" in
        --user-data-dir=*)
            profile=${arg#*=}
            test -d "$profile"
            /bin/mkdir "$profile/Default"
            printf 'test state\n' > "$profile/Default/Preferences"
            ;;
    esac
    printf '%s\n' "$arg"
done
SH
        );
        chmod($file, 0700);
    }
    putenv('PATH=' . $dir);
    putenv('CHROME_PATH=' . $override);
    $assert($override === HeadlessChrome::resolve(), 'CHROME_PATH takes precedence over PATH.');
    $child = <<<'PHP'
require $argv[1];
for ($i = 0; $i < 2; ++$i) {
    $flags = array();
    exec(\Automattic\BlocksEngine\PhpTransformer\Tests\Support\HeadlessChrome::command($argv[2]) . ' --dump-dom', $flags, $status);
    if (0 !== $status) {
        exit(2);
    }
    echo json_encode($flags, JSON_THROW_ON_ERROR) . "\n";
}
if ('throw' === $argv[3]) {
    throw new RuntimeException('intentional shutdown test');
}
PHP;
    foreach (array('return', 'throw') as $mode) {
        $output = array();
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($child) . ' -- '
            . escapeshellarg(dirname(__DIR__) . '/Support/HeadlessChrome.php') . ' ' . escapeshellarg($override) . ' ' . $mode . ' 2>&1', $output, $status);
        $assert('return' === $mode ? 0 === $status : 255 === $status && str_contains(implode("\n", $output), 'Uncaught RuntimeException: intentional shutdown test'), 'The child reached the expected exit: ' . implode("\n", $output));
        $profiles = array();
        foreach (array_slice($output, 0, 2) as $line) {
            $flags = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $profileFlag = array_splice($flags, 1 + count(HeadlessChrome::flags()), 1)[0] ?? '';
            $assert(array('--headless', ...HeadlessChrome::flags(), '--dump-dom') === $flags, 'The shared launch quotes a spaced executable path and passes headless flags.');
            $assert(in_array('--use-mock-keychain', $flags, true), 'The shared launch does not require access to the macOS login keychain.');
            $assert(str_starts_with($profileFlag, '--user-data-dir='), 'The launch explicitly sets its profile.');
            $profile = substr($profileFlag, strlen('--user-data-dir='));
            $assert(dirname($profile) === HeadlessChrome::tempDirectory(), 'The profile is below the helper temp directory.');
            $assert(!file_exists($profile), 'PHP shutdown removed the populated profile after ' . $mode . ': ' . $profile);
            $profiles[] = $profile;
        }
        $assert(2 === count(array_unique($profiles)), 'Two commands use different profiles.');
    }

    putenv('CHROME_PATH=' . $dir . '/not-installed');
    $assert($pathBrowser === HeadlessChrome::resolve(), 'An invalid override falls back to a browser on PATH.');

    $configScript = __DIR__ . '/../Support/headless-chrome-config.php';
    $config = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($configScript)), true, 512, JSON_THROW_ON_ERROR);
    $assert($pathBrowser === $config['executablePath'] && HeadlessChrome::flags() === $config['args'], 'Playwright receives the shared executable and flags.');

    unlink($pathBrowser);
    $output = array();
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
