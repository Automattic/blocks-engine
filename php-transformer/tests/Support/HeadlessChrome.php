<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

/** Resolve and configure the browser used by the browser contracts. */
final class HeadlessChrome
{
    public const MISSING = 'Chrome not found; install Chrome or set CHROME_PATH to its executable.';

    private const FLAGS = array('--no-sandbox', '--disable-gpu', '--use-mock-keychain');

    /** Return the executable, or an empty string if no browser is installed. */
    public static function resolve(string $fallback = ''): string
    {
        $override = getenv('CHROME_PATH');
        if ( false !== $override && is_file($override) && is_executable($override) ) {
            return self::absolutePath($override);
        }

        foreach ( array('google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser') as $name ) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($name)));
            if ( is_file($path) && is_executable($path) ) {
                return self::absolutePath($path);
            }
        }

        if ( 'Darwin' === PHP_OS_FAMILY ) {
            $home = getenv('HOME');
            $locations = $home ? array('/Applications', $home . '/Applications') : array('/Applications');
            foreach ( $locations as $location ) {
                foreach ( array('Google Chrome', 'Chromium') as $app ) {
                    $path = $location . '/' . $app . '.app/Contents/MacOS/' . $app;
                    if ( is_file($path) && is_executable($path) ) {
                        return $path;
                    }
                }
            }
        }

        return is_file($fallback) && is_executable($fallback) ? self::absolutePath($fallback) : '';
    }

    private static function absolutePath(string $path): string
    {
        // Keep the executable's filename (some Linux launchers are symlinks).
        return str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
    }

    /** Report browser availability once, keeping PHP-only assertions optional where supported. */
    public static function find(bool $required = false, string $fallback = ''): string
    {
        $path = self::resolve($fallback);
        if ( '' === $path ) {
            fwrite(STDERR, ($required ? 'ERROR: ' : 'SKIP browser assertions: ') . self::MISSING . PHP_EOL);
            if ( $required ) {
                exit(1);
            }
        }

        return $path;
    }

    /** @return list<string> */
    public static function flags(): array
    {
        // On macOS, the real keychain can block shutdown after Chrome has
        // written its DOM, causing the teardown watchdog to exit nonzero.
        return self::FLAGS;
    }

    public static function command(string $executable): string
    {
        return self::tmpdirPrefix() . escapeshellarg($executable) . ' --headless ' . implode(' ', self::flags());
    }

    public static function tempDirectory(): string
    {
        $tmp = rtrim(sys_get_temp_dir(), '/');

        return strlen($tmp) <= 50 ? ($tmp ?: '/') : '/tmp';
    }

    /**
     * Chrome creates its process-singleton socket under TMPDIR, and Unix
     * socket paths are capped near 104 bytes. Keep the caller's temp
     * directory when its path leaves room for Chrome's socket name, so runs
     * follow a relocated TMPDIR; fall back to /tmp for deep workspace paths.
     */
    public static function tmpdirPrefix(): string
    {
        return 'TMPDIR=' . escapeshellarg(self::tempDirectory()) . ' ';
    }
}
