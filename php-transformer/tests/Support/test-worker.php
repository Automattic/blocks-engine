<?php
/**
 * A reusable tests/run.php worker.
 *
 * Loads the Composer autoloader and every `src/` class once, then reads test
 * script paths, one per line, from file descriptor 3. For each path it forks a
 * child that runs the script at global scope, as `php <path>` would, and
 * writes `done <exit code>` to file descriptor 4 once the child has exited.
 * The forked child shares the compiled classes copy-on-write, and everything
 * the script changes (globals, functions, constants, static properties, ini
 * settings) disappears with the child. An `exit()`, uncaught exception or
 * fatal error ends only the child and becomes that script's exit code.
 * Standard output and error go to the descriptors tests/run.php gave the
 * worker, so the runner attributes them to the script it sent. See
 * TestIsolation for the scripts that keep their own process instead.
 *
 * Writes `ready` to file descriptor 4 once warm.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Preloading needs more heap than a script would; each child gets back the
// configured limit on top of what it inherits.
$blocksEngineWorkerLimit = (string) ini_get('memory_limit');
ini_set('memory_limit', '-1');
$blocksEngineWorkerSource = dirname(__DIR__, 2) . '/src';
foreach ( new RecursiveIteratorIterator(new RecursiveDirectoryIterator($blocksEngineWorkerSource, FilesystemIterator::SKIP_DOTS)) as $blocksEngineWorkerFile ) {
    if ( 'php' === $blocksEngineWorkerFile->getExtension() ) {
        $blocksEngineWorkerClass = 'Automattic\\BlocksEngine\\PhpTransformer\\'
            . str_replace('/', '\\', substr($blocksEngineWorkerFile->getPathname(), strlen($blocksEngineWorkerSource) + 1, -4));
        class_exists($blocksEngineWorkerClass) || interface_exists($blocksEngineWorkerClass) || trait_exists($blocksEngineWorkerClass);
    }
}

$blocksEngineWorkerCommands = fopen('php://fd/3', 'rb');
$blocksEngineWorkerResults = fopen('php://fd/4', 'wb');
if ( false === $blocksEngineWorkerCommands || false === $blocksEngineWorkerResults ) {
    fwrite(STDERR, "Test worker needs descriptors 3 and 4\n");
    exit(2);
}
fwrite($blocksEngineWorkerResults, "ready\n");

while ( false !== ($blocksEngineWorkerLine = fgets($blocksEngineWorkerCommands)) ) {
    $blocksEngineWorkerPid = pcntl_fork();
    if ( 0 === $blocksEngineWorkerPid ) {
        fclose($blocksEngineWorkerCommands);
        fclose($blocksEngineWorkerResults);
        $blocksEngineWorkerLimit = '-1' === trim($blocksEngineWorkerLimit) ? -1 : ini_parse_quantity($blocksEngineWorkerLimit);
        ini_set('memory_limit', (string) ($blocksEngineWorkerLimit < 0 ? -1 : $blocksEngineWorkerLimit + memory_get_usage(true)));
        memory_reset_peak_usage();
        mt_srand();
        // What `php <path>` would see.
        $argv = array(rtrim($blocksEngineWorkerLine, "\r\n"));
        $argc = 1;
        $_SERVER['argv'] = $argv;
        $_SERVER['argc'] = $argc;
        $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_FILENAME'] = $_SERVER['PATH_TRANSLATED'] = $argv[0];
        unset($blocksEngineWorkerLimit, $blocksEngineWorkerSource, $blocksEngineWorkerFile, $blocksEngineWorkerClass, $blocksEngineWorkerCommands, $blocksEngineWorkerResults, $blocksEngineWorkerLine, $blocksEngineWorkerPid);
        include (str_starts_with($argv[0], '/') ? '' : getcwd() . '/') . $argv[0];
        exit(0);
    }
    if ( -1 === $blocksEngineWorkerPid ) {
        fwrite(STDERR, "Test worker could not fork\n");
        $blocksEngineWorkerCode = 70;
    } else {
        pcntl_waitpid($blocksEngineWorkerPid, $blocksEngineWorkerStatus);
        $blocksEngineWorkerCode = pcntl_wifexited($blocksEngineWorkerStatus)
            ? pcntl_wexitstatus($blocksEngineWorkerStatus)
            : 128 + (int) pcntl_wtermsig($blocksEngineWorkerStatus);
    }
    fwrite($blocksEngineWorkerResults, "done {$blocksEngineWorkerCode}\n");
}
