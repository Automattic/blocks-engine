<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\Tests\Support;

/** Shell environment for headless Chrome runs in tests. */
final class HeadlessChrome
{
    /**
     * Chrome creates its process-singleton socket under TMPDIR, and Unix
     * socket paths are capped near 104 bytes. Keep the caller's temp
     * directory when its path leaves room for Chrome's socket name, so runs
     * follow a relocated TMPDIR; fall back to /tmp for deep workspace paths.
     */
    public static function tmpdirPrefix(): string
    {
        $tmp = rtrim(sys_get_temp_dir(), '/');

        return 'TMPDIR=' . escapeshellarg(strlen($tmp) <= 50 ? $tmp : '/tmp') . ' ';
    }

    /** Chrome binary: CHROME_PATH, else macOS Chrome, else chromium/google-chrome on PATH. */
    public static function binary(): string
    {
        $mac = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

        return getenv('CHROME_PATH') ?: (is_executable($mac) ? $mac : (trim((string) shell_exec('command -v chromium || command -v google-chrome || true')) ?: '/usr/bin/google-chrome'));
    }
}
