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

    /** Build a launch command with a fresh profile owned by this PHP process. */
    public static function command(string $executable): string
    {
        return self::commandWithProfile($executable, self::createProfile());
    }

    private static function commandWithProfile(string $executable, string $profile): string
    {
        return self::tmpdirPrefix() . escapeshellarg($executable) . ' --headless ' . implode(' ', self::flags())
            . ' --user-data-dir=' . escapeshellarg($profile);
    }

    private static function createProfile(): string
    {
        $profile = rtrim(self::tempDirectory(), '/') . '/chrome-profile-' . bin2hex(random_bytes(8));
        if ( ! mkdir($profile, 0700) ) {
            throw new \RuntimeException('Could not create Chrome profile: ' . $profile);
        }
        register_shutdown_function(static function () use ($profile): void {
            self::removeProfile($profile);
        });

        return $profile;
    }

    private static function removeProfile(string $profile): void
    {
        // Chrome writes nested files and symlinks. Use an absolute rm path so
        // cleanup also works when a test replaces PATH to stub the browser.
        clearstatcache(true, $profile);
        if ( is_dir($profile) ) {
            exec('/bin/rm -rf ' . escapeshellarg($profile));
        }
    }

    /**
     * Return the page's DOM once an element matching $selector is in it.
     *
     * Use this for a page that measures after its load event: --dump-dom prints
     * at that event, and --timeout only limits the wait for it. Here Chrome is
     * asked over its DevTools pipe until the element exists, so $seconds of real
     * time is an upper limit, never a delay. The page must add the element (or
     * attribute) only when its measurements are complete.
     *
     * @param list<string> $flags Extra browser flags.
     */
    public static function domWhenPresent(string $executable, string $url, string $selector, array $flags = array(), float $seconds = 60.0): string
    {
        $deadline = microtime(true) + $seconds;
        $expression = '(() => { const done = document.querySelector(' . json_encode($selector, JSON_THROW_ON_ERROR) . ');'
            . ' return { state: document.URL + " is " + document.readyState, dom: done && document.documentElement.outerHTML }; })()';
        $profile = self::createProfile();
        $log = $profile . '/stderr.log';
        // `exec` makes the browser, not a shell, the process that is stopped below.
        $command = 'exec env ' . self::commandWithProfile($executable, $profile) . ' --remote-debugging-pipe'
            . ' ' . implode(' ', array_map('escapeshellarg', array(...$flags, $url)));
        $process = proc_open($command, array(
            0 => array('file', '/dev/null', 'r'),
            1 => array('file', '/dev/null', 'w'),
            2 => array('file', $log, 'w'),
            3 => array('pipe', 'r'),
            4 => array('pipe', 'w'),
        ), $pipes);
        if ( ! is_resource($process) ) {
            self::removeProfile($profile);
            throw new \RuntimeException('Chrome did not start: ' . $executable);
        }

        $buffer = '';
        $lastId = 0;
        $state = 'Chrome did not answer';
        $fail = static function (string $reason) use ($selector, $url, &$state, $log): never {
            $stderr = trim(substr((string) file_get_contents($log), -1000));
            throw new \RuntimeException("Missing browser measurements: {$reason} before \"{$selector}\" was in {$url} (last state: {$state})." . ('' === $stderr ? '' : "\nChrome: {$stderr}"));
        };
        // Send one DevTools command and return its reply, skipping events.
        $call = static function (string $method, array $params = array(), ?string $session = null) use ($pipes, $deadline, $seconds, $fail, &$buffer, &$lastId): array {
            $message = array('id' => ++$lastId, 'method' => $method, 'params' => (object) $params);
            if ( null !== $session ) {
                $message['sessionId'] = $session;
            }
            if ( false === @fwrite($pipes[3], json_encode($message, JSON_THROW_ON_ERROR) . "\0") ) {
                $fail('Chrome exited');
            }
            while ( true ) {
                while ( false !== ($end = strpos($buffer, "\0")) ) {
                    $reply = json_decode(substr($buffer, 0, $end), true, 512, JSON_THROW_ON_ERROR);
                    $buffer = substr($buffer, $end + 1);
                    if ( ($reply['id'] ?? null) === $lastId ) {
                        return $reply;
                    }
                }
                $remaining = $deadline - microtime(true);
                if ( $remaining <= 0 ) {
                    $fail("the {$seconds}-second limit passed");
                }
                $read = array($pipes[4]);
                $write = $except = null;
                if ( @stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1e6)) ) {
                    $chunk = fread($pipes[4], 65536);
                    if ( '' === $chunk || false === $chunk ) {
                        $fail('Chrome exited');
                    }
                    $buffer .= $chunk;
                }
            }
        };

        $session = null;
        try {
            while ( true ) {
                if ( null === $session ) {
                    foreach ( $call('Target.getTargets')['result']['targetInfos'] ?? array() as $target ) {
                        if ( 'page' === $target['type'] ) {
                            $session = $call('Target.attachToTarget', array('targetId' => $target['targetId'], 'flatten' => true))['result']['sessionId'] ?? null;
                            break;
                        }
                    }
                }
                if ( null !== $session ) {
                    // A navigation can end the session during the call; attach and ask again.
                    $reply = $call('Runtime.evaluate', array('expression' => $expression, 'returnByValue' => true), $session);
                    $value = $reply['result']['result']['value'] ?? null;
                    if ( is_string($value['dom'] ?? null) ) {
                        return $value['dom'];
                    }
                    $state = $value['state'] ?? json_encode($reply['error'] ?? $reply['result']['exceptionDetails'] ?? $reply);
                    if ( isset($reply['error']) ) {
                        $session = null;
                    }
                }
                if ( microtime(true) >= $deadline ) {
                    $fail("the {$seconds}-second limit passed");
                }
                usleep(20000);
            }
        } finally {
            // Let Chrome stop its child processes, which write to the profile;
            // kill it only if it does not.
            @fwrite($pipes[3], json_encode(array('id' => ++$lastId, 'method' => 'Browser.close')) . "\0");
            fclose($pipes[3]);
            fclose($pipes[4]);
            for ( $attempt = 0; proc_get_status($process)['running'] && $attempt < 500; ++$attempt ) {
                usleep(10000);
            }
            proc_terminate($process, 9);
            proc_close($process);
            self::removeProfile($profile);
        }
    }

    public static function tempDirectory(): string
    {
        $tmp = rtrim(self::absolutePath(sys_get_temp_dir()), '/');

        return strlen($tmp) <= 50 ? ($tmp ?: '/') : '/tmp';
    }

    /**
     * Chrome creates its process-singleton socket under TMPDIR, and Unix
     * socket paths are capped near 104 bytes. Keep the caller's temp
     * directory when its path leaves room for Chrome's socket name, so runs
     * follow a relocated TMPDIR; fall back to /tmp for deep workspace paths.
     */
    private static function tmpdirPrefix(): string
    {
        return 'TMPDIR=' . escapeshellarg(self::tempDirectory()) . ' ';
    }
}
