<?php

declare(strict_types=1);

/**
 * Serve the generated site until the provider has finished reading it.
 * The provider writes JSON to stdout; diagnostics go to stderr.
 */
function matrix_capture_dom_boxes(string $command, string $artifactRoot, array $entrypoints, string $reportPath, array $targets, string $cwd): int
{
    $server = null;
    $log = tmpfile();
    if ( false === $log ) {
        fwrite(STDERR, "Unable to create a log for the DOM-box capture server.\n");
        return 1;
    }

    $logReader = null;
    try {
        // Read with a separate file handle so polling does not move the server's write offset.
        $logReader = fopen(stream_get_meta_data($log)['uri'], 'rb');
        if ( false === $logReader ) {
            throw new RuntimeException('Could not read the loopback server log.');
        }
        $documentRoot = realpath($artifactRoot);
        if ( false === $documentRoot || ! is_dir($documentRoot) ) {
            throw new RuntimeException('The generated artifact directory does not exist.');
        }
        if ( is_file($reportPath) && ! unlink($reportPath) ) {
            throw new RuntimeException('Could not remove the previous DOM-box report.');
        }

        // Port 0 lets the OS bind a free port without a reserve-and-rebind race.
        $environment = getenv();
        unset($environment['PHP_CLI_SERVER_WORKERS']);
        $server = proc_open(array(PHP_BINARY, '-S', '127.0.0.1:0', '-t', $documentRoot), array(STDIN, $log, $log), $pipes, $cwd, $environment);
        if ( ! is_resource($server) ) {
            throw new RuntimeException('Could not launch the loopback server.');
        }
        $deadline = microtime(true) + 5;
        do {
            rewind($logReader);
            $startup = fread($logReader, 8192);
            if ( preg_match('~Development Server \((http://127\.0\.0\.1:[0-9]+)\) started~', (string) $startup, $matches) ) {
                break;
            }
            if ( ! proc_get_status($server)['running'] || microtime(true) >= $deadline ) {
                throw new RuntimeException('Loopback server did not start: ' . trim((string) $startup));
            }
            usleep(20000);
        } while ( true );

        $environment['HOMEBOY_DOM_BOX_BASE_URL'] = $matches[1];
        $environment['HOMEBOY_DOM_BOX_PAGE_PATHS_JSON'] = json_encode(array_map(static fn (string $page): string => '/' . ltrim($page, '/'), $entrypoints), JSON_THROW_ON_ERROR);
        $environment['HOMEBOY_DOM_BOX_CAPTURE_TARGETS_JSON'] = json_encode($targets, JSON_THROW_ON_ERROR);
        $environment['HOMEBOY_DOM_BOX_NODE_ID_ATTR'] = 'data-figma-node-id';
        $environment['HOMEBOY_DOM_BOX_NODE_NAME_ATTR'] = 'data-figma-node-name,data-figma-name';
        $provider = proc_open($command, array(STDIN, array('pipe', 'w'), STDERR), $pipes, $cwd, $environment);
        if ( ! is_resource($provider) ) {
            throw new RuntimeException('Could not launch the DOM-box provider.');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($provider);
        if ( 0 !== $exitCode ) {
            return $exitCode;
        }

        $payload = json_decode((string) $output, false, 512, JSON_THROW_ON_ERROR);
        if ( ! is_array($payload->entrypoints ?? null) || empty($payload->entrypoints) ) {
            throw new RuntimeException('The provider did not return any DOM-box entrypoints.');
        }
        $report = array(
            'schema' => 'homeboy/static-artifact-dom-boxes/v1',
            'root' => $artifactRoot,
            'entrypoints' => $payload->entrypoints,
        );
        if ( false === file_put_contents($reportPath, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") ) {
            throw new RuntimeException('Could not write ' . $reportPath);
        }
        return 0;
    } catch ( RuntimeException | JsonException $error ) {
        fwrite(STDERR, 'DOM-box capture failed: ' . $error->getMessage() . "\n");
        return 1;
    } finally {
        if ( is_resource($server) ) {
            proc_terminate($server);
            proc_close($server);
        }
        if ( is_resource($logReader) ) {
            fclose($logReader);
        }
        fclose($log);
    }
}
